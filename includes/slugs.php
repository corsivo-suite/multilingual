<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_slug_hooks(): void
{
    add_filter('pre_wp_unique_post_slug', __NAMESPACE__ . '\\unique_language_post_slug', 10, 6);
    add_filter('wp_unique_post_slug_is_bad_hierarchical_slug', __NAMESPACE__ . '\\reserve_page_language_slug', 10, 4);
    add_filter('wp_unique_post_slug_is_bad_flat_slug', __NAMESPACE__ . '\\reserve_post_language_slug', 10, 3);
    add_filter('wp_insert_post_parent', __NAMESPACE__ . '\\preserve_post_parent_language', 20, 3);
    add_filter('corsivo_multilingual_validate_assignment', __NAMESPACE__ . '\\validate_post_language_assignment', 10, 4);
}

function valid_post_language_parent(int $parent, string $post_type, string $language): bool
{
    if (!$parent) {
        return true;
    }
    $parent_post = get_post($parent);
    return $parent_post && $parent_post->post_type === $post_type && object_language('post', $parent) === $language;
}

function preserve_post_parent_language(int $parent, int $post_id, array $post_args): int
{
    $post_type = $post_args['post_type'];
    if (!in_array($post_type, get_settings()['post_types'], true) || !is_post_type_hierarchical($post_type)) {
        return $parent;
    }

    $language = $post_id ? object_language('post', $post_id) : current_language();
    if (valid_post_language_parent($parent, $post_type, $language)) {
        return $parent;
    }

    $previous = $post_id ? (int) get_post_field('post_parent', $post_id) : 0;
    return valid_post_language_parent($previous, $post_type, $language) ? $previous : 0;
}

function reserve_page_language_slug(bool $reserved, string $slug, string $post_type, int $parent): bool
{
    return $reserved || (get_settings()['url_mode'] === 'directory' && $post_type === 'page' && !$parent && is_valid_language($slug));
}

function reserve_post_language_slug(bool $reserved, string $slug, string $post_type): bool
{
    $structure = trim((string) get_option('permalink_structure'), '/');
    return $reserved || (get_settings()['url_mode'] === 'directory' && $post_type === 'post' && str_starts_with($structure, '%postname%') && is_valid_language($slug));
}

function unique_language_post_slug($override, string $slug, int $post_id, string $status, string $post_type, int $parent)
{
    if ($override !== null || !in_array($post_type, get_settings()['post_types'], true)
        || in_array($post_type, ['attachment', 'nav_menu_item'], true)) {
        return $override;
    }

    if (reserved_post_slug($slug, $post_id, $post_type, $parent)) {
        return $override;
    }

    $language = $post_id ? object_language('post', $post_id) : current_language();
    $candidate = $slug;
    $suffix = 2;

    while (post_slug_exists($candidate, $post_id, $post_type, $parent, $language)) {
        $candidate = _truncate_post_slug($slug, 200 - strlen((string) $suffix) - 1) . '-' . $suffix;
        ++$suffix;
    }

    return apply_filters('wp_unique_post_slug', $candidate, $post_id, $status, $post_type, $parent, $slug);
}

function reserved_post_slug(string $slug, int $post_id, string $post_type, int $parent): bool
{
    global $wp_rewrite;

    if (in_array($slug, (array) $wp_rewrite->feeds, true) || $slug === 'embed') {
        return true;
    }

    if (is_post_type_hierarchical($post_type)) {
        return (bool) preg_match('@^(' . preg_quote($wp_rewrite->pagination_base, '@') . ')?\d+$@', $slug)
            || (bool) apply_filters('wp_unique_post_slug_is_bad_hierarchical_slug', false, $slug, $post_type, $parent);
    }

    if (apply_filters('wp_unique_post_slug_is_bad_flat_slug', false, $slug, $post_type)) {
        return true;
    }

    $post = $post_id ? get_post($post_id) : null;
    if ($post_type !== 'post' || ($post && $post->post_name === $slug) || !ctype_digit($slug) || !(int) $slug) {
        return false;
    }

    $segments = array_values(array_filter(explode('/', get_option('permalink_structure'))));
    $position = array_search('%postname%', $segments, true);

    return $position === 0
        || ($position && $segments[$position - 1] === '%year%' && (int) $slug < 13)
        || ($position && $segments[$position - 1] === '%monthnum%' && (int) $slug < 32);
}

function post_slug_exists(string $slug, int $post_id, string $post_type, int $parent, string $language): bool
{
    global $wpdb;

    $table = relationship_table();
    $scope = $wpdb->prepare('posts.post_type = %s', $post_type);
    $shared = '';

    if (is_post_type_hierarchical($post_type)) {
        $scope = $wpdb->prepare("posts.post_type IN (%s, 'attachment') AND posts.post_parent = %d", $post_type, $parent);
        $shared = "posts.post_type = 'attachment' OR ";
    }

    $language_scope = $wpdb->prepare('translations.language = %s', $language);
    if ($language === default_language()) {
        $language_scope .= ' OR translations.object_id IS NULL';
    }

    return (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT posts.ID FROM {$wpdb->posts} AS posts
        LEFT JOIN {$table} AS translations ON translations.object_type = 'post' AND translations.object_id = posts.ID
        WHERE posts.post_name = %s AND posts.ID <> %d AND {$scope}
        AND ({$shared}{$language_scope}) LIMIT 1",
        $slug,
        $post_id
    ));
}

function validate_post_language_assignment($valid, string $type, int $object_id, string $language)
{
    global $wpdb;

    if ($valid !== true || $type !== 'post') {
        return $valid;
    }

    $post = get_post($object_id);
    if (!$post || !in_array($post->post_type, get_settings()['post_types'], true)) {
        return $valid;
    }

    if (is_post_type_hierarchical($post->post_type)
        && !valid_post_language_parent((int) $post->post_parent, $post->post_type, $language)) {
        return new \WP_Error('corsivo_multilingual_parent_language', __('The parent must use the same language.', 'corsivo-multilingual'));
    }

    if (is_post_type_hierarchical($post->post_type) && object_language('post', $object_id) !== $language) {
        $table = relationship_table();
        $conflicting_child = $wpdb->get_var($wpdb->prepare(
            "SELECT posts.ID FROM {$wpdb->posts} AS posts
            LEFT JOIN {$table} AS translations ON translations.object_type = 'post' AND translations.object_id = posts.ID
            WHERE posts.post_parent = %d AND posts.post_type = %s AND COALESCE(translations.language, %s) <> %s LIMIT 1",
            $object_id,
            $post->post_type,
            default_language(),
            $language
        ));
        if ($conflicting_child) {
            return new \WP_Error('corsivo_multilingual_child_language', __('Move child pages before changing the parent language.', 'corsivo-multilingual'));
        }
    }

    if ($post->post_name !== '' && !in_array($post->post_status, ['draft', 'pending', 'auto-draft'], true)
        && post_slug_exists($post->post_name, $object_id, $post->post_type, (int) $post->post_parent, $language)) {
        return new \WP_Error('corsivo_multilingual_slug_collision', __('This slug is already used in the target language.', 'corsivo-multilingual'));
    }

    return $valid;
}
