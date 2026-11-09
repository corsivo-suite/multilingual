<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

const WPML_MIGRATION_OPTION = 'corsivo_multilingual_wpml_migration';
const WPML_MIGRATION_LOCK = 'corsivo_multilingual_wpml_migration_lock';

function register_migration_hooks(): void
{
    add_action('admin_menu', __NAMESPACE__ . '\register_migration_page');
    add_action('admin_post_corsivo_wpml_migration', __NAMESPACE__ . '\handle_migration_action');
    add_action('corsivo_multilingual_settings_tools', __NAMESPACE__ . '\render_migration_link');
}

function wpml_source_table(string $name = 'translations'): string
{
    global $wpdb;

    return $wpdb->prefix . ($name === 'languages' ? 'icl_languages' : 'icl_translations');
}

function wpml_migration_journal(): string
{
    global $wpdb;

    return $wpdb->prefix . 'corsivo_migration_journal';
}

function wpml_source_exists(string $name = 'translations'): bool
{
    global $wpdb;

    $table = wpml_source_table($name);

    return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
}

function wpml_migration_settings()
{
    global $wpdb;

    if (!wpml_source_exists()) {
        return new \WP_Error('corsivo_wpml_missing', __('No WPML translation table was found.', 'corsivo-multilingual'));
    }

    $source = (array) get_option('icl_sitepress_settings', []);
    $settings = get_settings();
    $languages = [];
    $codes = $wpdb->get_col('SELECT DISTINCT language_code FROM ' . wpml_source_table() . ' ORDER BY language_code');
    if (wpml_source_exists('languages')) {
        foreach ($wpdb->get_results('SELECT code, english_name, default_locale, active FROM ' . wpml_source_table('languages'), ARRAY_A) as $language) {
            if ($language['active'] || in_array($language['code'], $codes, true)) {
                $languages[$language['code']] = ['name' => $language['english_name'], 'locale' => $language['default_locale'] ?: $language['code']];
            }
        }
    }
    foreach ($codes as $code) {
        $languages[$code] ??= $settings['languages'][$code] ?? ['name' => $code, 'locale' => $code];
    }
    if (!$languages) {
        return new \WP_Error('corsivo_wpml_no_languages', __('The WPML source contains no languages.', 'corsivo-multilingual'));
    }

    $settings['languages'] = array_replace($settings['languages'], $languages);
    $settings['default_language'] = $source['default_language'] ?? array_key_first($languages);
    $settings['url_mode'] = [1 => 'directory', 2 => 'domain', 3 => 'query'][(int) ($source['language_negotiation_type'] ?? 1)] ?? 'directory';
    $settings['prefix_default'] = !empty($source['urls']['directory_for_default_language']);
    $settings['language_parameter'] = 'lang';
    if ($settings['url_mode'] === 'domain') {
        $settings['domains'] = array_replace($settings['domains'], (array) ($source['language_domains'] ?? []));
        $settings['domains'][$settings['default_language']] ??= get_option('home');
    }
    foreach ($wpdb->get_col('SELECT DISTINCT element_type FROM ' . wpml_source_table()) as $element_type) {
        $type = substr($element_type, strpos($element_type, '_') + 1);
        if (str_starts_with($element_type, 'post_') && post_type_exists($type)
            && !in_array($type, ['attachment', 'revision', 'nav_menu_item', 'product', 'product_variation'], true)) {
            $settings['post_types'][] = $type;
        } elseif (str_starts_with($element_type, 'tax_') && taxonomy_exists($type) && $type !== LANGUAGE_INDEX_TAXONOMY) {
            $settings['taxonomies'][] = $type;
        }
    }
    $settings['post_types'] = array_values(array_unique($settings['post_types']));
    $settings['taxonomies'] = array_values(array_unique($settings['taxonomies']));

    return $settings;
}

function wpml_source_member(array $row, array $settings)
{
    global $wpdb;

    $element_type = $row['element_type'];
    if (str_starts_with($element_type, 'post_')) {
        $object_type = 'post';
        $native_type = substr($element_type, 5);
        $object_id = (int) $row['element_id'];
        if (!in_array($native_type, $settings['post_types'], true)
            || in_array($native_type, ['attachment', 'revision', 'nav_menu_item', 'product', 'product_variation'], true)
            || get_post_type($object_id) !== $native_type) {
            return new \WP_Error('corsivo_wpml_post_type', __('This WPML post is missing or its type is not supported by this importer.', 'corsivo-multilingual'));
        }
    } elseif (str_starts_with($element_type, 'tax_')) {
        $object_type = 'term';
        $native_type = substr($element_type, 4);
        $object_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d AND taxonomy = %s", $row['element_id'], $native_type
        ));
        if (!$object_id || !in_array($native_type, $settings['taxonomies'], true) || $native_type === LANGUAGE_INDEX_TAXONOMY) {
            return new \WP_Error('corsivo_wpml_taxonomy', __('This WPML term is missing or its taxonomy is not configured.', 'corsivo-multilingual'));
        }
    } else {
        return new \WP_Error('corsivo_wpml_element_type', __('This WPML element type cannot be imported.', 'corsivo-multilingual'));
    }

    if (!isset($settings['languages'][$row['language_code']])) {
        return new \WP_Error('corsivo_wpml_language', __('A WPML language is not configured.', 'corsivo-multilingual'));
    }

    return ['object_type' => $object_type, 'object_id' => $object_id, 'native_type' => $native_type, 'language' => $row['language_code'], 'source_element_id' => (int) $row['element_id']];
}

function wpml_expected_object_language(string $type, int $object_id, string $native_type, array $settings): string
{
    global $wpdb;

    $existing = get_relationship($type, $object_id);
    if ($existing) {
        return $existing['language'];
    }

    $element_id = $object_id;
    if ($type === 'term') {
        $element_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", $object_id, $native_type
        ));
    }
    $source = $wpdb->get_var($wpdb->prepare(
        'SELECT language_code FROM ' . wpml_source_table() . ' WHERE element_type = %s AND element_id = %d',
        ($type === 'post' ? 'post_' : 'tax_') . $native_type, $element_id
    ));

    return $source ?? $settings['default_language'];
}

function validate_wpml_member(array $member, array $settings)
{
    global $wpdb;

    $type = $member['object_type'];
    $object_id = $member['object_id'];
    $native_type = $member['native_type'];
    $language = $member['language'];
    if ($type === 'post') {
        $post = get_post($object_id);
        $parent = is_post_type_hierarchical($native_type) ? (int) $post->post_parent : 0;
        $siblings = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND ID <> %d" . (is_post_type_hierarchical($native_type) ? ' AND post_parent = %d' : ''),
            is_post_type_hierarchical($native_type) ? [$post->post_name, $native_type, $object_id, $parent] : [$post->post_name, $native_type, $object_id]
        ));
        $children = is_post_type_hierarchical($native_type) ? $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s", $object_id, $native_type
        )) : [];
        if ($post->post_name === '' || in_array($post->post_status, ['draft', 'pending', 'auto-draft'], true)) {
            $siblings = [];
        }
    } else {
        $term = get_term($object_id, $native_type);
        $parent = (int) $term->parent;
        $siblings = $wpdb->get_col($wpdb->prepare(
            "SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s AND t.term_id <> %d",
            $term->slug, $native_type, $object_id
        ));
        $children = $wpdb->get_col($wpdb->prepare(
            "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE parent = %d AND taxonomy = %s", $object_id, $native_type
        ));
    }

    if ($parent && (object_native_type($type, $parent) !== $native_type || wpml_expected_object_language($type, $parent, $native_type, $settings) !== $language)) {
        return new \WP_Error('corsivo_wpml_parent_language', __('The source contains a parent in another language.', 'corsivo-multilingual'));
    }
    foreach ($children as $child_id) {
        if (wpml_expected_object_language($type, (int) $child_id, $native_type, $settings) !== $language) {
            return new \WP_Error('corsivo_wpml_child_language', __('The source contains a child in another language.', 'corsivo-multilingual'));
        }
    }
    foreach ($siblings as $sibling_id) {
        if (wpml_expected_object_language($type, (int) $sibling_id, $native_type, $settings) === $language) {
            return new \WP_Error('corsivo_wpml_slug_collision', __('The source contains duplicate slugs in the same language.', 'corsivo-multilingual'));
        }
    }

    return true;
}

function wpml_migration_group(int $translation_group, array $settings, int $boundary = PHP_INT_MAX)
{
    global $wpdb;

    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT translation_id, element_type, element_id, trid, language_code, source_language_code FROM ' . wpml_source_table()
        . ' WHERE trid = %d AND translation_id <= %d ORDER BY translation_id LIMIT 301', $translation_group, $boundary
    ), ARRAY_A);
    if (!$rows || count($rows) > 300) {
        return new \WP_Error('corsivo_wpml_group_size', __('The source group is empty or exceeds the import batch limit.', 'corsivo-multilingual'));
    }

    $members = [];
    $languages = [];
    $existing_group = null;
    $native_group = null;
    foreach ($rows as $row) {
        $member = wpml_source_member($row, $settings);
        if (is_wp_error($member)) {
            return $member;
        }
        $native = $member['object_type'] . ':' . $member['native_type'];
        if (isset($languages[$member['language']]) || ($native_group !== null && $native_group !== $native)) {
            return new \WP_Error('corsivo_wpml_group_conflict', __('The source group repeats a language or mixes native object types.', 'corsivo-multilingual'));
        }
        $languages[$member['language']] = true;
        $native_group = $native;
        $existing = get_relationship($member['object_type'], $member['object_id']);
        if ($existing) {
            if ($existing['language'] !== $member['language'] || ($existing_group && $existing_group !== $existing['translation_group'])) {
                return new \WP_Error('corsivo_wpml_existing_relationship', __('An existing Corsivo relationship conflicts with this WPML group.', 'corsivo-multilingual'));
            }
            $existing_group = $existing['translation_group'];
        }
        $valid = validate_wpml_member($member, $settings);
        if (is_wp_error($valid)) {
            return $valid;
        }
        $member['existing'] = (bool) $existing;
        $members[] = $member;
    }

    if ($existing_group) {
        $existing_members = $wpdb->get_results($wpdb->prepare(
            'SELECT object_type, object_id FROM ' . relationship_table() . ' WHERE translation_group = %s', $existing_group
        ), ARRAY_A);
        $allowed = array_column($members, 'object_id');
        foreach ($existing_members as $member) {
            if ($member['object_type'] !== $members[0]['object_type'] || !in_array((int) $member['object_id'], $allowed, true)) {
                return new \WP_Error('corsivo_wpml_existing_group', __('An existing translation group contains objects outside this WPML group.', 'corsivo-multilingual'));
            }
        }
    }

    return ['trid' => $translation_group, 'translation_group' => $existing_group, 'members' => $members];
}

function wpml_migration_plan(int $cursor = 0, int $limit = 20)
{
    global $wpdb;

    $settings = wpml_migration_settings();
    if (is_wp_error($settings)) {
        return $settings;
    }
    $limit = max(1, min(100, $limit));
    $groups = $wpdb->get_col($wpdb->prepare(
        'SELECT DISTINCT trid FROM ' . wpml_source_table() . ' WHERE trid > %d ORDER BY trid LIMIT %d', max(0, $cursor), $limit
    ));
    $valid_settings = validated_settings_change($settings);
    $plan = ['settings' => $settings, 'settings_error' => is_wp_error($valid_settings) ? $valid_settings->get_error_message() : '', 'groups' => [], 'cursor' => $groups ? (int) end($groups) : $cursor, 'complete' => count($groups) < $limit];
    foreach ($groups as $group_id) {
        $group = wpml_migration_group((int) $group_id, $settings);
        $plan['groups'][] = is_wp_error($group)
            ? ['trid' => (int) $group_id, 'error' => $group->get_error_code(), 'message' => $group->get_error_message()]
            : $group;
    }

    return $plan;
}

function install_wpml_migration_journal()
{
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = wpml_migration_journal();
    dbDelta("CREATE TABLE {$table} (
        journal_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        run_id char(36) NOT NULL,
        source_group bigint(20) unsigned NOT NULL,
        object_type varchar(8) NOT NULL,
        object_id bigint(20) unsigned NOT NULL,
        language varchar(32) NOT NULL,
        translation_group char(36) NOT NULL,
        status varchar(16) NOT NULL DEFAULT 'created',
        PRIMARY KEY  (journal_id),
        UNIQUE KEY run_object (run_id, object_type, object_id),
        KEY run_status (run_id, status, journal_id)
    ) ENGINE=InnoDB {$wpdb->get_charset_collate()};");
    foreach ([$table, relationship_table()] as $name) {
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $name), ARRAY_A);
        if (!$status || strtolower($status['Engine']) !== 'innodb') {
            return new \WP_Error('corsivo_wpml_transactional_storage', __('Migration requires InnoDB for its journal and translation tables.', 'corsivo-multilingual'));
        }
    }

    return true;
}

function acquire_wpml_migration_lock(): ?array
{
    global $wpdb;

    $lock = ['owner' => wp_generate_uuid4(), 'expires' => time() + 120];
    if (add_option(WPML_MIGRATION_LOCK, $lock, '', false)) {
        return $lock;
    }
    $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", WPML_MIGRATION_LOCK));
    $previous = maybe_unserialize($stored);
    if (is_array($previous) && ($previous['expires'] ?? PHP_INT_MAX) < time()) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", WPML_MIGRATION_LOCK, $stored));
        wp_cache_delete(WPML_MIGRATION_LOCK, 'options');
        if (add_option(WPML_MIGRATION_LOCK, $lock, '', false)) {
            return $lock;
        }
    }

    return null;
}

function release_wpml_migration_lock(array $lock): void
{
    global $wpdb;

    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", WPML_MIGRATION_LOCK, maybe_serialize($lock)));
    wp_cache_delete(WPML_MIGRATION_LOCK, 'options');
}

function start_wpml_migration(bool $apply_settings = false)
{
    global $wpdb;

    if (defined('ICL_SITEPRESS_VERSION') || isset($GLOBALS['sitepress'])) {
        return new \WP_Error('corsivo_wpml_active', __('Deactivate WPML before importing. Its tables and content will remain available.', 'corsivo-multilingual'));
    }
    $lock = acquire_wpml_migration_lock();
    if (!$lock) {
        return new \WP_Error('corsivo_wpml_busy', __('Another migration batch is running.', 'corsivo-multilingual'));
    }
    try {
        $previous = (array) get_option(WPML_MIGRATION_OPTION, []);
        if (!empty($previous['run_id']) && ($previous['status'] ?? '') !== 'rolled_back') {
            return new \WP_Error('corsivo_wpml_running', __('Roll back the current migration before starting another.', 'corsivo-multilingual'));
        }
        $proposed = wpml_migration_settings();
        if (is_wp_error($proposed)) {
            return $proposed;
        }
        $valid = validated_settings_change($apply_settings ? $proposed : get_settings());
        if (is_wp_error($valid)) {
            return $valid;
        }
        $installed = install_wpml_migration_journal();
        if (is_wp_error($installed)) {
            return $installed;
        }
        if ($apply_settings) {
            $updated = update_settings($proposed);
            if (is_wp_error($updated)) {
                return $updated;
            }
        }
        $state = [
            'run_id' => wp_generate_uuid4(),
            'status' => 'importing',
            'cursor' => 0,
            'boundary' => (int) $wpdb->get_var('SELECT MAX(translation_id) FROM ' . wpml_source_table()),
            'settings_signature' => md5(wp_json_encode(get_settings())),
            'groups_processed' => 0,
            'groups_failed' => 0,
            'created' => 0,
            'errors' => [],
        ];
        update_option(WPML_MIGRATION_OPTION, $state, false);

        return $state;
    } finally {
        release_wpml_migration_lock($lock);
    }
}

function wpml_migration_group_uuid(string $run_id, int $source_group): string
{
    $hash = hash('sha256', $run_id . ':' . $source_group);

    return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-4' . substr($hash, 13, 3)
        . '-' . dechex((hexdec($hash[16]) & 3) | 8) . substr($hash, 17, 3) . '-' . substr($hash, 20, 12);
}

function import_wpml_group(array $group, array $state)
{
    global $wpdb;

    $translation_group = $group['translation_group'] ?: wpml_migration_group_uuid($state['run_id'], $group['trid']);
    $created = [];
    $post_ids = [];
    foreach ($group['members'] as $member) {
        if (!$member['existing'] && $member['object_type'] === 'post') {
            begin_language_index_write();
            $post_ids[] = $member['object_id'];
        }
    }

    try {
        if ($wpdb->query('START TRANSACTION') === false) {
            return new \WP_Error('corsivo_wpml_transaction_failed', __('The migration transaction could not start.', 'corsivo-multilingual'));
        }
        $current_members = $wpdb->get_results($wpdb->prepare(
            'SELECT object_type, object_id, language FROM ' . relationship_table() . ' WHERE translation_group = %s FOR UPDATE',
            $translation_group
        ), ARRAY_A);
        if ($wpdb->last_error) {
            $wpdb->query('ROLLBACK');

            return new \WP_Error('corsivo_wpml_group_read', __('The existing translation group could not be read.', 'corsivo-multilingual'));
        }
        $expected_members = [];
        foreach ($group['members'] as $member) {
            if ($member['existing']) {
                $expected_members[$member['object_type'] . ':' . $member['object_id']] = $member['language'];
            }
        }
        $stored_members = [];
        foreach ($current_members as $member) {
            $stored_members[$member['object_type'] . ':' . $member['object_id']] = $member['language'];
        }
        ksort($expected_members);
        ksort($stored_members);
        if ($stored_members !== $expected_members) {
            $wpdb->query('ROLLBACK');

            return new \WP_Error('corsivo_wpml_group_changed', __('The translation group changed after validation. No relationships were imported.', 'corsivo-multilingual'));
        }
        foreach ($group['members'] as $member) {
            if ($member['existing']) {
                continue;
            }
            $relationship = ['object_type' => $member['object_type'], 'object_id' => $member['object_id'], 'language' => $member['language'], 'translation_group' => $translation_group];
            $journal = array_merge(['run_id' => $state['run_id'], 'source_group' => $group['trid']], $relationship);
            if ($wpdb->insert(wpml_migration_journal(), $journal, ['%s', '%d', '%s', '%d', '%s', '%s']) === false
                || $wpdb->insert(relationship_table(), $relationship, ['%s', '%d', '%s', '%s']) === false) {
                $wpdb->query('ROLLBACK');

                return new \WP_Error('corsivo_wpml_group_write', __('The group was not imported because a relationship changed or a database write failed.', 'corsivo-multilingual'));
            }
            $created[] = $relationship;
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');

            return new \WP_Error('corsivo_wpml_commit_failed', __('The migration group could not be committed.', 'corsivo-multilingual'));
        }
        foreach ($created as $relationship) {
            invalidate_relationship_cache($relationship['object_type'], $relationship['object_id'], $translation_group);
            do_action('corsivo_multilingual_relationship_changed', $relationship, null);
        }

        return count($created);
    } finally {
        foreach ($post_ids as $post_id) {
            finish_language_index_write($post_id);
        }
    }
}

function run_wpml_migration_batch(int $limit = 20)
{
    global $wpdb;

    if (defined('ICL_SITEPRESS_VERSION') || isset($GLOBALS['sitepress'])) {
        return new \WP_Error('corsivo_wpml_active', __('Deactivate WPML before importing. Its tables and content will remain available.', 'corsivo-multilingual'));
    }
    $lock = acquire_wpml_migration_lock();
    if (!$lock) {
        return new \WP_Error('corsivo_wpml_busy', __('Another migration batch is running.', 'corsivo-multilingual'));
    }
    try {
        $state = (array) get_option(WPML_MIGRATION_OPTION, []);
        if (($state['status'] ?? '') !== 'importing' || !wpml_source_exists()) {
            return new \WP_Error('corsivo_wpml_not_running', __('Start a migration with an available WPML source first.', 'corsivo-multilingual'));
        }
        if ($state['settings_signature'] !== md5(wp_json_encode(get_settings()))) {
            return new \WP_Error('corsivo_wpml_settings_changed', __('Language settings changed during migration. Roll back this run before starting another.', 'corsivo-multilingual'));
        }
        $limit = max(1, min(100, $limit));
        $groups = $wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT trid FROM ' . wpml_source_table() . ' WHERE trid > %d AND translation_id <= %d ORDER BY trid LIMIT %d',
            $state['cursor'], $state['boundary'], $limit
        ));
        if ($wpdb->last_error) {
            return new \WP_Error('corsivo_wpml_source_read', __('The source batch could not be read.', 'corsivo-multilingual'));
        }
        foreach ($groups as $group_id) {
            $group = wpml_migration_group((int) $group_id, get_settings(), $state['boundary']);
            $result = is_wp_error($group) ? $group : import_wpml_group($group, $state);
            if (is_wp_error($result)) {
                ++$state['groups_failed'];
                $state['errors'][] = ['trid' => (int) $group_id, 'code' => $result->get_error_code(), 'message' => $result->get_error_message()];
                $state['errors'] = array_slice($state['errors'], -100);
            }
            ++$state['groups_processed'];
            $state['cursor'] = (int) $group_id;
            update_option(WPML_MIGRATION_OPTION, $state, false);
        }
        $state['created'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . wpml_migration_journal() . ' WHERE run_id = %s', $state['run_id']));
        if (count($groups) < $limit) {
            $state['status'] = 'complete';
        }
        update_option(WPML_MIGRATION_OPTION, $state, false);

        return $state;
    } finally {
        release_wpml_migration_lock($lock);
    }
}

function rollback_wpml_migration_batch(int $limit = 100)
{
    global $wpdb;

    $lock = acquire_wpml_migration_lock();
    if (!$lock) {
        return new \WP_Error('corsivo_wpml_busy', __('Another migration batch is running.', 'corsivo-multilingual'));
    }
    try {
        $state = (array) get_option(WPML_MIGRATION_OPTION, []);
        if (empty($state['run_id'])) {
            return new \WP_Error('corsivo_wpml_no_run', __('No migration is available to roll back.', 'corsivo-multilingual'));
        }
        if (($state['status'] ?? '') === 'rolled_back') {
            return $state;
        }
        $state['status'] = 'rolling_back';
        $state['removed'] ??= 0;
        $state['preserved'] ??= 0;
        update_option(WPML_MIGRATION_OPTION, $state, false);
        $limit = max(1, min(500, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT journal_id, object_type, object_id, language, translation_group FROM ' . wpml_migration_journal()
            . " WHERE run_id = %s AND status = 'created' ORDER BY journal_id LIMIT %d", $state['run_id'], $limit
        ), ARRAY_A);
        if ($wpdb->last_error) {
            return new \WP_Error('corsivo_wpml_journal_read', __('The rollback journal could not be read. Retry this batch.', 'corsivo-multilingual'));
        }
        foreach ($rows as $row) {
            $row['object_id'] = (int) $row['object_id'];
            if ($row['object_type'] === 'post') {
                begin_language_index_write();
            }
            try {
                if ($wpdb->query('START TRANSACTION') === false) {
                    return new \WP_Error('corsivo_wpml_transaction_failed', __('The rollback transaction could not start.', 'corsivo-multilingual'));
                }
                $removed = $wpdb->query($wpdb->prepare(
                    'DELETE FROM ' . relationship_table() . ' WHERE object_type = %s AND object_id = %d AND language = %s AND translation_group = %s',
                    $row['object_type'], $row['object_id'], $row['language'], $row['translation_group']
                ));
                if ($removed === false) {
                    $wpdb->query('ROLLBACK');
                    return new \WP_Error('corsivo_wpml_rollback_failed', __('A migration relationship could not be rolled back.', 'corsivo-multilingual'));
                }
                if ($wpdb->update(wpml_migration_journal(), ['status' => $removed ? 'rolled_back' : 'modified'], ['journal_id' => $row['journal_id']], ['%s'], ['%d']) === false
                    || $wpdb->query('COMMIT') === false) {
                    $wpdb->query('ROLLBACK');

                    return new \WP_Error('corsivo_wpml_rollback_journal', __('The rollback journal could not be saved.', 'corsivo-multilingual'));
                }
                if ($removed) {
                    ++$state['removed'];
                    invalidate_relationship_cache($row['object_type'], $row['object_id'], $row['translation_group']);
                    do_action('corsivo_multilingual_relationship_deleted', $row['object_type'], $row['object_id'], array_diff_key($row, ['journal_id' => true]));
                } else {
                    ++$state['preserved'];
                }
            } finally {
                if ($row['object_type'] === 'post') {
                    finish_language_index_write($row['object_id']);
                }
            }
        }
        if (count($rows) < $limit) {
            $state['status'] = 'rolled_back';
        }
        $state['removed'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . wpml_migration_journal() . " WHERE run_id = %s AND status = 'rolled_back'", $state['run_id']));
        $state['preserved'] = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . wpml_migration_journal() . " WHERE run_id = %s AND status = 'modified'", $state['run_id']));
        update_option(WPML_MIGRATION_OPTION, $state, false);

        return $state;
    } finally {
        release_wpml_migration_lock($lock);
    }
}

function register_migration_page(): void
{
    add_submenu_page(null, __('WPML migration', 'corsivo-multilingual'), __('WPML migration', 'corsivo-multilingual'), 'manage_options', 'corsivo-multilingual-migration', __NAMESPACE__ . '\render_migration_page');
}

function render_migration_link(): void
{
    echo '<p><a href="' . esc_url(admin_url('admin.php?page=corsivo-multilingual-migration')) . '">' . esc_html__('Inspect or import WPML translations', 'corsivo-multilingual') . '</a></p>';
}

function migration_action_form(string $operation, string $label, bool $settings = false): void
{
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="corsivo_wpml_migration"><input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
    wp_nonce_field('corsivo_wpml_migration');
    if ($settings) {
        echo '<p><label><input type="checkbox" name="apply_settings" value="1"> ' . esc_html__('Apply the proposed language and URL settings', 'corsivo-multilingual') . '</label></p>';
    }
    submit_button($label, 'secondary');
    echo '</form>';
}

function render_migration_preview(array $plan): void
{
    echo '<h2>' . esc_html__('Proposed settings', 'corsivo-multilingual') . '</h2>';
    if ($plan['settings_error']) {
        echo '<div class="notice notice-error inline"><p>' . esc_html($plan['settings_error']) . '</p></div>';
    }
    echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Language', 'corsivo-multilingual') . '</th><th>' . esc_html__('Locale', 'corsivo-multilingual') . '</th><th>' . esc_html__('Domain', 'corsivo-multilingual') . '</th></tr></thead><tbody>';
    foreach ($plan['settings']['languages'] as $code => $language) {
        $label = $language['name'] . ' (' . $code . ')';
        if ($code === $plan['settings']['default_language']) {
            $label .= ' — ' . __('Default language', 'corsivo-multilingual');
        }
        echo '<tr><td>' . esc_html($label) . '</td><td>' . esc_html($language['locale']) . '</td><td>' . esc_html($plan['settings']['domains'][$code] ?? '') . '</td></tr>';
    }
    $modes = ['directory' => __('Directories', 'corsivo-multilingual'), 'domain' => __('Domains or subdomains', 'corsivo-multilingual'), 'query' => __('Query parameter', 'corsivo-multilingual')];
    echo '</tbody></table><p>' . esc_html__('Language URLs:', 'corsivo-multilingual') . ' ' . esc_html($modes[$plan['settings']['url_mode']]) . '. ';
    echo esc_html($plan['settings']['prefix_default'] ? __('The default language has a URL prefix.', 'corsivo-multilingual') : __('The default language has no URL prefix.', 'corsivo-multilingual')) . '</p>';
    echo '<h2>' . esc_html__('Read-only preview', 'corsivo-multilingual') . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__('Source group', 'corsivo-multilingual') . '</th><th>' . esc_html__('Translations', 'corsivo-multilingual') . '</th><th>' . esc_html__('Result', 'corsivo-multilingual') . '</th></tr></thead><tbody>';
    foreach ($plan['groups'] as $group) {
        $members = [];
        foreach ($group['members'] ?? [] as $member) {
            $members[] = $member['language'] . ': ' . $member['native_type'] . ' #' . $member['object_id'];
        }
        $result = $group['message'] ?? __('Ready to import', 'corsivo-multilingual');
        echo '<tr><td>' . esc_html($group['trid']) . '</td><td>' . esc_html(implode(', ', $members)) . '</td><td>' . esc_html($result) . '</td></tr>';
    }
    echo '</tbody></table>';
}

function render_migration_progress(array $state): void
{
    $statuses = ['importing' => __('Import in progress', 'corsivo-multilingual'), 'complete' => __('Import complete', 'corsivo-multilingual'), 'rolling_back' => __('Rollback in progress', 'corsivo-multilingual'), 'rolled_back' => __('Rollback complete', 'corsivo-multilingual')];
    echo '<h2>' . esc_html($statuses[$state['status']] ?? __('Migration progress', 'corsivo-multilingual')) . '</h2><p>';
    echo esc_html(sprintf(__('Groups processed: %1$d. Relationships created: %2$d. Groups requiring attention: %3$d.', 'corsivo-multilingual'), $state['groups_processed'], $state['created'], $state['groups_failed'])) . '</p>';
    if (isset($state['removed'])) {
        echo '<p>' . esc_html(sprintf(__('Relationships removed: %1$d. Changed or already missing relationships preserved: %2$d.', 'corsivo-multilingual'), $state['removed'], $state['preserved'])) . '</p>';
    }
    if ($state['errors']) {
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Source group', 'corsivo-multilingual') . '</th><th>' . esc_html__('Issue', 'corsivo-multilingual') . '</th></tr></thead><tbody>';
        foreach ($state['errors'] as $error) {
            echo '<tr><td>' . esc_html($error['trid']) . '</td><td>' . esc_html($error['message']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}

function render_migration_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You cannot manage translation migrations.', 'corsivo-multilingual'));
    }
    echo '<div class="wrap"><h1>' . esc_html__('WPML migration', 'corsivo-multilingual') . '</h1><p>' . esc_html__('Inspect the source, then import existing post and term language relationships in resumable batches. Content, IDs and WPML tables are preserved. Rollback removes only relationships created by this run that have not changed; settings remain in place.', 'corsivo-multilingual') . '</p>';
    $notice = get_transient('corsivo_wpml_migration_notice_' . get_current_user_id());
    if ($notice) {
        echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
        delete_transient('corsivo_wpml_migration_notice_' . get_current_user_id());
    }
    $plan = wpml_migration_plan(absint($_GET['cursor'] ?? 0), 20);
    if (is_wp_error($plan)) {
        echo '<p>' . esc_html($plan->get_error_message()) . '</p>';
    } else {
        render_migration_preview($plan);
        if (!$plan['complete']) {
            echo '<p><a href="' . esc_url(add_query_arg('cursor', $plan['cursor'], admin_url('admin.php?page=corsivo-multilingual-migration'))) . '">' . esc_html__('Inspect next groups', 'corsivo-multilingual') . '</a></p>';
        }
    }
    $state = (array) get_option(WPML_MIGRATION_OPTION, []);
    if ($state) {
        render_migration_progress($state);
    }
    if (($state['status'] ?? '') === 'importing') {
        migration_action_form('continue', __('Import next batch', 'corsivo-multilingual'));
    } elseif ((!$state || ($state['status'] ?? '') === 'rolled_back') && !is_wp_error($plan)) {
        migration_action_form('start', __('Start import', 'corsivo-multilingual'), true);
    }
    if ($state && ($state['status'] ?? '') !== 'rolled_back') {
        migration_action_form('rollback', __('Roll back next batch', 'corsivo-multilingual'));
    }
    echo '</div>';
}

function handle_migration_action(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You cannot manage translation migrations.', 'corsivo-multilingual'), '', ['response' => 403]);
    }
    check_admin_referer('corsivo_wpml_migration');
    $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
    $result = match ($operation) {
        'start' => start_wpml_migration(!empty($_POST['apply_settings'])),
        'continue' => run_wpml_migration_batch(),
        'rollback' => rollback_wpml_migration_batch(),
        default => new \WP_Error('corsivo_wpml_action', __('Unknown migration operation.', 'corsivo-multilingual')),
    };
    set_transient('corsivo_wpml_migration_notice_' . get_current_user_id(), is_wp_error($result) ? $result->get_error_message() : __('Migration progress saved.', 'corsivo-multilingual'), 60);
    wp_safe_redirect(admin_url('admin.php?page=corsivo-multilingual-migration'));
    exit;
}
