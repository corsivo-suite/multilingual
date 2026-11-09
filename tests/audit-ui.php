<?php

namespace Corsivo\Multilingual {
    function prime_translation_groups(string $type, array $ids): void {}
    function get_translations(string $type, int $id): array { return $GLOBALS['audit_translations'][$id] ?? ['it' => $id]; }
    function save_translation_editor_notice(string $notice): void { $GLOBALS['audit_notices'][] = $notice; }
}

namespace {
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        exit(1);
    }
    $core = realpath($argv[1] ?? '');
    if (!$core || !is_file($core . '/wp-includes/version.php')) {
        throw new RuntimeException('Pass a WordPress core directory. This test does not load WordPress or connect to its database.');
    }
    define('ABSPATH', $core . '/');
    define('WPINC', 'wp-includes');
    define('WP_LANG_DIR', sys_get_temp_dir() . '/corsivo-audit-no-language-files');
    define('Corsivo\Multilingual\SETTINGS_OPTION', 'corsivo_multilingual_settings');
    $GLOBALS['audit_options'] = [
        'corsivo_multilingual_settings' => [
            'languages' => ['it' => ['locale' => 'it_IT', 'name' => 'Italiano'], 'en' => ['locale' => 'en_US', 'name' => 'English'], 'fr' => ['locale' => 'fr_FR', 'name' => 'French']],
            'default_language' => 'it',
        ],
    ];
    function __(string $text, string $domain = ''): string { return $text; }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function is_utf8_charset($charset = null): bool { return true; }
    function get_option(string $name, $default = false) { return $GLOBALS['audit_options'][$name] ?? $default; }
    function update_option(...$arguments): bool { throw new RuntimeException('Invalid input attempted a persistent write.'); }
    function current_user_can(string $capability, ...$arguments): bool { return $capability !== 'edit_term' || !in_array($arguments[0], $GLOBALS['audit_denied_terms'] ?? [], true); }
    function is_admin(): bool { return $GLOBALS['audit_admin'] ?? false; }
    function wp_doing_cron(): bool { return false; }
    function _prime_post_caches(...$arguments): void {}
    function _prime_term_caches(...$arguments): void {}
    function is_post_publicly_viewable(int $id): bool { return ($GLOBALS['audit_statuses'][$id] ?? 'publish') === 'publish'; }
    function get_post_field(string $field, int $id) { return $field === 'post_title' ? ($id === 20 ? 'English' : 'Italian') : ($GLOBALS['audit_post_fields'][$id][$field] ?? ''); }
    function get_post_type(int $id): string { return 'page'; }
    function get_post_meta(...$arguments) { return 0; }
    function get_permalink(int $id): string { return 'https://example.test/page-' . $id . '/'; }
    function home_url(string $path = ''): string { return 'https://example.test' . $path; }
    function is_post_type_hierarchical(string $type): bool { return $type === 'page'; }
    function get_taxonomy(string $taxonomy) { return (object) ['cap' => (object) ['edit_terms' => 'manage_categories', 'manage_terms' => 'manage_categories']]; }
    function wp_verify_nonce(...$arguments): bool { return true; }
    function get_term(int $id) { return new WP_Term((object) ['term_id' => $id, 'taxonomy' => 'category']); }
    function absint($value): int { return abs((int) $value); }

    require ABSPATH . WPINC . '/compat.php';
    require ABSPATH . WPINC . '/plugin.php';
    require ABSPATH . WPINC . '/class-wp-error.php';
    require ABSPATH . WPINC . '/class-wp-term.php';
    require ABSPATH . WPINC . '/formatting.php';
    foreach (['compat-utf8.php', 'utf8.php'] as $file) {
        if (is_file(ABSPATH . WPINC . '/' . $file)) {
            require ABSPATH . WPINC . '/' . $file;
        }
    }
    if (is_file(ABSPATH . WPINC . '/class-wp-token-map.php')) {
        require ABSPATH . WPINC . '/class-wp-token-map.php';
    }
    foreach (['html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-doctype-info', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor'] as $file) {
        require ABSPATH . WPINC . '/html-api/' . $file . '.php';
    }
    require ABSPATH . WPINC . '/class-wp-walker.php';
    require ABSPATH . WPINC . '/nav-menu-template.php';
    foreach (['languages', 'translation-content', 'strings', 'locale', 'navigation', 'term-editor'] as $module) {
        require dirname(__DIR__) . '/includes/' . $module . '.php';
    }
    $checks = 0;
    $check = static function ($actual, $expected, string $label) use (&$checks): void {
        if ($actual !== $expected) {
            throw new RuntimeException($label . ': ' . var_export($actual, true));
        }
        ++$checks;
    };
    $check(is_wp_error(Corsivo\Multilingual\validate_string_translation('%s scored %d', '%d pour %s')), true, 'Unnumbered printf placeholders cannot change argument order');
    $check(Corsivo\Multilingual\validate_string_translation('%1$s scored %2$d', '%2$d pour %1$s'), true, 'Numbered printf placeholders can reorder');
    $check(Corsivo\Multilingual\validate_string_translation('Hello %s', 'Bonjour %s'), true, 'Valid placeholders remain accepted');
    $check(is_wp_error(Corsivo\Multilingual\register_string('audit', "broken\0name", 'Hello')), true, 'String identity rejects NUL bytes');
    $check(is_wp_error(Corsivo\Multilingual\register_string('audit', 'broken-utf8', "Hello \xff")), true, 'Invalid UTF-8 source rejected');

    $catalog_path = tempnam(sys_get_temp_dir(), 'corsivo-audit-po-');
    $catalog = <<<'PO'
msgid ""
msgstr ""
"Content-Type: text/plain; charset=UTF-8\n"
"Plural-Forms: nplurals=2; plural=(n > 1);\n"

msgid "First string"
msgstr "Premiere chaine"

msgid "Second %s"
msgstr "Deuxieme"
PO;
    try {
        file_put_contents($catalog_path, $catalog);
        $check(is_wp_error(Corsivo\Multilingual\import_string_catalog($catalog_path, 'audit', 'fr')), true, 'Late invalid PO entry rejected before writes');
        $check(isset($GLOBALS['corsivo_multilingual_registered_strings']['audit']), false, 'Failed PO import does not register earlier entries');
        file_put_contents($catalog_path, str_replace('plural=(n > 1);', 'plural=(n > 1); garbage', $catalog));
        $check(is_wp_error(Corsivo\Multilingual\import_string_catalog($catalog_path, 'audit', 'fr')), true, 'Plural header rejects trailing garbage');
        file_put_contents($catalog_path, str_replace('msgstr "Deuxieme"', 'msgstr "Deuxieme %s"', $catalog) . "\n\nmsgid \"%d file\"\nmsgid_plural \"%d files\"\nmsgstr[0] \"%d fichier\"\n");
        $check(is_wp_error(Corsivo\Multilingual\import_string_catalog($catalog_path, 'audit', 'fr')), true, 'Incomplete plural entry rejected before writes');
    } finally {
        unlink($catalog_path);
    }

    Corsivo\Multilingual\register_navigation_hooks();
    $check(has_filter('wp_get_nav_menu_items', 'Corsivo\Multilingual\\translated_menu_items'), 20, 'Menu translation runs before core computes active states');
    $check(has_filter('wp_nav_menu_objects', 'Corsivo\Multilingual\\translated_menu_items'), false, 'No late menu object remapping');
    $GLOBALS['audit_translations'][10] = ['it' => 10, 'en' => 20];
    Corsivo\Multilingual\set_current_language('en');
    $GLOBALS['wp_query'] = new class {
        public $queried_object_id = 20;
        public $is_singular = true;
        public $is_home = false;
        public $is_page = true;
        public function get_queried_object() { return (object) ['ID' => 20, 'post_type' => 'page', 'ancestors' => []]; }
    };
    $items = [(object) ['ID' => 101, 'db_id' => 101, 'object_id' => 10, 'object' => 'page', 'type' => 'post_type', 'menu_item_parent' => 0, 'post_parent' => 0, 'classes' => [], 'title' => 'Italian', 'url' => get_permalink(10)]];
    _wp_menu_item_classes_by_context($items);
    $check($items[0]->current, false, 'Source ID does not identify the translated current page');
    $items = apply_filters('wp_get_nav_menu_items', $items);
    _wp_menu_item_classes_by_context($items);
    $check((int) $items[0]->object_id, 20, 'Menu references translated page');
    $check($items[0]->current, true, 'Translated destination receives native aria-current state');
    $check(in_array('current-menu-item', $items[0]->classes, true), true, 'Translated destination receives native active class');

    $privacy_url = static fn(string $url = 'https://example.test/page-10/'): string => apply_filters('privacy_policy_url', $url, 10);
    $check($privacy_url(), get_permalink(20), 'Public privacy policy translation is linked');
    foreach (['draft', 'private'] as $status) {
        $GLOBALS['audit_statuses'][20] = $status;
        $check($privacy_url(), get_permalink(10), 'Non-public privacy policy translation falls back to the original: ' . $status);
    }
    $GLOBALS['audit_statuses'][20] = 'publish';
    $GLOBALS['audit_post_fields'][20]['post_password'] = 'protected';
    $check($privacy_url(), get_permalink(10), 'Password-protected privacy translation falls back to the original');
    unset($GLOBALS['audit_post_fields'][20]);
    unset($GLOBALS['audit_translations'][10]['en']);
    $check($privacy_url(), get_permalink(10), 'Missing privacy translation preserves access to the original policy');
    $GLOBALS['audit_translations'][10]['en'] = 20;
    $GLOBALS['audit_admin'] = true;
    $check($privacy_url(), get_permalink(10), 'Admin privacy policy links remain unchanged');
    $GLOBALS['audit_admin'] = false;
    $GLOBALS['audit_options']['corsivo_multilingual_settings']['post_types'] = ['post'];
    $check($privacy_url(), get_permalink(10), 'Shared pages do not acquire privacy policy translations');
    unset($GLOBALS['audit_options']['corsivo_multilingual_settings']['post_types']);
    $check($privacy_url(''), '', 'Unavailable original privacy policy remains unavailable');

    $_POST = ['corsivo_term_language' => 'en', '_corsivo_term_nonce' => 'valid'];
    $GLOBALS['audit_denied_terms'] = [200];
    Corsivo\Multilingual\save_term_translation_editor_fields(200, 'category');
    $check($GLOBALS['audit_notices'] ?? [], [], 'Object-level edit denial exits before any term mutation');
    $_POST['corsivo_term_link'] = 201;
    $GLOBALS['audit_denied_terms'] = [201];
    Corsivo\Multilingual\save_term_translation_editor_fields(200, 'category');
    $check(count($GLOBALS['audit_notices'] ?? []), 1, 'Linking checks edit permission on the source term');
    echo $checks . " standalone UI audit assertions passed.\n";
}
