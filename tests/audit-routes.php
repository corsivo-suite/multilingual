<?php

namespace {
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        throw new \RuntimeException('Run this standalone route regression suite from the CLI.');
    }

    define('ABSPATH', __DIR__ . '/');

    function get_option($key) {
        return $GLOBALS['route_options'][$key] ?? false;
    }

    function get_taxonomies($arguments = [], $output = 'names'): array {
        return $GLOBALS['route_taxonomies'];
    }

    function get_post_types($arguments = [], $output = 'names'): array {
        return $GLOBALS['route_post_types'];
    }

    function get_taxonomy($name) {
        return $GLOBALS['route_taxonomies'][$name] ?? false;
    }

    function get_post_type_object($name) {
        return $GLOBALS['route_post_types'][$name] ?? false;
    }

    function wp_parse_url($url, $component = -1) {
        return parse_url($url, $component);
    }
}

namespace Corsivo\Multilingual {
    function get_settings(): array {
        return $GLOBALS['route_settings'];
    }

    function get_languages(): array {
        return get_settings()['languages'];
    }

    function is_valid_language($language): bool {
        return is_string($language) && isset(get_languages()[$language]);
    }

    function default_language(): string {
        return 'it';
    }

    function has_language_context(): bool {
        return true;
    }

    function current_language(): string {
        return 'en';
    }

    function object_language($type, $id): string {
        return 'it';
    }

    function get_translations($type, $id): array {
        return $id === 10 ? ['it' => 10, 'en' => 20] : ['it' => $id];
    }

    require dirname(__DIR__) . '/includes/urls.php';
    require dirname(__DIR__) . '/includes/routing.php';
    require dirname(__DIR__) . '/includes/slugs.php';

    $GLOBALS['route_settings'] = [
        'languages' => ['it' => [], 'en' => []],
        'post_types' => ['post', 'page'],
        'url_mode' => 'directory',
        'prefix_default' => false,
        'domains' => [],
        'translated_bases' => [
            'it' => ['category' => 'categoria'],
            'en' => ['category' => 'topics', 'author' => 'writers', 'search' => 'find', 'post_type:book' => 'volumes', 'post_type_archive:book' => 'catalog', 'genre' => 'genres'],
        ],
    ];
    $GLOBALS['route_options'] = ['home' => 'https://example.test/site', 'permalink_structure' => '/%postname%/'];
    $GLOBALS['route_taxonomies'] = [
        'category' => (object) ['rewrite' => ['slug' => 'category', 'with_front' => true]],
        'post_tag' => (object) ['rewrite' => ['slug' => 'tag', 'with_front' => true]],
        'genre' => (object) ['rewrite' => ['slug' => 'genre', 'with_front' => false]],
    ];
    $GLOBALS['route_post_types'] = [
        'book' => (object) ['rewrite' => ['slug' => 'books', 'with_front' => true], 'has_archive' => 'library'],
        'film' => (object) ['rewrite' => ['slug' => 'films', 'with_front' => true], 'has_archive' => true],
        'album' => (object) ['rewrite' => ['slug' => 'albums', 'with_front' => true], 'has_archive' => 'albums'],
        'event' => (object) ['rewrite' => ['slug' => 'events', 'with_front' => false], 'has_archive' => false],
    ];
    $GLOBALS['wp_rewrite'] = (object) ['front' => '/blog/', 'root' => '', 'author_base' => 'author', 'search_base' => 'search'];
    $checks = [];
    $check = static function ($actual, $expected, string $label) use (&$checks): void {
        if ($actual !== $expected) {
            throw new \RuntimeException($label . ': expected ' . json_encode($expected) . ', received ' . json_encode($actual));
        }
        $checks[] = $label;
    };

    $check(translate_route_path('blog/category/news/', 'en'), 'blog/topics/news/', 'Category translation preserves the permalink front');
    $check(translate_route_path('blog/categoria/news/', 'en'), 'blog/topics/news/', 'Switching language translates an already localized base after the front');
    $check(translate_route_path('blog/category/(.+?)/?$', 'en', true), 'blog/topics/(.+?)/?$', 'Rewrite patterns use the same translated base as outgoing URLs');
    $check(translate_route_path('blog/author/alice/', 'en'), 'blog/writers/alice/', 'Author archives preserve the permalink front');
    $check(translate_route_path('search/example/', 'en'), 'find/example/', 'Search archives use the rewrite root instead of the post front');
    $check(translate_route_path('blog/books/example/', 'en'), 'blog/volumes/example/', 'Custom post types preserve with_front');
    $check(native_route_bases()['post_type_archive:book'] ?? null, 'library', 'A distinct custom archive has its own configurable base');
    $check(array_intersect(['post_type_archive:film', 'post_type_archive:album', 'post_type_archive:event'], array_keys(native_route_bases())), [], 'Shared and disabled archive bases do not create duplicate settings');
    $check(translate_route_path('blog/library/', 'en'), 'blog/catalog/', 'Custom archives translate independently of singular post bases');
    $check(translate_route_path('blog/library/page/2/', 'en'), 'blog/catalog/page/2/', 'Custom archive pagination preserves its translated base');
    $check(translate_route_path('blog/library/feed/', 'en'), 'blog/catalog/feed/', 'Custom archive feeds preserve their translated base');
    $check(translate_route_path('blog/catalog/', 'it'), 'blog/library/', 'Switching archive language restores its own native base');
    $check(translate_route_path('blog/library/page/([0-9]{1,})/?$', 'en', true), 'blog/catalog/page/([0-9]{1,})/?$', 'Custom archive rewrite patterns translate with the front');
    $GLOBALS['route_post_types']['book']->rewrite['with_front'] = false;
    $check(translate_route_path('library/', 'en'), 'catalog/', 'Custom archives honor with_front false');
    $GLOBALS['route_post_types']['book']->rewrite['with_front'] = true;
    $check(translate_route_path('genre/example/', 'en'), 'genres/example/', 'Custom taxonomies honor with_front false');
    $check(translate_route_path('category/shared-page/', 'en'), 'category/shared-page/', 'A root page does not accidentally match a taxonomy living below the front');
    $check(build_language_url('https://example.test/site/blog/category/news/?x=1#top', 'en'), 'https://example.test/site/en/blog/topics/news/?x=1#top', 'Full URLs preserve the installation path, front, query and fragment');

    $GLOBALS['wp_rewrite']->front = '/';
    $check(translate_route_path('category/news/', 'en'), 'topics/news/', 'Sites without a permalink front retain their routes');
    $GLOBALS['wp_rewrite']->root = 'index.php/';
    $check(translate_route_path('index.php/search/example/', 'en'), 'index.php/find/example/', 'Search translations preserve index permalinks');

    $check(language_page_option(10), 20, 'Enabled pages resolve the translated homepage');
    $check(language_page_option(30), 0, 'Enabled pages with no translation remain missing');
    $GLOBALS['route_settings']['post_types'] = ['post'];
    $check(language_page_option(10), 10, 'Shared homepages are not remapped when page translation is disabled');
    $check(language_page_option(30), 30, 'Shared posts pages do not disappear without a translation');

    $check(reserve_page_language_slug(false, 'en', 'page', 0), true, 'Directory language prefixes remain reserved for root pages');
    $check(reserve_post_language_slug(false, 'en', 'post'), true, 'Directory language prefixes remain reserved for root posts');
    foreach (['query', 'domain'] as $mode) {
        $GLOBALS['route_settings']['url_mode'] = $mode;
        $check(reserve_page_language_slug(false, 'en', 'page', 0), false, $mode . ' mode permits language codes as ordinary page slugs');
        $check(reserve_post_language_slug(false, 'en', 'post'), false, $mode . ' mode permits language codes as ordinary post slugs');
        $check(reserve_page_language_slug(true, 'en', 'page', 0), true, $mode . ' mode preserves other slug reservations');
    }

    echo '@@CM_ROUTE_AUDIT_REPORT@@' . json_encode(['passed' => count($checks), 'checks' => $checks], JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
