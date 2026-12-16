<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_admin_context_hooks(): void
{
    add_action('admin_bar_menu', __NAMESPACE__ . '\\admin_language_menu', 31);
    add_action('admin_bar_menu', __NAMESPACE__ . '\\localize_toolbar_links', 995);
    add_filter('submenu_file', __NAMESPACE__ . '\\localize_admin_content_menu', 995, 2);
    add_action('admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_admin_context');
    add_action('wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_admin_context');
    add_action('load-post-new.php', __NAMESPACE__ . '\\prepare_new_post_language');
    add_filter('get_edit_post_link', __NAMESPACE__ . '\\localize_edit_post_link', 20, 3);
    add_filter('redirect_post_location', __NAMESPACE__ . '\\localize_editor_redirect', 50, 2);
    add_filter('preview_post_link', __NAMESPACE__ . '\\language_post_link', 20, 2);
    add_action('admin_post_corsivo_create_translation', __NAMESPACE__ . '\\create_admin_translation');
}

function admin_language_name(string $language): string
{
    return $language === 'all' ? __('All languages', 'corsivo-multilingual') : (get_languages()[$language]['name'] ?? strtoupper($language));
}

function admin_content_url(string $url, string $language): string
{
    if (!$url || ($language !== 'all' && !is_valid_language($language))) {
        return $url;
    }

    return add_query_arg('corsivo_language', $language, remove_query_arg('cm_work', $url));
}

function admin_content_language(): string
{
    global $pagenow;

    if (!is_admin()) {
        return current_language();
    }
    if ($pagenow === 'post.php') {
        $post_id = absint($_GET['post'] ?? $_POST['post_ID'] ?? 0);
        if ($post_id && in_array(get_post_type($post_id), get_settings()['post_types'], true)) {
            return object_language('post', $post_id);
        }
    }
    if ($pagenow === 'term.php' && !empty($_GET['tag_ID']) && in_array($_GET['taxonomy'] ?? '', get_settings()['taxonomies'], true)) {
        return object_language('term', absint($_GET['tag_ID']));
    }
    $language = $_GET['corsivo_language'] ?? $_POST['corsivo_language'] ?? $_GET['cm_work'] ?? null;
    if ($language === null && $pagenow === 'edit.php' && (isset($_GET['trashed']) || isset($_GET['deleted']))) {
        $referer = wp_get_referer();
        if ($referer) {
            parse_str((string) wp_parse_url($referer, PHP_URL_QUERY), $args);
            $language = $args['corsivo_language'] ?? null;
        }
    }
    if ($language === 'all' && $pagenow !== 'post-new.php') {
        return 'all';
    }

    return is_valid_language($language) ? $language : default_language();
}

function admin_new_language(): string
{
    $language = admin_content_language();
    return $language === 'all' ? default_language() : $language;
}

function filter_admin_post_list(\WP_Query $query): void
{
    if (!$query->is_main_query() || $query->get('post_type') !== get_current_screen()->post_type) {
        return;
    }
    $query->set('corsivo_language', admin_content_language());
    $query->set('corsivo_prime_translations', true);
}

function label_admin_post_list(): void
{
    global $post_type_object, $post_new_file;

    if (!$post_type_object) {
        return;
    }
    $post_type_object = clone $post_type_object;
    $post_type_object->labels = clone $post_type_object->labels;
    $post_type_object->labels->name .= ' · ' . admin_language_name(admin_content_language());
    $post_type_object->labels->add_new_item .= ' · ' . admin_language_name(admin_new_language());
    if ($post_new_file) {
        $post_new_file = admin_content_url($post_new_file, admin_new_language());
    }
}

function prepare_new_post_language(): void
{
    $screen = get_current_screen();
    if (!$screen || !in_array($screen->post_type, get_settings()['post_types'], true) || admin_new_language() === default_language()) {
        return;
    }
    add_action('wp_insert_post', __NAMESPACE__ . '\\assign_new_draft_language', 8, 3);
}

function assign_new_draft_language(int $post_id, \WP_Post $post, bool $update): void
{
    if ($update || $post->post_status !== 'auto-draft' || $post->post_type !== get_current_screen()->post_type || has_language_context()) {
        return;
    }
    remove_action('wp_insert_post', __NAMESPACE__ . '\\assign_new_draft_language', 8);
    $result = assign_language('post', $post_id, admin_new_language());
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()));
    }
}

function localize_edit_post_link(string $link, int $post_id, string $context): string
{
    if (!$link || basename((string) wp_parse_url($link, PHP_URL_PATH)) !== 'post.php' || count(get_languages()) < 2) {
        return $link;
    }
    $url = str_replace('&amp;', '&', $link);
    if (in_array(get_post_type($post_id), get_settings()['post_types'], true)) {
        $url = admin_content_url($url, object_language('post', $post_id));
    } elseif (is_admin() && admin_content_language() !== default_language()) {
        $url = add_query_arg('cm_work', admin_content_language(), $url);
    }

    return $context === 'display' ? str_replace('&', '&amp;', $url) : $url;
}

function localize_editor_redirect(string $url, int $post_id): string
{
    if (basename((string) wp_parse_url($url, PHP_URL_PATH)) !== 'post.php') {
        return $url;
    }
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $args);
    $target = absint($args['post'] ?? $post_id);
    if (!in_array(get_post_type($target), get_settings()['post_types'], true) || count(get_languages()) < 2) {
        return $url;
    }

    return admin_content_url($url, object_language('post', $target));
}

function localized_admin_destination(string $url, string $language): string
{
    $path = basename((string) wp_parse_url($url, PHP_URL_PATH));
    parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $args);
    if (isset($args['page']) || isset($args['action']) || isset($args['corsivo_language'])) {
        return $url;
    }
    if (in_array($path, ['edit.php', 'post-new.php'], true) && in_array($args['post_type'] ?? 'post', get_settings()['post_types'], true)) {
        return admin_content_url($url, $path === 'post-new.php' && $language === 'all' ? default_language() : $language);
    }
    if ($path === 'edit-tags.php' && in_array($args['taxonomy'] ?? '', get_settings()['taxonomies'], true)) {
        return admin_content_url($url, $language);
    }
    if ($language !== default_language() && in_array($path, ['edit.php', 'edit-tags.php', 'upload.php', 'post-new.php'], true)) {
        return add_query_arg('cm_work', $language, $url);
    }

    return $url;
}

function localize_admin_content_menu($current, $parent)
{
    global $submenu;

    if (!is_array($submenu) || count(get_languages()) < 2 || is_network_admin() || is_user_admin()) {
        return $current;
    }
    $language = admin_content_language();
    foreach ($submenu as $parent_slug => $items) {
        foreach ($items as $index => $item) {
            $slug = $item[2] ?? '';
            if (!is_string($slug) || !preg_match('/^(edit|post-new|edit-tags|upload)\.php(?:\?|$)/', $slug)) {
                continue;
            }
            $url = localized_admin_destination($slug, $language);
            if ($url === $slug) {
                continue;
            }
            $submenu[$parent_slug][$index][2] = esc_url($url);
            if ($parent_slug === $parent && ($current === $slug || (!$current && $parent === $slug))) {
                $current = $submenu[$parent_slug][$index][2];
            }
        }
    }

    return $current;
}

function admin_language_destination(string $language): string
{
    global $pagenow;

    $screen = get_current_screen();
    if ($screen->base === 'edit-tags' || $screen->base === 'term') {
        $url = add_query_arg(['post_type' => $screen->post_type ?: 'post', 'taxonomy' => $screen->taxonomy], admin_url('edit-tags.php'));
        return localized_admin_destination($url, $language);
    }
    if (in_array($screen->base, ['post', 'edit'], true) && $screen->post_type) {
        $args = $screen->base === 'edit' ? admin_post_list_args($screen->post_type) : ['post_type' => $screen->post_type];
        $url = add_query_arg($args, admin_url('edit.php'));
        return localized_admin_destination($url, $language);
    }
    if ($screen->base === 'upload') {
        return localized_admin_destination(admin_url('upload.php'), $language);
    }

    $file = is_string($pagenow) && preg_match('/^[a-z-]+\.php$/D', $pagenow) ? $pagenow : 'index.php';
    $url = admin_url($file);
    if ($file === 'user-edit.php' && isset($_GET['user_id'])) {
        $url = add_query_arg('user_id', absint($_GET['user_id']), $url);
    }
    if (isset($_GET['page']) && is_string($_GET['page'])) {
        $url = add_query_arg('page', rawurlencode(wp_unslash($_GET['page'])), $url);
        if (isset($_GET['post_type']) && is_string($_GET['post_type'])) {
            $url = add_query_arg('post_type', sanitize_key($_GET['post_type']), $url);
        }
    }

    return add_query_arg('cm_work', $language, $url);
}

function admin_language_menu(\WP_Admin_Bar $bar): void
{
    if (is_network_admin() || is_user_admin() || count(get_languages()) < 2
        || (is_admin() ? !get_current_screen() : !current_user_can('edit_posts'))) {
        return;
    }
    $current = admin_content_language();
    $short = $current === 'all' ? __('All', 'corsivo-multilingual') : strtoupper($current);
    $bar->add_node([
        'id' => 'corsivo-language',
        'title' => '<span class="ab-icon" aria-hidden="true"></span>'
            . '<span class="cm-language-name">' . esc_html(admin_language_name($current)) . '</span>'
            . '<span class="cm-language-code" aria-hidden="true">' . esc_html($short) . '</span>',
        'meta' => ['tabindex' => 0, 'title' => __('Content language', 'corsivo-multilingual'), 'menu_title' => __('Content language', 'corsivo-multilingual')],
    ]);
    $screen = is_admin() ? get_current_screen() : null;
    $post = $screen && $screen->base === 'post' && in_array($screen->post_type, get_settings()['post_types'], true) ? ($GLOBALS['post'] ?? null) : null;
    $versions = $post instanceof \WP_Post ? get_translations('post', $post->ID) : [];
    $languages = array_keys(get_languages());
    if ($screen) {
        $languages[] = 'all';
    } else {
        $alternates = language_alternates();
        if (!array_diff_key($alternates, [$current => true])) {
            return;
        }
    }
    foreach ($languages as $language) {
        if (!$screen && $language !== $current && empty($alternates[$language])) {
            continue;
        }
        $title = admin_language_name($language);
        $url = $screen ? admin_language_destination($language) : ($alternates[$language] ?? false);
        if ($versions && $language !== 'all' && $current !== $language) {
            $target = $versions[$language] ?? 0;
            if ($target && get_post_status($target) !== 'trash' && current_user_can('edit_post', $target)) {
                $url = get_edit_post_link($target, 'raw');
            } elseif (!$target && $post->post_status !== 'auto-draft' && current_user_can(get_post_type_object($post->post_type)->cap->create_posts)) {
                $url = admin_translation_create_url($post->ID, $language);
                $title = sprintf(__('Create draft · %s', 'corsivo-multilingual'), $title);
            } else {
                $title = sprintf(__('List · %s', 'corsivo-multilingual'), $title);
            }
        }
        $bar->add_node([
            'id' => 'corsivo-language-' . $language,
            'parent' => 'corsivo-language',
            'title' => esc_html(($current === $language ? '✓ ' : '') . $title),
            'href' => $current === $language ? false : $url,
        ]);
    }
}

function localize_toolbar_links(\WP_Admin_Bar $bar): void
{
    if (count(get_languages()) < 2 || is_network_admin() || is_user_admin()) {
        return;
    }
    $language = admin_new_language();
    foreach ($bar->get_nodes() ?: [] as $node) {
        if (($node->parent === 'new-content' || $node->id === 'new-content') && $node->href && str_starts_with($node->href, admin_url('post-new.php'))) {
            $bar->add_node(['id' => $node->id, 'href' => localized_admin_destination($node->href, $language)]);
        }
    }
    if (!is_admin()) {
        foreach (['site-name', 'dashboard'] as $id) {
            $node = $bar->get_node($id);
            if ($node && $node->href === admin_url() && $language !== default_language()) {
                $bar->add_node(['id' => $id, 'href' => add_query_arg('cm_work', $language, $node->href)]);
            }
        }
        return;
    }
    foreach (['site-name', 'view-site'] as $id) {
        if ($bar->get_node($id)) {
            $bar->add_node(['id' => $id, 'href' => get_language_url(home_url('/'), $language)]);
        }
    }
    $screen = get_current_screen();
    if ($screen && $screen->base === 'edit' && $bar->get_node('archive') && in_array($screen->post_type, get_settings()['post_types'], true)) {
        $url = with_language($language, static fn() => get_post_type_archive_link($screen->post_type));
        if ($url) {
            $bar->add_node(['id' => 'archive', 'href' => $url]);
        }
    }
}

function enqueue_admin_context(): void
{
    if ((!is_admin() && (!is_admin_bar_showing() || !current_user_can('edit_posts')))
        || count(get_languages()) < 2 || is_network_admin() || is_user_admin()) {
        return;
    }
    $file = dirname(__DIR__) . '/assets/admin-context.css';
    wp_enqueue_style('corsivo-admin-language', plugins_url('assets/admin-context.css', dirname(__DIR__) . '/corsivo-multilingual.php'), [], (string) filemtime($file));
    if (is_admin() && admin_content_language() !== default_language()) {
        $script = dirname(__DIR__) . '/assets/admin-context.js';
        wp_enqueue_script('corsivo-admin-language', plugins_url('assets/admin-context.js', dirname(__DIR__) . '/corsivo-multilingual.php'), [], (string) filemtime($script), true);
        wp_add_inline_script('corsivo-admin-language', 'window.corsivoWorkLanguage = ' . wp_json_encode(admin_content_language()) . ';', 'before');
    }
}

function admin_translation_create_url(int $source_id, string $language): string
{
    return add_query_arg([
        'post_type' => get_post_type($source_id),
        'corsivo_language' => admin_content_language(),
        'cm_source' => $source_id,
        'cm_target' => $language,
    ], admin_url('edit.php'));
}

function confirm_admin_translation(): void
{
    $language = $_GET['cm_target'] ?? null;
    if (!is_valid_language($language) || empty($_GET['cm_source'])) {
        return;
    }
    $post = get_post(absint($_GET['cm_source']));
    if (!$post || $post->post_type !== get_current_screen()->post_type || !current_user_can('edit_post', $post->ID)
        || !current_user_can(get_post_type_object($post->post_type)->cap->create_posts) || in_array($post->post_status, ['auto-draft', 'trash'], true)) {
        return;
    }

    $cancel = remove_query_arg(['cm_source', 'cm_target']);
    $target = get_translations('post', $post->ID)[$language] ?? 0;
    if ($target) {
        return;
    }
    $from = admin_language_name(object_language('post', $post->ID));
    $to = admin_language_name($language);
    $title = $post->post_title ?: __('(no title)');
    ?>
    <div class="notice notice-info cm-create-translation">
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="corsivo_create_translation">
            <input type="hidden" name="cm_source" value="<?php echo (int) $post->ID; ?>">
            <input type="hidden" name="cm_target" value="<?php echo esc_attr($language); ?>">
            <?php wp_nonce_field("corsivo_translate_{$post->ID}_{$language}", '_wpnonce', false); ?>
            <p><strong><?php echo esc_html($title . ' · ' . $from . ' → ' . $to); ?></strong><br>
            <?php esc_html_e('Create a linked draft using the saved content. The original will stay unchanged.', 'corsivo-multilingual'); ?></p>
            <p><button class="button button-primary"><?php echo esc_html(sprintf(__('Create draft · %s', 'corsivo-multilingual'), $to)); ?></button>
            <a class="button" href="<?php echo esc_url($cancel); ?>"><?php esc_html_e('Cancel'); ?></a></p>
        </form>
    </div>
    <?php
}

function create_admin_translation(): void
{
    $id = absint($_POST['cm_source'] ?? 0);
    $language = $_POST['cm_target'] ?? null;
    if (!$id || !is_valid_language($language)) {
        wp_die(esc_html__('The requested language is not configured.', 'corsivo-multilingual'), 400);
    }
    check_admin_referer("corsivo_translate_{$id}_{$language}");
    $result = perform_translation_editor_action($id, ['action' => 'create', 'target_language' => $language]);
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()), '', ['response' => $result->get_error_data()['status'] ?? 400, 'back_link' => true]);
    }
    wp_safe_redirect($result['edit_url']);
    exit;
}
