<?php

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME
    || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

function index_benchmark_percentile(array $samples, float $percentile): float
{
    sort($samples);

    return round($samples[max(0, (int) ceil(count($samples) * $percentile) - 1)], 3);
}

function index_benchmark_enable_projection(bool $enabled): void
{
    if ($enabled) {
        add_filter('corsivo_multilingual_language_index_enabled', '__return_true');
        if (!taxonomy_exists(Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY)) {
            Corsivo\Multilingual\register_language_index_taxonomy();
        }
    } else {
        remove_filter('corsivo_multilingual_language_index_enabled', '__return_true');
        if (taxonomy_exists(Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY)) {
            unregister_taxonomy(Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY);
        }
    }
}

function index_benchmark_measure(array $arguments): array
{
    global $wpdb;

    index_benchmark_enable_projection(($arguments['corsivo_language_index'] ?? false) === true);
    $count_sql = [];
    $observe = static function (string $sql) use (&$count_sql): string {
        if (preg_match('/^\s*SELECT\s+(?:COUNT|FOUND_ROWS)\s*\(/i', $sql)) {
            $count_sql[] = $sql;
        }

        return $sql;
    };
    add_filter('query', $observe, PHP_INT_MAX);
    $before = $wpdb->num_queries;
    $started = hrtime(true);
    try {
        $query = new WP_Query($arguments);
        $elapsed = (hrtime(true) - $started) / 1000000;
        $queries = $wpdb->num_queries - $before;
    } finally {
        remove_filter('query', $observe, PHP_INT_MAX);
    }

    return [
        'elapsed_ms' => $elapsed,
        'queries' => $queries,
        'results' => [
            'ids' => array_map(static fn($post): int => $post instanceof WP_Post ? $post->ID : (int) $post, $query->posts),
            'total' => (int) $query->found_posts,
            'pages' => (int) $query->max_num_pages,
        ],
        'backend' => str_contains($query->request, 'AS corsivo_language_index') ? 'native_taxonomy_projection' : 'relationship_map',
        'select_sql' => $query->request,
        'count_sql' => $count_sql,
    ];
}

function index_benchmark_variants(array $variants, int $iterations, int $matching): array
{
    global $wpdb;

    $samples = [];
    $reference = null;
    foreach ($variants as $name => $arguments) {
        $samples[$name] = ['cold_ms' => [], 'warm_ms' => [], 'cold_queries' => [], 'warm_queries' => [], 'sample' => index_benchmark_measure($arguments)];
    }
    $names = array_keys($variants);
    foreach (range(0, $iterations - 1) as $iteration) {
        $offset = $iteration % count($names);
        $order = array_merge(array_slice($names, $offset), array_slice($names, 0, $offset));
        foreach ($order as $name) {
            $arguments = $variants[$name];
            wp_cache_flush();
            Corsivo\Multilingual\get_settings();
            $cold = index_benchmark_measure($arguments);
            $warm = index_benchmark_measure($arguments);
            $reference ??= $cold['results'];
            $page = max(1, (int) ($arguments['paged'] ?? 1));
            $rows = min($arguments['posts_per_page'], max(0, $matching - ($page - 1) * $arguments['posts_per_page']));
            $total = empty($arguments['no_found_rows']) && $rows > 0 ? $matching : 0;
            if ($cold['results'] !== $reference || $warm['results'] !== $reference || $warm['queries'] !== 0
                || count($cold['results']['ids']) !== $rows || $cold['results']['total'] !== $total
                || $cold['results']['pages'] !== (int) ceil($total / $arguments['posts_per_page'])) {
                throw new RuntimeException('Index benchmark parity, pagination or warm-cache assertion failed: ' . $name . '/' . $iteration);
            }
            $samples[$name]['cold_ms'][] = $cold['elapsed_ms'];
            $samples[$name]['warm_ms'][] = $warm['elapsed_ms'];
            $samples[$name]['cold_queries'][] = $cold['queries'];
            $samples[$name]['warm_queries'][] = $warm['queries'];
        }
    }

    $report = [];
    foreach ($samples as $name => $sample) {
        $example = $sample['sample'];
        $report[$name] = [
            'backend' => $example['backend'],
            'object_cache_cold_ms' => ['median' => index_benchmark_percentile($sample['cold_ms'], .5), 'p95' => index_benchmark_percentile($sample['cold_ms'], .95)],
            'object_cache_warm_ms' => ['median' => index_benchmark_percentile($sample['warm_ms'], .5), 'p95' => index_benchmark_percentile($sample['warm_ms'], .95)],
            'cold_queries' => ['min' => min($sample['cold_queries']), 'max' => max($sample['cold_queries'])],
            'warm_queries_max' => max($sample['warm_queries']),
            'results' => $example['results'],
            'select_sql' => $example['select_sql'],
            'count_sql' => $example['count_sql'],
            'select_explain' => $wpdb->get_results('EXPLAIN ' . $example['select_sql'], ARRAY_A),
        ];
    }

    return $report;
}

function index_benchmark_write(callable $operation, array &$samples, string $name)
{
    global $wpdb;

    wp_cache_flush();
    Corsivo\Multilingual\get_settings();
    $before = $wpdb->num_queries;
    $started = hrtime(true);
    $result = $operation();
    $elapsed = (hrtime(true) - $started) / 1000000;
    $queries = $wpdb->num_queries - $before;
    if (is_wp_error($result) || !$result || (Corsivo\Multilingual\language_index_enabled() && !Corsivo\Multilingual\language_index_ready())) {
        throw new RuntimeException('Write benchmark failed or left an unready index: ' . $name . (is_wp_error($result) ? ' ' . $result->get_error_message() : ''));
    }
    $samples[$name]['elapsed_ms'][] = $elapsed;
    $samples[$name]['queries'][] = $queries;

    return $result;
}

global $wpdb;
if (($args[2] ?? '') === 'innodb') {
    foreach ([$wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_relationships, $wpdb->term_taxonomy, Corsivo\Multilingual\relationship_table()] as $table) {
        if ($wpdb->query("ALTER TABLE {$table} ENGINE=InnoDB") === false) {
            throw new RuntimeException('The isolated benchmark storage engine could not be configured.');
        }
    }
}
$post_count = isset($args[0]) ? (int) $args[0] : 10000;
$iterations = isset($args[1]) ? (int) $args[1] : 7;
if ($post_count < 1000 || $post_count > 100000 || $post_count % 2 || $iterations < 1 || $iterations > 25) {
    throw new RuntimeException('Use an even post count between 1000 and 100000, with 1 to 25 iterations.');
}
register_post_type('cm_benchmark', ['public' => false, 'supports' => ['title']]);
register_taxonomy('cm_benchmark_topic', 'cm_benchmark', ['public' => false]);
$existing = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s", 'cm_benchmark', 'publish'));
if ($existing !== $post_count) {
    throw new RuntimeException('Seed the existing tests/benchmark.php dataset first; this benchmark never replaces that dataset.');
}
$topic = term_exists('selected', 'cm_benchmark_topic');
if (!$topic) {
    throw new RuntimeException('The existing benchmark topic fixture is missing.');
}
$topic_id = (int) $topic['term_id'];
$settings = Corsivo\Multilingual\get_settings();
$configured = Corsivo\Multilingual\update_settings(['post_types' => array_values(array_unique(array_merge($settings['post_types'], ['cm_benchmark'])))]);
if (is_wp_error($configured)) {
    throw new RuntimeException($configured->get_error_message());
}

$build_started = hrtime(true);
$build_queries = $wpdb->num_queries;
$batches = 0;
index_benchmark_enable_projection(true);
Corsivo\Multilingual\initialize_language_index();
while (!Corsivo\Multilingual\language_index_ready()) {
    $state = Corsivo\Multilingual\rebuild_language_index(500);
    if (is_wp_error($state) || ++$batches > 1000) {
        throw new RuntimeException(is_wp_error($state) ? $state->get_error_message() : 'Index rebuild exceeded its safety bound.');
    }
}
$build = ['batches' => $batches, 'elapsed_ms' => round((hrtime(true) - $build_started) / 1000000, 3), 'queries' => $wpdb->num_queries - $build_queries];
$engines = [];
foreach ([$wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_relationships, $wpdb->term_taxonomy, Corsivo\Multilingual\relationship_table()] as $table) {
    $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
    $engines[$table] = $status['Engine'] ?? 'unknown';
    $wpdb->get_results('ANALYZE TABLE ' . $table);
}

$base = ['post_type' => 'cm_benchmark', 'post_status' => 'publish', 'posts_per_page' => 20, 'fields' => 'ids', 'orderby' => ['date' => 'DESC', 'ID' => 'DESC'], 'ignore_sticky_posts' => true];
$last_page = (int) ceil(($post_count / 2) / 20);
$scenarios = [
    'first_page' => [],
    'first_page_posts' => ['fields' => ''],
    'page_15' => ['paged' => 15],
    'last_page' => ['paged' => $last_page],
    'beyond_last_page' => ['paged' => $last_page + 1],
    'list_without_total' => ['no_found_rows' => true],
    'topic_and_meta_order' => ['tax_query' => [['taxonomy' => 'cm_benchmark_topic', 'field' => 'term_id', 'terms' => [$topic_id]]], 'meta_key' => 'cm_score', 'orderby' => ['meta_value_num' => 'ASC', 'ID' => 'DESC']],
];
$measurements = [];
foreach ($scenarios as $name => $arguments) {
    foreach (['en', 'it'] as $language) {
        $common = array_merge($base, $arguments, ['corsivo_language' => $language]);
        $variants = [
            'map_native' => array_merge($common, ['corsivo_language_index' => false, 'corsivo_separate_count' => false]),
            'map_separate_count' => array_merge($common, ['corsivo_language_index' => false, 'corsivo_separate_count' => true]),
            'index_native' => array_merge($common, ['corsivo_language_index' => true, 'corsivo_separate_count' => false]),
            'production_auto' => $common,
        ];
        $matching = $name === 'topic_and_meta_order' ? (int) floor($post_count / 4) : $post_count / 2;
        $measurements[$name . '_' . $language] = index_benchmark_variants($variants, $iterations, $matching);
    }
}

$writes = [];
foreach (['experimental_projection' => true, 'default_table_core' => false] as $mode => $enabled) {
    index_benchmark_enable_projection($enabled);
    $write_samples = [];
    $write_posts = [];
    $write_prefix = 'Index write ' . wp_generate_uuid4();
    try {
        foreach (range(1, $iterations) as $iteration) {
            $italian = $write_posts[] = index_benchmark_write(static fn() => Corsivo\Multilingual\insert_post(['post_type' => 'cm_benchmark', 'post_status' => 'publish', 'post_title' => $write_prefix . ' IT ' . $iteration], 'it'), $write_samples, 'create_it');
            $english = $write_posts[] = index_benchmark_write(static fn() => Corsivo\Multilingual\insert_post(['post_type' => 'cm_benchmark', 'post_status' => 'publish', 'post_title' => $write_prefix . ' EN ' . $iteration], 'en'), $write_samples, 'create_en');
            index_benchmark_write(static fn() => wp_update_post(['ID' => $italian, 'post_title' => $write_prefix . ' edited ' . $iteration], true), $write_samples, 'update_title');
            index_benchmark_write(static fn() => Corsivo\Multilingual\assign_language('post', $italian, 'en'), $write_samples, 'change_language');
            index_benchmark_write(static fn() => wp_delete_post($italian, true), $write_samples, 'delete');
            index_benchmark_write(static fn() => wp_delete_post($english, true), $write_samples, 'delete');
        }
    } finally {
        foreach ($write_posts as $post_id) {
            if (get_post($post_id)) {
                wp_delete_post($post_id, true);
            }
        }
    }
    foreach ($write_samples as $name => $samples) {
        $writes[$mode][$name] = ['elapsed_ms' => ['median' => index_benchmark_percentile($samples['elapsed_ms'], .5), 'p95' => index_benchmark_percentile($samples['elapsed_ms'], .95)], 'queries' => ['min' => min($samples['queries']), 'max' => max($samples['queries'])]];
    }
}
$report = [
    'wordpress' => get_bloginfo('version'), 'php' => PHP_VERSION, 'database' => $wpdb->get_var('SELECT VERSION()'),
    'table_engines' => $engines, 'posts' => $post_count, 'iterations_per_case' => $iterations,
    'measurement' => 'Actual plugin WP_Query paths, warm database buffers with cold/warm object caches. Not frontend TTFB, not a WPML comparison. Engine metadata is part of this result; older MyISAM runs are not directly comparable.',
    'method' => 'Four variants rotate order per iteration; IDs/totals/pages match on every execution and warm queries execute zero SQL. Settings are primed outside each timer. Only index_native explicitly enables the taxonomy experiment; production_auto uses the actual default map and native WordPress count. index_native honors the map-only guard for no_found_rows. Writes compare actual default operation with the optional projection enabled. Experiment switches and taxonomy registration happen outside read timers.',
    'index_build' => $build, 'scenarios' => $measurements, 'writes' => $writes, 'timestamp' => gmdate('c'),
];
$path = dirname(untrailingslashit(ABSPATH)) . '/benchmark-index-' . $post_count . '.json';
file_put_contents($path, wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo wp_json_encode(['report' => $path, 'table_engines' => $engines, 'index_build' => $build, 'scenarios' => array_map(static fn($variants) => array_map(static fn($variant) => ['backend' => $variant['backend'], 'cold_ms' => $variant['object_cache_cold_ms']['median'], 'warm_sql' => $variant['warm_queries_max']], $variants), $measurements), 'writes' => $writes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
