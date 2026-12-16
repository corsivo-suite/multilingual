<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_admin_term_hooks(): void
{
    add_action('admin_init', __NAMESPACE__ . '\register_admin_term_columns');
    add_action('admin_init', __NAMESPACE__ . '\prepare_classic_term_request');
    add_action('load-edit-tags.php', __NAMESPACE__ . '\prepare_admin_term_list');
    add_filter('get_edit_term_link', __NAMESPACE__ . '\localize_edit_term_link', 20, 3);
    add_filter('taxonomy_parent_dropdown_args', __NAMESPACE__ . '\admin_term_parent_args', 10, 3);
    add_action('admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_admin_term_controls');
    add_action('wp_ajax_corsivo_find_terms', __NAMESPACE__ . '\find_admin_term_translations');
    add_action('load-post.php', __NAMESPACE__ . '\prepare_classic_tag_input');
    add_filter('rest_dispatch_request', __NAMESPACE__ . '\create_editor_term_in_language', 10, 4);
}

function localize_edit_term_link(string $url, int $term_id, string $taxonomy): string
{
    if (!$url || count(get_languages()) < 2 || !in_array($taxonomy, get_settings()['taxonomies'], true)
        || !str_ends_with((string) wp_parse_url($url, PHP_URL_PATH), '/term.php')) {
        return $url;
    }
    return admin_content_url($url, object_language('term', $term_id));
}

function register_admin_term_columns(): void
{
    if (count(get_languages()) < 2) {
        return;
    }
    foreach (get_settings()['taxonomies'] as $taxonomy) {
        add_filter("manage_edit-{$taxonomy}_columns", __NAMESPACE__ . '\admin_term_columns');
        add_filter("manage_{$taxonomy}_custom_column", __NAMESPACE__ . '\admin_term_column', 10, 3);
    }
}

function prepare_admin_term_list(): void
{
    $screen = get_current_screen();
    if (count(get_languages()) < 2 || !in_array($screen->taxonomy, get_settings()['taxonomies'], true)) {
        return;
    }
    add_filter("views_{$screen->id}", __NAMESPACE__ . '\admin_term_language_tabs');
    add_action('quick_edit_custom_box', static function ($column) {
        if ($column === 'cm_translations') {
            echo '<input type="hidden" name="corsivo_language" value="' . esc_attr(admin_content_language()) . '">';
        }
    });
    add_action('admin_head-edit-tags.php', static function () {
        $GLOBALS['title'] .= ' · ' . admin_language_name(admin_content_language());
    });
    add_action('pre_get_terms', static function (\WP_Term_Query $query) use ($screen) {
        $args = $query->query_vars;
        if (isset($args['corsivo_language']) || !empty($args['hide_empty'])
            || (array) $args['taxonomy'] !== [$screen->taxonomy] || is_global_term_query($args)
            || (!isset($args['page']) && $args['fields'] !== 'count')) {
            return;
        }
        $query->query_vars['corsivo_language'] = admin_content_language();
    }, 10);
    add_filter('get_terms', static function ($terms, $taxonomies, $args) use ($screen) {
        if (is_array($terms) && $terms && isset($args['page']) && $args['fields'] === 'all'
            && (array) $taxonomies === [$screen->taxonomy]) {
            $ids = wp_list_pluck($terms, 'term_id');
            prime_translation_groups('term', $ids);
            $targets = [];
            foreach ($ids as $id) {
                foreach (get_translations('term', $id) as $target) {
                    $targets[$target] = $target;
                }
            }
            _prime_term_caches(array_values($targets), false);
        }
        return $terms;
    }, 10, 3);
}

function admin_term_language_tabs(array $views): array
{
    $screen = get_current_screen();
    $language = admin_content_language();
    $search = isset($_GET['s']) && is_string($_GET['s']) ? trim(wp_unslash($_GET['s'])) : '';
    $url = remove_query_arg(['paged', 'message', 'error', 'action', '_wpnonce']);
    echo '<nav class="cm-list-languages" aria-label="' . esc_attr__('Content languages', 'corsivo-multilingual') . '">';
    foreach (array_merge(array_keys(get_languages()), ['all']) as $code) {
        $count = wp_count_terms(['taxonomy' => $screen->taxonomy, 'search' => $search, 'corsivo_language' => $code]);
        echo '<a href="' . esc_url(admin_content_url($url, $code)) . '" data-language="' . esc_attr($code) . '"'
            . ($code === $language ? ' aria-current="page"' : '') . '>' . esc_html(admin_language_name($code))
            . (is_wp_error($count) ? '' : ' <span data-count="' . (int) $count . '">(' . esc_html(number_format_i18n((int) $count)) . ')</span>') . '</a>';
    }
    echo '</nav>';
    return $views;
}

function admin_term_columns(array $columns): array
{
    $index = array_search('name', array_keys($columns), true);
    $index = $index === false ? count($columns) : $index + 1;
    $extra = [];
    if (admin_content_language() === 'all') {
        $extra['cm_language'] = __('Language', 'corsivo-multilingual');
    }
    $extra['cm_translations'] = __('Translations', 'corsivo-multilingual');
    return array_slice($columns, 0, $index, true) + $extra + array_slice($columns, $index, null, true);
}

function admin_term_column($html, string $column, int $term_id)
{
    if (!in_array($column, ['cm_language', 'cm_translations'], true)) {
        return $html;
    }
    $current = object_language('term', $term_id);
    if ($column === 'cm_language') {
        return '<span class="cm-list-language">' . esc_html(admin_language_name($current)) . '</span>';
    }
    $translations = get_translations('term', $term_id);
    $term = get_term($term_id);
    $links = '<div class="cm-list-translations" data-term-language="' . esc_attr($current) . '">';
    foreach (get_languages() as $code => $details) {
        if ($code === $current) {
            continue;
        }
        $target = $translations[$code] ?? 0;
        $url = get_edit_term_link($target ?: $term_id, $term->taxonomy, $GLOBALS['post_type'] ?? '');
        if (!$url || (!$target && !current_user_can(get_taxonomy($term->taxonomy)->cap->manage_terms))) {
            $links .= '<span class="cm-list-version">' . esc_html($details['name']) . '</span>';
            continue;
        }
        $label = $target ? __('Edit', 'corsivo-multilingual') : __('Create', 'corsivo-multilingual');
        $links .= '<a class="cm-list-version' . ($target ? '' : ' is-missing') . '" href="'
            . esc_url($target ? $url : $url . '#cm-term-' . $code) . '" aria-label="'
            . esc_attr($term->name . ' · ' . $details['name'] . ' · ' . $label) . '"><b>' . esc_html(strtoupper($code))
            . '</b> <span>' . esc_html($label) . '</span></a>';
    }
    return $links . '</div>';
}

function admin_term_parent_args(array $args, string $taxonomy, string $context): array
{
    if (count(get_languages()) > 1 && in_array($taxonomy, get_settings()['taxonomies'], true) && !isset($args['corsivo_language'])) {
        $args['corsivo_language'] = $context === 'edit' && isset($GLOBALS['tag']->term_id)
            ? object_language('term', $GLOBALS['tag']->term_id) : admin_new_language();
        $args['option_none_value'] = 0;
    }
    return $args;
}

function find_admin_term_translations(): void
{
    $term_id = absint($_GET['term_id'] ?? 0);
    check_ajax_referer('corsivo_find_terms_' . $term_id);
    $term = get_term($term_id);
    if (!$term instanceof \WP_Term || !in_array($term->taxonomy, get_settings()['taxonomies'], true)
        || !current_user_can('edit_term', $term_id)) {
        wp_send_json_error(null, 403);
    }
    $search = isset($_GET['s']) && is_string($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
    if ($search === '') {
        wp_send_json_success([]);
    }
    $language = object_language('term', $term_id);
    $matches = get_terms([
        'taxonomy' => $term->taxonomy, 'search' => $search, 'exclude' => [$term_id],
        'number' => 40, 'hide_empty' => false, 'hierarchical' => false, 'corsivo_language' => 'all',
    ]);
    if (is_wp_error($matches)) {
        wp_send_json_error(null, 400);
    }
    prime_translation_groups('term', wp_list_pluck($matches, 'term_id'));
    $items = [];
    foreach ($matches as $match) {
        if (!isset(get_translations('term', $match->term_id)[$language]) && current_user_can('edit_term', $match->term_id)) {
            $items[] = [
                'id' => $match->term_id,
                'label' => admin_language_name(object_language('term', $match->term_id)) . ' · ' . $match->name . ' (' . $match->slug . ')',
            ];
        }
    }
    wp_send_json_success($items);
}

function editor_term_taxonomies(string $post_type): array
{
    return in_array($post_type, get_settings()['post_types'], true)
        ? array_values(array_intersect(get_object_taxonomies($post_type), get_settings()['taxonomies'])) : [];
}

function prepare_classic_term_request(): void
{
    if (!wp_doing_ajax() || !isset($_REQUEST['cm_editor_post'], $_REQUEST['action']) || !is_string($_REQUEST['action'])) {
        return;
    }
    $post_id = absint($_REQUEST['cm_editor_post']);
    $action = $_REQUEST['action'];
    $taxonomy = in_array($action, ['ajax-tag-search', 'get-tagcloud'], true)
        ? ($_REQUEST['tax'] ?? '') : (str_starts_with($action, 'add-') ? substr($action, 4) : '');
    if ($post_id && current_user_can('edit_post', $post_id) && in_array($taxonomy, editor_term_taxonomies(get_post_type($post_id)), true)) {
        set_current_language(object_language('post', $post_id));
    }
}

function enqueue_admin_term_controls(string $hook): void
{
    global $post;

    $screen = get_current_screen();
    if (!$screen || count(get_languages()) < 2) {
        return;
    }
    $handle = 'corsivo-multilingual-admin-terms';
    $plugin = dirname(__DIR__) . '/corsivo-multilingual.php';
    $dependencies = [];
    if (in_array($hook, ['edit-tags.php', 'term.php'], true) && in_array($screen->taxonomy, get_settings()['taxonomies'], true)) {
        $config = ['language' => admin_content_language(), 'translatePosts' => in_array($screen->post_type, get_settings()['post_types'], true)];
        wp_enqueue_style($handle, plugins_url('assets/admin-terms.css', $plugin), [], (string) filemtime(dirname(__DIR__) . '/assets/admin-terms.css'));
    } elseif (in_array($hook, ['post.php', 'post-new.php'], true) && $post instanceof \WP_Post
        && in_array($post->post_type, get_settings()['post_types'], true)) {
        $language = object_language('post', $post->ID);
        $taxonomies = editor_term_taxonomies($post->post_type);
        $config = ['language' => $language, 'postId' => $post->ID, 'taxonomies' => $taxonomies];
        if ($screen->is_block_editor()) {
            $dependencies = ['wp-api-fetch'];
            $config['terms'] = array_values(array_filter(array_map('rest_get_route_for_taxonomy_items', $taxonomies)));
            $config['parents'] = is_post_type_hierarchical($post->post_type) ? rest_get_route_for_post_type_items($post->post_type) : '';
        } else {
            $dependencies = ['jquery'];
            add_filter('get_pages_query_args', static function ($query, $args) use ($post, $language) {
                if (($args['name'] ?? '') === 'parent_id' && (int) ($args['exclude_tree'] ?? 0) === $post->ID
                    && $args['post_type'] === $post->post_type && !isset($query['corsivo_language'])) {
                    $query['corsivo_language'] = $language;
                }
                return $query;
            }, 10, 2);
            add_filter('post_edit_category_parent_dropdown_args', static function ($args) use ($language, $taxonomies) {
                if (!isset($args['corsivo_language']) && in_array($args['taxonomy'] ?? '', $taxonomies, true)) {
                    $args['corsivo_language'] = $language;
                }
                return $args;
            });
            add_action('pre_get_terms', static function (\WP_Term_Query $query) use ($language, $taxonomies) {
                $args = $query->query_vars;
                $taxes = (array) $args['taxonomy'];
                if (isset($args['corsivo_language']) || count($taxes) !== 1 || !in_array(reset($taxes), $taxonomies, true)
                    || is_global_term_query($args) || $args['fields'] !== 'all') {
                    return;
                }
                if (($args['get'] === 'all' && !$args['number']) || ($args['orderby'] === 'count' && $args['number'] === 10)) {
                    $query->query_vars['corsivo_language'] = $language;
                }
            }, 10);
        }
    } else {
        return;
    }
    wp_enqueue_script($handle, plugins_url('assets/admin-terms.js', $plugin), $dependencies, (string) filemtime(dirname(__DIR__) . '/assets/admin-terms.js'), true);
    wp_add_inline_script($handle, 'window.corsivoAdminTerms = ' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');
}

function create_editor_term_in_language($response, \WP_REST_Request $request, string $route, array $handler)
{
    if ($response !== null || $request->get_method() !== 'POST' || !$request->has_param('cm_editor_post') || $request->has_param('corsivo_language')) {
        return $response;
    }
    $post_id = absint($request['cm_editor_post']);
    if (!$post_id || !current_user_can('edit_post', $post_id)) {
        return new \WP_Error('corsivo_invalid_document', __('You cannot edit this post.', 'corsivo-multilingual'), ['status' => 403]);
    }
    foreach (editor_term_taxonomies(get_post_type($post_id)) as $taxonomy) {
        if (untrailingslashit($request->get_route()) === rest_get_route_for_taxonomy_items($taxonomy)) {
            return with_language(object_language('post', $post_id), static fn() => call_user_func($handler['callback'], $request));
        }
    }
    return $response;
}

function prepare_classic_tag_input(): void
{
    $post_id = absint($_POST['post_ID'] ?? 0);
    if (!$post_id || ($_POST['action'] ?? '') !== 'editpost' || empty($_POST['tax_input']) || count(get_languages()) < 2
        || !current_user_can('edit_post', $post_id) || !is_string($_POST['_wpnonce'] ?? null) || !wp_verify_nonce($_POST['_wpnonce'], 'update-post_' . $post_id)) {
        return;
    }
    foreach (editor_term_taxonomies(get_post_type($post_id)) as $taxonomy) {
        $tax = get_taxonomy($taxonomy);
        if (empty($_POST['tax_input'][$taxonomy]) || $tax->meta_box_sanitize_cb !== 'taxonomy_meta_box_sanitize_cb_input'
            || !current_user_can($tax->cap->assign_terms)) {
            continue;
        }
        $tax->meta_box_sanitize_cb = static function ($name, $terms) use ($post_id, $tax) {
            $tax->meta_box_sanitize_cb = 'taxonomy_meta_box_sanitize_cb_input';
            return with_language(object_language('post', $post_id), static function () use ($name, $terms) {
                $ids = taxonomy_meta_box_sanitize_cb_input($name, $terms);
                foreach ($ids as $key => $term) {
                    if (is_string($term)) {
                        $result = wp_insert_term($term, $name);
                        if (is_wp_error($result)) {
                            save_translation_editor_notice($result->get_error_message());
                            unset($ids[$key]);
                        } else {
                            $ids[$key] = (int) $result['term_id'];
                        }
                    }
                }
                return $ids;
            });
        };
    }
}
