<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function translation_source_fingerprint(int $post_id): string
{
    $post = get_post($post_id);
    if (!$post) {
        return '';
    }
    $fields = [$post->post_title, $post->post_content, $post->post_excerpt, (int) $post->post_parent];
    foreach (post_meta_policies($post->post_type) as $key => $policy) {
        if ($policy !== 'ignore') {
            $fields['meta'][$key] = get_post_meta($post_id, $key, false);
        }
    }

    return hash('sha256', (string) wp_json_encode($fields));
}

function post_translation_state(int $post_id): array
{
    $source_id = (int) get_post_meta($post_id, '_corsivo_translation_source', true);
    $fingerprint = (string) get_post_meta($post_id, '_corsivo_translation_fingerprint', true);
    $current = $source_id ? translation_source_fingerprint($source_id) : '';

    return [
        'source_id' => $source_id,
        'source_exists' => $current !== '',
        'source_changed' => $source_id > 0 && $current !== $fingerprint,
        'reviewed' => get_post_meta($post_id, '_corsivo_translation_reviewed', true) === '1',
    ];
}

function record_translation_source(int $source_id, int $target_id): void
{
    update_post_meta($target_id, '_corsivo_translation_source', $source_id);
    update_post_meta($target_id, '_corsivo_translation_fingerprint', translation_source_fingerprint($source_id));
    update_post_meta($target_id, '_corsivo_translation_reviewed', '0');
}

function acquire_translation_lock(int $source_id)
{
    return acquire_object_translation_lock('post', $source_id);
}

function acquire_object_translation_lock(string $object_type, int $source_id)
{
    global $wpdb;

    $relationship = get_relationship($object_type, $source_id);
    $name = 'corsivo_translation_lock_' . md5($relationship['translation_group'] ?? $object_type . ':' . $source_id);
    $token = wp_generate_uuid4() . ':' . (time() + 120);
    if (!add_option($name, $token, '', false)) {
        $previous = get_option($name);
        $expires = is_string($previous) ? (int) substr($previous, strrpos($previous, ':') + 1) : 0;
        if ($expires > time() || !$expires) {
            return new \WP_Error('corsivo_translation_busy', __('A translation is already being created. Try again shortly.', 'corsivo-multilingual'), ['status' => 409]);
        }
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $previous));
        wp_cache_delete($name, 'options');
        if (!add_option($name, $token, '', false)) {
            return new \WP_Error('corsivo_translation_busy', __('A translation is already being created. Try again shortly.', 'corsivo-multilingual'), ['status' => 409]);
        }
    }

    return ['name' => $name, 'token' => $token];
}

function release_translation_lock(array $lock): void
{
    global $wpdb;

    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock['name'], $lock['token']));
    wp_cache_delete($lock['name'], 'options');
}

function create_post_translation(int $source_id, string $target_language)
{
    $source = get_post($source_id);
    if (!$source || !in_array($source->post_type, get_settings()['post_types'], true)
        || in_array($source->post_status, ['trash', 'auto-draft'], true)) {
        return new \WP_Error('corsivo_invalid_source', __('Save a post before creating its translation.', 'corsivo-multilingual'));
    }
    if (!is_valid_language($target_language)) {
        return new \WP_Error('corsivo_invalid_language', __('The requested language is not configured.', 'corsivo-multilingual'));
    }
    $allowed = apply_filters('corsivo_multilingual_validate_translation_source', true, $source_id);
    if (is_wp_error($allowed)) {
        return $allowed;
    }

    $lock = acquire_translation_lock($source_id);
    if (is_wp_error($lock)) {
        return $lock;
    }
    try {
        $existing = get_translations('post', $source_id)[$target_language] ?? 0;
        if ($existing) {
            return $existing;
        }
        $relationship = get_relationship('post', $source_id) ?? assign_language('post', $source_id, default_language());
        if (is_wp_error($relationship)) {
            return $relationship;
        }
        $parent = $source->post_parent ? (get_translations('post', (int) $source->post_parent)[$target_language] ?? 0) : 0;
        $slug = with_language($target_language, static function () use ($source, $parent) {
            return wp_unique_post_slug($source->post_name ?: sanitize_title($source->post_title), 0, 'publish', $source->post_type, $parent);
        });
        $target_id = insert_post(wp_slash([
            'post_type' => $source->post_type,
            'post_status' => 'draft',
            'post_title' => $source->post_title,
            'post_name' => $slug,
            'post_content' => translated_post_content($source->post_content, $target_language),
            'post_excerpt' => $source->post_excerpt,
            'post_password' => $source->post_password,
            'post_parent' => $parent,
            'post_author' => get_current_user_id() ?: (int) $source->post_author,
            'menu_order' => (int) $source->menu_order,
            'comment_status' => $source->comment_status,
            'ping_status' => $source->ping_status,
        ]), $target_language, $relationship['translation_group']);
        if (is_wp_error($target_id) || !$target_id) {
            return $target_id ?: new \WP_Error('corsivo_insert_failed', __('The translation could not be created.', 'corsivo-multilingual'));
        }
        $metadata = copy_translation_metadata($source_id, $target_id);
        $terms = is_wp_error($metadata) ? $metadata : copy_translation_terms($source_id, $target_id);
        if (!is_wp_error($terms)) {
            $finalized = apply_filters('corsivo_multilingual_finalize_translation', true, $target_id, $source_id);
            if (is_wp_error($finalized)) {
                $terms = $finalized;
            }
        }
        if (is_wp_error($terms)) {
            wp_delete_post($target_id, true);

            return $terms;
        }
        record_translation_source($source_id, $target_id);
        if ($terms || ($source->post_parent && !$parent)) {
            update_post_meta($target_id, '_corsivo_translation_missing', ['terms' => $terms, 'parent' => $source->post_parent && !$parent]);
        }
        do_action('corsivo_multilingual_translation_created', $target_id, $source_id, $target_language);

        return $target_id;
    } finally {
        release_translation_lock($lock);
    }
}

function link_post_translation(int $source_id, int $target_id, string $language)
{
    return with_post_translation_locks([$source_id, $target_id], static function () use ($source_id, $target_id, $language) {
        return link_post_translation_unlocked($source_id, $target_id, $language);
    });
}

function with_post_translation_locks(array $post_ids, callable $callback)
{
    $groups = [];
    foreach ($post_ids as $post_id) {
        $groups[get_relationship('post', $post_id)['translation_group'] ?? 'post:' . $post_id] = $post_id;
    }
    ksort($groups);
    $locks = [];
    try {
        foreach ($groups as $post_id) {
            $lock = acquire_translation_lock($post_id);
            if (is_wp_error($lock)) {
                return $lock;
            }
            $locks[] = $lock;
        }
        return $callback();
    } finally {
        foreach (array_reverse($locks) as $lock) {
            release_translation_lock($lock);
        }
    }
}

function link_post_translation_unlocked(int $source_id, int $target_id, string $language)
{
    $allowed = apply_filters('corsivo_multilingual_validate_translation_link', true, $source_id, $target_id);
    if (is_wp_error($allowed)) {
        return $allowed;
    }
    $source = get_post($source_id);
    $target = get_post($target_id);
    if (!$source || !$target || $source_id === $target_id || $source->post_type !== $target->post_type
        || !in_array($source->post_type, get_settings()['post_types'], true)
        || in_array($target->post_status, ['trash', 'auto-draft'], true)) {
        return new \WP_Error('corsivo_invalid_target', __('Choose a different post of the same type.', 'corsivo-multilingual'));
    }
    if (!is_valid_language($language) || object_language('post', $target_id) !== $language) {
        return new \WP_Error('corsivo_target_language_mismatch', __('The existing post must already use the selected language.', 'corsivo-multilingual'));
    }
    $source_group = get_relationship('post', $source_id) ?? assign_language('post', $source_id, default_language());
    if (is_wp_error($source_group)) {
        return $source_group;
    }
    $target_group = get_relationship('post', $target_id);
    if ($target_group && $target_group['translation_group'] === $source_group['translation_group']) {
        return $target_id;
    }
    if (count(get_translations('post', $target_id)) > 1) {
        return new \WP_Error('corsivo_target_already_linked', __('Unlink the existing post from its translation group first.', 'corsivo-multilingual'));
    }
    $assigned = assign_language('post', $target_id, $language, $source_group['translation_group']);
    if (is_wp_error($assigned)) {
        return $assigned;
    }
    record_translation_source($source_id, $target_id);

    return $target_id;
}

function unlink_post_translation(int $source_id, int $target_id)
{
    return with_post_translation_locks([$source_id, $target_id], static function () use ($source_id, $target_id) {
        return unlink_post_translation_unlocked($source_id, $target_id);
    });
}

function unlink_post_translation_unlocked(int $source_id, int $target_id)
{
    global $wpdb;

    $allowed = apply_filters('corsivo_multilingual_validate_translation_unlink', true, $source_id, $target_id);
    if (is_wp_error($allowed)) {
        return $allowed;
    }

    $source = get_relationship('post', $source_id);
    $target = get_relationship('post', $target_id);
    if (!$source || !$target || $source['translation_group'] !== $target['translation_group']) {
        return new \WP_Error('corsivo_unrelated_translation', __('The post is not part of this translation group.', 'corsivo-multilingual'));
    }
    $members = get_translations('post', $target_id);
    if (count($members) > 1) {
        $updated = $target;
        $updated['translation_group'] = wp_generate_uuid4();
        $written = $wpdb->update(relationship_table(), ['translation_group' => $updated['translation_group']], [
            'object_type' => 'post', 'object_id' => $target_id, 'translation_group' => $target['translation_group'],
        ], ['%s'], ['%s', '%d', '%s']);
        if (!$written) {
            return new \WP_Error('corsivo_unlink_failed', __('The translation relationship changed. Reload and try again.', 'corsivo-multilingual'));
        }
        invalidate_relationship_cache('post', $target_id, $target['translation_group']);
        wp_cache_delete(relationship_cache_key('group:' . $updated['translation_group']), 'corsivo_multilingual');
        do_action('corsivo_multilingual_relationship_changed', $updated, $target);
    }
    foreach (['_corsivo_translation_source', '_corsivo_translation_fingerprint', '_corsivo_translation_reviewed', '_corsivo_translation_missing'] as $key) {
        delete_post_meta($target_id, $key);
    }
    foreach ($members as $member_id) {
        if ($member_id !== $target_id && (int) get_post_meta($member_id, '_corsivo_translation_source', true) === $target_id) {
            foreach (['_corsivo_translation_source', '_corsivo_translation_fingerprint', '_corsivo_translation_reviewed', '_corsivo_translation_missing'] as $key) {
                delete_post_meta($member_id, $key);
            }
        }
    }

    return $target_id;
}
