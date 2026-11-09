<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_count_hooks(): void
{
    add_action('pre_get_posts', __NAMESPACE__ . '\\reset_post_count_query', PHP_INT_MIN);
    add_filter('posts_clauses_request', __NAMESPACE__ . '\\capture_post_count_clauses', PHP_INT_MAX, 2);
    add_filter('posts_request', __NAMESPACE__ . '\\separate_post_count_request', PHP_INT_MAX, 2);
    add_filter('split_the_query', __NAMESPACE__ . '\\preserve_post_count_query_split', PHP_INT_MIN, 4);
    add_filter('posts_request_ids', __NAMESPACE__ . '\\separate_post_id_count_request', PHP_INT_MAX, 2);
    add_filter('found_posts_query', __NAMESPACE__ . '\\replace_post_count_request', PHP_INT_MAX, 2);
}

function post_count_queries(): \WeakMap
{
    static $queries;

    return $queries ??= new \WeakMap();
}

function reset_post_count_query(\WP_Query $query): void
{
    unset(post_count_queries()[$query]);
}

function has_external_post_count_provider(): bool
{
    global $wp_filter;

    foreach ($wp_filter['found_posts_query']->callbacks ?? [] as $callbacks) {
        foreach ($callbacks as $callback) {
            if ($callback['function'] !== __NAMESPACE__ . '\\replace_post_count_request') {
                return true;
            }
        }
    }

    return false;
}

function is_last_post_count_request_filter(string $hook_name, string $callback_name): bool
{
    global $wp_filter;

    $callbacks = $wp_filter[$hook_name]->callbacks[PHP_INT_MAX] ?? [];
    $last_callback = $callbacks ? $callbacks[array_key_last($callbacks)]['function'] : null;

    return $last_callback === __NAMESPACE__ . '\\' . $callback_name;
}

function can_separate_post_count(\WP_Query $query): bool
{
    if ($query->get('corsivo_separate_count') !== true || $query->is_singular() || $query->get('no_found_rows') || $query->get('suppress_filters')
        || has_external_post_count_provider()) {
        return false;
    }

    return true;
}

function can_count_post_clauses(array $clauses): bool
{
    global $wpdb;

    foreach (['where', 'groupby', 'join', 'orderby', 'distinct', 'fields', 'limits'] as $clause) {
        if (!isset($clauses[$clause]) || !is_string($clauses[$clause])) {
            return false;
        }

        if (preg_match('/\bHAVING\b/i', $clauses[$clause])) {
            return false;
        }
    }

    if (!$clauses['limits'] || !empty($clauses['having'])) {
        return false;
    }

    if (!in_array($clauses['fields'], ["{$wpdb->posts}.*", "{$wpdb->posts}.ID", "{$wpdb->posts}.ID, {$wpdb->posts}.post_parent"], true)
        || !in_array(trim($clauses['groupby']), ['', "{$wpdb->posts}.ID"], true)
        || !in_array(strtoupper(trim($clauses['distinct'])), ['', 'DISTINCT'], true)) {
        return false;
    }

    return true;
}

function post_count_source_request(array $clauses, ?string $fields = null): string
{
    global $wpdb;

    $fields ??= $clauses['fields'];
    $groupby = $clauses['groupby'] !== '' ? 'GROUP BY ' . $clauses['groupby'] : '';
    $orderby = $clauses['orderby'] !== '' ? 'ORDER BY ' . $clauses['orderby'] : '';

    return "SELECT SQL_CALC_FOUND_ROWS {$clauses['distinct']} {$fields}\n"
        . "\t\t\t\t\t FROM {$wpdb->posts} {$clauses['join']}\n"
        . "\t\t\t\t\t WHERE 1=1 {$clauses['where']}\n"
        . "\t\t\t\t\t {$groupby}\n"
        . "\t\t\t\t\t {$orderby}\n"
        . "\t\t\t\t\t {$clauses['limits']}";
}

function capture_post_count_clauses(array $clauses, \WP_Query $query): array
{
    global $wpdb;

    reset_post_count_query($query);
    if (!can_separate_post_count($query) || !can_count_post_clauses($clauses)) {
        return $clauses;
    }

    $count = trim($clauses['groupby']) !== '' || trim($clauses['distinct']) !== ''
        ? "COUNT(DISTINCT {$wpdb->posts}.ID)"
        : 'COUNT(*)';
    $request = post_count_source_request($clauses);
    $ids_request = post_count_source_request($clauses, "{$wpdb->posts}.ID");

    post_count_queries()[$query] = [
        'original' => $request,
        'original_ids' => $ids_request,
        'request' => 'SELECT ' . substr($request, strlen('SELECT SQL_CALC_FOUND_ROWS ')),
        'ids_request' => 'SELECT ' . substr($ids_request, strlen('SELECT SQL_CALC_FOUND_ROWS ')),
        'count' => "SELECT {$count} FROM {$wpdb->posts} {$clauses['join']} WHERE 1=1 {$clauses['where']}",
        'active' => false,
    ];

    return $clauses;
}

function separate_post_count_request(string $request, \WP_Query $query): string
{
    $queries = post_count_queries();
    $count_query = $queries[$query] ?? null;
    if (!$count_query) {
        return $request;
    }

    if ($request !== $query->request || $request !== $count_query['original']
        || has_external_post_count_provider()
        || !is_last_post_count_request_filter('posts_request', 'separate_post_count_request')) {
        unset($queries[$query]);

        return $request;
    }

    $count_query['active'] = true;
    $queries[$query] = $count_query;

    return $count_query['request'];
}

function preserve_post_count_query_split(bool $split, \WP_Query $query, string $original_request, array $clauses): bool
{
    global $wpdb;

    $count_query = post_count_queries()[$query] ?? null;
    if (!$count_query || !$count_query['active'] || $original_request !== $count_query['original']
        || $query->request !== $count_query['request']
        || $clauses['fields'] !== "{$wpdb->posts}.*") {
        return $split;
    }

    return wp_using_ext_object_cache() || (!empty($clauses['limits']) && $query->get('posts_per_page') < 500);
}

function separate_post_id_count_request(string $request, \WP_Query $query): string
{
    $queries = post_count_queries();
    $count_query = $queries[$query] ?? null;
    if (!$count_query || !$count_query['active']) {
        return $request;
    }

    if ($request !== $query->request || $request !== $count_query['original_ids']
        || has_external_post_count_provider()
        || !is_last_post_count_request_filter('posts_request_ids', 'separate_post_id_count_request')) {
        unset($queries[$query]);

        return $request;
    }

    return $count_query['ids_request'];
}

function replace_post_count_request(string $request, \WP_Query $query): string
{
    $count_query = post_count_queries()[$query] ?? null;
    if ($request !== 'SELECT FOUND_ROWS()' || !$count_query || !$count_query['active']) {
        return $request;
    }

    return $count_query['count'];
}
