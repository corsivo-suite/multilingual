<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_string_hooks(): void
{
    add_action('admin_init', __NAMESPACE__ . '\\ensure_string_schema', 5);
    add_action('admin_init', __NAMESPACE__ . '\\persist_registered_strings', 20);
    add_action('admin_menu', __NAMESPACE__ . '\\register_string_translator', 9);
    add_action('admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_string_translator_assets');
    add_action('admin_post_corsivo_multilingual_strings', __NAMESPACE__ . '\\handle_string_translator');
    add_action('corsivo_multilingual_settings_tools', __NAMESPACE__ . '\\string_translator_link');
    add_filter('gettext', __NAMESPACE__ . '\\filter_registered_gettext', 20, 3);
    add_filter('gettext_with_context', __NAMESPACE__ . '\\filter_registered_gettext_context', 20, 4);
    add_filter('ngettext', __NAMESPACE__ . '\\filter_registered_ngettext', 20, 5);
    add_filter('ngettext_with_context', __NAMESPACE__ . '\\filter_registered_ngettext_context', 20, 6);
}

function string_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'corsivo_strings';
}

function install_string_schema()
{
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = string_table();
    $collation = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        identity_hash char(64) NOT NULL,
        domain varchar(191) NOT NULL,
        name varchar(191) NOT NULL,
        context text NOT NULL,
        source longtext NOT NULL,
        plural longtext NOT NULL,
        source_hash char(64) NOT NULL,
        translations longtext NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY identity_hash (identity_hash),
        KEY domain (domain)
    ) ENGINE=InnoDB {$collation};");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return new \WP_Error('corsivo_string_schema_failed', __('The string catalog could not be created.', 'corsivo-multilingual'));
    }
    update_option('corsivo_multilingual_strings_version', '1', false);
    return true;
}

function ensure_string_schema(): void
{
    if (current_user_can('manage_options') && get_option('corsivo_multilingual_strings_version') !== '1') {
        install_string_schema();
    }
}

function string_source_hash(string $source, string $context = '', string $plural = ''): string
{
    return hash('sha256', $context . "\4" . $source . "\0" . $plural);
}

function validate_string_registration(string $domain, string $name, string $source, string $context = '', string $plural = '')
{
    $text = $name . $source . $plural . $context;
    if (!preg_match('/^[a-zA-Z0-9_.-]{1,191}$/D', $domain) || $name === '' || strlen($name) > 191 || $source === '' || strlen($source . $plural . $context) > 65536 || str_contains($text, "\0") || wp_check_invalid_utf8($text, true) !== $text) {
        return new \WP_Error('corsivo_invalid_string', __('The string registration is not valid.', 'corsivo-multilingual'));
    }

    return true;
}

function register_string(string $domain, string $name, string $source, string $context = '', string $plural = '')
{
    $valid = validate_string_registration($domain, $name, $source, $context, $plural);
    if (is_wp_error($valid)) {
        return $valid;
    }
    $GLOBALS['corsivo_multilingual_registered_strings'][$domain][$name] = compact('domain', 'name', 'source', 'context', 'plural') + ['source_hash' => string_source_hash($source, $context, $plural)];
    return true;
}

function invalidate_string_catalog(string $domain): void
{
    foreach (array_keys(get_languages()) as $language) {
        $key = md5(string_table() . $domain) . ':' . $language;
        wp_cache_delete($key, 'corsivo_multilingual_strings');
        unset($GLOBALS['corsivo_multilingual_string_catalogs'][$key]);
    }
}

function persist_registered_strings()
{
    global $wpdb;
    if (!current_user_can('manage_options')) {
        return new \WP_Error('corsivo_strings_forbidden', __('You cannot manage translation strings.', 'corsivo-multilingual'), ['status' => 403]);
    }
    if (get_option('corsivo_multilingual_strings_version') !== '1') {
        $installed = install_string_schema();
        if (is_wp_error($installed)) {
            return $installed;
        }
    }
    $domains = get_option('corsivo_multilingual_string_domains', []);
    $table = string_table();
    foreach ($GLOBALS['corsivo_multilingual_registered_strings'] ?? [] as $domain => $strings) {
        foreach (array_chunk($strings, 100) as $batch) {
            $placeholders = [];
            $values = [];
            foreach ($batch as $string) {
                $placeholders[] = '(%s, %s, %s, %s, %s, %s, %s, %s)';
                array_push($values, hash('sha256', $string['domain'] . "\0" . $string['name']), $string['domain'], $string['name'], $string['context'], $string['source'], $string['plural'], $string['source_hash'], '{}');
            }
            $sql = "INSERT INTO {$table} (identity_hash, domain, name, context, source, plural, source_hash, translations) VALUES " . implode(',', $placeholders) . ' ON DUPLICATE KEY UPDATE context = VALUES(context), source = VALUES(source), plural = VALUES(plural), source_hash = VALUES(source_hash)';
            if ($wpdb->query($wpdb->prepare($sql, $values)) === false) {
                return new \WP_Error('corsivo_string_save_failed', __('The string catalog could not be saved.', 'corsivo-multilingual'));
            }
        }
        $domains[$domain] = true;
        invalidate_string_catalog($domain);
    }
    update_option('corsivo_multilingual_string_domains', $domains, false);
    return true;
}

function get_string_catalog(string $domain, string $language): array
{
    global $wpdb;
    $domains = get_option('corsivo_multilingual_string_domains', []);
    if (empty($domains[$domain]) || !is_valid_language($language)) {
        return [];
    }
    $key = md5(string_table() . $domain) . ':' . $language;
    if (isset($GLOBALS['corsivo_multilingual_string_catalogs'][$key])) {
        return $GLOBALS['corsivo_multilingual_string_catalogs'][$key];
    }
    $catalog = wp_cache_get($key, 'corsivo_multilingual_strings');
    if (!is_array($catalog)) {
        $catalog = ['names' => [], 'sources' => []];
        $rows = $wpdb->get_results($wpdb->prepare('SELECT name, source_hash, translations FROM ' . string_table() . ' WHERE domain = %s', $domain), ARRAY_A);
        foreach ($rows as $row) {
            $translations = json_decode($row['translations'], true);
            $translated = $translations[$language] ?? null;
            if (!is_array($translated) || ($translated['source_hash'] ?? '') !== $row['source_hash'] || !isset($translated['forms'])) {
                continue;
            }
            $catalog['names'][$row['name']] = ['source_hash' => $row['source_hash'], 'forms' => $translated['forms']];
            $catalog['sources'][$row['source_hash']] = $translated['forms'];
        }
        wp_cache_set($key, $catalog, 'corsivo_multilingual_strings');
    }
    $GLOBALS['corsivo_multilingual_string_catalogs'][$key] = $catalog;
    return $catalog;
}

function string_translation_language(): ?string
{
    if (has_language_context()) {
        return current_language();
    }
    if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('WP_CLI') && WP_CLI) || wp_doing_cron()) {
        return null;
    }
    return current_language();
}

function string_plural_rule(string $language, string $domain = ''): string
{
    $rules = get_option('corsivo_multilingual_string_plural_rules', []);
    if (isset($rules[$language][$domain])) {
        return $rules[$language][$domain];
    }
    $locale = get_languages()[$language]['locale'] ?? 'en_US';
    if (!array_key_exists($locale, $GLOBALS['corsivo_multilingual_native_plural_rules'] ?? [])) {
        $header = null;
        foreach (['.l10n.php', '.mo'] as $extension) {
            $header = string_plural_file_header(WP_LANG_DIR . '/' . $locale . $extension);
            if ($header !== null) {
                break;
            }
        }
        $GLOBALS['corsivo_multilingual_native_plural_rules'][$locale] = $header;
    }
    return $GLOBALS['corsivo_multilingual_native_plural_rules'][$locale] ?? 'nplurals=2; plural=(n != 1);';
}

function string_plural_file_header(string $path): ?string
{
    if (!is_readable($path)) {
        return null;
    }
    $file = \WP_Translation_File::create($path);
    if (!$file) {
        return null;
    }
    $headers = $file->headers();
    $header = $headers['plural-forms'] ?? null;
    return is_string($header) && preg_match('/^\s*nplurals\s*=\s*[1-6]\s*;\s*plural\s*=/', $header) ? $header : null;
}

function string_plural_translator(string $language, string $domain = ''): \MO
{
    require_once ABSPATH . WPINC . '/pomo/mo.php';
    $header = string_plural_rule($language, $domain);
    $key = $language . ':' . md5($header);
    if (!isset($GLOBALS['corsivo_multilingual_plural_translators'][$key])) {
        $translator = new \MO();
        $translator->set_header('Plural-Forms', $header);
        $GLOBALS['corsivo_multilingual_plural_translators'][$key] = $translator;
    }
    return $GLOBALS['corsivo_multilingual_plural_translators'][$key];
}

function select_string_plural(string $language, int $number, string $domain = ''): int
{
    try {
        $translator = string_plural_translator($language, $domain);
        $index = (int) $translator->select_plural_form($number);
        if ($index >= 0 && $index < $translator->get_plural_forms_count()) {
            return $index;
        }
    } catch (\Throwable $exception) {
        return $number === 1 ? 0 : 1;
    }
    return $number === 1 ? 0 : 1;
}

function lookup_string_translation(string $domain, string $source, string $context = '', string $plural = '', ?int $number = null, ?string $language = null): ?string
{
    $language ??= string_translation_language();
    if ($language === null) {
        return null;
    }
    $catalog = get_string_catalog($domain, $language);
    $forms = $catalog['sources'][string_source_hash($source, $context, $plural)] ?? null;
    if (!is_array($forms)) {
        return null;
    }
    $index = $number === null ? 0 : select_string_plural($language, $number, $domain);
    return isset($forms[$index]) && $forms[$index] !== '' ? $forms[$index] : null;
}

function translate_string(string $domain, string $name, string $source, string $context = '', ?string $language = null, ?int $number = null, string $plural = ''): string
{
    register_string($domain, $name, $source, $context, $plural);
    $language ??= string_translation_language();
    $fallback = $number !== null && $number !== 1 && $plural !== '' ? $plural : $source;
    if ($language === null) {
        return $fallback;
    }
    $catalog = get_string_catalog($domain, $language);
    $entry = $catalog['names'][$name] ?? null;
    if (!$entry || $entry['source_hash'] !== string_source_hash($source, $context, $plural)) {
        return $fallback;
    }
    $index = $number === null ? 0 : select_string_plural($language, $number, $domain);
    return isset($entry['forms'][$index]) && $entry['forms'][$index] !== '' ? $entry['forms'][$index] : $fallback;
}

function filter_registered_gettext(string $translation, string $source, string $domain): string
{
    return lookup_string_translation($domain, $source) ?? $translation;
}

function filter_registered_gettext_context(string $translation, string $source, string $context, string $domain): string
{
    return lookup_string_translation($domain, $source, $context) ?? $translation;
}

function filter_registered_ngettext(string $translation, string $source, string $plural, $number, string $domain): string
{
    return lookup_string_translation($domain, $source, '', $plural, (int) $number) ?? $translation;
}

function filter_registered_ngettext_context(string $translation, string $source, string $plural, $number, string $context, string $domain): string
{
    return lookup_string_translation($domain, $source, $context, $plural, (int) $number) ?? $translation;
}

function string_markup_signature(string $text): array
{
    $processor = new \WP_HTML_Tag_Processor($text);
    $signature = [];
    while ($processor->next_token()) {
        if ($processor->get_token_type() === '#tag') {
            $attributes = [];
            foreach ($processor->get_attribute_names_with_prefix('') ?? [] as $name) {
                $attributes[$name] = $processor->get_attribute($name);
            }
            ksort($attributes);
            $signature[] = [$processor->get_tag(), $processor->is_tag_closer(), $attributes, $processor->get_modifiable_text()];
        } elseif ($processor->get_token_type() !== '#text') {
            $signature[] = [$processor->get_token_type(), $processor->get_modifiable_text()];
        }
    }
    if ($processor->paused_at_incomplete_token()) {
        $signature[] = ['incomplete', $text];
    }
    return $signature;
}

function validate_string_translation(string $source, string $translation)
{
    if (strlen($translation) > 65536 || wp_check_invalid_utf8($translation, true) !== $translation || string_markup_signature($source) !== string_markup_signature($translation)) {
        return new \WP_Error('corsivo_string_markup_changed', __('A translation must preserve the original HTML markup.', 'corsivo-multilingual'));
    }
    $source_tokens = array_values(translation_protected_text($source)['tokens']);
    $translated_tokens = array_values(translation_protected_text($translation)['tokens']);
    $unpositioned = static fn(array $tokens): array => array_values(array_filter($tokens, static fn(string $token): bool => (bool) preg_match('/^%(?!%|[0-9]+\$)/', $token)));
    if ($unpositioned($source_tokens) !== $unpositioned($translated_tokens)) {
        return new \WP_Error('corsivo_string_placeholder_changed', __('A translation must preserve placeholders, shortcodes, and URLs.', 'corsivo-multilingual'));
    }
    sort($source_tokens);
    sort($translated_tokens);
    if ($source_tokens !== $translated_tokens) {
        return new \WP_Error('corsivo_string_placeholder_changed', __('A translation must preserve placeholders, shortcodes, and URLs.', 'corsivo-multilingual'));
    }
    return true;
}

function validate_string_translation_forms(string $source, string $plural, array $forms, int $count)
{
    if (!array_is_list($forms) || count($forms) !== ($plural === '' ? 1 : $count)) {
        return new \WP_Error('corsivo_string_plural_forms', __('Supply all plural forms for this language.', 'corsivo-multilingual'));
    }
    foreach ($forms as $index => $form) {
        if (!is_string($form)) {
            return new \WP_Error('corsivo_invalid_string', __('The translated string is not valid.', 'corsivo-multilingual'));
        }
        if ($form !== '') {
            $valid = validate_string_translation($index === 0 ? $source : ($plural ?: $source), $form);
            if (is_wp_error($valid)) {
                return $valid;
            }
        }
    }

    return true;
}

function save_string_translation(int $string_id, string $language, array $forms, string $source_hash)
{
    global $wpdb;
    if (!current_user_can('manage_options')) {
        return new \WP_Error('corsivo_strings_forbidden', __('You cannot manage translation strings.', 'corsivo-multilingual'), ['status' => 403]);
    }
    if (!is_valid_language($language)) {
        return new \WP_Error('corsivo_invalid_language', __('The translation language is not configured.', 'corsivo-multilingual'));
    }
    $table = string_table();
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $string_id), ARRAY_A);
    if (!$row || !hash_equals($row['source_hash'], $source_hash)) {
        return new \WP_Error('corsivo_string_conflict', __('The source string changed. Reload the translator before saving.', 'corsivo-multilingual'));
    }
    $count = $row['plural'] === '' ? 1 : string_plural_translator($language, $row['domain'])->get_plural_forms_count();
    $valid = validate_string_translation_forms($row['source'], $row['plural'], $forms, $count);
    if (is_wp_error($valid)) {
        return $valid;
    }
    $translations = json_decode($row['translations'], true) ?: [];
    $translations[$language] = ['source_hash' => $source_hash, 'forms' => $forms];
    $updated = $wpdb->query($wpdb->prepare("UPDATE {$table} SET translations = %s WHERE id = %d AND source_hash = %s AND translations = %s", wp_json_encode($translations, JSON_UNESCAPED_UNICODE), $string_id, $source_hash, $row['translations']));
    if ($updated === false || ($updated === 0 && wp_json_encode($translations, JSON_UNESCAPED_UNICODE) !== $row['translations'])) {
        return new \WP_Error('corsivo_string_conflict', __('Another translation changed. Reload before saving.', 'corsivo-multilingual'));
    }
    invalidate_string_catalog($row['domain']);
    return true;
}

function delete_registered_string(int $string_id, string $source_hash)
{
    global $wpdb;
    if (!current_user_can('manage_options')) {
        return new \WP_Error('corsivo_strings_forbidden', __('You cannot manage translation strings.', 'corsivo-multilingual'), ['status' => 403]);
    }
    $table = string_table();
    $row = $wpdb->get_row($wpdb->prepare("SELECT domain, name, source_hash FROM {$table} WHERE id = %d", $string_id), ARRAY_A);
    if (!$row || !hash_equals($row['source_hash'], $source_hash)) {
        return new \WP_Error('corsivo_string_conflict', __('The source string changed. Reload the translator before saving.', 'corsivo-multilingual'));
    }
    $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE id = %d AND source_hash = %s", $string_id, $source_hash));
    if ($deleted !== 1) {
        return new \WP_Error('corsivo_string_conflict', __('The string could not be removed.', 'corsivo-multilingual'));
    }
    unset($GLOBALS['corsivo_multilingual_registered_strings'][$row['domain']][$row['name']]);
    invalidate_string_catalog($row['domain']);
    return true;
}

function import_string_catalog(string $path, string $domain, string $language)
{
    if (!current_user_can('manage_options')) {
        return new \WP_Error('corsivo_strings_forbidden', __('You cannot manage translation strings.', 'corsivo-multilingual'), ['status' => 403]);
    }
    if (!is_valid_language($language) || !preg_match('/^[a-zA-Z0-9_.-]{1,191}$/D', $domain) || !is_file($path) || filesize($path) > 2000000) {
        return new \WP_Error('corsivo_invalid_catalog', __('Choose a valid PO catalog smaller than 2 MB.', 'corsivo-multilingual'));
    }
    require_once ABSPATH . WPINC . '/pomo/po.php';
    $catalog = new \PO();
    if (!$catalog->import_from_file($path) || count($catalog->entries) > 2000) {
        return new \WP_Error('corsivo_invalid_catalog', __('The PO catalog is not valid or exceeds 2,000 strings.', 'corsivo-multilingual'));
    }
    $plural_header = $catalog->get_header('Plural-Forms');
    $form_count = string_plural_translator($language, $domain)->get_plural_forms_count();
    if ($plural_header) {
        require_once ABSPATH . WPINC . '/pomo/plural-forms.php';
        if (!preg_match('/^\s*nplurals\s*=\s*([1-6])\s*;\s*plural\s*=\s*([^;]+);?\s*$/D', $plural_header, $matches)) {
            return new \WP_Error('corsivo_invalid_plural_rule', __('The catalog plural rule is not valid.', 'corsivo-multilingual'));
        }
        try {
            $rule = new \Plural_Forms($matches[2]);
            foreach (array_merge(range(0, 200), [1000, 1000000]) as $number) {
                $form = $rule->get($number);
                if ($form < 0 || $form >= (int) $matches[1]) {
                    throw new \RuntimeException('Invalid plural form.');
                }
            }
        } catch (\Throwable $exception) {
            return new \WP_Error('corsivo_invalid_plural_rule', __('The catalog plural rule is not valid.', 'corsivo-multilingual'));
        }
        $form_count = (int) $matches[1];
        $plural_header = 'nplurals=' . $form_count . '; plural=' . trim($matches[2]) . ';';
    }
    foreach ($catalog->entries as $entry) {
        $valid = validate_string_registration($domain, string_source_hash($entry->singular, (string) $entry->context, (string) $entry->plural), $entry->singular, (string) $entry->context, (string) $entry->plural);
        if (!is_wp_error($valid) && $entry->translations && !in_array('fuzzy', $entry->flags, true)) {
            $valid = validate_string_translation_forms($entry->singular, (string) $entry->plural, array_values($entry->translations), $form_count);
        }
        if (is_wp_error($valid)) {
            return $valid;
        }
    }
    if ($plural_header) {
        $rules = get_option('corsivo_multilingual_string_plural_rules', []);
        $rules[$language][$domain] = $plural_header;
        update_option('corsivo_multilingual_string_plural_rules', $rules, false);
    }
    foreach ($catalog->entries as $entry) {
        $registered = register_string($domain, string_source_hash($entry->singular, (string) $entry->context, (string) $entry->plural), $entry->singular, (string) $entry->context, (string) $entry->plural);
        if (is_wp_error($registered)) {
            return $registered;
        }
    }
    $persisted = persist_registered_strings();
    if (is_wp_error($persisted)) {
        return $persisted;
    }
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare('SELECT id, name, source_hash FROM ' . string_table() . ' WHERE domain = %s', $domain), ARRAY_A);
    $indexed = array_column($rows, null, 'name');
    $saved = 0;
    foreach ($catalog->entries as $entry) {
        if (!$entry->translations || in_array('fuzzy', $entry->flags, true)) {
            continue;
        }
        $name = string_source_hash($entry->singular, (string) $entry->context, (string) $entry->plural);
        $row = $indexed[$name];
        $result = save_string_translation((int) $row['id'], $language, array_values($entry->translations), $row['source_hash']);
        if (is_wp_error($result)) {
            return $result;
        }
        ++$saved;
    }
    return ['registered' => count($catalog->entries), 'translated' => $saved];
}

function register_string_translator(): void
{
    $hook = add_menu_page(__('Translations', 'corsivo-multilingual'), __('Translations', 'corsivo-multilingual'), 'manage_options', 'corsivo-multilingual-strings', __NAMESPACE__ . '\\render_string_translator', 'dashicons-translation', 27);
    add_submenu_page('corsivo-multilingual-strings', __('String translations', 'corsivo-multilingual'), __('Texts', 'corsivo-multilingual'), 'manage_options', 'corsivo-multilingual-strings', __NAMESPACE__ . '\\render_string_translator');
    $GLOBALS['corsivo_multilingual_admin_page_hooks']['strings'] = $hook;
    add_action('load-' . $hook, __NAMESPACE__ . '\\set_string_translator_title');
}

function string_translator_link(): void
{
    echo '<p><a href="' . esc_url(admin_url('admin.php?page=corsivo-multilingual-strings')) . '">' . esc_html__('Translate strings', 'corsivo-multilingual') . '</a></p>';
}

function handle_string_translator(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You cannot manage translation strings.', 'corsivo-multilingual'), '', ['response' => 403]);
    }
    check_admin_referer('corsivo_multilingual_strings');
    $input = wp_unslash($_POST);
    $language = sanitize_key($input['language'] ?? '');
    $domain = sanitize_text_field($input['domain'] ?? '');
    $result = true;
    if (($input['operation'] ?? '') === 'import') {
        $upload = $_FILES['catalog'] ?? [];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name']) || strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'po') {
            $result = new \WP_Error('corsivo_invalid_catalog', __('Choose a PO file to import.', 'corsivo-multilingual'));
        } else {
            $result = import_string_catalog($upload['tmp_name'], $domain, $language);
        }
    } elseif (($input['operation'] ?? '') === 'register') {
        $result = register_string($domain, sanitize_text_field($input['name'] ?? ''), (string) ($input['source'] ?? ''), (string) ($input['context'] ?? ''), (string) ($input['plural'] ?? ''));
        if (!is_wp_error($result)) {
            $result = persist_registered_strings();
        }
    } else {
        foreach (array_slice((array) ($input['strings'] ?? []), 0, 50, true) as $id => $translation) {
            $result = !empty($translation['delete'])
                ? delete_registered_string((int) $id, (string) ($translation['source_hash'] ?? ''))
                : save_string_translation((int) $id, $language, array_values((array) ($translation['forms'] ?? [])), (string) ($translation['source_hash'] ?? ''));
            if (is_wp_error($result)) {
                break;
            }
        }
    }
    if (is_wp_error($result)) {
        set_transient('corsivo_multilingual_string_notice_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS);
    }
    $operation = sanitize_key($input['operation'] ?? 'save');
    $view = is_wp_error($result) && in_array($operation, ['import', 'register'], true) ? $operation : 'translate';
    wp_safe_redirect(add_query_arg(['page' => 'corsivo-multilingual-strings', 'language' => $language, 'domain' => $domain, 'view' => $view, 'paged' => $operation === 'save' ? max(1, (int) ($input['paged'] ?? 1)) : 1, 'saved' => is_wp_error($result) ? '0' : '1'], admin_url('admin.php')));
    exit;
}

function string_translator_form_fields(string $domain, string $language, string $operation): void
{
    wp_nonce_field('corsivo_multilingual_strings');
    foreach (['action' => 'corsivo_multilingual_strings', 'operation' => $operation] + ($language !== '' ? ['language' => $language] : []) + ($domain !== '' ? ['domain' => $domain] : []) as $name => $value) {
        echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
    }
}
