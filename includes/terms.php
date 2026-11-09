<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_term_hooks(): void
{
    add_filter('wp_unique_term_slug_is_bad_slug', __NAMESPACE__ . '\\term_slug_needs_suffix', 20, 3);
    add_filter('wp_unique_term_slug', __NAMESPACE__ . '\\unique_term_language_slug', 20, 3);
    add_filter('wp_insert_term_duplicate_term_check', __NAMESPACE__ . '\\check_duplicate_term_language', 20, 5);
    add_filter('pre_insert_term', __NAMESPACE__ . '\\validate_inserted_term_parent', 20, 3);
    add_filter('wp_update_term_parent', __NAMESPACE__ . '\\prepare_updated_term_language', PHP_INT_MAX, 5);
    add_filter('corsivo_multilingual_validate_assignment', __NAMESPACE__ . '\\validate_term_language_assignment', 10, 4);
}

function term_write_language(object $term): string
{
    if (!empty($term->term_id)) {
        return object_language('term', (int) $term->term_id);
    }

    return has_language_context() ? current_language() : default_language();
}

function prepare_updated_term_language(int $parent, int $term_id, string $taxonomy, array $parsed, array $arguments): int
{
    if (!in_array($taxonomy, get_settings()['taxonomies'], true)) {
        return $parent;
    }

    $language = object_language('term', $term_id);
    if ($parent && object_language('term', $parent) !== $language) {
        $term = get_term($term_id, $taxonomy);
        $previous = $term instanceof \WP_Term ? (int) $term->parent : 0;
        $parent = $previous && object_language('term', $previous) === $language ? $previous : 0;
    }

    $slug = (string) ($parsed['slug'] ?? '');
    if ($slug === '') {
        return $parent;
    }

    $scope_duplicate_lookup = static function (\WP_Term_Query $query) use ($slug, $taxonomy, $language, &$scope_duplicate_lookup) {
        $arguments = $query->query_vars;
        if ((array) ($arguments['taxonomy'] ?? []) !== [$taxonomy]
            || (array) ($arguments['slug'] ?? []) !== [$slug]
            || (int) ($arguments['number'] ?? 0) !== 1
            || ($arguments['get'] ?? '') !== 'all'
            || ($arguments['orderby'] ?? '') !== 'none') {
            return;
        }

        remove_action('pre_get_terms', $scope_duplicate_lookup, 40);
        $query->query_vars['corsivo_language'] = $language;
        $query->query_vars['_corsivo_language'] = $language;
    };

    add_action('pre_get_terms', $scope_duplicate_lookup, 40);

    return $parent;
}

function term_slug_collision(string $slug, string $taxonomy, string $language, int $exclude_id = 0): ?object
{
    global $wpdb;

    $table = relationship_table();
    $condition = language_sql_condition('corsivo_term_collision', $language);
    $sql = "SELECT t.term_id, t.slug, tt.term_taxonomy_id, tt.taxonomy FROM {$wpdb->terms} AS t
        INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id
        LEFT JOIN {$table} AS corsivo_term_collision ON corsivo_term_collision.object_type = 'term' AND corsivo_term_collision.object_id = t.term_id
        WHERE t.slug = %s AND tt.taxonomy = %s AND t.term_id != %d AND {$condition} LIMIT 1";

    return $wpdb->get_row($wpdb->prepare($sql, $slug, $taxonomy, $exclude_id));
}

function term_slug_needs_suffix(bool $needs_suffix, string $slug, object $term): bool
{
    if (!in_array($term->taxonomy ?? '', get_settings()['taxonomies'], true)) {
        return $needs_suffix;
    }

    return term_slug_collision($slug, $term->taxonomy, term_write_language($term), (int) ($term->term_id ?? 0)) !== null;
}

function unique_term_language_slug(string $slug, object $term, string $original_slug): string
{
    if (!in_array($term->taxonomy ?? '', get_settings()['taxonomies'], true)) {
        return $slug;
    }

    $language = term_write_language($term);
    $exclude_id = (int) ($term->term_id ?? 0);
    if (!term_slug_collision($original_slug, $term->taxonomy, $language, $exclude_id)) {
        return $original_slug;
    }

    $candidate = $original_slug;
    $parent_id = is_taxonomy_hierarchical($term->taxonomy) ? (int) ($term->parent ?? 0) : 0;
    $visited = [];
    while ($parent_id && !isset($visited[$parent_id])) {
        $visited[$parent_id] = true;
        $parent = get_term($parent_id, $term->taxonomy);
        if (!$parent instanceof \WP_Term) {
            break;
        }

        $candidate .= '-' . $parent->slug;
        if (!term_slug_collision($candidate, $term->taxonomy, $language, $exclude_id)) {
            return $candidate;
        }

        $parent_id = (int) $parent->parent;
    }

    $suffix = 2;
    while (term_slug_collision($candidate . '-' . $suffix, $term->taxonomy, $language, $exclude_id)) {
        ++$suffix;
    }

    return $candidate . '-' . $suffix;
}

function check_duplicate_term_language($duplicate, string $name, string $taxonomy, array $arguments, int $taxonomy_id)
{
    global $wpdb;

    if (!$duplicate || !in_array($taxonomy, get_settings()['taxonomies'], true)) {
        return $duplicate;
    }

    $language = has_language_context() ? current_language() : default_language();
    if (object_language('term', (int) $duplicate->term_id) === $language) {
        return $duplicate;
    }

    $table = relationship_table();
    $condition = language_sql_condition('corsivo_term_duplicate', $language);
    $sql = "SELECT t.term_id, t.slug, tt.term_taxonomy_id, tt.taxonomy FROM {$wpdb->terms} AS t
        INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id
        INNER JOIN {$wpdb->term_taxonomy} AS inserted_term ON inserted_term.term_taxonomy_id = %d
        LEFT JOIN {$table} AS corsivo_term_duplicate ON corsivo_term_duplicate.object_type = 'term' AND corsivo_term_duplicate.object_id = t.term_id
        WHERE t.slug = %s AND tt.taxonomy = %s AND tt.parent = %d AND t.term_id < inserted_term.term_id AND {$condition}
        ORDER BY t.term_id ASC LIMIT 1";

    return $wpdb->get_row($wpdb->prepare($sql, $taxonomy_id, $duplicate->slug, $taxonomy, (int) ($arguments['parent'] ?? 0)));
}

function validate_inserted_term_parent($name, string $taxonomy, array $arguments)
{
    if (is_wp_error($name) || !in_array($taxonomy, get_settings()['taxonomies'], true) || empty($arguments['parent'])) {
        return $name;
    }

    $language = has_language_context() ? current_language() : default_language();
    if (object_language('term', (int) $arguments['parent']) !== $language) {
        return new \WP_Error('corsivo_parent_language_mismatch', __('The parent term must use the same language.', 'corsivo-multilingual'));
    }

    return $name;
}

function validate_term_language_assignment($valid, string $object_type, int $object_id, string $language)
{
    if (is_wp_error($valid) || $object_type !== 'term') {
        return $valid;
    }

    $term = get_term($object_id);
    if (!$term instanceof \WP_Term) {
        return new \WP_Error('corsivo_invalid_term', __('The term does not exist.', 'corsivo-multilingual'));
    }

    if ($term->parent && object_language('term', (int) $term->parent) !== $language) {
        return new \WP_Error('corsivo_parent_language_mismatch', __('The parent term must use the same language.', 'corsivo-multilingual'));
    }

    if (term_has_other_language_children($object_id, $term->taxonomy, $language)) {
        return new \WP_Error('corsivo_children_language_mismatch', __('Move or reassign the child terms before changing this term language.', 'corsivo-multilingual'));
    }

    if ($term->slug && term_slug_collision($term->slug, $term->taxonomy, $language, $object_id)) {
        return new \WP_Error('corsivo_term_slug_collision', __('Another term already uses this slug in the target language.', 'corsivo-multilingual'));
    }

    return $valid;
}

function term_has_other_language_children(int $term_id, string $taxonomy, string $language): bool
{
    global $wpdb;

    $table = relationship_table();
    $sql = "SELECT terms.term_id FROM {$wpdb->term_taxonomy} AS terms
        LEFT JOIN {$table} AS translations ON translations.object_type = 'term' AND translations.object_id = terms.term_id
        WHERE terms.parent = %d AND terms.taxonomy = %s AND COALESCE(translations.language, %s) <> %s LIMIT 1";

    return (bool) $wpdb->get_var($wpdb->prepare($sql, $term_id, $taxonomy, default_language(), $language));
}
