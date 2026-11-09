<?php

use function Corsivo\Multilingual\create_post_translation;
use function Corsivo\Multilingual\create_term_translation;
use function Corsivo\Multilingual\get_media_translation;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\get_translations;
use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\insert_term;
use function Corsivo\Multilingual\object_language;
use function Corsivo\Multilingual\save_term_translation_editor;
use function Corsivo\Multilingual\set_media_translation;
use function Corsivo\Multilingual\translated_post_content;
use function Corsivo\Multilingual\unlink_term_translation;
use function Corsivo\Multilingual\valid_term_editor_submission;
use function Corsivo\Multilingual\with_language;

$frontend_probe = PHP_SAPI === 'cli' && !defined('ABSPATH') && ($argv[1] ?? '') === '--frontend';
if ($frontend_probe) {
    $runtime = realpath($argv[2] ?? '');
    if (!$runtime || !is_file($runtime . '/wp-load.php') || basename(dirname($runtime)) !== 'corsivo-multilingual-phase1-runtime') {
        throw new RuntimeException('The isolated frontend runtime is required.');
    }
    $_SERVER['HTTP_HOST'] = '127.0.0.1:8878';
    $_SERVER['REQUEST_URI'] = '/site/en/';
    require $runtime . '/wp-load.php';
}

if ((!$frontend_probe && (!defined('WP_CLI') || !WP_CLI)) || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME
    || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

$checks = [];
$posts = [];
$terms = [];
$prefix = 'editor-ext-' . substr(wp_generate_uuid4(), 0, 8);
$original_user = get_current_user_id();
$original_post = $_POST;
$administrator = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0];
wp_set_current_user($administrator);
$check = static function ($actual, $expected, $label) use (&$checks) {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', received ' . wp_json_encode($actual));
    }
    $checks[] = $label;
};
$valid = static function ($result) {
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    }
    return $result;
};
$make_term = static function ($suffix, $language, $parent = 0) use (&$terms, $prefix, $valid) {
    $created = $valid(insert_term($prefix . $suffix, 'category', $language, null, ['slug' => $prefix . $suffix, 'parent' => $parent]));
    $terms[] = (int) $created['term_id'];
    return (int) $created['term_id'];
};
$translate_term = static function ($source_id, $language) use (&$terms, $valid) {
    $id = $valid(create_term_translation($source_id, $language));
    $terms[] = $id;
    return $id;
};

if ($frontend_probe) {
    $settings = Corsivo\Multilingual\get_settings();
    $theme = get_stylesheet();
    $make_template = static function ($suffix, $type, $content) use (&$posts, $prefix, $theme, $valid) {
        $source = $valid(insert_post(['post_type' => $type, 'post_status' => 'publish', 'post_title' => $prefix . $suffix, 'post_name' => $prefix . $suffix, 'post_content' => $content], 'it'));
        $posts[] = $source;
        wp_set_object_terms($source, $theme, 'wp_theme');
        $target = $valid(create_post_translation($source, 'en'));
        $posts[] = $target;
        wp_update_post(['ID' => $target, 'post_status' => 'publish', 'post_name' => $prefix . $suffix . '-english', 'post_content' => str_replace('Italian', 'English', $content)]);
        return [$source, $target];
    };
    try {
        $valid(Corsivo\Multilingual\update_settings(['post_types' => array_values(array_unique(array_merge($settings['post_types'], ['wp_template', 'wp_template_part'])))]));
        [$template_it, $template_en] = $make_template('-page', 'wp_template', '<!-- wp:paragraph --><p>Italian template</p><!-- /wp:paragraph -->');
        [$part_it, $part_en] = $make_template('-header', 'wp_template_part', '<!-- wp:paragraph --><p>Italian header</p><!-- /wp:paragraph -->');
        with_language('en', static function () use ($check, $theme, $template_it, $template_en, $part_it, $part_en) {
            $slug = get_post_field('post_name', $template_it);
            $id = $theme . '//' . $slug;
            $template = get_block_template($id);
            $check((int) ($template->wp_id ?? 0), $template_en, 'Core single-template lookup resolves translations with different slugs');
            $check($template->slug, $slug, 'Translated templates preserve the logical hierarchy slug');
            $check(str_contains($template->content, 'English template'), true, 'Core template lookup returns translated content');
            $templates = get_block_templates(['slug__in' => [$slug]]);
            $check(array_map('intval', wp_list_pluck($templates, 'wp_id')), [$template_en], 'Core template list resolves translated database templates');
            $all_templates = get_block_templates();
            $check(count(array_filter($all_templates, static fn($candidate) => (int) ($candidate->wp_id ?? 0) === $template_en)), 1, 'A template translation group appears only once in public template lists');
            $resolved = resolve_block_template('page', [$slug . '.php'], '');
            $check((int) ($resolved->wp_id ?? 0), $template_en, 'Native template hierarchy selects the translated template');
            $part_block = '<!-- wp:template-part ' . wp_json_encode(['slug' => get_post_field('post_name', $part_it), 'theme' => $theme]) . ' /-->';
            $rendered = do_blocks($part_block);
            $check(str_contains($rendered, 'English header'), true, 'Core template-part rendering follows the translated slug');
            $check(str_contains($rendered, 'Italian header'), false, 'Core template-part rendering does not leak source content');
            wp_set_object_terms($template_en, 'unrelated-theme', 'wp_theme');
            $check(get_block_template($id), null, 'Template translations cannot cross theme ownership');
            wp_set_object_terms($template_en, $theme, 'wp_theme');
            wp_update_post(['ID' => $template_en, 'post_status' => 'draft']);
            $check(get_block_template($id), null, 'Single-template lookup never serves draft translations');
            $check(get_block_templates(['slug__in' => [$slug]]), [], 'Template hierarchy omits unpublished translations');
            wp_update_post(['ID' => $template_en, 'post_status' => 'publish']);
            wp_update_post(['ID' => $part_en, 'post_status' => 'draft']);
            $check(str_contains(do_blocks($part_block), 'English header'), false, 'Template-part rendering never serves a draft translation');
        });
        $source = $valid(insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Public source', 'post_name' => $prefix . '-public'], 'it'));
        $posts[] = $source;
        $target = $valid(create_post_translation($source, 'en'));
        $posts[] = $target;
        $public = $valid(insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Valid child', 'post_name' => $prefix . '-child'], 'en'));
        $posts[] = $public;
        with_language('en', static function () use ($check, $source, $target, $public) {
            $link = static fn($id, $label) => '<!-- wp:navigation-link ' . wp_json_encode(['id' => $id, 'kind' => 'post-type', 'type' => 'page', 'url' => get_permalink($id), 'label' => $label]) . ' /-->';
            $check(trim(do_blocks($link($source, 'Draft translation label'))), '', 'A draft translation hides its published source navigation link');
            $check(trim(do_blocks($link($target, 'Saved draft label'))), '', 'Previously saved draft navigation links produce no public markup');
            wp_update_post(['ID' => $target, 'post_status' => 'private']);
            $parent = '<!-- wp:navigation-submenu ' . wp_json_encode(['id' => $target, 'kind' => 'post-type', 'type' => 'page', 'url' => get_permalink($target), 'label' => 'Private parent label']) . ' -->' . $link($public, 'Valid child label') . '<!-- /wp:navigation-submenu -->';
            $rendered = do_blocks($parent);
            $check(str_contains($rendered, 'Private parent label'), false, 'Private navigation parents are hidden even for an administrator');
            $check(str_contains($rendered, 'Valid child label'), true, 'Removing a private navigation parent preserves its public children');
            $check(str_contains($rendered, esc_url(get_permalink($public))), true, 'Promoted navigation children retain their public destinations');
        });
        $original_policy = get_option('wp_page_for_privacy_policy');
        update_option('wp_page_for_privacy_policy', $source);
        try {
            with_language('en', static function () use ($check, $source, $target) {
                $check(get_privacy_policy_url(), get_permalink($source), 'Private privacy policy translations fall back to the source policy');
                wp_update_post(['ID' => $target, 'post_status' => 'publish']);
                $check(get_privacy_policy_url(), get_permalink($target), 'Native privacy policy URL resolves to the public translation');
                wp_update_post(['ID' => $target, 'post_password' => 'protected']);
                $check(get_privacy_policy_url(), get_permalink($source), 'Protected privacy policy translations retain public source access');
                wp_update_post(['ID' => $target, 'post_status' => 'draft', 'post_password' => '']);
                $check(get_privacy_policy_url(), get_permalink($source), 'Draft privacy policy translations never replace the public source');
            });
        } finally {
            update_option('wp_page_for_privacy_policy', $original_policy);
        }
        $valid(Corsivo\Multilingual\update_settings(['post_types' => array_values(array_diff($settings['post_types'], ['wp_template', 'wp_template_part']))]));
        with_language('en', static function () use ($check, $theme, $template_it) {
            $template = get_block_template($theme . '//' . get_post_field('post_name', $template_it));
            $check((int) ($template->wp_id ?? 0), $template_it, 'Unconfigured template post types retain native shared-template behavior');
        });
    } finally {
        foreach (array_reverse($posts) as $post_id) {
            wp_delete_post($post_id, true);
        }
        Corsivo\Multilingual\update_settings($settings);
        wp_set_current_user($original_user);
    }
    echo '@@CM_FRONTEND_EXTENSIONS_REPORT@@' . wp_json_encode(['checks' => $checks]) . PHP_EOL;
    return;
}

try {
    $_POST = [];
    $parent = $make_term('-parent', 'it');
    $parent_en = $translate_term($parent, 'en');
    $term = $make_term('-child', 'it', $parent);
    $term_en = $translate_term($term, 'en');
    $check(object_language('term', $term_en), 'en', 'Term translations receive the requested language');
    $check(get_translations('term', $term)['en'], $term_en, 'Translated terms share a group');
    $check((int) get_term($term_en)->parent, $parent_en, 'Term translations map translated parents');
    $check(get_term($term_en)->slug, get_term($term)->slug, 'Equal term slugs are preserved across languages');
    $check(create_term_translation($term, 'en'), $term_en, 'Term creation is idempotent');
    $term_fr = $translate_term($term, 'fr');
    $check((int) get_term($term_fr)->parent, 0, 'Missing term parents are not assigned across languages');
    $valid(unlink_term_translation($term_fr));
    $check(get_translations('term', $term_fr), ['fr' => $term_fr], 'Term unlink preserves its language');
    $check(isset(get_translations('term', $term)['fr']), false, 'Term unlink invalidates the former group cache');
    $check(valid_term_editor_submission('category'), false, 'Term editing requires its own nonce');
    $_POST = ['taxonomy' => 'category', 'corsivo_term_language' => 'it', 'corsivo_term_create' => 'en', '_corsivo_term_nonce' => wp_create_nonce('corsivo_term_editor_category')];
    $check(valid_term_editor_submission('category'), true, 'Authorized native term forms are accepted');
    $standalone = $make_term('-native-form', 'it');
    if (isset(get_translations('term', $standalone)['en'])) {
        $terms[] = get_translations('term', $standalone)['en'];
    }
    save_term_translation_editor($standalone, get_term($standalone)->term_taxonomy_id, 'category');
    $created_native = get_translations('term', $standalone)['en'];
    $terms[] = $created_native;
    $check(object_language('term', $created_native), 'en', 'Native term save creates its translation without recursive reassignment');
    $check(count(get_translations('term', $standalone)), 2, 'Native term save creates a single linked translation');
    wp_set_current_user(0);
    $check(valid_term_editor_submission('category'), false, 'Term forms reject users without edit permissions');
    wp_set_current_user($administrator);
    $_POST = [];
    $missing_term = $make_term('-missing', 'it');
    $source = $valid(insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => $prefix, 'post_name' => $prefix], 'it'));
    $posts[] = $source;
    wp_set_object_terms($source, [$term, $missing_term], 'category');
    $target = $valid(create_post_translation($source, 'en'));
    $posts[] = $target;
    $check(array_map('intval', wp_get_object_terms($target, 'category', ['fields' => 'ids', 'corsivo_language' => 'all'])), [$term_en], 'Post cloning uses only the translated category IDs');
    $check(get_post_meta($target, '_corsivo_translation_missing', true)['terms'], [$missing_term], 'Missing category translations are reported');
    $check(object_language('post', $target), 'en', 'Copying taxonomies leaves the derived language index consistent');
    wp_update_post(['ID' => $target, 'post_status' => 'publish']);
    $block = '<!-- wp:navigation-link ' . wp_json_encode(['id' => $source, 'kind' => 'post-type', 'type' => 'post', 'url' => get_permalink($source), 'label' => 'Original']) . ' /-->';
    $translated = parse_blocks(translated_post_content($block, 'en'))[0];
    $check($translated['attrs']['id'], $target, 'Navigation block references map to translated posts');
    $check($translated['attrs']['url'], get_permalink($target), 'Navigation block URLs match the translated object');
    $check($translated['attrs']['label'], 'Original', 'Reference remapping preserves authored navigation labels');
    $attachment = $valid(wp_insert_attachment(['post_title' => 'Original image', 'post_excerpt' => 'Original caption', 'post_status' => 'inherit', 'post_mime_type' => 'image/png', 'guid' => 'http://example.invalid/shared.png'], '', 0, true));
    $posts[] = $attachment;
    update_post_meta($attachment, '_wp_attachment_image_alt', 'Original alternative text');
    $original_url = wp_get_attachment_url($attachment);
    $valid(set_media_translation($attachment, 'en', ['alt' => 'English alternative text', 'title' => 'English title', 'caption' => '<em>English caption</em>', 'description' => '<script>unsafe()</script><p>Description</p>']));
    $media = get_media_translation($attachment, 'en');
    $check($media['alt'], 'English alternative text', 'Attachment alternative text can be localized');
    $check($media['caption'], '<em>English caption</em>', 'Localized captions preserve allowed markup');
    $check(str_contains($media['description'], '<script'), false, 'Localized attachment descriptions reject script markup');
    $check(wp_get_attachment_url($attachment), $original_url, 'Media translations share the original file URL');
    $check(get_post_field('post_title', $attachment), 'Original image', 'Media translations preserve original attachment fields');
    $valid(set_media_translation($attachment, 'en', ['alt' => null]));
    $check(isset(get_media_translation($attachment, 'en')['alt']), false, 'Clearing a media translation restores the original-field fallback');
    $check(set_media_translation($source, 'en', ['alt' => 'Invalid'])->get_error_code(), 'corsivo_invalid_media_translation', 'Media translation rejects ordinary posts');
    $locale = get_locale();
    $check(with_language('en', static fn() => get_locale()), $locale, 'Content-language scopes do not change the CLI/editor locale');
} finally {
    $_POST = [];
    wp_set_current_user($administrator);
    foreach (array_reverse(array_unique($posts)) as $post_id) {
        if (get_post_type($post_id) === 'attachment') {
            wp_delete_attachment($post_id, true);
        } else {
            wp_delete_post($post_id, true);
        }
    }
    foreach (array_reverse(array_unique($terms)) as $term_id) {
        wp_delete_term($term_id, 'category');
    }
    unset($GLOBALS['corsivo_term_editor_redirect']);
    $_POST = $original_post;
    wp_set_current_user($original_user);
}

echo '@@CM_EDITOR_EXTENSIONS_REPORT@@' . wp_json_encode(['checks' => $checks]) . PHP_EOL;
