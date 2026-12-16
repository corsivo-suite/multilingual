<?php

namespace Corsivo\Multilingual {
    function get_settings(): array { return ['post_types' => ['post', 'page'], 'taxonomies' => []]; }
    function get_languages(): array { return ['it' => ['name' => 'Italiano'], 'en' => ['name' => 'English']]; }
    function default_language(): string { return 'it'; }
    function is_valid_language($language): bool { return is_string($language) && isset(get_languages()[$language]); }
    function relationship_table(): string { return 'cm_translations'; }
    function object_language($type, $id): string { return $id === 2 ? 'en' : 'it'; }
    function prime_relationships($type, $ids): void {}
    function wp_die($error, $code): void { throw new \RuntimeException($error, $code); }
    function wp_cache_get_last_changed($group): string { return 'same'; }
    function get_option($key, $default = null) { return $key === 'sticky_posts' ? [1] : $default; }
    function esc_html($text): string { return htmlspecialchars($text, ENT_QUOTES); }
    function esc_attr($text): string { return htmlspecialchars($text, ENT_QUOTES); }
    function esc_attr__($text): string { return esc_attr($text); }
    function esc_html__($text): string { return esc_html($text); }
}

namespace {
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        exit(1);
    }
    $core = realpath($argv[1] ?? dirname(__DIR__, 4));
    if (!$core || !is_file($core . '/wp-includes/version.php')) {
        throw new RuntimeException('Pass a WordPress core directory.');
    }
    define('ABSPATH', $core . '/');
    define('WPINC', 'wp-includes');
    foreach (['compat', 'plugin', 'functions', 'formatting', 'http', 'class-wp-post', 'compat-utf8', 'utf8', 'class-wp-token-map'] as $file) {
        if (is_file(ABSPATH . WPINC . '/' . $file . '.php')) {
            require ABSPATH . WPINC . '/' . $file . '.php';
        }
    }
    foreach (['html5-named-character-references', 'class-wp-html-attribute-token', 'class-wp-html-span', 'class-wp-html-doctype-info', 'class-wp-html-text-replacement', 'class-wp-html-decoder', 'class-wp-html-tag-processor'] as $file) {
        require ABSPATH . WPINC . '/html-api/' . $file . '.php';
    }
    require dirname(__DIR__) . '/includes/admin-context.php';
    require dirname(__DIR__) . '/includes/admin-post-list.php';

    use Corsivo\Multilingual as cm;

    $pagenow = 'edit.php';
    $denied = [];
    $checks = 0;
    function check($condition, $message): void {
        ++$GLOBALS['checks'];
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
    function __($text) { return $text; }
    function _nx($single) { return $single; }
    function wp_kses_uri_attributes() { return ['href']; }
    function wp_kses_normalize_entities($text) { return htmlspecialchars($text, ENT_QUOTES); }
    function wp_kses_bad_protocol($url) { return $url; }
    function is_admin() { return true; }
    function get_current_screen() { return (object) ['base' => 'edit', 'post_type' => $GLOBALS['screen_type'] ?? 'post']; }
    function get_current_user_id() { return 7; }
    function get_current_blog_id() { return 1; }
    function absint($value) { return abs((int) $value); }
    function current_user_can($permission) { return !in_array($permission, $GLOBALS['denied'], true); }
    function wp_verify_nonce($nonce, $action) { return $nonce === 'test' && $action === 'bulk-posts'; }
    function get_post_type_object($type) {
        return (object) ['cap' => (object) ['read_private_posts' => 'read_private_posts', 'edit_others_posts' => 'edit_others_posts', 'create_posts' => 'create_posts']];
    }
    function get_object_taxonomies($type) { return [(object) ['name' => 'category', 'query_var' => 'category_name']]; }
    function get_post_stati() { return ['publish', 'draft', 'trash', 'auto-draft', 'private']; }
    function get_post_status_object($status) {
        return !in_array($status, get_post_stati(), true) ? null : (object) [
            'name' => $status, 'label' => ucfirst($status), 'show_in_admin_status_list' => true,
            'show_in_admin_all_list' => !in_array($status, ['trash', 'auto-draft'], true),
        ];
    }
    function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
    function get_edit_post_link($id) { return admin_url("post.php?post=$id&action=edit"); }
    function get_post_type($id) { return 'post'; }
    function is_post_publicly_viewable($post) { return $post->post_status === 'publish'; }

    $wpdb = new class {
        public string $posts = 'wp_posts';
        public int $requests = 0;
        public string $latest = '';
        public function prepare($sql, ...$args) { return vsprintf($sql, $args); }
        public function get_results($sql) {
            ++$this->requests;
            $this->latest = $sql;
            check(str_contains($sql, 'LEFT JOIN cm_translations') && str_contains($sql, 'p.post_author = 7'), 'Post groups or owner not considered.');
            return array_map(static fn ($row) => (object) array_combine(['language', 'post_status', 'items', 'mine', 'sticky'], $row), [
                [null, 'publish', 3, 1, 0],
                ['it', 'publish', 1, 1, 1],
                ['en', 'publish', 1, 1, 0],
                ['en', 'draft', 2, 1, 0],
                ['en', 'trash', 2, 1, 0],
                [null, 'auto-draft', 3, 0, 0],
            ]);
        }
    };

    check(cm\admin_content_language() === 'it', 'Default to the site language.');
    $_GET = ['corsivo_language' => 'xx'];
    check(cm\admin_content_language() === 'it', 'Ignore unconfigured languages.');
    $_GET = ['cm_work' => 'en'];
    check(cm\admin_content_language() === 'en', 'Shared screens should remember the content language.');
    check(cm\localized_admin_destination('upload.php', 'en') === 'upload.php?cm_work=en', 'Media must stay shared.');
    check(cm\localized_admin_destination('edit.php?post_type=page', 'en') === 'edit.php?post_type=page&corsivo_language=en', 'Keep language between lists.');
    check(cm\localized_admin_destination('post-new.php', 'all') === 'post-new.php?corsivo_language=it', 'New content in All uses the default language.');
    check(cm\localized_admin_destination('edit.php?page=custom', 'en') === 'edit.php?page=custom', 'Custom screen URLs must not get a query filter.');
    $pagenow = 'post-new.php';
    $_GET = ['corsivo_language' => 'all'];
    check(cm\admin_content_language() === 'it', 'A draft cannot belong to All.');
    $pagenow = 'post.php';
    $_GET = ['post' => '2', 'corsivo_language' => 'it'];
    check(cm\admin_content_language() === 'en', 'The edited post must override a conflicting URL.');
    check(str_ends_with(cm\localize_editor_redirect('post.php?post=1&action=edit', 2), 'corsivo_language=it'), 'Follow the redirect target language.');
    check(str_ends_with(cm\localize_edit_post_link('post.php?post=2&amp;action=edit', 2, 'display'), '&amp;corsivo_language=en'), 'Display links must use the post language and valid HTML entities.');
    $pagenow = 'edit.php';
    $_REQUEST = $_GET = ['corsivo_language' => 'en', 'paged' => 3];
    $counts = cm\admin_post_list_counts('post');
    check($counts['it']['total'] === 4 && $counts['it']['sticky'] === 1, 'Default language must include unassigned posts.');
    check($counts['en']['total'] === 3 && $counts['en']['mine'] === 2, 'Filtered counts must exclude trash and auto-drafts.');
    check($counts['all']['total'] === 7 && $counts['all']['statuses']['trash'] === 2, 'All-language totals are wrong.');
    check(cm\filter_admin_post_counts(new stdClass(), 'post', 'readable')->publish === 1, 'Published count should match active language.');
    check(cm\filter_admin_post_counts('unchanged', 'page', 'readable') === 'unchanged', 'Counts for other post types leaked.');
    check(cm\filter_admin_post_counts('unchanged', 'post', '') === 'unchanged', 'Unscoped counts leaked.');

    ob_start();
    $views = cm\admin_post_list_views([
        'all' => 'old', 'mine' => 'old', 'sticky' => 'old',
        'publish' => '<a href="edit.php?post_status=publish&#038;post_type=post">Published (1)</a>',
    ]);
    $tabs = html_entity_decode(ob_get_clean());
    check(substr_count($tabs, 'aria-current') === 1 && str_contains($tabs, 'English <span>(3)') && str_contains($tabs, 'All languages <span>(7)'), 'Missing active language or group count.');
    $_GET += ['s' => 'blue & green', 'cat' => '3'];
    ob_start();
    cm\admin_post_language_tabs('post', $counts);
    $tabs = html_entity_decode(ob_get_clean());
    check(!str_contains($tabs, 'paged=') && str_contains(urldecode($tabs), 's=blue & green'), 'Switching languages should reset pagination and preserve search.');
    check(!str_contains($tabs, '<span>') && str_contains($tabs, 'cat=3'), 'Keep shared filters and hide totals that do not match the filtered query.');
    $destination = cm\admin_language_destination('it');
    check(str_contains($tabs, $destination) && str_contains($destination, 'corsivo_language=it'), 'Toolbar and tabs must share the same list URL.');
    check(str_contains($views['publish'], 'corsivo_language=en') && str_contains($views['publish'], 'post_type=post'), 'Native status links lost parameters.');
    check(str_contains($views['all'], '(3)') && str_contains($views['mine'], '(2)') && !isset($views['sticky']), 'Mine, Sticky or All counts not localized.');
    check($wpdb->requests === 1, 'Counts not batched per request.');
    check(array_keys(cm\admin_post_list_columns(['title' => 'Title', 'date' => 'Date'])) === ['title', 'cm_translations', 'date'], 'Wrong single-language columns.');
    $_GET['corsivo_language'] = 'all';
    check(isset(cm\admin_post_list_columns(['title' => 'Title'])['cm_language']), 'All-language list lacks language column.');
    $screen_type = 'page';
    $wp_the_query = (object) ['query_vars' => ['post_type' => 'page', 'post__not_in' => [31, 32, '32']]];
    $denied = ['read_private_posts'];
    cm\filter_admin_post_counts(new stdClass(), 'page', 'readable');
    check(str_contains($wpdb->latest, 'p.ID NOT IN (31,32)') && str_contains($wpdb->latest, "p.post_status != 'private'"), 'All languages must honor main-query exclusions and private permissions.');
    $wp_the_query->query_vars['post__in'] = [31];
    cm\filter_admin_post_counts(new stdClass(), 'page', 'readable');
    check(!str_contains($wpdb->latest, 'NOT IN'), 'Main-query inclusions take priority over exclusions.');
    $screen_type = 'post';
    $denied = [];
    $_GET['corsivo_language'] = 'en';

    $post = new WP_Post((object) ['ID' => 2, 'post_title' => 'Title "with" <b>markup</b>', 'post_type' => 'post', 'post_status' => 'publish']);
    $target = new WP_Post((object) ['ID' => 1, 'post_title' => 'Italiano', 'post_type' => 'post', 'post_status' => 'draft']);
    $html = cm\admin_post_translation_link($post, 'it', $target);
    check(str_contains($html, 'post=1') && !str_contains($html, '<b>markup') && str_contains($html, 'Draft'), 'Translation should navigate to correct draft and escape labels.');
    $denied = ['edit_post'];
    check(!str_contains(cm\admin_post_translation_link($post, 'it', $target), 'href='), 'Non-editors should not have a draft edit link.');
    $denied = [];
    $html = cm\admin_post_translation_link($post, 'it', null);
    check(str_contains($html, 'cm_source=2') && str_contains($html, 'cm_target=it') && str_contains($html, 'edit.php'), 'Missing translations should require an explicit confirmation.');
    $target->post_status = 'trash';
    $html = cm\admin_post_translation_link($post, 'it', $target);
    check(str_contains($html, 'post_status=trash') && str_contains($html, 'corsivo_language=it') && !str_contains($html, 'Create'), 'Trashed versions must navigate to Trash.');
    $denied = ['create_posts'];
    check(!str_contains(cm\admin_post_translation_link($post, 'it', null), 'href='), 'Creation requires create_posts.');

    foreach ([['delete_all' => 1], ['delete_all2' => 1], ['action' => 'delete_all'], ['action' => 'delete', 'post' => [1, 2]]] as $action) {
        $_REQUEST = ['corsivo_language' => 'en', 'post_status' => 'trash', '_wpnonce' => 'test'] + $action;
        try {
            cm\guard_admin_post_bulk_actions();
            throw new RuntimeException('A destructive cross-language request was not blocked.');
        } catch (RuntimeException $exception) {
            check(in_array($exception->getCode(), [403, 409], true), $exception->getMessage());
        }
    }
    $_GET = $_REQUEST = ['delete_all' => 1, 'post_status' => 'trash', 'corsivo_language' => 'all'];
    cm\guard_admin_post_bulk_actions();
    echo $checks . " admin post list checks passed.\n";
}
