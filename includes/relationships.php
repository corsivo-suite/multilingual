<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function relationship_table(): string
{
    global $wpdb;

    return $wpdb->prefix . 'corsivo_translations';
}

function relationship_cache_key(string $key): string
{
    return md5(relationship_table()) . ':' . $key;
}

function install_schema()
{
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table = relationship_table();
    $collation = $wpdb->get_charset_collate();

    dbDelta("CREATE TABLE {$table} (
        object_type varchar(8) NOT NULL,
        object_id bigint(20) unsigned NOT NULL,
        language varchar(32) NOT NULL,
        translation_group char(36) NOT NULL,
        PRIMARY KEY  (object_type, object_id),
        UNIQUE KEY translation_language (translation_group, language),
        KEY language_objects (language, object_type, object_id)
    ) ENGINE=InnoDB {$collation};");

    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return new \WP_Error('corsivo_schema_failed', __('The translation table could not be created.', 'corsivo-multilingual'));
    }

    return true;
}

function register_relationship_hooks(): void
{
    add_action('wp_insert_post', __NAMESPACE__ . '\\assign_inserted_post_language', 10, 3);
    add_action('created_term', __NAMESPACE__ . '\\assign_created_term_language', 10, 3);
    add_action('after_delete_post', __NAMESPACE__ . '\\delete_post_relationship');
    add_action('delete_term', __NAMESPACE__ . '\\delete_term_relationship');
}

function normalize_relationship(array $relationship): array
{
    $relationship['object_id'] = (int) $relationship['object_id'];

    return $relationship;
}

function get_relationship(string $object_type, int $object_id): ?array
{
    if (!in_array($object_type, ['post', 'term'], true) || $object_id < 1) {
        return null;
    }

    prime_relationships($object_type, [$object_id]);
    $relationship = wp_cache_get(relationship_cache_key("object:{$object_type}:{$object_id}"), 'corsivo_multilingual');

    return is_array($relationship) ? $relationship : null;
}

function prime_relationships(string $object_type, array $object_ids): void
{
    global $wpdb;

    if (!in_array($object_type, ['post', 'term'], true)) {
        return;
    }

    $missing = [];
    foreach (array_unique(array_map('absint', $object_ids)) as $object_id) {
        if (!$object_id) {
            continue;
        }

        wp_cache_get(relationship_cache_key("object:{$object_type}:{$object_id}"), 'corsivo_multilingual', false, $found);
        if (!$found) {
            $missing[] = $object_id;
        }
    }

    foreach (array_chunk($missing, 500) as $batch) {
        $placeholders = implode(', ', array_fill(0, count($batch), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT object_type, object_id, language, translation_group FROM ' . relationship_table() . " WHERE object_type = %s AND object_id IN ({$placeholders})",
            array_merge([$object_type], $batch)
        ), ARRAY_A);

        if ($wpdb->last_error) {
            continue;
        }

        $relationships = [];
        foreach ($rows as $row) {
            $relationships[(int) $row['object_id']] = normalize_relationship($row);
        }

        foreach ($batch as $object_id) {
            wp_cache_set(relationship_cache_key("object:{$object_type}:{$object_id}"), $relationships[$object_id] ?? false, 'corsivo_multilingual');
        }
    }
}

function object_language(string $object_type, int $object_id): string
{
    return get_relationship($object_type, $object_id)['language'] ?? default_language();
}

function prime_translation_groups(string $object_type, array $object_ids): void
{
    global $wpdb;

    prime_relationships($object_type, $object_ids);
    $missing = [];
    foreach (array_unique(array_map('absint', $object_ids)) as $object_id) {
        $relationship = get_relationship($object_type, $object_id);
        if (!$relationship) {
            continue;
        }

        $group = $relationship['translation_group'];
        wp_cache_get(relationship_cache_key('group:' . $group), 'corsivo_multilingual', false, $found);
        if (!$found) {
            $missing[$group] = $group;
        }
    }

    foreach (array_chunk(array_values($missing), 500) as $batch) {
        $placeholders = implode(', ', array_fill(0, count($batch), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT object_type, object_id, language, translation_group FROM ' . relationship_table() . " WHERE translation_group IN ({$placeholders})",
            $batch
        ), ARRAY_A);

        if ($wpdb->last_error) {
            continue;
        }

        $groups = array_fill_keys($batch, []);
        foreach ($rows as $row) {
            $row = normalize_relationship($row);
            $groups[$row['translation_group']][$row['language']] = $row['object_id'];
            wp_cache_set(relationship_cache_key("object:{$row['object_type']}:{$row['object_id']}"), $row, 'corsivo_multilingual');
        }

        foreach ($groups as $group => $translations) {
            wp_cache_set(relationship_cache_key('group:' . $group), $translations, 'corsivo_multilingual');
        }
    }
}

function get_translations(string $object_type, int $object_id): array
{
    $relationship = get_relationship($object_type, $object_id);
    if (!$relationship) {
        return object_native_type($object_type, $object_id) ? [default_language() => $object_id] : [];
    }

    prime_translation_groups($object_type, [$object_id]);
    $translations = wp_cache_get(relationship_cache_key('group:' . $relationship['translation_group']), 'corsivo_multilingual');

    return is_array($translations) ? $translations : [];
}

function object_native_type(string $object_type, int $object_id): ?string
{
    if ($object_type === 'post') {
        return get_post_type($object_id) ?: null;
    }

    if ($object_type === 'term') {
        $term = get_term($object_id);

        return $term instanceof \WP_Term ? $term->taxonomy : null;
    }

    return null;
}

function validate_translation_group(string $object_type, string $native_type, string $language, ?string $group, int $object_id = 0)
{
    global $wpdb;

    if (!is_valid_language($language)) {
        return new \WP_Error('corsivo_invalid_language', __('The requested language is not configured.', 'corsivo-multilingual'));
    }

    if ($group === null) {
        return true;
    }

    if (!wp_is_uuid($group, 4)) {
        return new \WP_Error('corsivo_invalid_group', __('The translation group is invalid.', 'corsivo-multilingual'));
    }

    $members = $wpdb->get_results($wpdb->prepare(
        'SELECT object_type, object_id, language FROM ' . relationship_table() . ' WHERE translation_group = %s',
        $group
    ), ARRAY_A);

    if (!$members) {
        return new \WP_Error('corsivo_missing_group', __('The translation group does not exist.', 'corsivo-multilingual'));
    }

    foreach ($members as $member) {
        if ($member['object_type'] !== $object_type || object_native_type($object_type, (int) $member['object_id']) !== $native_type) {
            return new \WP_Error('corsivo_group_type_mismatch', __('Translations must have the same post type or taxonomy.', 'corsivo-multilingual'));
        }

        if ($member['language'] === $language && (int) $member['object_id'] !== $object_id) {
            return new \WP_Error('corsivo_translation_exists', __('This group already has a translation in that language.', 'corsivo-multilingual'));
        }
    }

    return true;
}

function assign_language(string $object_type, int $object_id, string $language, ?string $group = null)
{
    global $wpdb;

    $native_type = object_native_type($object_type, $object_id);
    $configured = get_settings()[$object_type === 'post' ? 'post_types' : 'taxonomies'];
    if (!$native_type || !in_array($native_type, $configured, true)) {
        return new \WP_Error('corsivo_invalid_object', __('This object cannot be assigned a translation language.', 'corsivo-multilingual'));
    }

    $previous = get_relationship($object_type, $object_id);
    $group = $group ?? ($previous['translation_group'] ?? null);
    $valid = validate_translation_group($object_type, $native_type, $language, $group, $object_id);
    if (is_wp_error($valid)) {
        return $valid;
    }

    $valid = apply_filters('corsivo_multilingual_validate_assignment', true, $object_type, $object_id, $language);
    if (is_wp_error($valid)) {
        return $valid;
    }

    $relationship = [
        'object_type' => $object_type,
        'object_id' => $object_id,
        'language' => $language,
        'translation_group' => $group ?? wp_generate_uuid4(),
    ];

    if ($previous === $relationship) {
        return $relationship;
    }

    $index_write = $object_type === 'post' && function_exists(__NAMESPACE__ . '\\begin_language_index_write');
    if ($index_write) {
        begin_language_index_write();
    }

    try {
        if ($previous) {
            $written = $wpdb->update(relationship_table(), $relationship, $previous, ['%s', '%d', '%s', '%s'], ['%s', '%d', '%s', '%s']);
        } else {
            $written = $wpdb->insert(relationship_table(), $relationship, ['%s', '%d', '%s', '%s']);
        }

        if ($written === 0) {
            invalidate_relationship_cache($object_type, $object_id, $previous['translation_group'] ?? null);
            wp_cache_delete(relationship_cache_key('group:' . $relationship['translation_group']), 'corsivo_multilingual');

            return new \WP_Error('corsivo_relationship_conflict', __('The translation relationship changed during the update. Reload and try again.', 'corsivo-multilingual'));
        }

        if ($written === false) {
            return new \WP_Error('corsivo_relationship_write_failed', __('The translation relationship could not be saved. The group may already contain this language.', 'corsivo-multilingual'));
        }

        invalidate_relationship_cache($object_type, $object_id, $previous['translation_group'] ?? null);
        wp_cache_delete(relationship_cache_key('group:' . $relationship['translation_group']), 'corsivo_multilingual');
        wp_cache_set(relationship_cache_key("object:{$object_type}:{$object_id}"), $relationship, 'corsivo_multilingual');
        do_action('corsivo_multilingual_relationship_changed', $relationship, $previous);

        return $relationship;
    } finally {
        if ($index_write) {
            finish_language_index_write($object_id);
        }
    }
}

function invalidate_relationship_cache(string $object_type, int $object_id, ?string $group = null): void
{
    wp_cache_delete(relationship_cache_key("object:{$object_type}:{$object_id}"), 'corsivo_multilingual');
    if ($group) {
        wp_cache_delete(relationship_cache_key('group:' . $group), 'corsivo_multilingual');
    }

    wp_cache_set_posts_last_changed();
    wp_cache_set_terms_last_changed();
}

function delete_relationship(string $object_type, int $object_id)
{
    global $wpdb;

    $previous = get_relationship($object_type, $object_id);
    $index_write = $object_type === 'post' && function_exists(__NAMESPACE__ . '\\begin_language_index_write');
    if ($index_write) {
        begin_language_index_write();
    }

    try {
        $deleted = $wpdb->delete(relationship_table(), ['object_type' => $object_type, 'object_id' => $object_id], ['%s', '%d']);
        if ($deleted === false) {
            return new \WP_Error('corsivo_relationship_delete_failed', __('The translation relationship could not be removed.', 'corsivo-multilingual'));
        }

        invalidate_relationship_cache($object_type, $object_id, $previous['translation_group'] ?? null);
        do_action('corsivo_multilingual_relationship_deleted', $object_type, $object_id, $previous);

        return true;
    } finally {
        if ($index_write) {
            finish_language_index_write($object_id);
        }
    }
}

function assign_inserted_post_language(int $post_id, \WP_Post $post, bool $update): void
{
    if (!in_array($post->post_type, get_settings()['post_types'], true) || get_relationship('post', $post_id)) {
        return;
    }

    assign_language('post', $post_id, !$update && has_language_context() ? current_language() : default_language());
}

function assign_created_term_language(int $term_id, int $taxonomy_id, string $taxonomy): void
{
    if (in_array($taxonomy, get_settings()['taxonomies'], true)) {
        assign_language('term', $term_id, has_language_context() ? current_language() : default_language());
    }
}

function delete_post_relationship(int $post_id): void
{
    delete_relationship('post', $post_id);
}

function delete_term_relationship(int $term_id): void
{
    delete_relationship('term', $term_id);
}

function insert_post(array $post_args, string $language, ?string $group = null)
{
    if (!empty($post_args['ID'])) {
        return new \WP_Error('corsivo_insert_requires_new_post', __('Use a new post when creating a translation.', 'corsivo-multilingual'));
    }

    $post_type = $post_args['post_type'] ?? 'post';
    if (!in_array($post_type, get_settings()['post_types'], true)) {
        return new \WP_Error('corsivo_invalid_post_type', __('This post type is not configured for translation.', 'corsivo-multilingual'));
    }

    $valid = validate_translation_group('post', $post_type, $language, $group);
    if (is_wp_error($valid)) {
        return $valid;
    }

    if (!valid_post_language_parent((int) ($post_args['post_parent'] ?? 0), $post_type, $language)) {
        return new \WP_Error('corsivo_multilingual_parent_language', __('The parent must use the same language.', 'corsivo-multilingual'));
    }

    return with_language($language, static function () use ($post_args, $language, $group) {
        $post_id = wp_insert_post($post_args, true);
        if (is_wp_error($post_id)) {
            return $post_id;
        }

        $relationship = assign_language('post', $post_id, $language, $group);
        if (is_wp_error($relationship)) {
            wp_delete_post($post_id, true);

            return $relationship;
        }

        return $post_id;
    });
}

function insert_term(string $name, string $taxonomy, string $language, ?string $group = null, array $args = [])
{
    if (!in_array($taxonomy, get_settings()['taxonomies'], true)) {
        return new \WP_Error('corsivo_invalid_taxonomy', __('This taxonomy is not configured for translation.', 'corsivo-multilingual'));
    }

    $valid = validate_translation_group('term', $taxonomy, $language, $group);
    if (is_wp_error($valid)) {
        return $valid;
    }

    return with_language($language, static function () use ($name, $taxonomy, $language, $group, $args) {
        $created_id = 0;
        $capture_created = static function ($term_id, $taxonomy_id, $created_taxonomy) use (&$created_id, $taxonomy) {
            if (!$created_id && $created_taxonomy === $taxonomy) {
                $created_id = (int) $term_id;
            }
        };

        add_action('create_term', $capture_created, 1, 3);
        try {
            $term = wp_insert_term($name, $taxonomy, $args);
        } finally {
            remove_action('create_term', $capture_created, 1);
        }

        if (is_wp_error($term)) {
            return $term;
        }

        if (!$created_id || $created_id !== (int) $term['term_id']) {
            return new \WP_Error('corsivo_term_already_exists', __('This term already exists in the requested language.', 'corsivo-multilingual'));
        }

        $relationship = assign_language('term', $created_id, $language, $group);
        if (is_wp_error($relationship)) {
            wp_delete_term($created_id, $taxonomy);

            return $relationship;
        }

        return $term;
    });
}
