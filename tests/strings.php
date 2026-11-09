<?php

use function Corsivo\Multilingual\delete_registered_string;
use function Corsivo\Multilingual\import_string_catalog;
use function Corsivo\Multilingual\install_string_schema;
use function Corsivo\Multilingual\lookup_string_translation;
use function Corsivo\Multilingual\persist_registered_strings;
use function Corsivo\Multilingual\register_string;
use function Corsivo\Multilingual\save_string_translation;
use function Corsivo\Multilingual\string_source_hash;
use function Corsivo\Multilingual\string_plural_file_header;
use function Corsivo\Multilingual\string_table;
use function Corsivo\Multilingual\translate_string;
use function Corsivo\Multilingual\validate_string_translation;
use function Corsivo\Multilingual\with_language;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

$checks = 0;
$check = static function ($actual, $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', received ' . wp_json_encode($actual));
    }
    ++$checks;
};
$valid = static function ($result) {
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    }
    return $result;
};
$administrator = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) $administrator[0]);
$valid(install_string_schema());
$domain = 'corsivo-strings-test-' . wp_generate_password(8, false, false);
$row_for = static function (string $name) use ($domain): array {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . string_table() . ' WHERE domain = %s AND name = %s', $domain, $name), ARRAY_A);
};
$queries = $GLOBALS['wpdb']->num_queries;
$valid(register_string($domain, 'hello', 'Hello %s'));
$check($GLOBALS['wpdb']->num_queries - $queries, 0, 'String registration performs no database writes or queries');
$valid(register_string($domain, 'open-button', 'Open', 'button'));
$valid(register_string($domain, 'open-status', 'Open', 'status'));
$valid(register_string($domain, 'items', '%d item', '', '%d items'));
$valid(register_string($domain, 'link', '<a href="%s">Read more</a>'));
$valid(persist_registered_strings());
$hello = $row_for('hello');
$valid(save_string_translation((int) $hello['id'], 'en', ['Welcome %s'], $hello['source_hash']));
$button = $row_for('open-button');
$valid(save_string_translation((int) $button['id'], 'en', ['Open document'], $button['source_hash']));
$status = $row_for('open-status');
$valid(save_string_translation((int) $status['id'], 'en', ['Available'], $status['source_hash']));
$items = $row_for('items');
$valid(save_string_translation((int) $items['id'], 'en', ['%d entry', '%d entries'], $items['source_hash']));
$link = $row_for('link');
$valid(save_string_translation((int) $link['id'], 'en', ['<a href="%s">Continue reading</a>'], $link['source_hash']));

$check(translate_string($domain, 'hello', 'Hello %s', '', 'en'), 'Welcome %s', 'Explicit registered string translation');
$check(with_language('en', static fn() => __('Hello %s', $domain)), 'Welcome %s', 'Native gettext integration');
$check(with_language('en', static fn() => _x('Open', 'button', $domain)), 'Open document', 'Native gettext context button');
$check(with_language('en', static fn() => _x('Open', 'status', $domain)), 'Available', 'Native gettext context status');
$check(with_language('en', static fn() => _n('%d item', '%d items', 1, $domain)), '%d entry', 'Native singular form');
$check(with_language('en', static fn() => _n('%d item', '%d items', 4, $domain)), '%d entries', 'Native plural form');
$check(translate_string($domain, 'hello', 'Hello %s', '', 'it'), 'Hello %s', 'Untranslated language falls back to source');
$check(lookup_string_translation('unregistered-domain', 'Hello %s', '', '', null, 'en'), null, 'Unknown domains untouched');

$queries = $GLOBALS['wpdb']->num_queries;
for ($index = 0; $index < 100; ++$index) {
    translate_string($domain, 'hello', 'Hello %s', '', 'en');
}
$check($GLOBALS['wpdb']->num_queries - $queries, 0, 'One hundred warm string lookups issue zero SQL');
$check(is_wp_error(save_string_translation((int) $hello['id'], 'en', ['Welcome'], $hello['source_hash'])), true, 'Missing printf placeholder rejected');
$check(is_wp_error(save_string_translation((int) $hello['id'], 'en', ['Welcome %d'], $hello['source_hash'])), true, 'Changed printf placeholder rejected');
$check(is_wp_error(save_string_translation((int) $link['id'], 'en', ['<a href="javascript:alert(1)">Continue %s</a>'], $link['source_hash'])), true, 'Changed URL markup rejected');
$check(is_wp_error(validate_string_translation('Hello', '<script>alert(1)</script>')), true, 'Injected markup rejected');
$check(is_wp_error(validate_string_translation('<script>keep()</script>', '<script>changed()</script>')), true, 'Executable raw text preserved');
$check(is_wp_error(validate_string_translation('Run [gallery ids="1"]', 'Show [gallery ids="2"]')), true, 'Shortcode attributes preserved');
$check(validate_string_translation('%1$s and %2$s', '%2$s e %1$s'), true, 'Numbered placeholders can reorder');
$check(is_wp_error(validate_string_translation('%s scored %d', '%d pour %s')), true, 'Unnumbered placeholders preserve argument order');
$check(is_wp_error(register_string($domain, 'invalid-utf8', "Invalid \xff")), true, 'String sources reject malformed UTF-8');
$check(is_wp_error(save_string_translation((int) $items['id'], 'en', ['%d entry'], $items['source_hash'])), true, 'Missing plural form rejected');
$check(is_wp_error(save_string_translation((int) $hello['id'], 'en', ['Welcome %s'], str_repeat('a', 64))), true, 'Stale admin save rejected');

$valid(register_string($domain, 'hello', 'Goodbye %s'));
$valid(persist_registered_strings());
$check(translate_string($domain, 'hello', 'Goodbye %s', '', 'en'), 'Goodbye %s', 'Source change invalidates previous translation');
$updated = $row_for('hello');
$previous_translations = json_decode($updated['translations'], true);
$check($previous_translations['en']['forms'][0], 'Welcome %s', 'Old translation retained for review');
$valid(save_string_translation((int) $updated['id'], 'en', ['See you %s'], $updated['source_hash']));
$check(translate_string($domain, 'hello', 'Goodbye %s', '', 'en'), 'See you %s', 'Saved translation invalidates warm catalog cache');

$po_path = wp_tempnam('corsivo-strings-test.po');
$po = <<<'PO'
msgid ""
msgstr ""
"Content-Type: text/plain; charset=UTF-8\n"
"Language: fr_FR\n"
"Plural-Forms: nplurals=2; plural=(n > 1);\n"

msgctxt "action"
msgid "Save"
msgstr "Enregistrer"

msgid "%d file"
msgid_plural "%d files"
msgstr[0] "%d fichier"
msgstr[1] "%d fichiers"

#, fuzzy
msgid "Draft"
msgstr "Brouillon"
PO;
file_put_contents($po_path, $po);
try {
    $imported = $valid(import_string_catalog($po_path, $domain, 'fr'));
    $check($imported['registered'], 3, 'PO imports all source entries');
    $check($imported['translated'], 2, 'PO skips fuzzy translation');
    $check(lookup_string_translation($domain, 'Save', 'action', '', null, 'fr'), 'Enregistrer', 'PO context translation');
    $check(lookup_string_translation($domain, '%d file', '', '%d files', 0, 'fr'), '%d fichier', 'French zero selects imported singular rule');
    $check(lookup_string_translation($domain, '%d file', '', '%d files', 2, 'fr'), '%d fichiers', 'French multiple selects imported plural rule');
    $check(lookup_string_translation($domain, 'Draft', '', '', null, 'fr'), null, 'Fuzzy string remains untranslated');
    $before_rows = $GLOBALS['wpdb']->get_results($GLOBALS['wpdb']->prepare('SELECT * FROM ' . string_table() . ' WHERE domain = %s ORDER BY id', $domain), ARRAY_A);
    $before_rules = get_option('corsivo_multilingual_string_plural_rules');
    $invalid_po = str_replace('plural=(n > 1)', 'plural=(n != 1)', $po) . "\n\nmsgid \"Unimported new string\"\nmsgstr \"New translation\"\n\nmsgid \"Invalid %s\"\nmsgstr \"Missing placeholder\"\n";
    file_put_contents($po_path, $invalid_po);
    $check(is_wp_error(import_string_catalog($po_path, $domain, 'fr')), true, 'Invalid late PO entry aborts the complete import');
    $check(get_option('corsivo_multilingual_string_plural_rules'), $before_rules, 'Rejected PO import preserves existing plural rules');
    $check($GLOBALS['wpdb']->get_results($GLOBALS['wpdb']->prepare('SELECT * FROM ' . string_table() . ' WHERE domain = %s ORDER BY id', $domain), ARRAY_A), $before_rows, 'Rejected PO import preserves every catalog row');
    file_put_contents($po_path, str_replace('nplurals=2; plural=(n > 1);', 'nplurals=2;plural=(n > 1);', $po));
    $valid(import_string_catalog($po_path, $domain, 'fr'));
    $check(get_option('corsivo_multilingual_string_plural_rules')['fr'][$domain], 'nplurals=2; plural=(n > 1);', 'PO plural rules are normalized for the native WordPress parser');
    file_put_contents($po_path, str_replace('plural=(n > 1)', 'plural=(n / 0)', $po));
    $check(is_wp_error(import_string_catalog($po_path, $domain, 'fr')), true, 'Unsafe plural expression rejected');
} finally {
    unlink($po_path);
}

$valid(delete_registered_string((int) $link['id'], $link['source_hash']));
$check(lookup_string_translation($domain, '<a href="%s">Read more</a>', '', '', null, 'en'), null, 'Explicit catalog removal invalidates cache');
$native_catalog_temporary = wp_tempnam('corsivo-native-plurals');
$native_catalog_path = $native_catalog_temporary . '.mo';
require_once ABSPATH . WPINC . '/pomo/mo.php';
$native_catalog = new MO();
$native_catalog->set_header('Plural-Forms', 'nplurals=3; plural=(n==1 ? 0 : n==2 ? 1 : 2);');
$native_catalog->export_to_file($native_catalog_path);
try {
    $check(string_plural_file_header($native_catalog_path), 'nplurals=3; plural=(n==1 ? 0 : n==2 ? 1 : 2);', 'Plural rules read with native WordPress translation file parser');
} finally {
    unlink($native_catalog_path);
    unlink($native_catalog_temporary);
}
wp_set_current_user(0);
$check(is_wp_error(persist_registered_strings()), true, 'Anonymous persistence rejected');
$check(is_wp_error(save_string_translation((int) $updated['id'], 'en', ['See you %s'], $updated['source_hash'])), true, 'Anonymous string editing rejected');
$check(is_wp_error(delete_registered_string((int) $updated['id'], $updated['source_hash'])), true, 'Anonymous catalog deletion rejected');
wp_set_current_user((int) $administrator[0]);
WP_CLI::success($checks . ' string translation assertions passed.');
