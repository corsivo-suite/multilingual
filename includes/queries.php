<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_query_hooks(): void
{
    add_action('pre_get_posts', __NAMESPACE__ . '\\prepare_post_language_query', 20);
    add_action('parse_tax_query', __NAMESPACE__ . '\\prepare_post_taxonomy_language', 20);
    add_filter('posts_clauses', __NAMESPACE__ . '\\filter_post_language_clauses', 20, 2);
    add_filter('posts_results', __NAMESPACE__ . '\\prepare_language_sticky_results', 20, 2);
    add_filter('comment_feed_join', __NAMESPACE__ . '\\join_comment_feed_language', 20, 2);
    add_filter('comment_feed_where', __NAMESPACE__ . '\\filter_comment_feed_language', 20, 2);
    add_filter('the_posts', __NAMESPACE__ . '\\prime_post_query_relationships', 10, 2);
    add_action('pre_get_terms', __NAMESPACE__ . '\\prepare_term_language_query', 20);
    add_filter('terms_clauses', __NAMESPACE__ . '\\filter_term_language_clauses', 20, 3);
    add_filter('get_terms', __NAMESPACE__ . '\\prime_term_query_relationships', 10, 4);
    add_action('rest_api_init', __NAMESPACE__ . '\\register_rest_language_queries', 5);
}

function query_language(array $arguments): ?string
{
    if (isset($arguments['corsivo_language']) && $arguments['corsivo_language'] !== '') {
        $language = $arguments['corsivo_language'];
        if ($language === 'all') {
            return null;
        }

        return is_string($language) && is_valid_language($language) ? $language : '__invalid__';
    }

    if (has_language_context()) {
        return current_language();
    }

    if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST) || (defined('WP_CLI') && WP_CLI) || wp_doing_cron()) {
        return null;
    }

    return current_language();
}

function prepare_post_language_query(\WP_Query $query): void
{
    $explicit = $query->get('corsivo_language');
    if ($explicit !== '' && $explicit !== null && $explicit !== 'all') {
        $query->set('suppress_filters', false);
    }

    $query->set('_corsivo_language', query_language($query->query_vars));
    prepare_language_sticky_posts($query);
}

function prepare_language_sticky_posts(\WP_Query $query): void
{
    $query->set('_corsivo_sticky_posts', []);
    $language = $query->get('_corsivo_language');
    if ($language === '__invalid__') {
        $query->set('ignore_sticky_posts', true);

        return;
    }

    $post_types = $query->get('post_type') ?: 'post';
    if ((!$language && $query->get('corsivo_language') !== 'all') || !$query->is_home()
        || $query->get('ignore_sticky_posts') || (int) $query->get('paged') > 1 || $query->get('suppress_filters')
        || ($post_types !== 'any' && !array_intersect((array) $post_types, get_settings()['post_types']))) {
        return;
    }

    $sticky_ids = wp_parse_id_list(get_option('sticky_posts', []));
    if (!$sticky_ids) {
        return;
    }

    if ($language) {
        prime_relationships('post', $sticky_ids);
    }
    $excluded = wp_parse_id_list($query->get('post__not_in'));
    $allowed = [];
    foreach ($sticky_ids as $post_id) {
        if ($language && object_language('post', $post_id) !== $language) {
            $excluded[] = $post_id;
        } elseif (!in_array($post_id, $excluded, true)) {
            $allowed[] = $post_id;
        }
    }

    $query->set('post__not_in', array_values(array_unique($excluded)));
    $query->set('_corsivo_sticky_posts', $allowed);
    $query->set('_corsivo_sticky_language', $language ?: 'all');
}

function prepare_language_sticky_results(array $posts, \WP_Query $query): array
{
    $sticky_ids = $query->get('_corsivo_sticky_posts');
    if (!$sticky_ids) {
        return $posts;
    }

    $missing = array_values(array_diff($sticky_ids, wp_list_pluck($posts, 'ID')));
    if (!$missing) {
        return $posts;
    }

    $arguments = [
        'post__in' => $missing,
        'post_type' => $query->get('post_type') ?: 'post',
        'post_status' => 'publish',
        'posts_per_page' => count($missing),
        'corsivo_language' => $query->get('_corsivo_sticky_language'),
    ];
    foreach (['cache_results', 'update_post_meta_cache', 'update_post_term_cache', 'lazy_load_term_meta'] as $argument) {
        $arguments[$argument] = $query->get($argument);
    }

    return array_merge($posts, get_posts($arguments));
}

function language_sql_condition(string $alias, string $language): string
{
    global $wpdb;

    $condition = $wpdb->prepare("{$alias}.language = %s", $language);

    return $language === default_language() ? "({$condition} OR {$alias}.object_id IS NULL)" : $condition;
}

function prepare_post_taxonomy_language(\WP_Query $query): void
{
    if (!array_key_exists('_corsivo_language', $query->query_vars) || !$query->tax_query || !$query->tax_query->queries) {
        return;
    }

    $language = $query->get('_corsivo_language');
    $explicit = $query->get('corsivo_language');
    if ($language === '__invalid__' || (!$language && $explicit !== 'all') || ($query->get('suppress_filters') && !$explicit)) {
        return;
    }

    $inherit_language = static function (\WP_Term_Query $terms) use ($language) {
        if (is_global_term_query($terms->query_vars)) {
            return;
        }

        $terms->query_vars['corsivo_language'] = $language ?: 'all';
        $terms->query_vars['_corsivo_language'] = $language;
    };

    add_action('pre_get_terms', $inherit_language, 30);
    try {
        $query->tax_query->queries = normalize_taxonomy_language_clauses($query->tax_query->queries, $query->tax_query);
        if ($query->is_category() || $query->is_tag() || $query->is_tax()) {
            $query->queried_object = null;
            $query->queried_object_id = 0;
            $query->get_queried_object();
        }
    } finally {
        remove_action('pre_get_terms', $inherit_language, 30);
    }
}

function normalize_taxonomy_language_clauses(array $clauses, \WP_Tax_Query $tax_query): array
{
    foreach ($clauses as $index => $clause) {
        if (!is_array($clause)) {
            continue;
        }

        if (!isset($clause['taxonomy'])) {
            $clauses[$index] = normalize_taxonomy_language_clauses($clause, $tax_query);

            continue;
        }

        $taxonomy = $clause['taxonomy'];
        if (!in_array($taxonomy, get_settings()['taxonomies'], true) || in_array($clause['operator'] ?? 'IN', ['EXISTS', 'NOT EXISTS'], true)) {
            continue;
        }

        $tax_query->transform_query($clause, 'term_id');
        if (is_wp_error($clause)) {
            $clauses[$index] = ['taxonomy' => $taxonomy, 'field' => 'term_taxonomy_id', 'terms' => [0], 'operator' => 'IN', 'include_children' => false];

            continue;
        }

        if (!empty($clause['include_children']) && is_taxonomy_hierarchical($taxonomy)) {
            $terms = $clause['terms'];
            foreach ($terms as $term_id) {
                $children = get_term_children((int) $term_id, $taxonomy);
                if (is_array($children)) {
                    $clause['terms'] = array_merge($clause['terms'], $children);
                }
            }
        }

        $clause['include_children'] = false;
        $tax_query->transform_query($clause, 'term_taxonomy_id');
        $clauses[$index] = is_wp_error($clause)
            ? ['taxonomy' => $taxonomy, 'field' => 'term_taxonomy_id', 'terms' => [0], 'operator' => 'IN', 'include_children' => false]
            : $clause;
    }

    return $clauses;
}

function filter_post_language_clauses(array $clauses, \WP_Query $query): array
{
    global $wpdb;

    $language = $query->get('_corsivo_language');
    if (!$language || $query->get('suppress_filters')) {
        return $clauses;
    }

    if ($language === '__invalid__') {
        $clauses['where'] .= ' AND 1 = 0';

        return $clauses;
    }

    $post_types = get_settings()['post_types'];
    $requested = query_post_types($query);
    if (!$post_types || !array_intersect($requested, $post_types)) {
        return $clauses;
    }

    if (function_exists(__NAMESPACE__ . '\\should_query_language_index') && should_query_language_index($query, $clauses)) {
        return filter_language_index_clauses($clauses, $language);
    }

    $table = relationship_table();
    $mixed = (bool) array_diff($requested, $post_types);
    $condition = language_sql_condition('corsivo_post_language', $language);
    if ($mixed) {
        $placeholders = implode(', ', array_fill(0, count($post_types), '%s'));
        $untranslated = $wpdb->prepare("{$wpdb->posts}.post_type NOT IN ({$placeholders})", $post_types);
        $condition = "({$untranslated} OR {$condition})";
    }

    $join = !$mixed && $language !== default_language() ? 'INNER' : 'LEFT';
    $clauses['join'] .= " {$join} JOIN {$table} AS corsivo_post_language ON corsivo_post_language.object_type = 'post' AND corsivo_post_language.object_id = {$wpdb->posts}.ID";
    $clauses['where'] .= " AND {$condition}";

    return $clauses;
}

function query_post_types(\WP_Query $query): array
{
    $requested = $query->get('post_type');
    if ($requested === 'any' || (!$requested && $query->is_tax())) {
        return array_values(get_post_types(['exclude_from_search' => false]));
    }

    if ($requested) {
        return (array) $requested;
    }

    return [$query->is_attachment() ? 'attachment' : ($query->is_page() ? 'page' : 'post')];
}

function join_comment_feed_language(string $join, \WP_Query $query): string
{
    global $wpdb;

    if (!$query->get('_corsivo_language') || $query->get('suppress_filters') || $query->is_singular() || !get_settings()['post_types']) {
        return $join;
    }

    $table = relationship_table();

    return $join . " LEFT JOIN {$table} AS corsivo_comment_language ON corsivo_comment_language.object_type = 'post' AND corsivo_comment_language.object_id = {$wpdb->comments}.comment_post_ID";
}

function filter_comment_feed_language(string $where, \WP_Query $query): string
{
    global $wpdb;

    $language = $query->get('_corsivo_language');
    $post_types = get_settings()['post_types'];
    if (!$language || $query->get('suppress_filters') || $query->is_singular() || !$post_types) {
        return $where;
    }

    if ($language === '__invalid__') {
        return $where . ' AND 1 = 0';
    }

    $placeholders = implode(', ', array_fill(0, count($post_types), '%s'));
    $untranslated = $wpdb->prepare("{$wpdb->posts}.post_type NOT IN ({$placeholders})", $post_types);
    $condition = language_sql_condition('corsivo_comment_language', $language);

    return $where . " AND ({$untranslated} OR {$condition})";
}

function prime_post_query_relationships(array $posts, \WP_Query $query): array
{
    if ($query->get('_corsivo_language')) {
        prime_relationships('post', wp_list_pluck($posts, 'ID'));
        if ($query->get('corsivo_prime_translations')) {
            prime_translation_groups('post', wp_list_pluck($posts, 'ID'));
        }
    }

    return $posts;
}

function prepare_term_language_query(\WP_Term_Query $query): void
{
    $arguments = $query->query_vars;
    $explicit = isset($arguments['corsivo_language']) && $arguments['corsivo_language'] !== '';

    if (!$explicit && is_global_term_query($arguments)) {
        $query->query_vars['_corsivo_language'] = null;

        return;
    }

    $query->query_vars['_corsivo_language'] = !$explicit && !empty($arguments['suppress_filters']) ? null : query_language($arguments);
}

function is_global_term_query(array $arguments): bool
{
    return !empty($arguments['object_ids']) || (($arguments['get'] ?? '') === 'all' && ($arguments['fields'] ?? '') === 'id=>parent' && ($arguments['orderby'] ?? '') === 'id');
}

function filter_term_language_clauses(array $clauses, array $taxonomies, array $arguments): array
{
    global $wpdb;

    $language = $arguments['_corsivo_language'] ?? null;
    if (!$language) {
        return $clauses;
    }

    if ($language === '__invalid__') {
        $clauses['where'] = ($clauses['where'] ? '(' . $clauses['where'] . ') AND ' : '') . '1 = 0';

        return $clauses;
    }

    $configured = get_settings()['taxonomies'];
    $requested = $taxonomies ?: array_values(get_taxonomies());
    if (!$configured || !array_intersect($requested, $configured)) {
        return $clauses;
    }

    $table = relationship_table();
    $mixed = (bool) array_diff($requested, $configured);
    $condition = language_sql_condition('corsivo_term_language', $language);
    if ($mixed) {
        $placeholders = implode(', ', array_fill(0, count($configured), '%s'));
        $untranslated = $wpdb->prepare("tt.taxonomy NOT IN ({$placeholders})", $configured);
        $condition = "({$untranslated} OR {$condition})";
    }

    $join = !$mixed && $language !== default_language() ? 'INNER' : 'LEFT';
    $clauses['join'] .= " {$join} JOIN {$table} AS corsivo_term_language ON corsivo_term_language.object_type = 'term' AND corsivo_term_language.object_id = t.term_id";
    $clauses['where'] = ($clauses['where'] ? '(' . $clauses['where'] . ') AND ' : '') . $condition;

    return $clauses;
}

function prime_term_query_relationships($terms, $taxonomies, array $arguments, \WP_Term_Query $query)
{
    if (!is_array($terms) || empty($arguments['_corsivo_language'])) {
        return $terms;
    }

    $fields = $arguments['fields'] ?? 'all';
    if (in_array($fields, ['all', 'all_with_object_id'], true)) {
        $term_ids = wp_list_pluck($terms, 'term_id');
    } elseif ($fields === 'ids') {
        $term_ids = $terms;
    } elseif (str_starts_with($fields, 'id=>')) {
        $term_ids = array_keys($terms);
    } else {
        return $terms;
    }

    prime_relationships('term', $term_ids);
    if (!empty($arguments['corsivo_prime_translations'])) {
        prime_translation_groups('term', $term_ids);
    }

    return $terms;
}

function register_rest_language_queries(): void
{
    foreach (get_settings()['post_types'] as $post_type) {
        add_filter("rest_{$post_type}_collection_params", __NAMESPACE__ . '\\rest_language_collection_params');
        add_filter("rest_{$post_type}_query", __NAMESPACE__ . '\\rest_language_query', 10, 2);
    }

    foreach (get_settings()['taxonomies'] as $taxonomy) {
        add_filter("rest_{$taxonomy}_collection_params", __NAMESPACE__ . '\\rest_language_collection_params');
        add_filter("rest_{$taxonomy}_query", __NAMESPACE__ . '\\rest_language_query', 10, 2);
    }
}

function rest_language_collection_params(array $parameters): array
{
    $parameters['corsivo_language'] = [
        'description' => __('Return content in the requested language, or all languages.', 'corsivo-multilingual'),
        'type' => 'string',
        'enum' => array_merge(array_keys(get_languages()), ['all']),
        'validate_callback' => 'rest_validate_request_arg',
    ];

    return $parameters;
}

function rest_language_query(array $arguments, \WP_REST_Request $request): array
{
    if ($request->has_param('corsivo_language')) {
        $arguments['corsivo_language'] = $request->get_param('corsivo_language');
    } else {
        $arguments['corsivo_language'] = 'all';
    }

    return $arguments;
}
