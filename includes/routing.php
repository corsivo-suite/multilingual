<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_routing_hooks(): void
{
    register_slug_hooks();
    add_filter('query_vars', __NAMESPACE__ . '\\register_language_query_var');
    add_filter('allowed_redirect_hosts', __NAMESPACE__ . '\\language_redirect_hosts');
    add_filter('rewrite_rules_array', __NAMESPACE__ . '\\language_rewrite_rules');
    add_filter('do_parse_request', __NAMESPACE__ . '\\detect_request_language');
    add_filter('request', __NAMESPACE__ . '\\resolve_language_request', 20);
    add_action('parse_request', __NAMESPACE__ . '\\retry_unmatched_language_page');
    add_action('parse_query', __NAMESPACE__ . '\\resolve_language_query_path', 1);
    add_filter('post_link', __NAMESPACE__ . '\\language_post_link', 20, 2);
    add_filter('post_type_link', __NAMESPACE__ . '\\language_post_link', 20, 2);
    add_filter('page_link', __NAMESPACE__ . '\\language_page_link', 20, 2);
    add_filter('term_link', __NAMESPACE__ . '\\language_term_link', 20, 2);
    add_filter('option_page_on_front', __NAMESPACE__ . '\\language_page_option');
    add_filter('option_page_for_posts', __NAMESPACE__ . '\\language_page_option');
    add_filter('redirect_canonical', __NAMESPACE__ . '\\language_canonical_redirect', 20, 2);
    add_filter('pre_redirect_guess_404_permalink', __NAMESPACE__ . '\\disable_language_permalink_guess');
    add_filter('old_slug_redirect_post_id', __NAMESPACE__ . '\\restrict_old_slug_redirect');
    add_action('template_redirect', __NAMESPACE__ . '\\redirect_language_prefix', 9);

    foreach (['post_type_archive_link', 'author_link', 'year_link', 'month_link', 'day_link', 'search_link', 'get_pagenum_link', 'feed_link'] as $hook) {
        add_filter($hook, __NAMESPACE__ . '\\language_context_link', 20);
    }
}

function register_language_query_var(array $query_vars): array
{
    $GLOBALS['corsivo_multilingual_reserved_query_parameters'] = $query_vars;
    $query_vars[] = 'corsivo_language';
    if (get_settings()['url_mode'] === 'query') {
        $query_vars[] = get_settings()['language_parameter'];
    }
    return array_values(array_unique($query_vars));
}

function language_rewrite_rules(array $rules): array
{
    $localized = [];
    $translated_rules = [];
    foreach (array_keys(get_languages()) as $language) {
        $prefix = get_settings()['url_mode'] === 'directory' ? preg_quote($language, '#') . '/' : '';
        if ($prefix) {
            $localized[$prefix . '?$'] = 'index.php?';
        }
        foreach ($rules as $pattern => $query) {
            if (str_contains($query, 'rest_route=') || str_contains($query, 'robots=') || str_contains($query, 'favicon=') || str_contains($query, 'sitemap=')) {
                continue;
            }
            $translated = translate_route_path(ltrim($pattern, '^'), $language, true);
            $localized[$prefix . $translated] = $query;
            if ($translated !== ltrim($pattern, '^')) {
                $translated_rules[$prefix . $translated] = $query;
                $localized[$prefix . ltrim($pattern, '^')] = $query;
                if ($language === default_language()) {
                    $translated_rules[$translated] = $query;
                }
            }
        }
    }

    return $translated_rules + $localized + $rules;
}

function relative_site_path(string $url): ?string
{
    $path = wp_parse_url($url, PHP_URL_PATH);
    $base = rtrim((string) wp_parse_url(get_option('home'), PHP_URL_PATH), '/');

    if (!is_string($path) || ($base !== '' && $path !== $base && !str_starts_with($path, $base . '/'))) {
        return null;
    }

    return ltrim(substr($path, strlen($base)), '/');
}

function url_language(string $url): ?string
{
    return configured_url_language($url);
}

function detect_request_language(bool $parse): bool
{
    if ($parse && !is_admin()) {
        set_current_language(url_language(request_language_url()) ?? default_language());
    }
    return $parse;
}

function get_language_url(string $url, string $language): string
{
    return build_language_url($url, $language);
}

function resolve_language_request(array $query_vars): array
{
    if (is_admin() || !has_language_context()) {
        return $query_vars;
    }

    $query_vars['corsivo_language'] = current_language();
    if (get_settings()['url_mode'] === 'query') {
        $parameter = get_settings()['language_parameter'];
        if (isset($query_vars[$parameter]) && !is_valid_language($query_vars[$parameter])) {
            return ['error' => '404', 'post__in' => [0], 'corsivo_language' => '__invalid__'];
        }
        unset($query_vars[$parameter]);
    }

    $path = $query_vars['pagename'] ?? '';
    $post_type = $query_vars['post_type'] ?? ($path ? 'page' : 'post');
    if (!$path && is_string($post_type) && is_post_type_hierarchical($post_type)) {
        $path = $query_vars['name'] ?? '';
    }

    if ($path && empty($query_vars['attachment']) && empty($query_vars['attachment_id'])) {
        if (is_string($post_type) && in_array($post_type, get_settings()['post_types'], true)) {
            $post_id = resolve_post_path($path, current_language(), $post_type);
            unset($query_vars['pagename'], $query_vars['name']);
            if (!$post_id) {
                $query_vars['error'] = '404';
                $query_vars['post__in'] = [0];
                if ($post_type === 'page') {
                    $query_vars['corsivo_unmatched_page'] = true;
                }
            } else {
                $query_vars[$post_type === 'page' ? 'page_id' : 'p'] = $post_id;
            }
        }
    }

    $home_arguments = ['corsivo_language', 'page', 'paged', 'cpage', 'preview'];
    if (get_option('show_on_front') === 'page' && !array_diff(array_keys($query_vars), $home_arguments)) {
        $front_page = (int) get_option('page_on_front');
        if ($front_page) {
            $query_vars['page_id'] = $front_page;
        } else {
            $query_vars['error'] = '404';
            $query_vars['post__in'] = [0];
        }
    }

    return $query_vars;
}

function retry_unmatched_language_page(\WP $request): void
{
    global $wp_rewrite;
    static $retrying = false;

    if (empty($request->query_vars['corsivo_unmatched_page'])) {
        return;
    }
    unset($request->query_vars['corsivo_unmatched_page']);
    if ($retrying) {
        return;
    }

    $without_page_rules = static function ($rules) {
        return is_array($rules)
            ? array_filter($rules, static fn(string $query): bool => !str_contains($query, 'pagename='))
            : $rules;
    };

    $previous_rules = $wp_rewrite->rules;
    add_filter('option_rewrite_rules', $without_page_rules, PHP_INT_MAX);
    $request->matched_rule = '';
    $request->matched_query = '';
    $retrying = true;
    try {
        $request->parse_request($request->extra_query_vars);
    } finally {
        remove_filter('option_rewrite_rules', $without_page_rules, PHP_INT_MAX);
        $wp_rewrite->rules = $previous_rules;
        $retrying = false;
    }
}

function resolve_language_query_path(\WP_Query $query): void
{
    if ($query->get('suppress_filters') && !$query->get('corsivo_language')) {
        return;
    }

    $language = $query->get('corsivo_language') ?: (has_language_context() ? current_language() : null);
    $path = $query->get('pagename');
    $post_type = $query->get('post_type') ?: ($path ? 'page' : 'post');
    if (!$path && is_string($post_type) && is_post_type_hierarchical($post_type)) {
        $path = $query->get('name');
    }
    if (!$path || !is_string($language) || !is_valid_language($language) || !is_string($post_type)
        || !in_array($post_type, get_settings()['post_types'], true)
        || $query->get('attachment') || $query->get('attachment_id')) {
        return;
    }

    $post_id = resolve_post_path($path, $language, $post_type);
    $query->set('pagename', '');
    $query->set('name', '');
    unset($query->queried_object, $query->queried_object_id);

    if (!$post_id) {
        $query->set('post__in', [0]);
        $query->set_404();
        return;
    }

    $query->set($post_type === 'page' ? 'page_id' : 'p', $post_id);
    $query->queried_object = get_post($post_id);
    $query->queried_object_id = $post_id;
    $query->is_page = $post_type === 'page';
    $query->is_single = !$query->is_page;
    $query->is_home = false;
    $query->is_posts_page = false;
    $query->is_singular = true;

    if ($post_type === 'page' && get_option('show_on_front') === 'page'
        && $post_id === with_language($language, static fn(): int => (int) get_option('page_for_posts'))) {
        $query->is_page = false;
        $query->is_singular = false;
        $query->is_home = true;
        $query->is_posts_page = true;
        $query->set('page_id', 0);
        $query->set('post_type', 'post');
    }
}

function resolve_post_path(string $path, string $language, string $post_type = 'page'): int
{
    global $wpdb;

    if (!is_valid_language($language) || !in_array($post_type, get_settings()['post_types'], true)) {
        return 0;
    }

    $path = str_replace(['%2F', '%20'], ['/', ' '], rawurlencode(urldecode($path)));
    $segments = array_map('sanitize_title_for_query', explode('/', trim($path, '/')));
    $key = md5(serialize([$segments, $language, $post_type, default_language(), wp_cache_get_last_changed('posts')]));
    $cached = wp_cache_get($key, 'corsivo_multilingual_paths', false, $found);
    if ($found) {
        return (int) $cached;
    }

    $table = relationship_table();
    $placeholders = implode(',', array_fill(0, count($segments), '%s'));
    $language_scope = $wpdb->prepare('translations.language = %s', $language);
    if ($language === default_language()) {
        $language_scope .= ' OR translations.object_id IS NULL';
    }

    $posts = $wpdb->get_results($wpdb->prepare(
        "SELECT posts.ID, posts.post_name, posts.post_parent FROM {$wpdb->posts} AS posts
        LEFT JOIN {$table} AS translations ON translations.object_type = 'post' AND translations.object_id = posts.ID
        WHERE posts.post_name IN ({$placeholders}) AND posts.post_type = %s AND ({$language_scope})
        ORDER BY CASE posts.post_status WHEN 'publish' THEN 0 WHEN 'private' THEN 1 ELSE 2 END, posts.ID",
        ...array_merge($segments, [$post_type])
    ), OBJECT_K);

    $post_id = match_post_path($posts, array_reverse($segments));
    wp_cache_set($key, $post_id, 'corsivo_multilingual_paths', DAY_IN_SECONDS);
    return $post_id;
}

function match_post_path(array $posts, array $segments): int
{
    foreach ($posts as $post) {
        if ($post->post_name !== $segments[0]) {
            continue;
        }

        $ancestor = $post;
        foreach ($segments as $position => $segment) {
            if ($ancestor->post_name !== $segment) {
                break;
            }
            if ($position === count($segments) - 1) {
                if (!(int) $ancestor->post_parent) {
                    return (int) $post->ID;
                }
                break;
            }
            if (!isset($posts[$ancestor->post_parent])) {
                break;
            }
            $ancestor = $posts[$ancestor->post_parent];
        }
    }
    return 0;
}

function language_post_link(string $url, \WP_Post $post): string
{
    return in_array($post->post_type, get_settings()['post_types'], true)
        ? get_language_url($url, object_language('post', $post->ID)) : $url;
}

function language_page_link(string $url, int $post_id): string
{
    if (!in_array('page', get_settings()['post_types'], true)) {
        return $url;
    }
    $language = object_language('post', $post_id);
    $front_page = with_language($language, static fn(): int => (int) get_option('page_on_front'));
    if (get_option('show_on_front') === 'page' && $post_id === $front_page) {
        $url = home_url('/');
    }
    return get_language_url($url, $language);
}

function language_term_link(string $url, \WP_Term $term): string
{
    return in_array($term->taxonomy, get_settings()['taxonomies'], true)
        ? get_language_url($url, object_language('term', $term->term_id)) : $url;
}

function language_context_link(string $url): string
{
    return has_language_context() ? get_language_url($url, current_language()) : $url;
}

function language_page_option($post_id): int
{
    $post_id = (int) $post_id;
    if (!$post_id || !in_array('page', get_settings()['post_types'], true)
        || !has_language_context() || object_language('post', $post_id) === current_language()) {
        return $post_id;
    }
    return (int) (get_translations('post', $post_id)[current_language()] ?? 0);
}

function language_canonical_redirect($redirect_url, string $requested_url)
{
    if (!has_language_context() || is_robots() || is_favicon()) {
        return $redirect_url;
    }
    if (is_404()) {
        return false;
    }
    return $redirect_url ? get_language_url($redirect_url, current_language()) : false;
}

function disable_language_permalink_guess($redirect)
{
    return has_language_context() ? false : $redirect;
}

function restrict_old_slug_redirect($post_id): int
{
    return $post_id && has_language_context() && object_language('post', (int) $post_id) !== current_language()
        ? 0 : (int) $post_id;
}

function redirect_language_prefix(): void
{
    if (!has_language_context() || is_404() || is_preview() || is_admin() || is_robots() || is_favicon()
        || (defined('REST_REQUEST') && REST_REQUEST)
        || !in_array(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET', 'HEAD'], true)) {
        return;
    }

    $requested_url = request_language_url();
    if (!known_language_url(wp_parse_url($requested_url) ?: [])) {
        return;
    }
    $normalized = get_language_url($requested_url, current_language());
    if ($normalized === $requested_url) {
        return;
    }
    $canonical = redirect_canonical($requested_url, false);
    $target = get_language_url($canonical ?: $requested_url, current_language());
    if ($target !== $requested_url) {
        wp_safe_redirect($target, 301, 'Corsivo Multilingual');
        exit;
    }
}
