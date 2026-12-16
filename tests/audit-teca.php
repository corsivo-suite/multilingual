<?php

namespace Corsivo\Multilingual {
    function get_languages(): array { return ['it' => ['name' => 'Italiano'], 'en' => ['name' => 'English']]; }
    function get_translations(string $type, int $id): array { return $GLOBALS['versions']; }
    function get_string_catalog(string $domain, string $language): array { return ['names' => ['tour/title' => []]]; }
    function admin_language_name(string $language): string { return get_languages()[$language]['name']; }
    function admin_translation_create_url(int $id, string $language): string { return "edit.php?id=$id&language=$language"; }
    function object_language(string $type, int $id): string { return $id === 1 ? 'it' : 'en'; }
}

namespace {
    use Corsivo\Multilingual as ML;

    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        exit(1);
    }

    $core = realpath($argv[1] ?? dirname(__DIR__, 4));
    $teca = realpath($argv[2] ?? dirname(__DIR__, 2) . '/teca');
    if (!is_file($core . '/wp-includes/version.php') || !is_file($teca . '/includes/tour-data.php')) {
        throw new RuntimeException('Pass WordPress and Teca directories. Only local parsers are loaded.');
    }
    define('ABSPATH', $core . '/');
    define('WPINC', 'wp-includes');
    function __($text, $domain) { return $text; }
    function esc_html__($text, $domain) { return esc_html($text); }
    function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_url($value) { return esc_attr($value); }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
    function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
    function sanitize_text_field($value) { return trim(strip_tags($value)); }
    function current_user_can($permission, ...$args) { return $GLOBALS['can_edit']; }
    function get_post_type_object($type) { return (object) ['cap' => (object) ['create_posts' => 'cteca_manage']]; }
    function get_post_type($id) { return get_post($id)->post_type; }
    function get_post($id) { return $GLOBALS['posts'][$id]; }
    function get_registered_meta_keys($type, $subtype = '') { return []; }
    function get_post_meta($id, $key, $single) {
        $value = $GLOBALS['metadata'][$id][$key] ?? null;
        return $single ? ($value ?? '') : ($value === null ? [] : [$value]);
    }
    function add_post_meta($id, $key, $value) {
        if (isset($GLOBALS['metadata'][$id][$key])) return false;
        $GLOBALS['metadata'][$id][$key] = $value;
        return true;
    }
    function wp_slash($value) { return $value; }
    function cteca_access_rule($id, $kind) { return get_post_meta($id, '_cteca_access', true); }
    function cteca_module_enabled($module) { return true; }
    function cteca_content_is_translated($id, $language) { return $GLOBALS['has_texts']; }

    foreach (['plugin', 'class-wp-error', 'class-wp-post', 'class-wp-block-parser-block', 'class-wp-block-parser-frame',
        'html-api/class-wp-html-span', 'class-wp-block-processor', 'class-wp-block-parser', 'blocks'] as $module) {
        $file = ABSPATH . WPINC . '/' . $module . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
    require $teca . '/includes/tour-data.php';
    require dirname(__DIR__) . '/includes/metadata.php';
    require dirname(__DIR__) . '/includes/translations.php';
    require dirname(__DIR__) . '/includes/integrations/teca.php';
    ML\register_teca_admin_hooks();

    $checks = [];
    $check = static function (bool $ok, string $label) use (&$checks) {
        if (!$ok) {
            throw new RuntimeException($label);
        }
        $checks[] = $label;
    };
    $original = new WP_Post((object) ['ID' => 1, 'post_type' => 'cteca_tour', 'post_status' => 'publish']);
    $chapter = cteca_tour_derived_uuid('chapter');
    $slide = cteca_tour_derived_uuid('slide');
    $artwork = cteca_tour_derived_uuid('artwork');
    $audio = 'attachment/' . cteca_tour_derived_uuid('audio');
    $original->post_content = serialize_block(cteca_tour_block(CTECA_TOUR_SEQUENCE_BLOCK, ['narration' => $audio, 'panelTransition' => 'slide'], [
        cteca_tour_block(CTECA_TOUR_CHAPTER_BLOCK, ['id' => $chapter, 'title' => 'Capitolo']),
        cteca_tour_block(CTECA_TOUR_STEP_BLOCK, [
            'id' => $slide, 'layout' => 'left', 'template' => 'detail',
            'items' => [['id' => cteca_tour_derived_uuid('item'), 'ref' => $artwork]],
        ], [cteca_tour_block('core/paragraph', [], [], '<p>Particolare &amp; luce</p>')]),
    ]));
    $copy = clone $original;
    $copy->ID = 2;
    $copy->post_content = ML\translated_post_content($original->post_content, 'en');
    $posts = [1 => $original, 2 => $copy];
    $metadata = [
        1 => ['_cteca_tour_uuid' => cteca_tour_derived_uuid('original')],
        2 => ['_cteca_tour_uuid' => cteca_tour_derived_uuid('copy')],
    ];
    $metadata[2]['_corsivo_translation_source'] = 1;
    $metadata[2]['_corsivo_translation_fingerprint'] = ML\translation_source_fingerprint(1);
    do_action('plugins_loaded');
    $check(!ML\post_translation_state(2)['source_changed'], 'Existing tours keep their fingerprint even without optional metadata');
    $metadata[1] += ['_cteca_access' => 'membership', '_cteca_embed' => '1', '_cteca_initial_artwork' => 28];
    $check(!ML\post_translation_state(2)['source_changed'], 'Copy-only settings do not invalidate existing translations');
    $original->post_title = 'Titolo aggiornato';
    $check(ML\post_translation_state(2)['source_changed'], 'Real changes to the original are still detected');
    $policies = ML\post_meta_policies('cteca_tour', true);
    $check($policies['_cteca_tour_uuid'] === 'ignore' && $policies['_cteca_tour'] === 'ignore', 'Keep UUID and generated index independent');
    $check(ML\copy_translation_metadata(1, 2) === true && $metadata[2]['_cteca_access'] === 'membership'
        && $metadata[2]['_cteca_embed'] === '1' && $metadata[2]['_cteca_initial_artwork'] === 28, 'Carry access, artwork and embed settings only during a copy');
    $check(ML\post_meta_policies('page') === ML\post_meta_policies('page', true), 'Leave other content types alone');
    $check(apply_filters('corsivo_multilingual_finalize_translation', true, 2, 1) === true, 'Teca and WordPress accept the copied tour');
    $source = cteca_tour_source($copy, false);
    $check($source['tour']['steps'][0]['items'][0]['ref'] === $artwork && $source['tour']['options']['narration'] === $audio, 'Keep media references');
    $check($source['tour']['steps'][0]['chapter'] === $chapter && $source['tour']['options']['panelTransition'] === 'slide', 'Keep chapter and transitions');
    $check(str_contains(serialize_blocks($source['cards'][$slide]), 'Particolare &amp; luce'), 'Keep the right slide body');
    $metadata[2]['_cteca_access'] = '';
    $check(is_wp_error(ML\validate_teca_tour_translation(true, 2, 1)), 'Reject a less restrictive access policy');
    $metadata[2] = $metadata[1];
    $check(is_wp_error(ML\validate_teca_tour_translation(true, 2, 1)), 'Reject a duplicate tour UUID');
    $metadata[2]['_cteca_tour_uuid'] = cteca_tour_derived_uuid('copy');
    $copy->post_content = '';
    $check(is_wp_error(ML\validate_teca_tour_translation(true, 2, 1)), 'Reject a missing slide sequence');

    $versions = ['it' => 1];
    $has_texts = false;
    $can_edit = true;
    $check(ML\teca_tour_translation_action('', $original, 'en') === '', 'No strings use the standard action');
    $has_texts = true;
    $html = ML\teca_tour_translation_action('', $original, 'en');
    $check(str_contains($html, 'Texts only') && str_contains($html, 'Create version'), 'A localized string is not a second tour');
    $check(str_contains(ML\teca_tour_editor_note('', $original), 'English'), 'Name the language with translated strings');
    $can_edit = false;
    $check(!str_contains(ML\teca_tour_translation_action('', $original, 'en'), 'href='), 'No create link without permission');
    $versions['en'] = 2;
    $check(ML\teca_tour_editor_note('', $original) === '', 'A linked post takes precedence over strings');
    echo json_encode(['passed' => count($checks), 'checks' => $checks], JSON_PRETTY_PRINT), "\n";
}
