<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

const LANGUAGE_INDEX_TAXONOMY = 'corsivo_language';
const LANGUAGE_INDEX_OPTION = 'corsivo_multilingual_language_index';
const LANGUAGE_INDEX_LOCK = 'corsivo_multilingual_language_index_lock';
const LANGUAGE_INDEX_EVENT = 'corsivo_multilingual_rebuild_language_index';

function language_index_enabled(): bool
{
    return (bool) apply_filters('corsivo_multilingual_language_index_enabled', false);
}

function disable_language_index_projection(): array
{
    $state = language_index_state();
    if ($state && ($state['phase'] ?? '') !== 'disabled') {
        $state['phase'] = 'disabled';
        $state['generation'] = wp_generate_uuid4();
        $state['cursor'] = 0;
        $state['terms'] = [];
        save_language_index_state($state);
    }

    return $state ?: ['phase' => 'disabled'];
}

function register_language_index_hooks(): void
{
    add_action('init', __NAMESPACE__ . '\initialize_language_index', 5);
    add_action(LANGUAGE_INDEX_EVENT, __NAMESPACE__ . '\run_language_index_batch');
    add_action('corsivo_multilingual_settings_updated', __NAMESPACE__ . '\update_language_index_settings', 10, 2);
    add_filter('wp_insert_post_data', __NAMESPACE__ . '\begin_post_language_index_write', PHP_INT_MAX, 2);
    add_action('wp_insert_post', __NAMESPACE__ . '\finish_post_language_index_write', PHP_INT_MAX, 3);
    add_action('before_delete_post', __NAMESPACE__ . '\begin_deleted_post_language_index_write');
    add_action('after_delete_post', __NAMESPACE__ . '\finish_deleted_post_language_index_write', 20);
    add_action('add_term_relationship', __NAMESPACE__ . '\watch_language_index_relationships', 1, 3);
    add_action('delete_term_relationships', __NAMESPACE__ . '\watch_language_index_relationships', 1, 3);
    add_action('pre_delete_term', __NAMESPACE__ . '\watch_language_index_term', 1, 2);
    add_action('edit_terms', __NAMESPACE__ . '\watch_language_index_term', 1, 2);
    add_action('shutdown', __NAMESPACE__ . '\release_interrupted_language_index_write');
}

function language_index_signature(?array $settings = null): string
{
    $settings ??= get_settings();
    $languages = array_keys($settings['languages']);
    $post_types = $settings['post_types'];
    sort($languages);
    sort($post_types);

    return md5(wp_json_encode([1, $languages, $settings['default_language'], $post_types]));
}

function register_language_index_taxonomy(): void
{
    if (!language_index_enabled()) {
        return;
    }

    register_taxonomy(LANGUAGE_INDEX_TAXONOMY, get_settings()['post_types'], [
        'public' => false,
        'publicly_queryable' => false,
        'show_ui' => false,
        'show_in_menu' => false,
        'show_in_rest' => false,
        'show_in_nav_menus' => false,
        'rewrite' => false,
        'query_var' => false,
        'hierarchical' => false,
        'capabilities' => array_fill_keys(['manage_terms', 'edit_terms', 'delete_terms', 'assign_terms'], 'do_not_allow'),
        'update_count_callback' => '_update_generic_term_count',
    ]);
}

function language_index_state(bool $fresh = false): array
{
    global $wpdb;

    if (!$fresh) {
        return (array) get_option(LANGUAGE_INDEX_OPTION, []);
    }

    $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", LANGUAGE_INDEX_OPTION));

    return $stored === null ? [] : (array) maybe_unserialize($stored);
}

function save_language_index_state(array $state, ?array $expected = null): bool
{
    global $wpdb;

    if ($expected === null) {
        return update_option(LANGUAGE_INDEX_OPTION, $state, false);
    }

    $written = $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
        maybe_serialize($state), LANGUAGE_INDEX_OPTION, maybe_serialize($expected)
    ));
    if ($written === 1) {
        wp_cache_delete(LANGUAGE_INDEX_OPTION, 'options');
    }

    return $written === 1;
}

function schedule_language_index_rebuild(): void
{
    if (!language_index_enabled()) {
        return;
    }

    if (!wp_next_scheduled(LANGUAGE_INDEX_EVENT)) {
        wp_schedule_single_event(time() + 30, LANGUAGE_INDEX_EVENT);
    }
}

function invalidate_language_index(string $reason = ''): array
{
    if (!language_index_enabled()) {
        return disable_language_index_projection();
    }

    $state = [
        'signature' => language_index_signature(),
        'generation' => wp_generate_uuid4(),
        'phase' => 'building',
        'cursor' => 0,
        'terms' => [],
        'error' => $reason,
    ];
    save_language_index_state($state);
    schedule_language_index_rebuild();

    return $state;
}

function initialize_language_index(): void
{
    if (!language_index_enabled()) {
        return;
    }

    register_language_index_taxonomy();
    $state = language_index_state();
    if (($state['signature'] ?? '') !== language_index_signature() || ($state['phase'] ?? '') === 'disabled') {
        invalidate_language_index();
    } elseif (($state['phase'] ?? '') !== 'ready') {
        schedule_language_index_rebuild();
    }
}

function update_language_index_settings(array $settings, array $previous): void
{
    if (!language_index_enabled()) {
        disable_language_index_projection();

        return;
    }

    if (language_index_signature($settings) !== language_index_signature($previous)) {
        register_language_index_taxonomy();
        invalidate_language_index();
    }
}

function language_index_ready(): bool
{
    if (!language_index_enabled()) {
        return false;
    }

    $state = language_index_state();

    return empty($GLOBALS['corsivo_language_index_write'])
        && ($state['phase'] ?? '') === 'ready'
        && ($state['signature'] ?? '') === language_index_signature()
        && !array_diff(array_keys(get_languages()), array_keys($state['terms'] ?? []));
}

function acquire_language_index_lock(): ?array
{
    global $wpdb;

    $lock = ['owner' => wp_generate_uuid4(), 'expires' => time() + 120];
    if (add_option(LANGUAGE_INDEX_LOCK, $lock, '', false)) {
        return $lock;
    }

    $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", LANGUAGE_INDEX_LOCK));
    $previous = maybe_unserialize($stored);
    if (is_array($previous) && ($previous['expires'] ?? PHP_INT_MAX) < time()) {
        $removed = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", LANGUAGE_INDEX_LOCK, $stored
        ));
        if ($removed) {
            wp_cache_delete(LANGUAGE_INDEX_LOCK, 'options');
            if (add_option(LANGUAGE_INDEX_LOCK, $lock, '', false)) {
                return $lock;
            }
        }
    }

    return null;
}

function release_language_index_lock(?array $lock): void
{
    global $wpdb;

    if (!$lock) {
        return;
    }

    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", LANGUAGE_INDEX_LOCK, maybe_serialize($lock)
    ));
    wp_cache_delete(LANGUAGE_INDEX_LOCK, 'options');
}

function begin_language_index_write(): void
{
    if (!language_index_enabled()) {
        disable_language_index_projection();

        return;
    }

    if (!empty($GLOBALS['corsivo_language_index_write'])) {
        ++$GLOBALS['corsivo_language_index_write']['depth'];

        return;
    }

    $lock = acquire_language_index_lock();
    $previous = language_index_state(true);
    $state = $previous;
    if (!$lock || ($state['signature'] ?? '') !== language_index_signature()) {
        $state = invalidate_language_index($lock ? '' : 'concurrent_write');
    } elseif (($state['phase'] ?? '') === 'ready') {
        $state['phase'] = 'writing';
        $state['generation'] = wp_generate_uuid4();
        if (!save_language_index_state($state, $previous)) {
            $state = invalidate_language_index('state_changed');
        }
    }

    $GLOBALS['corsivo_language_index_write'] = [
        'depth' => 1,
        'lock' => $lock,
        'state' => $state,
        'restore_ready' => $lock && ($previous['phase'] ?? '') === 'ready' && $state['phase'] === 'writing',
        'failed' => false,
    ];
    schedule_language_index_rebuild();
}

function finish_language_index_write(int $post_id): void
{
    if (empty($GLOBALS['corsivo_language_index_write'])) {
        return;
    }

    if (!language_index_enabled()) {
        release_interrupted_language_index_write();

        return;
    }

    $write = &$GLOBALS['corsivo_language_index_write'];
    $result = sync_post_language_index($post_id, $write['state']['terms'] ?? []);
    if (is_wp_error($result)) {
        $write['failed'] = true;
        invalidate_language_index($result->get_error_code());
    }

    if (--$write['depth'] > 0) {
        return;
    }

    try {
        if ($write['restore_ready'] && !$write['failed']) {
            $restored = $write['state'];
            $restored['phase'] = 'ready';
            save_language_index_state($restored, $write['state']);
        }
    } finally {
        release_language_index_lock($write['lock']);
        unset($GLOBALS['corsivo_language_index_write']);
    }
}

function release_interrupted_language_index_write(): void
{
    $write = $GLOBALS['corsivo_language_index_write'] ?? null;
    if ($write) {
        invalidate_language_index('interrupted_write');
        release_language_index_lock($write['lock']);
        unset($GLOBALS['corsivo_language_index_write'], $GLOBALS['corsivo_language_index_post_writes']);
    }
}

function begin_post_language_index_write(array $post, array $arguments): array
{
    if (!language_index_enabled()) {
        disable_language_index_projection();

        return $post;
    }

    $configured = get_settings()['post_types'];
    $old_type = empty($arguments['ID']) ? null : get_post_type((int) $arguments['ID']);
    if (in_array($post['post_type'], $configured, true) || in_array($old_type, $configured, true)) {
        begin_language_index_write();
        $GLOBALS['corsivo_language_index_post_writes'][] = (int) ($arguments['ID'] ?? 0);
    }

    return $post;
}

function finish_post_language_index_write(int $post_id, \WP_Post $post, bool $update): void
{
    $pending = $GLOBALS['corsivo_language_index_post_writes'] ?? [];
    if (!$pending) {
        return;
    }

    $expected = end($pending);
    if ($expected === $post_id || (!$expected && !$update)) {
        array_pop($GLOBALS['corsivo_language_index_post_writes']);
        finish_language_index_write($post_id);
    }
}

function begin_deleted_post_language_index_write(int $post_id): void
{
    if (!language_index_enabled()) {
        disable_language_index_projection();

        return;
    }

    if (in_array(get_post_type($post_id), get_settings()['post_types'], true)) {
        begin_language_index_write();
        $GLOBALS['corsivo_language_index_deleted_posts'][$post_id] = true;
    }
}

function finish_deleted_post_language_index_write(int $post_id): void
{
    if (!empty($GLOBALS['corsivo_language_index_deleted_posts'][$post_id])) {
        unset($GLOBALS['corsivo_language_index_deleted_posts'][$post_id]);
        finish_language_index_write($post_id);
    }
}

function with_language_index_sync(callable $callback)
{
    $previous = $GLOBALS['corsivo_language_index_sync'] ?? false;
    $GLOBALS['corsivo_language_index_sync'] = true;
    try {
        return $callback();
    } finally {
        $GLOBALS['corsivo_language_index_sync'] = $previous;
    }
}

function language_index_terms()
{
    $terms = [];
    foreach (get_languages() as $language => $configuration) {
        $term = get_term_by('slug', $language, LANGUAGE_INDEX_TAXONOMY);
        if (!$term) {
            $created = with_language_index_sync(static fn() => wp_insert_term($language, LANGUAGE_INDEX_TAXONOMY, ['slug' => $language]));
            if (is_wp_error($created)) {
                return $created;
            }
            $term = get_term((int) $created['term_id'], LANGUAGE_INDEX_TAXONOMY);
        }
        if (!$term instanceof \WP_Term) {
            return new \WP_Error('corsivo_index_term_missing', __('A language index term is unavailable.', 'corsivo-multilingual'));
        }
        $terms[$language] = ['term_id' => $term->term_id, 'term_taxonomy_id' => $term->term_taxonomy_id];
    }

    return $terms;
}

function sync_post_language_index(int $post_id, array $terms = [])
{
    global $wpdb;

    if (!language_index_enabled()) {
        return true;
    }

    $post_type = get_post_type($post_id);
    if (!$post_type) {
        return true;
    }

    if (!in_array($post_type, get_settings()['post_types'], true)) {
        $result = with_language_index_sync(static fn() => wp_set_object_terms($post_id, [], LANGUAGE_INDEX_TAXONOMY));

        return is_wp_error($result) ? $result : true;
    }

    $language = $wpdb->get_var($wpdb->prepare(
        'SELECT language FROM ' . relationship_table() . ' WHERE object_type = %s AND object_id = %d', 'post', $post_id
    ));
    if ($wpdb->last_error) {
        return new \WP_Error('corsivo_index_source_failed', __('The authoritative language could not be read.', 'corsivo-multilingual'));
    }
    $language ??= default_language();
    if (!isset($terms[$language])) {
        $terms = language_index_terms();
        if (is_wp_error($terms)) {
            return $terms;
        }
    }
    if (!isset($terms[$language])) {
        return new \WP_Error('corsivo_index_language_missing', __('A stored language is no longer configured.', 'corsivo-multilingual'));
    }

    $result = with_language_index_sync(static fn() => wp_set_object_terms($post_id, [(int) $terms[$language]['term_id']], LANGUAGE_INDEX_TAXONOMY));
    if (is_wp_error($result)) {
        return $result;
    }

    $actual = wp_get_object_terms($post_id, LANGUAGE_INDEX_TAXONOMY, ['fields' => 'tt_ids']);
    if (is_wp_error($actual) || array_map('intval', $actual) !== [(int) $terms[$language]['term_taxonomy_id']]) {
        return new \WP_Error('corsivo_index_sync_failed', __('The language index could not be synchronized.', 'corsivo-multilingual'));
    }

    return true;
}

function watch_language_index_relationships(int $post_id, $term_taxonomy_ids, string $taxonomy): void
{
    if (!language_index_enabled()) {
        return;
    }

    if ($taxonomy === LANGUAGE_INDEX_TAXONOMY && empty($GLOBALS['corsivo_language_index_sync'])
        && empty($GLOBALS['corsivo_language_index_deleted_posts'][$post_id])) {
        invalidate_language_index('external_relationship_change');
    }
}

function watch_language_index_term(int $term_id, string $taxonomy): void
{
    if (!language_index_enabled()) {
        return;
    }

    if ($taxonomy === LANGUAGE_INDEX_TAXONOMY && empty($GLOBALS['corsivo_language_index_sync'])) {
        invalidate_language_index('external_term_change');
    }
}

function language_index_post_batch(int $cursor, int $limit): array
{
    global $wpdb;

    $post_types = get_settings()['post_types'];
    if (!$post_types) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($post_types), '%s'));

    return array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$placeholders}) ORDER BY ID ASC LIMIT %d",
        array_merge([$cursor], $post_types, [$limit])
    )));
}

function inspect_language_index_batch(array $post_ids, array $terms): array
{
    global $wpdb;

    if (!$post_ids) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($post_ids), '%d'));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.ID, COALESCE(m.language, %s) AS language, tt.term_taxonomy_id
        FROM {$wpdb->posts} p
        LEFT JOIN " . relationship_table() . " m ON m.object_type = 'post' AND m.object_id = p.ID
        LEFT JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
        LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
        WHERE p.ID IN ({$placeholders})",
        array_merge([default_language(), LANGUAGE_INDEX_TAXONOMY], $post_ids)
    ), ARRAY_A);
    if ($wpdb->last_error) {
        return $post_ids;
    }

    $actual = [];
    $expected = [];
    foreach ($rows as $row) {
        $post_id = (int) $row['ID'];
        $actual[$post_id] ??= [];
        $expected[$post_id] = (int) ($terms[$row['language']]['term_taxonomy_id'] ?? 0);
        if ($row['term_taxonomy_id'] !== null) {
            $actual[$post_id][] = (int) $row['term_taxonomy_id'];
        }
    }

    return array_values(array_filter($post_ids, static fn($post_id) => !isset($actual[$post_id]) || $actual[$post_id] !== [$expected[$post_id]]));
}

function audit_language_index(int $cursor = 0, int $limit = 200): array
{
    if (!language_index_enabled()) {
        return ['cursor' => $cursor, 'complete' => true, 'checked' => 0, 'mismatches' => [], 'disabled' => true];
    }

    $limit = max(1, min(500, $limit));
    $post_ids = language_index_post_batch(max(0, $cursor), $limit);
    $state = language_index_state();
    $mismatches = inspect_language_index_batch($post_ids, $state['terms'] ?? []);
    if ($mismatches) {
        invalidate_language_index('index_drift');
    }

    return ['cursor' => $post_ids ? end($post_ids) : $cursor, 'complete' => count($post_ids) < $limit, 'checked' => count($post_ids), 'mismatches' => $mismatches];
}

function rebuild_language_index(int $limit = 200)
{
    if (!language_index_enabled()) {
        return new \WP_Error('corsivo_index_disabled', __('Enable the experimental language index before rebuilding it.', 'corsivo-multilingual'));
    }

    $limit = max(1, min(500, $limit));
    register_language_index_taxonomy();
    $lock = acquire_language_index_lock();
    if (!$lock) {
        return new \WP_Error('corsivo_index_busy', __('The language index is being updated by another request.', 'corsivo-multilingual'));
    }

    try {
        $state = language_index_state(true);
        if (($state['signature'] ?? '') !== language_index_signature() || !in_array($state['phase'] ?? '', ['building', 'verifying', 'ready'], true)) {
            $state = invalidate_language_index();
        }
        if ($state['phase'] === 'ready') {
            return $state;
        }

        $next = $state;
        if (!$next['terms']) {
            $next['terms'] = language_index_terms();
            if (is_wp_error($next['terms'])) {
                return $next['terms'];
            }
        }

        $post_ids = language_index_post_batch((int) $state['cursor'], $limit);
        if ($GLOBALS['wpdb']->last_error) {
            return new \WP_Error('corsivo_index_scan_failed', __('The index batch could not be read.', 'corsivo-multilingual'));
        }

        if ($state['phase'] === 'building') {
            foreach ($post_ids as $post_id) {
                $result = sync_post_language_index($post_id, $next['terms']);
                if (is_wp_error($result)) {
                    invalidate_language_index($result->get_error_code());

                    return $result;
                }
            }
        } elseif (inspect_language_index_batch($post_ids, $next['terms'])) {
            invalidate_language_index('index_drift');

            return new \WP_Error('corsivo_index_drift', __('The index changed during verification. The rebuild will restart.', 'corsivo-multilingual'));
        }

        $next['cursor'] = $post_ids ? end($post_ids) : $state['cursor'];
        $next['error'] = '';
        if (count($post_ids) < $limit) {
            $next['phase'] = $state['phase'] === 'building' ? 'verifying' : 'ready';
            $next['cursor'] = 0;
        }
        if (!save_language_index_state($next, $state)) {
            return new \WP_Error('corsivo_index_changed', __('The index state changed during the batch. Retry the rebuild.', 'corsivo-multilingual'));
        }

        return $next;
    } finally {
        release_language_index_lock($lock);
    }
}

function run_language_index_batch(): void
{
    if (!language_index_enabled()) {
        return;
    }

    $result = rebuild_language_index();
    if (is_wp_error($result) || $result['phase'] !== 'ready') {
        schedule_language_index_rebuild();
    }
}

function should_query_language_index(\WP_Query $query, array $clauses): bool
{
    if (!language_index_enabled()) {
        return false;
    }

    $requested = $query->get('corsivo_language_index');
    if ($requested === false || $query->is_singular() || $query->get('no_found_rows')
        || (int) $query->get('posts_per_page') < 1 || !language_index_ready()
        || array_diff(query_post_types($query), get_settings()['post_types'])) {
        return false;
    }

    if ($requested === true) {
        return true;
    }

    if ($query->get('corsivo_separate_count') === true) {
        return false;
    }

    return true;
}

function filter_language_index_clauses(array $clauses, string $language): array
{
    global $wpdb;

    $state = language_index_state();
    $term_taxonomy_id = (int) ($state['terms'][$language]['term_taxonomy_id'] ?? 0);
    $taxonomy = new \WP_Tax_Query([
        ['taxonomy' => LANGUAGE_INDEX_TAXONOMY, 'field' => 'term_taxonomy_id', 'terms' => [$term_taxonomy_id], 'include_children' => false],
    ]);
    $sql = $taxonomy->get_sql($wpdb->posts, 'ID');
    $join = str_replace($wpdb->term_relationships . '.', 'corsivo_language_index.', $sql['join']);
    $clauses['join'] .= str_replace('JOIN ' . $wpdb->term_relationships . ' ', 'JOIN ' . $wpdb->term_relationships . ' AS corsivo_language_index ', $join);
    $clauses['where'] .= str_replace($wpdb->term_relationships . '.', 'corsivo_language_index.', $sql['where']);
    $clauses['groupby'] = $clauses['groupby'] ?: "{$wpdb->posts}.ID";

    return $clauses;
}
