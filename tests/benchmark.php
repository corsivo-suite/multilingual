<?php

use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\update_settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'CORSIVO_MULTILINGUAL_TEST_RUNTIME' ) || ! CORSIVO_MULTILINGUAL_TEST_RUNTIME || ! str_starts_with( DB_NAME, 'corsivo_multilingual_phase1_' ) || $GLOBALS['wpdb']->prefix !== 'cmtest_' ) {
	throw new RuntimeException( 'An isolated Corsivo test runtime is required.' );
}

register_post_type( 'cm_benchmark', array( 'public' => false, 'supports' => array( 'title' ) ) );
register_taxonomy( 'cm_benchmark_language', 'cm_benchmark', array( 'public' => false ) );
register_taxonomy( 'cm_benchmark_topic', 'cm_benchmark', array( 'public' => false ) );
$settings = Corsivo\Multilingual\get_settings();
$configured = update_settings( array( 'post_types' => array_unique( array_merge( $settings['post_types'], array( 'cm_benchmark' ) ) ) ) );
if ( is_wp_error( $configured ) ) {
	throw new RuntimeException( $configured->get_error_message() );
}

function percentile( array $samples, float $percentile ): float {
	sort( $samples );
	return round( $samples[ max( 0, (int) ceil( count( $samples ) * $percentile ) - 1 ) ], 3 );
}

function benchmark_query( array $arguments ): array {
	global $wpdb;
	$query = new WP_Query();
	$count_queries = array();
	$observe_count = static function ( string $sql ) use ( &$count_queries ): string {
		if ( preg_match( '/^\s*SELECT\s+(?:COUNT|FOUND_ROWS)\s*\(/i', $sql ) ) {
			$count_queries[] = $sql;
		}
		return $sql;
	};
	add_filter( 'query', $observe_count, PHP_INT_MAX );
	$before_queries = $wpdb->num_queries;
	$started = hrtime( true );
	try {
		$query->query( $arguments );
		$elapsed = ( hrtime( true ) - $started ) / 1000000;
		$query_count = $wpdb->num_queries - $before_queries;
	} finally {
		remove_filter( 'query', $observe_count, PHP_INT_MAX );
	}
	return array(
		'elapsed_ms' => $elapsed,
		'query_count' => $query_count,
		'results' => array(
			'ids' => array_map( static fn( $post ): int => $post instanceof WP_Post ? $post->ID : (int) $post, $query->posts ),
			'found_posts' => (int) $query->found_posts,
			'max_num_pages' => (int) $query->max_num_pages,
		),
		'select_sql' => $query->request,
		'count_queries' => $count_queries,
	);
}

function verify_benchmark_query( array $sample, array $arguments, int $matching_posts, string $label, bool $warm ): void {
	$page_size = (int) $arguments['posts_per_page'];
	$page = (int) ( $arguments['paged'] ?? 1 );
	$expected_rows = min( $page_size, max( 0, $matching_posts - ( $page - 1 ) * $page_size ) );
	$expects_total = empty( $arguments['no_found_rows'] ) && $expected_rows > 0;
	$expected_total = $expects_total ? $matching_posts : 0;
	if ( count( $sample['results']['ids'] ) !== $expected_rows || $sample['results']['found_posts'] !== $expected_total || $sample['results']['max_num_pages'] !== (int) ceil( $expected_total / $page_size ) ) {
		throw new RuntimeException( 'Unexpected pagination for ' . $label . ': ' . wp_json_encode( $sample['results'] ) );
	}
	if ( $warm ) {
		if ( 0 !== $sample['query_count'] || $sample['count_queries'] ) {
			throw new RuntimeException( 'A warm query executed SQL for ' . $label . ': ' . wp_json_encode( $sample ) );
		}
		return;
	}
	if ( count( $sample['count_queries'] ) !== ( $expects_total ? 1 : 0 ) ) {
		throw new RuntimeException( 'Unexpected count-query calls for ' . $label . ': ' . wp_json_encode( $sample['count_queries'] ) );
	}
	if ( $expects_total ) {
		$uses_native_total = str_contains( strtoupper( $sample['count_queries'][0] ), 'FOUND_ROWS' );
		$select_calculates_total = str_contains( strtoupper( $sample['select_sql'] ), 'SQL_CALC_FOUND_ROWS' );
		if ( $uses_native_total === $arguments['corsivo_separate_count'] || $select_calculates_total === $arguments['corsivo_separate_count'] ) {
			throw new RuntimeException( 'The requested count strategy was not used for ' . $label );
		}
		if ( $arguments['corsivo_separate_count'] && ! preg_match( '/\bCOUNT\s*\(/i', $sample['count_queries'][0] ) ) {
			throw new RuntimeException( 'The separate count query has no COUNT expression for ' . $label );
		}
	} elseif ( ! empty( $arguments['no_found_rows'] ) && str_contains( strtoupper( $sample['select_sql'] ), 'SQL_CALC_FOUND_ROWS' ) ) {
		throw new RuntimeException( 'A query without totals calculates found rows for ' . $label );
	}
}

function benchmark_variants( array $variants, int $iterations, int $matching_posts, string $scenario ): array {
	global $wpdb;
	$measurements = array();
	$reference = null;
	foreach ( $variants as $variant => $arguments ) {
		wp_cache_flush();
		Corsivo\Multilingual\get_settings();
		$sample = benchmark_query( $arguments );
		verify_benchmark_query( $sample, $arguments, $matching_posts, $scenario . '/' . $variant . '/prewarm', false );
		$measurements[ $variant ] = array( 'cold_ms' => array(), 'warm_ms' => array(), 'cold_queries' => array(), 'warm_queries' => array(), 'sample' => $sample );
	}
	$variant_names = array_keys( $variants );
	foreach ( range( 0, $iterations - 1 ) as $iteration ) {
		$offset = $iteration % count( $variant_names );
		$order = array_merge( array_slice( $variant_names, $offset ), array_slice( $variant_names, 0, $offset ) );
		foreach ( $order as $variant ) {
			$arguments = $variants[ $variant ];
			$label = $scenario . '/' . $variant . '/iteration-' . ( $iteration + 1 );
			wp_cache_flush();
			Corsivo\Multilingual\get_settings();
			$cold = benchmark_query( $arguments );
			$warm = benchmark_query( $arguments );
			verify_benchmark_query( $cold, $arguments, $matching_posts, $label . '/cold', false );
			verify_benchmark_query( $warm, $arguments, $matching_posts, $label . '/warm', true );
			$reference ??= $cold['results'];
			if ( $cold['results'] !== $reference || $warm['results'] !== $reference ) {
				throw new RuntimeException( 'Storage or count strategies returned different results for ' . $label );
			}
			$measurements[ $variant ]['cold_ms'][] = $cold['elapsed_ms'];
			$measurements[ $variant ]['warm_ms'][] = $warm['elapsed_ms'];
			$measurements[ $variant ]['cold_queries'][] = $cold['query_count'];
			$measurements[ $variant ]['warm_queries'][] = $warm['query_count'];
		}
	}
	foreach ( $measurements as $variant => $samples ) {
		$sample = $samples['sample'];
		$count_sql = $sample['count_queries'][0] ?? null;
		$measurements[ $variant ] = array(
			'object_cache_cold_ms' => array( 'median' => percentile( $samples['cold_ms'], 0.5 ), 'p95' => percentile( $samples['cold_ms'], 0.95 ) ),
			'object_cache_warm_ms' => array( 'median' => percentile( $samples['warm_ms'], 0.5 ), 'p95' => percentile( $samples['warm_ms'], 0.95 ) ),
			'cold_query_count_min' => min( $samples['cold_queries'] ),
			'cold_query_count_max' => max( $samples['cold_queries'] ),
			'warm_query_count_max' => max( $samples['warm_queries'] ),
			'results' => $sample['results'],
			'select_sql' => $sample['select_sql'],
			'select_explain' => $wpdb->get_results( 'EXPLAIN ' . $sample['select_sql'], ARRAY_A ),
			'count_sql' => $count_sql,
			'count_explain' => $count_sql && ! str_contains( strtoupper( $count_sql ), 'FOUND_ROWS' ) ? $wpdb->get_results( 'EXPLAIN ' . $count_sql, ARRAY_A ) : null,
		);
	}
	return $measurements;
}

$language_terms = array();
foreach ( array( 'it', 'en' ) as $language ) {
	$term = term_exists( $language, 'cm_benchmark_language' ) ?: wp_insert_term( $language, 'cm_benchmark_language' );
	$language_terms[ $language ] = (int) $term['term_taxonomy_id'];
}
$topic = term_exists( 'selected', 'cm_benchmark_topic' ) ?: wp_insert_term( 'selected', 'cm_benchmark_topic' );
$topic_id = (int) $topic['term_id'];
$post_count = isset( $args[0] ) ? (int) $args[0] : 10000;
$iterations = isset( $args[1] ) ? (int) $args[1] : 25;
if ( $post_count < 1000 || $post_count > 100000 || 0 !== $post_count % 2 ) {
	throw new RuntimeException( 'Use an even post count between 1000 and 100000.' );
}
if ( $iterations < 1 || $iterations > 100 ) {
	throw new RuntimeException( 'Use between 1 and 100 iterations per case.' );
}
$existing = new WP_Query( array( 'post_type' => 'cm_benchmark', 'posts_per_page' => -1, 'fields' => 'ids', 'corsivo_language' => 'all' ) );
if ( count( $existing->posts ) !== $post_count ) {
	foreach ( $existing->posts as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	wp_defer_term_counting( true );
	foreach ( range( 1, $post_count / 2 ) as $position ) {
		foreach ( array( 'it', 'en' ) as $language ) {
			$post_id = insert_post( array( 'post_type' => 'cm_benchmark', 'post_title' => 'Benchmark ' . $position, 'post_status' => 'publish', 'post_date' => gmdate( 'Y-m-d H:i:s', strtotime( '2025-01-01 UTC' ) + $position * 3600 ), 'meta_input' => array( 'cm_score' => $position % 13 ) ), $language );
			if ( is_wp_error( $post_id ) ) {
				throw new RuntimeException( $post_id->get_error_message() );
			}
			wp_set_object_terms( $post_id, $language, 'cm_benchmark_language' );
			if ( 0 === $position % 2 ) {
				wp_set_object_terms( $post_id, array( $topic_id ), 'cm_benchmark_topic' );
			}
		}
	}
	wp_defer_term_counting( false );
}

global $wpdb;
foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->term_taxonomy, Corsivo\Multilingual\relationship_table() ) as $table ) {
	$wpdb->get_results( 'ANALYZE TABLE `' . $table . '`' );
}

$base = array( 'post_type' => 'cm_benchmark', 'posts_per_page' => 20, 'fields' => 'ids', 'orderby' => array( 'date' => 'DESC', 'ID' => 'DESC' ) );
$last_page = (int) ceil( ( $post_count / 2 ) / $base['posts_per_page'] );
$scenarios = array(
	'first_page' => array(),
	'first_page_posts' => array( 'fields' => '' ),
	'page_15' => array( 'paged' => 15 ),
	'last_page' => array( 'paged' => $last_page ),
	'beyond_last_page' => array( 'paged' => $last_page + 1 ),
	'list_without_total' => array( 'no_found_rows' => true ),
	'topic_and_meta_order' => array( 'tax_query' => array( array( 'taxonomy' => 'cm_benchmark_topic', 'field' => 'term_id', 'terms' => array( $topic_id ) ) ), 'meta_key' => 'cm_score', 'orderby' => array( 'meta_value_num' => 'ASC', 'ID' => 'DESC' ) ),
);
$measurements = array();
foreach ( $scenarios as $name => $arguments ) {
	foreach ( array( 'en', 'it' ) as $language ) {
		$native_tax_query = $arguments['tax_query'] ?? array();
		$native_tax_query[] = array( 'taxonomy' => 'cm_benchmark_language', 'field' => 'term_taxonomy_id', 'terms' => array( $language_terms[ $language ] ), 'include_children' => false );
		$variants = array(
			'relationship_native' => array_merge( $base, $arguments, array( 'corsivo_language' => $language, 'corsivo_separate_count' => false ) ),
			'relationship_separate' => array_merge( $base, $arguments, array( 'corsivo_language' => $language, 'corsivo_separate_count' => true ) ),
			'taxonomy_native' => array_merge( $base, $arguments, array( 'corsivo_language' => 'all', 'tax_query' => $native_tax_query, 'corsivo_separate_count' => false ) ),
			'taxonomy_separate' => array_merge( $base, $arguments, array( 'corsivo_language' => 'all', 'tax_query' => $native_tax_query, 'corsivo_separate_count' => true ) ),
		);
		$matching_posts = 'topic_and_meta_order' === $name ? (int) floor( $post_count / 4 ) : $post_count / 2;
		$measurements[ $name . '_' . $language ] = array(
			'language' => $language,
			'arguments' => array_merge( $base, $arguments ),
			'variants' => benchmark_variants( $variants, $iterations, $matching_posts, $name . '/' . $language ),
			'identical_results' => true,
			'warm_queries_zero' => true,
		);
	}
}
$report = array(
	'wordpress' => get_bloginfo( 'version' ),
	'php' => PHP_VERSION,
	'database' => $GLOBALS['wpdb']->get_var( 'SELECT VERSION()' ),
	'posts' => $post_count,
	'languages' => 2,
	'iterations_per_case' => $iterations,
	'measurement' => 'WP_Query execution only, local database buffers warm, object cache cold/warm; not frontend TTFB and not a comparison with WPML. Default-language queries also support unassigned legacy content; benchmark posts are fully assigned.',
	'method' => 'ANALYZE TABLE before measurements. One unmeasured query per variant warms database buffers. The four variants are interleaved on each iteration, rotating their first position. Before each cold query the object cache is flushed and plugin settings loaded outside the timer; an identical warm query follows immediately. IDs, found_posts, max_num_pages and zero warm SQL are asserted for every measured execution. Empty pages retain native WordPress totals of zero. first_page_posts returns WP_Post objects with standard post/meta/term cache behavior; other scenarios return IDs. EXPLAIN is collected after timing.',
	'scenarios' => $measurements,
	'timestamp' => gmdate( 'c' ),
);
$report_path = dirname( untrailingslashit( ABSPATH ) ) . '/benchmark-counts-' . $post_count . '.json';
file_put_contents( $report_path, wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo wp_json_encode( array( 'report' => $report_path, 'posts' => $post_count, 'scenarios' => array_map( static fn( array $measurement ): array => array( 'variants' => array_map( static fn( array $variant ): array => $variant['object_cache_cold_ms'], $measurement['variants'] ), 'same_results' => $measurement['identical_results'], 'warm_queries_zero' => $measurement['warm_queries_zero'] ), $measurements ) ) ) . "\n";
