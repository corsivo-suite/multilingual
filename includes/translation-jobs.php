<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_translation_job_hooks(): void
{
    add_action('corsivo_multilingual_translate', __NAMESPACE__ . '\\run_translation_job');
    add_action('corsivo_multilingual_expire_job', __NAMESPACE__ . '\\expire_translation_job');
    add_action('rest_api_init', __NAMESPACE__ . '\\register_translation_job_routes');
}

function translation_job_option(string $job_id): string
{
    return '_corsivo_translation_job_' . $job_id;
}

function translation_job_record(string $job_id)
{
    if (!wp_is_uuid($job_id, 4)) {
        return new \WP_Error('corsivo_invalid_job', __('The translation job does not exist.', 'corsivo-multilingual'), ['status' => 404]);
    }
    $job = get_option(translation_job_option($job_id));
    if (!is_array($job)) {
        return new \WP_Error('corsivo_invalid_job', __('The translation job does not exist.', 'corsivo-multilingual'), ['status' => 404]);
    }

    return $job;
}

function get_translation_job(string $job_id)
{
    $job = translation_job_record($job_id);
    if (is_wp_error($job)) {
        return $job;
    }
    if (!current_user_can('edit_post', $job['target_id'])) {
        return new \WP_Error('corsivo_job_forbidden', __('You cannot edit this translation.', 'corsivo-multilingual'), ['status' => 403]);
    }

    return array_intersect_key($job, array_flip(['id', 'source_id', 'target_id', 'status', 'attempts', 'created_at', 'updated_at', 'error', 'completed_segments', 'total_segments']));
}

function translation_job_fingerprint(\WP_Post $post): string
{
    return hash('sha256', wp_json_encode([
        $post->post_title, $post->post_excerpt, $post->post_content, $post->post_status,
        (int) $post->post_parent, $post->post_type, (int) $post->post_author, $post->post_name,
        translation_text_meta($post),
    ]));
}

function translation_job_storage_supported(): bool
{
    global $wpdb;
    $engines = $wpdb->get_col($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s)', $wpdb->posts, $wpdb->postmeta, $wpdb->options, relationship_table()));
    return count($engines) === 4 && count(array_filter($engines, static fn(string $engine): bool => strtoupper($engine) === 'INNODB')) === 4;
}

function translation_job_lock(int $target_id)
{
    global $wpdb;

    $name = '_corsivo_translation_lock_' . $target_id;
    $lock = ['token' => wp_generate_uuid4(), 'expires' => time() + 180];
    if (add_option($name, $lock, '', false)) {
        return $lock;
    }
    $existing = get_option($name);
    if (!is_array($existing) || ($existing['expires'] ?? PHP_INT_MAX) >= time()) {
        return new \WP_Error('corsivo_job_busy', __('A translation is already being processed.', 'corsivo-multilingual'), ['status' => 409]);
    }
    $removed = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, maybe_serialize($existing)));
    wp_cache_delete($name, 'options');
    if ($removed && add_option($name, $lock, '', false)) {
        return $lock;
    }

    return new \WP_Error('corsivo_job_busy', __('A translation is already being processed.', 'corsivo-multilingual'), ['status' => 409]);
}

function release_translation_job_lock(int $target_id, array $lock): void
{
    global $wpdb;

    $name = '_corsivo_translation_lock_' . $target_id;
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, maybe_serialize($lock)));
    wp_cache_delete($name, 'options');
}

function owns_translation_job_lock(int $target_id, array $lock, bool $for_update = false): bool
{
    global $wpdb;

    return time() < $lock['expires'] && $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s" . ($for_update ? ' FOR UPDATE' : ''),
        '_corsivo_translation_lock_' . $target_id
    )) === maybe_serialize($lock);
}

function translation_job_authorized(int $source_id, int $target_id, int $user_id)
{
    $source = get_post($source_id);
    $target = get_post($target_id);
    if (!$source || !$target || $source_id === $target_id || $source->post_type !== $target->post_type || !in_array($source->post_type, get_settings()['post_types'], true)) {
        return new \WP_Error('corsivo_invalid_translation', __('The source and translation are not valid posts.', 'corsivo-multilingual'));
    }
    if (!user_can($user_id, 'edit_post', $source_id) || !user_can($user_id, 'edit_post', $target_id)) {
        return new \WP_Error('corsivo_job_forbidden', __('You cannot edit the source and translation.', 'corsivo-multilingual'), ['status' => 403]);
    }
    if (!in_array($target->post_status, ['draft', 'pending'], true) || in_array($source->post_status, ['trash', 'auto-draft'], true)) {
        return new \WP_Error('corsivo_translation_requires_draft', __('AI translations can only be written to a draft or pending translation.', 'corsivo-multilingual'), ['status' => 409]);
    }
    $source_relationship = get_relationship('post', $source_id);
    $target_relationship = get_relationship('post', $target_id);
    if (!$source_relationship || !$target_relationship || $source_relationship['translation_group'] !== $target_relationship['translation_group'] || $source_relationship['language'] === $target_relationship['language']) {
        return new \WP_Error('corsivo_unlinked_translation', __('The posts must be linked translations in different languages.', 'corsivo-multilingual'));
    }
    foreach (array_unique(array_merge(array_keys(translation_text_meta($source)), array_keys(translation_text_meta($target)))) as $key) {
        if (!user_can($user_id, 'edit_post_meta', $source_id, $key) || !user_can($user_id, 'edit_post_meta', $target_id, $key)) {
            return new \WP_Error('corsivo_meta_forbidden', __('You cannot translate one of the selected custom fields.', 'corsivo-multilingual'), ['status' => 403]);
        }
    }

    return ['source' => $source, 'target' => $target, 'source_language' => $source_relationship['language'], 'target_language' => $target_relationship['language'], 'translation_group' => $source_relationship['translation_group']];
}

function revalidate_translation_job_authority(array $job, bool $lock_relationships = false)
{
    global $wpdb;

    $sql = 'SELECT object_id, language, translation_group FROM ' . relationship_table() . " WHERE object_type = 'post' AND object_id IN (%d, %d) ORDER BY object_id";
    if ($lock_relationships) {
        $sql .= ' FOR UPDATE';
    }
    $relationships = $wpdb->get_results($wpdb->prepare($sql, $job['source_id'], $job['target_id']), OBJECT_K);
    foreach (['source', 'target'] as $side) {
        $post_id = $job[$side . '_id'];
        $relationship = $relationships[$post_id] ?? null;
        if (!$relationship || $relationship->language !== $job[$side . '_language'] || $relationship->translation_group !== ($job['translation_group'] ?? '') || !is_valid_language($relationship->language)) {
            return new \WP_Error('corsivo_translation_conflict', __('The translation language or group changed while translating.', 'corsivo-multilingual'));
        }
        wp_cache_delete(relationship_cache_key('object:post:' . $post_id), 'corsivo_multilingual');
        clean_post_cache($post_id);
    }
    clean_user_cache($job['user_id']);
    wp_cache_delete($wpdb->get_blog_prefix() . 'user_roles', 'options');
    wp_cache_delete('alloptions', 'options');
    wp_roles()->for_site(get_current_blog_id());
    wp_set_current_user(0);
    wp_set_current_user($job['user_id']);
    $authorized = translation_job_authorized($job['source_id'], $job['target_id'], $job['user_id']);

    return is_wp_error($authorized) ? $authorized : true;
}

function enqueue_translation_job(int $source_id, int $target_id)
{
    $posts = translation_job_authorized($source_id, $target_id, get_current_user_id());
    if (is_wp_error($posts)) {
        return $posts;
    }
    if (!translation_job_storage_supported()) {
        return new \WP_Error('corsivo_ai_requires_innodb', __('AI translation requires InnoDB for posts, postmeta, options, and translation relationships so concurrent edits can be protected.', 'corsivo-multilingual'));
    }
    $lock = translation_job_lock($target_id);
    if (is_wp_error($lock)) {
        return $lock;
    }
    try {
        $active_id = (string) get_option('_corsivo_translation_active_' . $target_id, '');
        $active = translation_job_record($active_id);
        if (!is_wp_error($active) && in_array($active['status'], ['queued', 'running'], true)) {
            return $active['id'];
        }
        $source_fingerprint = translation_job_fingerprint($posts['source']);
        $target_fingerprint = translation_job_fingerprint($posts['target']);
        if (!is_wp_error($active) && $active['status'] === 'completed' && $active['source_id'] === $source_id && $active['source_fingerprint'] === $source_fingerprint && ($active['result_fingerprint'] ?? '') === $target_fingerprint) {
            return $active['id'];
        }
        if (!ai_translation_available()) {
            return new \WP_Error('corsivo_ai_unavailable', __('Configure an AI provider in WordPress Connectors to enable translation.', 'corsivo-multilingual'));
        }
        $segments = extract_translation_segments($posts['source']);
        if (is_wp_error($segments)) {
            return $segments;
        }
        $job_id = wp_generate_uuid4();
        $job = [
            'id' => $job_id, 'source_id' => $source_id, 'target_id' => $target_id,
            'source_language' => $posts['source_language'], 'target_language' => $posts['target_language'],
            'translation_group' => $posts['translation_group'],
            'user_id' => get_current_user_id(), 'status' => 'queued',
            'source_fingerprint' => $source_fingerprint, 'target_fingerprint' => $target_fingerprint,
            'attempts' => 0, 'retries' => 0, 'created_at' => time(), 'updated_at' => time(),
            'translations' => [], 'total_segments' => count($segments), 'completed_segments' => 0, 'error' => null,
        ];
        if (!add_option(translation_job_option($job_id), $job, '', false)) {
            return new \WP_Error('corsivo_job_storage_failed', __('The translation job could not be saved.', 'corsivo-multilingual'));
        }
        update_option('_corsivo_translation_active_' . $target_id, $job_id, false);
        $scheduled = wp_schedule_single_event(time() + 1, 'corsivo_multilingual_translate', [$job_id], true);
        if (is_wp_error($scheduled)) {
            finish_translation_job($job, 'failed', $scheduled);
            return $scheduled;
        }

        return $job_id;
    } finally {
        release_translation_job_lock($target_id, $lock);
    }
}

function save_translation_job(array $job): bool
{
    $job['updated_at'] = time();
    return update_option(translation_job_option($job['id']), $job, false);
}

function finish_translation_job(array $job, string $status, ?\WP_Error $error = null): void
{
    $job['status'] = $status;
    $job['error'] = $error ? ['code' => $error->get_error_code(), 'message' => sanitize_text_field($error->get_error_message())] : null;
    unset($job['translations']);
    save_translation_job($job);
    notify_translation_job_finished($job['id'], $status);
}

function notify_translation_job_finished(string $job_id, string $status): void
{
    wp_clear_scheduled_hook('corsivo_multilingual_translate', [$job_id]);
    wp_schedule_single_event(time() + 30 * DAY_IN_SECONDS, 'corsivo_multilingual_expire_job', [$job_id]);
    do_action('corsivo_multilingual_translation_job_finished', $job_id, $status);
}

function translation_job_batch(array $segments, array $translated)
{
    $batch = [];
    $length = 0;
    foreach ($segments as $id => $segment) {
        if (isset($translated[$id])) {
            continue;
        }
        $size = strlen($segment['text']);
        if ($size > 24000) {
            return new \WP_Error('corsivo_segment_too_large', __('One text segment is too large for automatic translation. Split it into paragraphs first.', 'corsivo-multilingual'));
        }
        if ($batch && ($length + $size > 12000 || count($batch) >= 40)) {
            break;
        }
        $batch[$id] = $segment;
        $length += $size;
    }

    return $batch;
}

function retry_translation_job(array $job, \WP_Error $error): void
{
    $details = $error->get_error_data();
    $status = is_array($details) ? (int) ($details['status'] ?? 0) : 0;
    $transient = in_array($error->get_error_code(), ['prompt_network_error', 'prompt_upstream_server_error'], true) || $status === 429 || $status >= 500;
    if (!$transient || $job['retries'] >= 2) {
        finish_translation_job($job, 'failed', $error);
        return;
    }
    ++$job['retries'];
    $job['status'] = 'queued';
    $job['error'] = ['code' => $error->get_error_code(), 'message' => __('The provider is temporarily unavailable. The translation will be retried.', 'corsivo-multilingual')];
    save_translation_job($job);
    wp_clear_scheduled_hook('corsivo_multilingual_translate', [$job['id']]);
    wp_schedule_single_event(time() + 30 * (2 ** $job['retries']), 'corsivo_multilingual_translate', [$job['id']]);
}

function run_translation_job(string $job_id): void
{
    $job = translation_job_record($job_id);
    if (is_wp_error($job) || !in_array($job['status'], ['queued', 'running'], true)) {
        return;
    }
    $lock = translation_job_lock($job['target_id']);
    if (is_wp_error($lock)) {
        if (!wp_next_scheduled('corsivo_multilingual_translate', [$job_id])) {
            wp_schedule_single_event(time() + 181, 'corsivo_multilingual_translate', [$job_id]);
        }
        return;
    }
    $previous_user = get_current_user_id();
    $target_id = $job['target_id'];
    $committed = false;
    try {
        wp_cache_delete(translation_job_option($job_id), 'options');
        $job = translation_job_record($job_id);
        if (is_wp_error($job) || !in_array($job['status'], ['queued', 'running'], true)) {
            return;
        }
        wp_set_current_user($job['user_id']);
        clean_post_cache($job['source_id']);
        clean_post_cache($job['target_id']);
        $posts = translation_job_authorized($job['source_id'], $job['target_id'], $job['user_id']);
        if (is_wp_error($posts)) {
            finish_translation_job($job, 'failed', $posts);
            return;
        }
        if ($posts['source_language'] !== $job['source_language'] || $posts['target_language'] !== $job['target_language'] || translation_job_fingerprint($posts['source']) !== $job['source_fingerprint'] || translation_job_fingerprint($posts['target']) !== $job['target_fingerprint']) {
            finish_translation_job($job, 'conflict', new \WP_Error('corsivo_translation_conflict', __('The source or translation changed. Start a new translation to use the latest content.', 'corsivo-multilingual')));
            return;
        }
        if ($job['attempts'] >= 200 || time() - $job['created_at'] > DAY_IN_SECONDS) {
            finish_translation_job($job, 'failed', new \WP_Error('corsivo_job_expired', __('The translation exceeded its processing limit.', 'corsivo-multilingual')));
            return;
        }
        $segments = extract_translation_segments($posts['source']);
        if (is_wp_error($segments)) {
            finish_translation_job($job, 'failed', $segments);
            return;
        }
        $batch = translation_job_batch($segments, $job['translations']);
        if (is_wp_error($batch)) {
            finish_translation_job($job, 'failed', $batch);
            return;
        }
        $job['status'] = 'running';
        ++$job['attempts'];
        save_translation_job($job);
        wp_clear_scheduled_hook('corsivo_multilingual_translate', [$job_id]);
        wp_schedule_single_event(time() + 181, 'corsivo_multilingual_translate', [$job_id]);
        if ($batch) {
            $translated = request_translation_segments($batch, $job['source_language'], $job['target_language']);
            if (!owns_translation_job_lock($target_id, $lock)) {
                return;
            }
            if (is_wp_error($translated)) {
                retry_translation_job($job, $translated);
                return;
            }
            $job['translations'] += $translated;
            $job['completed_segments'] = count($job['translations']);
            $job['retries'] = 0;
            $job['error'] = null;
        }
        if (!owns_translation_job_lock($target_id, $lock)) {
            return;
        }
        $authorized = revalidate_translation_job_authority($job);
        if (is_wp_error($authorized)) {
            finish_translation_job($job, $authorized->get_error_code() === 'corsivo_translation_conflict' ? 'conflict' : 'failed', $authorized);
            return;
        }
        if ($job['completed_segments'] < count($segments)) {
            $job['status'] = 'queued';
            save_translation_job($job);
            wp_clear_scheduled_hook('corsivo_multilingual_translate', [$job_id]);
            wp_schedule_single_event(time() + 2, 'corsivo_multilingual_translate', [$job_id]);
            return;
        }
        $saved = commit_translation_job($job, $lock);
        if (is_wp_error($saved)) {
            if (owns_translation_job_lock($target_id, $lock)) {
                finish_translation_job($job, $saved->get_error_code() === 'corsivo_translation_conflict' ? 'conflict' : 'failed', $saved);
            }
            return;
        }
        $committed = true;
        notify_translation_job_finished($job_id, 'completed');
    } catch (\Throwable $exception) {
        if (!$committed && is_array($job) && owns_translation_job_lock($target_id, $lock)) {
            $stored = translation_job_record($job_id);
            if (!is_wp_error($stored) && $stored['status'] === 'completed') {
                return;
            }
            finish_translation_job($job, 'failed', new \WP_Error('corsivo_job_failed', __('The translation could not be completed. The original content has been preserved.', 'corsivo-multilingual')));
        }
    } finally {
        wp_set_current_user($previous_user);
        release_translation_job_lock($target_id, $lock);
    }
}

function commit_translation_job(array $job, array $lock)
{
    global $wpdb;

    if (!translation_job_storage_supported() || $wpdb->query('START TRANSACTION') === false) {
        return new \WP_Error('corsivo_job_storage_failed', __('The translation could not acquire a database transaction.', 'corsivo-multilingual'));
    }
    try {
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID IN (%d, %d) ORDER BY ID FOR UPDATE", $job['source_id'], $job['target_id']), OBJECT_K);
        if (count($rows) !== 2 || !owns_translation_job_lock($job['target_id'], $lock, true)) {
            return new \WP_Error('corsivo_translation_conflict', __('The source or translation changed while translating.', 'corsivo-multilingual'));
        }
        $wpdb->get_results($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id IN (%d, %d) ORDER BY post_id, meta_id FOR UPDATE", $job['source_id'], $job['target_id']));
        $authorized = revalidate_translation_job_authority($job, true);
        if (is_wp_error($authorized)) {
            return $authorized;
        }
        wp_cache_delete($job['source_id'], 'post_meta');
        wp_cache_delete($job['target_id'], 'post_meta');
        $source = new \WP_Post($rows[$job['source_id']]);
        $target = new \WP_Post($rows[$job['target_id']]);
        if (translation_job_fingerprint($source) !== $job['source_fingerprint'] || translation_job_fingerprint($target) !== $job['target_fingerprint']) {
            return new \WP_Error('corsivo_translation_conflict', __('The source or translation changed while translating.', 'corsivo-multilingual'));
        }
        $fields = apply_translation_segments($source, $job['translations']);
        $fields['post_content'] = translated_post_content($fields['post_content'], $job['target_language']);
        $fields['ID'] = $target->ID;
        $fields['post_status'] = 'draft';
        $updated = wp_update_post(wp_slash($fields), true);
        if (is_wp_error($updated)) {
            return $updated;
        }
        foreach ($fields['meta_input'] ?? [] as $key => $value) {
            $expected = sanitize_meta($key, $value, 'post', $target->post_type);
            if (get_post_meta($target->ID, $key, true) !== (is_scalar($expected) ? (string) $expected : $expected)) {
                return new \WP_Error('corsivo_job_storage_failed', __('A translated custom field could not be saved.', 'corsivo-multilingual'));
            }
        }
        update_post_meta($target->ID, '_corsivo_translation_source', $source->ID);
        if (function_exists(__NAMESPACE__ . '\\translation_source_fingerprint')) {
            update_post_meta($target->ID, '_corsivo_translation_fingerprint', translation_source_fingerprint($source->ID));
        }
        update_post_meta($target->ID, '_corsivo_translation_reviewed', '0');
        $authorized = revalidate_translation_job_authority($job, true);
        if (is_wp_error($authorized)) {
            return $authorized;
        }
        if (!owns_translation_job_lock($job['target_id'], $lock, true)) {
            return new \WP_Error('corsivo_translation_conflict', __('The translation lock expired before saving.', 'corsivo-multilingual'));
        }
        $job['result_fingerprint'] = translation_job_fingerprint(get_post($target->ID));
        $job['status'] = 'completed';
        $job['error'] = null;
        unset($job['translations']);
        if (!save_translation_job($job)) {
            return new \WP_Error('corsivo_job_storage_failed', __('The translated draft could not be saved.', 'corsivo-multilingual'));
        }
        if ($wpdb->query('COMMIT') === false) {
            return new \WP_Error('corsivo_job_storage_failed', __('The translated draft could not be saved.', 'corsivo-multilingual'));
        }
        clean_post_cache($source->ID);
        clean_post_cache($target->ID);

        return $updated;
    } finally {
        $wpdb->query('ROLLBACK');
        wp_cache_delete(translation_job_option($job['id']), 'options');
        clean_post_cache($job['source_id']);
        clean_post_cache($job['target_id']);
    }
}

function expire_translation_job(string $job_id): void
{
    $job = translation_job_record($job_id);
    if (is_wp_error($job) || in_array($job['status'], ['queued', 'running'], true)) {
        return;
    }
    delete_option(translation_job_option($job_id));
    delete_post_meta($job['target_id'], '_corsivo_translation_job', $job_id);
    if (get_option('_corsivo_translation_active_' . $job['target_id']) === $job_id) {
        delete_option('_corsivo_translation_active_' . $job['target_id']);
    }
}

function register_translation_job_routes(): void
{
    register_rest_route('corsivo-multilingual/v1', '/jobs', [
        'methods' => 'POST',
        'permission_callback' => static function (\WP_REST_Request $request) {
            return current_user_can('edit_post', (int) $request['source_id']) && current_user_can('edit_post', (int) $request['target_id']);
        },
        'args' => [
            'source_id' => ['type' => 'integer', 'minimum' => 1, 'required' => true],
            'target_id' => ['type' => 'integer', 'minimum' => 1, 'required' => true],
        ],
        'callback' => static function (\WP_REST_Request $request) {
            $job_id = enqueue_translation_job((int) $request['source_id'], (int) $request['target_id']);
            return is_wp_error($job_id) ? $job_id : new \WP_REST_Response(get_translation_job($job_id), 202);
        },
    ]);
    register_rest_route('corsivo-multilingual/v1', '/jobs/(?P<id>[a-f0-9-]{36})', [
        'methods' => 'GET',
        'permission_callback' => static function (\WP_REST_Request $request) {
            $job = get_translation_job($request['id']);
            return is_wp_error($job) ? $job : true;
        },
        'callback' => static fn(\WP_REST_Request $request) => get_translation_job($request['id']),
    ]);
}
