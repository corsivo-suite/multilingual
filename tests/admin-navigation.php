<?php

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

define('ABSPATH', dirname(__DIR__, 4) . '/');
define('Corsivo\\Multilingual\\SETTINGS_OPTION', 'corsivo_multilingual_settings');

$actions = $menus = $submenus = $styles = $scripts = [];
$can_manage = true;
$checks = 0;

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['actions'][$hook][$callback] = $priority;
}
function add_filter(...$arguments) {}
function plugin_basename($file) { return basename(dirname($file)) . '/' . basename($file); }
function __($text, $domain = '') {
    return ['Translations' => 'Traduzioni', 'Texts' => 'Testi', 'Languages and settings' => 'Lingue e impostazioni'][$text] ?? $text;
}
function esc_attr__($text, $domain = '') { return htmlspecialchars(__($text, $domain), ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars($text, ENT_QUOTES); }
function esc_url($url) { return htmlspecialchars($url, ENT_QUOTES); }
function add_menu_page($title, $label, $capability, $slug, $callback, $icon, $position) {
    $GLOBALS['menus'][$slug] = compact('title', 'label', 'capability', 'callback', 'icon', 'position');
    return 'toplevel_page_' . $slug;
}
function add_submenu_page($parent, $title, $label, $capability, $slug, $callback) {
    $GLOBALS['submenus'][$parent][$slug] = compact('title', 'label', 'capability', 'callback');
    return $slug === $parent ? 'toplevel_page_' . $slug : 'traduzioni_page_' . $slug;
}
function current_user_can($capability) { return $capability === 'manage_options' && $GLOBALS['can_manage']; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($arguments, $url) { return $url . '?' . http_build_query($arguments); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value); }
function wp_safe_redirect($url) { throw new RuntimeException($url); }
function plugins_url($path, $plugin) { return 'https://example.test/plugins/corsivo-multilingual/' . $path; }
function wp_enqueue_style($handle, ...$arguments) { $GLOBALS['styles'][] = $handle; }
function wp_enqueue_script($handle, ...$arguments) { $GLOBALS['scripts'][] = $handle; }
function wp_set_script_translations(...$arguments) {}
function test_assert($condition, $message) {
    ++$GLOBALS['checks'];
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

require dirname(__DIR__) . '/includes/settings.php';
require dirname(__DIR__) . '/includes/settings-screen.php';
require dirname(__DIR__) . '/includes/strings.php';
require dirname(__DIR__) . '/includes/strings-screen.php';

Corsivo\Multilingual\register_settings_hooks();
Corsivo\Multilingual\register_string_hooks();
$root_callback = 'Corsivo\\Multilingual\\register_string_translator';
$settings_callback = 'Corsivo\\Multilingual\\register_language_settings_page';
$redirect_callback = 'Corsivo\\Multilingual\\redirect_legacy_admin_page';
test_assert($actions['admin_menu'][$root_callback] < $actions['admin_menu'][$settings_callback], 'The translation root must exist before its settings submenu.');
test_assert(isset($actions['admin_menu'][$redirect_callback]) && !isset($actions['admin_init'][$redirect_callback]), 'Legacy redirects must run before WordPress checks page access.');

Corsivo\Multilingual\register_string_translator();
Corsivo\Multilingual\register_language_settings_page();
$parent = 'corsivo-multilingual-strings';
test_assert(count($menus) === 1 && isset($menus[$parent]), 'Translations must own its root without another plugin.');
test_assert($menus[$parent]['label'] === 'Traduzioni' && $menus[$parent]['position'] === 27, 'The translation root does not follow the suite navigation.');
test_assert(array_keys($submenus[$parent]) === [$parent, 'corsivo-languages'], 'Texts and language settings must be reachable from the same area.');
test_assert($submenus[$parent][$parent]['label'] === 'Testi', 'The first submenu must identify the string workspace.');
foreach (array_merge(array_values($menus), array_values($submenus[$parent])) as $page) {
    test_assert($page['capability'] === 'manage_options' && is_callable($page['callback']), 'Menu capabilities or callbacks changed unexpectedly.');
}
test_assert(isset($actions['load-toplevel_page_' . $parent]['Corsivo\\Multilingual\\set_string_translator_title']), 'The translation page title hook was lost.');

Corsivo\Multilingual\enqueue_language_settings_assets('dashboard');
Corsivo\Multilingual\enqueue_string_translator_assets('dashboard');
test_assert(!$styles && !$scripts, 'Translation assets leaked to another admin screen.');
Corsivo\Multilingual\enqueue_language_settings_assets('traduzioni_page_corsivo-languages');
test_assert($styles === ['corsivo-multilingual-workspace', 'corsivo-multilingual-settings'] && $scripts === ['corsivo-multilingual-settings'], 'Language assets did not use the registered localized page hook.');
$styles = $scripts = [];
Corsivo\Multilingual\enqueue_string_translator_assets('toplevel_page_' . $parent);
test_assert($styles === ['corsivo-multilingual-workspace', 'corsivo-multilingual-strings'] && $scripts === ['corsivo-multilingual-strings'], 'String assets did not follow the new top-level screen.');
foreach (['strings', 'languages'] as $active) {
    ob_start();
    Corsivo\Multilingual\render_admin_workspace_navigation($active);
    $navigation = ob_get_clean();
    test_assert(substr_count($navigation, 'aria-current="page"') === 1, 'Exactly one workspace group must be current.');
    $slug = $active === 'strings' ? $parent : 'corsivo-languages';
    test_assert(str_contains($navigation, '?page=' . $slug . '" aria-current="page"'), 'The workspace group does not match the screen.');
}

$pagenow = 'options-general.php';
foreach (['corsivo-languages', $parent] as $page) {
    $_GET = ['page' => $page, 'language' => 'en', 'domain' => 'example theme', 'view' => 'import', 'paged' => '3'];
    $redirect = null;
    try {
        Corsivo\Multilingual\redirect_legacy_admin_page();
    } catch (RuntimeException $error) {
        $redirect = $error->getMessage();
    }
    test_assert(str_starts_with((string) $redirect, admin_url('admin.php') . '?'), 'A legacy URL did not redirect to its independent screen.');
    parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
    test_assert($query === $_GET, 'The legacy redirect lost translation filters or pagination.');
}
$pagenow = 'admin.php';
Corsivo\Multilingual\redirect_legacy_admin_page();
test_assert(true, 'Canonical URLs must not redirect.');
$pagenow = 'options-general.php';
$_GET = ['page' => 'unrelated'];
Corsivo\Multilingual\redirect_legacy_admin_page();
$_GET = ['page' => [$parent]];
Corsivo\Multilingual\redirect_legacy_admin_page();
test_assert(true, 'Other settings pages and invalid page parameters must not redirect.');
$can_manage = false;
$_GET = ['page' => $parent];
Corsivo\Multilingual\redirect_legacy_admin_page();
Corsivo\Multilingual\render_string_translator();
test_assert(true, 'Users without manage_options must not access translation screens.');

echo 'Admin navigation: ' . $checks . " checks passed.\n";
