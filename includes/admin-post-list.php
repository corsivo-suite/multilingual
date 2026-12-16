<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_admin_post_list_hooks(): void
{
    add_action('load-edit.php', __NAMESPACE__ . '\\load_admin_post_list');
    add_action('wp_ajax_inline-save', __NAMESPACE__ . '\\register_admin_post_list_columns', 1);
    add_action('admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_admin_list_styles');
}

function load_admin_post_list(): void
{
    $screen = get_current_screen();
    if (!$screen || $screen->base !== 'edit' || count(get_languages()) < 2
        || !in_array($screen->post_type, get_settings()['post_types'], true)) {
        return;
    }

    guard_admin_post_bulk_actions();
    register_admin_post_list_columns();
    add_action('pre_get_posts', __NAMESPACE__ . '\\filter_admin_post_list', 10);
    add_action('admin_head-edit.php', __NAMESPACE__ . '\\label_admin_post_list');
    add_action('admin_notices', __NAMESPACE__ . '\\confirm_admin_translation');
    add_filter('wp_count_posts', __NAMESPACE__ . '\\filter_admin_post_counts', 20, 3);
    add_filter("views_{$screen->id}", __NAMESPACE__ . '\\admin_post_list_views', 20);
    add_action('manage_posts_extra_tablenav', __NAMESPACE__ . '\\admin_post_list_form');
    add_action('quick_edit_custom_box', __NAMESPACE__ . '\\admin_quick_edit_language');
    add_action('admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_admin_post_list_links');
}

function guard_admin_post_bulk_actions(): void
{
    $language = admin_content_language();
    $action = $_REQUEST['action'] ?? '';
    if (isset($_REQUEST['delete_all']) || isset($_REQUEST['delete_all2']) || $action === 'delete_all') {
        if ($language !== 'all' || ($_REQUEST['post_status'] ?? '') !== 'trash') {
            wp_die(esc_html__('Empty Trash affects every language. Open All languages to continue.', 'corsivo-multilingual'), 403);
        }
        return;
    }
    if ($language === 'all' || !isset($_REQUEST['corsivo_language']) || !in_array($action, ['trash', 'delete', 'untrash', 'edit'], true)) {
        return;
    }
    if (!is_string($_REQUEST['_wpnonce'] ?? null) || !wp_verify_nonce($_REQUEST['_wpnonce'], 'bulk-posts')) {
        return;
    }

    $ids = wp_parse_id_list($_REQUEST['media'] ?? $_REQUEST['ids'] ?? $_REQUEST['post'] ?? []);
    prime_relationships('post', $ids);
    foreach ($ids as $id) {
        if (object_language('post', $id) !== $language) {
            wp_die(esc_html__('A selected item belongs to a different language. Reload the list and try again.', 'corsivo-multilingual'), 409);
        }
    }
}

function admin_post_list_counts(string $post_type): array
{
    global $wpdb, $wp_the_query;
    static $cache = [];

    $query = $wp_the_query->query_vars ?? [];
    $excluded = ($query['post_type'] ?? '') === $post_type && empty($query['post__in'])
        ? wp_parse_id_list($query['post__not_in'] ?? []) : [];
    $user = get_current_user_id();
    $key = get_current_blog_id() . ':' . $user . ':' . $post_type . ':' . wp_cache_get_last_changed('posts') . ':' . implode(',', $excluded);
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $sticky = $post_type === 'post' ? wp_parse_id_list(get_option('sticky_posts', [])) : [];
    $sticky_sql = $sticky ? 'SUM(p.ID IN (' . implode(',', $sticky) . '))' : '0';
    $exclude_sql = $excluded ? 'AND p.ID NOT IN (' . implode(',', $excluded) . ')' : '';
    $private = current_user_can(get_post_type_object($post_type)->cap->read_private_posts)
        ? '' : $wpdb->prepare("AND (p.post_status != 'private' OR p.post_author = %d)", $user);
    $table = relationship_table();
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT t.language, p.post_status, COUNT(*) AS items, SUM(p.post_author = %d) AS mine, {$sticky_sql} AS sticky
         FROM {$wpdb->posts} p
         LEFT JOIN {$table} t ON t.object_type = 'post' AND t.object_id = p.ID
         WHERE p.post_type = %s {$private} {$exclude_sql}
         GROUP BY t.language, p.post_status",
        $user, $post_type
    ));

    $empty = ['statuses' => array_fill_keys(get_post_stati(), 0), 'total' => 0, 'mine' => 0, 'sticky' => 0];
    $counts = array_fill_keys(array_merge(array_keys(get_languages()), ['all']), $empty);
    foreach ($rows as $row) {
        $status = get_post_status_object($row->post_status);
        if (!$status) {
            continue;
        }
        foreach ([$row->language ?? default_language(), 'all'] as $language) {
            if (!isset($counts[$language])) {
                continue;
            }
            $counts[$language]['statuses'][$status->name] += (int) $row->items;
            if ($status->show_in_admin_all_list) {
                $counts[$language]['total'] += (int) $row->items;
                $counts[$language]['mine'] += (int) $row->mine;
                $counts[$language]['sticky'] += (int) $row->sticky;
            }
        }
    }

    return $cache[$key] = $counts;
}

function filter_admin_post_counts($counts, string $post_type, string $permission)
{
    if ($permission !== 'readable' || $post_type !== get_current_screen()->post_type) {
        return $counts;
    }

    return (object) admin_post_list_counts($post_type)[admin_content_language()]['statuses'];
}

function admin_post_list_args(string $post_type): array
{
    $args = ['post_type' => $post_type];
    $filters = ['post_status', 's', 'm', 'mode', 'author', 'all_posts', 'show_sticky', 'order', 'orderby', 'post_format'];
    foreach (get_object_taxonomies($post_type, 'objects') as $taxonomy) {
        if (!in_array($taxonomy->name, get_settings()['taxonomies'], true) && $taxonomy->query_var) {
            $filters[] = $taxonomy->query_var;
            if ($taxonomy->name === 'category') {
                $filters[] = 'cat';
            }
        }
    }
    foreach ($filters as $key) {
        if (isset($_GET[$key]) && is_string($_GET[$key]) && $_GET[$key] !== '') {
            $args[$key] = rawurlencode(wp_unslash($_GET[$key]));
        }
    }
    return $args;
}

function admin_post_language_tabs(string $post_type, array $counts): void
{
    $args = admin_post_list_args($post_type);
    $url = add_query_arg($args, admin_url('edit.php'));
    $status = $args['post_status'] ?? 'all';
    $scope = !empty($args['show_sticky']) ? 'sticky' : ((int) ($args['author'] ?? 0) === get_current_user_id() ? 'mine' : 'total');
    $other_filters = array_diff_key($args, array_flip(['post_type', 'post_status', 'mode', 'all_posts', 'author', 'show_sticky', 'order', 'orderby']));
    $show_counts = !isset($args['s']) && !array_filter($other_filters)
        && (empty($args['author']) || $scope === 'mine') && ($scope === 'total' || $status === 'all');
    echo '<nav class="cm-list-languages" aria-label="' . esc_attr__('Content languages', 'corsivo-multilingual') . '">';
    foreach ($counts as $language => $data) {
        $number = $data['statuses'][$status] ?? $data[$scope];
        $current = $language === admin_content_language() ? ' aria-current="page"' : '';
        printf(
            '<a href="%s"%s>%s%s</a>',
            esc_url(admin_content_url($url, $language)), $current, esc_html(admin_language_name($language)),
            $show_counts ? ' <span>(' . esc_html(number_format_i18n($number)) . ')</span>' : ''
        );
    }
    echo '</nav>';
}

function admin_post_list_views(array $views): array
{
    $post_type = get_current_screen()->post_type;
    $language = admin_content_language();
    $counts = admin_post_list_counts($post_type);
    admin_post_language_tabs($post_type, $counts);
    if (!isset($views['all'])) {
        return $views;
    }

    $current = $counts[$language];
    $user = get_current_user_id();
    $status = isset($_GET['post_status']) && is_string($_GET['post_status']) ? $_GET['post_status'] : 'all';
    $author = (int) ($_GET['author'] ?? 0);
    $sticky = !empty($_GET['show_sticky']);
    $link = static function (array $args, string $label, bool $selected) use ($post_type, $language): string {
        $url = add_query_arg(['post_type' => $post_type] + $args, 'edit.php');
        return sprintf('<a href="%s"%s>%s</a>', esc_url(admin_content_url($url, $language)), $selected ? ' class="current" aria-current="page"' : '', $label);
    };

    unset($views['mine'], $views['sticky']);
    $mine = $current['mine'];
    $show_mine = $mine && $mine !== $current['total'];
    $all_args = $show_mine || !current_user_can(get_post_type_object($post_type)->cap->edit_others_posts) ? ['all_posts' => 1] : [];
    $views['all'] = $link(
        $all_args,
        sprintf(_nx('All <span class="count">(%s)</span>', 'All <span class="count">(%s)</span>', $current['total'], 'posts'), number_format_i18n($current['total'])),
        $status === 'all' && !$sticky && !$author
    );
    if ($show_mine || $author === $user) {
        $views = ['all' => $views['all'], 'mine' => $link(
            ['author' => $user],
            sprintf(_nx('Mine <span class="count">(%s)</span>', 'Mine <span class="count">(%s)</span>', $mine, 'posts'), number_format_i18n($mine)),
            $author === $user
        )] + $views;
    }
    if ($current['sticky'] || $sticky) {
        $views['sticky'] = $link(
            ['show_sticky' => 1],
            sprintf(_nx('Sticky <span class="count">(%s)</span>', 'Sticky <span class="count">(%s)</span>', $current['sticky'], 'posts'), number_format_i18n($current['sticky'])),
            $sticky
        );
    }
    $selected = get_post_status_object($status);
    if ($selected && $selected->show_in_admin_status_list && !isset($views[$status])) {
        $views[$status] = $link(['post_status' => $status], sprintf(translate_nooped_plural($selected->label_count, 0), '0'), true);
    }
    foreach ($views as $key => $html) {
        if (in_array($key, ['all', 'mine', 'sticky'], true)) {
            continue;
        }
        $tag = new \WP_HTML_Tag_Processor($html);
        if ($tag->next_tag('a') && is_string($href = $tag->get_attribute('href')) && wp_basename(wp_parse_url($href, PHP_URL_PATH) ?: '') === 'edit.php') {
            $tag->set_attribute('href', admin_content_url($href, $language));
            $views[$key] = $tag->get_updated_html();
        }
    }

    return $views;
}

function admin_post_list_form(string $which): void
{
    global $wp_query;

    if ($which !== 'top') {
        remove_filter('update_post_metadata_cache', __NAMESPACE__ . '\\prime_admin_page_translations');
        return;
    }
    $language = admin_content_language();
    echo '<input type="hidden" name="corsivo_language" value="' . esc_attr($language) . '">';
    if ($language !== 'all' && ($_REQUEST['post_status'] ?? '') === 'trash'
        && current_user_can(get_post_type_object(get_current_screen()->post_type)->cap->edit_others_posts)) {
        echo '<span class="cm-list-trash-note">' . esc_html__('Empty Trash is available under All languages.', 'corsivo-multilingual') . '</span>';
    }

    if (!$wp_query->posts) {
        return;
    }
    if ($wp_query->get('fields') === 'id=>parent') {
        add_filter('update_post_metadata_cache', __NAMESPACE__ . '\\prime_admin_page_translations', 10, 2);
    } else {
        prime_admin_post_translations(wp_list_pluck($wp_query->posts, 'ID'));
    }
}

function prime_admin_page_translations($value, array $ids)
{
    prime_admin_post_translations($ids);

    return $value;
}

function prime_admin_post_translations(array $ids): void
{
    prime_translation_groups('post', $ids);
    $targets = [];
    foreach ($ids as $id) {
        if (get_relationship('post', $id)) {
            foreach (get_translations('post', $id) as $target_id) {
                $targets[$target_id] = $target_id;
            }
        }
    }
    if ($targets) {
        _prime_post_caches(array_values($targets), false, false);
    }
}

function admin_quick_edit_language(string $column): void
{
    if ($column === 'cm_translations') {
        echo '<input type="hidden" name="corsivo_language" value="' . esc_attr(admin_content_language()) . '">';
    }
}

function register_admin_post_list_columns(): void
{
    $post_type = wp_doing_ajax() ? ($_POST['post_type'] ?? '') : get_current_screen()->post_type;
    if (count(get_languages()) < 2 || !in_array($post_type, get_settings()['post_types'], true)) {
        return;
    }
    add_filter("manage_{$post_type}_posts_columns", __NAMESPACE__ . '\\admin_post_list_columns', 30);
    add_action("manage_{$post_type}_posts_custom_column", __NAMESPACE__ . '\\admin_post_list_column', 10, 2);
}

function admin_post_list_columns(array $columns): array
{
    $extra = [];
    if (admin_content_language() === 'all') {
        $extra['cm_language'] = __('Language', 'corsivo-multilingual');
    }
    $extra['cm_translations'] = __('Translations', 'corsivo-multilingual');
    $position = array_search('title', array_keys($columns), true);
    if ($position === false) {
        return $columns + $extra;
    }

    return array_slice($columns, 0, $position + 1) + $extra + array_slice($columns, $position + 1);
}

function admin_post_list_column(string $column, int $id): void
{
    if ($column === 'cm_language') {
        echo '<span class="cm-list-language">' . esc_html(admin_language_name(object_language('post', $id))) . '</span>';
        return;
    }
    if ($column !== 'cm_translations') {
        return;
    }
    $post = get_post($id);
    $translations = get_translations('post', $id);
    $current = object_language('post', $id);
    echo '<div class="cm-list-translations">';
    foreach (array_keys(get_languages()) as $language) {
        if ($language === $current) {
            continue;
        }
        $target = isset($translations[$language]) ? get_post($translations[$language]) : null;
        echo admin_post_translation_link($post, $language, $target);
    }
    echo '</div>';
}

function admin_post_translation_link(\WP_Post $post, string $language, ?\WP_Post $target): string
{
    $name = admin_language_name($language);
    $title = $post->post_title ?: __('(no title)');
    $url = '';
    $class = '';
    $label = __('Unavailable', 'corsivo-multilingual');
    if (!$target && $post->post_status !== 'trash' && current_user_can('edit_post', $post->ID)) {
        $custom = apply_filters('corsivo_multilingual_admin_translation_action', '', $post, $language);
        if ($custom !== '') {
            return $custom;
        }
        if (current_user_can(get_post_type_object($post->post_type)->cap->create_posts)) {
            $url = admin_translation_create_url($post->ID, $language);
            $class = ' is-missing';
            $label = __('Create', 'corsivo-multilingual');
            $description = sprintf(__('Create %1$s translation of “%2$s”', 'corsivo-multilingual'), $name, $title);
        }
    } elseif ($target && $target->post_status === 'trash') {
        if (current_user_can('delete_post', $target->ID)) {
            $url = admin_content_url(add_query_arg(['post_type' => $post->post_type, 'post_status' => 'trash', 's' => rawurlencode($target->post_title)], admin_url('edit.php')), $language);
            $class = ' is-trashed';
            $label = __('In Trash', 'corsivo-multilingual');
            $description = sprintf(__('Find %1$s translation of “%2$s” in Trash', 'corsivo-multilingual'), $name, $title);
        }
    } elseif ($target && $target->post_status !== 'auto-draft') {
        $editable = current_user_can('edit_post', $target->ID);
        if ($editable || is_post_publicly_viewable($target)) {
            $label = get_post_status_object($target->post_status)->label ?? $label;
            $class = match ($target->post_status) {
                'publish' => ' is-published',
                'draft', 'pending' => ' is-draft',
                default => '',
            };
            if ($editable) {
                $url = get_edit_post_link($target->ID, 'raw');
                $description = sprintf(__('Edit %1$s translation of “%2$s” (%3$s)', 'corsivo-multilingual'), $name, $title, $label);
            }
        }
    }
    $text = '<b>' . esc_html(strtoupper($language)) . '</b> <span>' . esc_html($label) . '</span>';
    if (!$url) {
        return '<span class="cm-list-version' . $class . '">' . $text . '</span>';
    }

    return sprintf('<a class="cm-list-version%s" href="%s" aria-label="%s">%s</a>', $class, esc_url($url), esc_attr($description), $text);
}

function enqueue_admin_list_styles(string $hook): void
{
    $screen = get_current_screen();
    if (!$screen || !in_array($hook, ['edit.php', 'edit-tags.php'], true) || count(get_languages()) < 2) {
        return;
    }
    $posts = $hook === 'edit.php' && in_array($screen->post_type, get_settings()['post_types'], true);
    $terms = $hook === 'edit-tags.php' && in_array($screen->taxonomy, get_settings()['taxonomies'], true);
    if (!$posts && !$terms) {
        return;
    }
    $path = dirname(__DIR__) . '/assets/admin-post-list.css';
    wp_enqueue_style('corsivo-multilingual-list', plugins_url('assets/admin-post-list.css', dirname(__DIR__) . '/corsivo-multilingual.php'), [], (string) filemtime($path));
    if ($posts && admin_content_language() !== 'all') {
        wp_add_inline_style('corsivo-multilingual-list', '#posts-filter [name="delete_all"],#posts-filter [name="delete_all2"]{display:none}');
    }
}

function enqueue_admin_post_list_links(): void
{
    wp_add_inline_script('inline-edit-post', <<<'JS'
jQuery(function ($) {
    const language = document.querySelector('#posts-filter input[name="corsivo_language"]')?.value;
    if (!language) return;
    function keepLanguage() {
        document.querySelectorAll('#the-list .column-author a, #the-list .column-categories a, #the-list .column-tags a, #the-list [class*="column-taxonomy-"] a, #message a').forEach((link) => {
            const url = new URL(link.href, location.href);
            if (url.origin === location.origin && url.pathname === location.pathname && !url.searchParams.has('corsivo_language')) {
                url.searchParams.set('corsivo_language', language);
                link.href = url.href;
            }
        });
    }
    keepLanguage();
    $(document).on('ajaxComplete', (_, xhr, settings) => {
        if (typeof settings.data === 'string' && settings.data.includes('action=inline-save')) keepLanguage();
    });
});
JS);
}
