<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_teca_admin_hooks(): void
{
    add_action('plugins_loaded', static function () {
        if (!defined('CTECA_TOUR_POST_TYPE') || !function_exists('cteca_tour_source')) {
            return;
        }
        add_filter('corsivo_multilingual_copy_meta_policies', __NAMESPACE__ . '\teca_tour_meta_policies', 100, 2);
        add_filter('corsivo_multilingual_finalize_translation', __NAMESPACE__ . '\validate_teca_tour_translation', 20, 3);
        add_filter('corsivo_multilingual_admin_translation_action', __NAMESPACE__ . '\teca_tour_translation_action', 10, 3);
        add_filter('corsivo_multilingual_editor_note', __NAMESPACE__ . '\teca_tour_editor_note', 10, 2);
        add_action('admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_teca_translation_editor', 30);
        add_filter('post_row_actions', __NAMESPACE__ . '\teca_create_tour_action', 20);
    });
}

function teca_tour_meta_policies(array $policies, string $post_type): array
{
    if ($post_type !== CTECA_TOUR_POST_TYPE) {
        return $policies;
    }

    // Teca generates a new UUID on save and rebuilds the slide index from the sequence block.
    $policies['_cteca_tour_uuid'] = 'ignore';
    $policies['_cteca_tour'] = 'ignore';
    $policies['_cteca_access'] = 'copy';
    $policies['_cteca_initial_artwork'] = 'copy';
    $policies['_cteca_embed'] = 'copy';
    return $policies;
}

function validate_teca_tour_translation($result, int $target_id, int $source_id)
{
    if (is_wp_error($result) || get_post_type($source_id) !== CTECA_TOUR_POST_TYPE) {
        return $result;
    }

    $source = get_post($source_id);
    $target = get_post($target_id);
    if (!$target || !cteca_tour_uuid($target_id) || cteca_tour_uuid($source_id) === cteca_tour_uuid($target_id)
        || cteca_tour_source($source, false)['tour'] !== cteca_tour_source($target, false)['tour']) {
        return new \WP_Error('corsivo_teca_tour_copy', __('The Teca tour structure could not be copied. The translation was not created.', 'corsivo-multilingual'));
    }
    if (function_exists('cteca_access_rule')) {
        $access = cteca_access_rule($source_id, 'tour');
        if ($access !== '' && cteca_access_rule($target_id, 'tour') !== $access) {
            return new \WP_Error('corsivo_teca_tour_access', __('The translated tour would have a different access rule. Check the Teca access settings.', 'corsivo-multilingual'));
        }
    }
    return $result;
}

function teca_tour_has_translated_texts(int $post_id, string $language): bool
{
    if (!function_exists('cteca_content_is_translated') || !cteca_module_enabled('suite_languages')) {
        return false;
    }
    if (!has_filter('corsivo_teca_content_translation') && empty(get_string_catalog('corsivo-teca-content', $language)['names'])) {
        return false;
    }
    return cteca_content_is_translated($post_id, $language);
}

function teca_tour_translation_action(string $html, \WP_Post $post, string $language): string
{
    if ($html !== '' || $post->post_type !== CTECA_TOUR_POST_TYPE || !teca_tour_has_translated_texts($post->ID, $language)) {
        return $html;
    }

    $html = '<span class="cm-list-version"><b>' . esc_html(strtoupper($language)) . '</b> <span>'
        . esc_html__('Texts only', 'corsivo-multilingual') . '</span>';
    if (current_user_can('edit_post', $post->ID) && current_user_can(get_post_type_object($post->post_type)->cap->create_posts)
        && !in_array($post->post_status, ['auto-draft', 'trash'], true)) {
        $title = sprintf(__('Create tour in %s', 'corsivo-multilingual'), admin_language_name($language));
        $html .= ' <a href="' . esc_url(admin_translation_create_url($post->ID, $language)) . '" aria-label="' . esc_attr($title) . '">'
            . '+ ' . esc_html__('Create version', 'corsivo-multilingual') . '</a>';
    }
    return $html . '</span>';
}

function teca_tour_editor_note(string $note, ?\WP_Post $post): string
{
    if (!$post || $post->post_type !== CTECA_TOUR_POST_TYPE) {
        return $note;
    }
    $languages = [];
    foreach (array_diff_key(get_languages(), get_translations('post', $post->ID)) as $code => $language) {
        if (teca_tour_has_translated_texts($post->ID, $code)) {
            $languages[] = $language['name'];
        }
    }
    if (!$languages) {
        return $note;
    }
    $message = sprintf(__('Some texts are available in %s. Create a separate tour to edit the slides in that language.', 'corsivo-multilingual'), implode(', ', $languages));
    return trim($note . ' ' . $message);
}

function teca_create_tour_action(array $actions): array
{
    if (!isset($actions['cteca_create_tour']) || count(get_languages()) < 2 || !in_array(CTECA_TOUR_POST_TYPE, get_settings()['post_types'], true)) {
        return $actions;
    }
    $link = new \WP_HTML_Tag_Processor($actions['cteca_create_tour']);
    if ($link->next_tag('a') && is_string($link->get_attribute('href'))) {
        $link->set_attribute('href', admin_content_url($link->get_attribute('href'), admin_new_language()));
        $actions['cteca_create_tour'] = $link->get_updated_html();
    }
    return $actions;
}

function enqueue_teca_translation_editor(): void
{
    global $post;

    if (!$post instanceof \WP_Post || !in_array(CTECA_TOUR_POST_TYPE, get_settings()['post_types'], true)
        || count(get_languages()) < 2 || !current_user_can('edit_post', $post->ID)) {
        return;
    }
    $tour = $post->post_type === CTECA_TOUR_POST_TYPE && wp_script_is('cteca-tour-visual-editor', 'enqueued');
    if (!$tour && !wp_script_is('cteca-image-editor', 'enqueued')) {
        return;
    }
    $plugin = dirname(__DIR__, 2) . '/corsivo-multilingual.php';
    $assets = dirname($plugin) . '/assets';
    $handle = 'corsivo-multilingual-teca';
    $dependencies = ['wp-api-fetch', 'wp-hooks', $tour ? 'cteca-tour-visual-editor' : 'cteca-image-editor'];
    if ($tour) {
        enqueue_translation_editor_assets(false);
        $dependencies[] = 'corsivo-multilingual-editor';
        wp_enqueue_style($handle, plugins_url('assets/admin-teca.css', $plugin), ['cteca-tour-visual-editor', 'corsivo-multilingual-editor'], (string) filemtime($assets . '/admin-teca.css'));
        add_action('admin_footer', static function () use ($post) {
            echo '<div id="cm-teca-language" hidden>';
            render_translation_editor($post, true);
            echo '</div>';
        });
    }
    $language = $tour ? object_language('post', $post->ID) : admin_content_language();
    $config = [
        'id' => $post->ID,
        'listUrl' => localized_admin_destination(admin_url('edit.php?post_type=' . $post->post_type), $language),
        'language' => $language === 'all' ? default_language() : $language,
    ];
    wp_enqueue_script($handle, plugins_url('assets/admin-teca.js', $plugin), $dependencies, (string) filemtime($assets . '/admin-teca.js'), true);
    wp_add_inline_script($handle, 'window.corsivoTecaLanguages = ' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');
}
