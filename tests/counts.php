<?php

if ( ! defined( 'CORSIVO_MULTILINGUAL_TEST_RUNTIME' ) || ! CORSIVO_MULTILINGUAL_TEST_RUNTIME || ! function_exists( 'check' ) ) {
	throw new RuntimeException( 'Run the isolated integration suite.' );
}

function counted_query( array $arguments ): array {
	wp_cache_flush();
	$query = new WP_Query();
	$count_sql = '';
	$split = false;
	$observe_count = static function ( $sql ) use ( &$count_sql ) {
		if ( preg_match( '/^SELECT\s+(?:COUNT\s*\(|FOUND_ROWS\s*\(|4\b)/i', $sql ) ) {
			$count_sql = $sql;
		}
		return $sql;
	};
	$observe_split = static function ( $sql, $observed ) use ( $query, &$split ) {
		if ( $observed === $query ) {
			$split = true;
		}
		return $sql;
	};
	add_filter( 'query', $observe_count, PHP_INT_MAX );
	add_filter( 'posts_request_ids', $observe_split, 0, 2 );
	try {
		$query->query( array_merge( array( 'post_type' => 'post', 'post_status' => 'publish', 'corsivo_language' => 'en', 'posts_per_page' => 3, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'ignore_sticky_posts' => true, 'corsivo_count_test' => true ), $arguments ) );
	} finally {
		remove_filter( 'query', $observe_count, PHP_INT_MAX );
		remove_filter( 'posts_request_ids', $observe_split, 0 );
	}
	$ids = 'ids' === $query->get( 'fields' ) ? $query->posts : wp_list_pluck( $query->posts, 'ID' );
	return array( 'query' => $query, 'ids' => array_map( 'intval', $ids ), 'total' => (int) $query->found_posts, 'pages' => (int) $query->max_num_pages, 'count_sql' => $count_sql, 'split' => $split );
}

function compare_count_strategy( array $arguments, string $label, bool $separated = true ): array {
	$native = counted_query( array_merge( $arguments, array( 'corsivo_separate_count' => false ) ) );
	$optimized = counted_query( array_merge( $arguments, array( 'corsivo_separate_count' => true ) ) );
	check( $optimized['ids'], $native['ids'], $label . ': IDs match' );
	check( array( $optimized['total'], $optimized['pages'] ), array( $native['total'], $native['pages'] ), $label . ': total and page count match' );
	if ( '' !== $native['count_sql'] ) {
		check( str_starts_with( $optimized['count_sql'], 'SELECT COUNT(' ), $separated, $label . ': count strategy is exercised' );
	} else {
		check( $optimized['count_sql'], '', $label . ': no unnecessary count runs' );
	}
	return $optimized;
}

$cases = array(
	'First page' => array(),
	'Default language' => array( 'corsivo_language' => 'it' ),
	'Later page' => array( 'paged' => 2 ),
	'Last page' => array( 'paged' => 3 ),
	'Past last page' => array( 'paged' => 100 ),
	'Offset' => array( 'offset' => 2 ),
	'Empty results' => array( 'post__in' => array( 0 ) ),
	'Without total' => array( 'no_found_rows' => true ),
	'Unpaginated' => array( 'posts_per_page' => -1 ),
	'Post objects' => array( 'fields' => '' ),
	'Parent mapping' => array( 'fields' => 'id=>parent' ),
	'Taxonomy OR' => array( 'tax_query' => array( 'relation' => 'OR', array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( $fixture['news_en'] ) ), array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( $fixture['local_en'] ) ) ) ),
);
foreach ( $cases as $label => $arguments ) {
	$result = compare_count_strategy( $arguments, $label );
	if ( 'Post objects' === $label ) {
		check( $result['split'], true, 'Native object queries retain the ID-first split' );
	}
}

$metadata_key = 'corsivo_count_fixture';
add_post_meta( $fixture['posts_en'][0], $metadata_key, 'matched' );
add_post_meta( $fixture['posts_en'][0], $metadata_key, 'matched' );
add_post_meta( $fixture['posts_en'][1], $metadata_key, 'matched' );
try {
	$meta_arguments = array( 'posts_per_page' => 1, 'meta_query' => array( array( 'key' => $metadata_key, 'value' => 'matched' ) ) );
	$meta_result = compare_count_strategy( $meta_arguments, 'Repeated matching metadata' );
	check( $meta_result['total'], 2, 'Multiple matching metadata rows count each grouped post once' );
	$before = counted_query( array_merge( $meta_arguments, array( 'corsivo_separate_count' => true ) ) );
	delete_post_meta( $fixture['posts_en'][1], $metadata_key );
	$after = new WP_Query( $before['query']->query );
	check( (int) $after->found_posts, 1, 'Metadata changes invalidate the cached separated count' );
} finally {
	delete_post_meta( $fixture['posts_en'][0], $metadata_key );
	delete_post_meta( $fixture['posts_en'][1], $metadata_key );
}

global $wpdb;
$customizations = array(
	'DISTINCT results' => array( 'posts_distinct', static fn() => 'DISTINCT', true ),
	'Custom grouping' => array( 'posts_groupby', static fn() => $wpdb->posts . '.ID, ' . $wpdb->posts . '.post_author', false ),
	'HAVING grouping' => array( 'posts_groupby', static fn() => $wpdb->posts . '.ID HAVING COUNT(*) > 0', false ),
	'Custom fields' => array( 'posts_fields', static fn() => $wpdb->posts . '.ID, ' . $wpdb->posts . '.post_title', false ),
	'Rewritten full SQL' => array( 'posts_request', static fn( $sql ) => $sql . ' /* custom request */', false ),
);
foreach ( $customizations as $label => [ $hook, $callback, $separated ] ) {
	add_filter( $hook, $callback, 25 );
	try {
		compare_count_strategy( array(), $label, $separated );
	} finally {
		remove_filter( $hook, $callback, 25 );
	}
}

$rewrite_ids = static fn( $sql ) => $sql . ' /* custom IDs */';
add_filter( 'posts_request_ids', $rewrite_ids, 25 );
try {
	compare_count_strategy( array( 'fields' => '' ), 'Rewritten ID SQL', false );
} finally {
	remove_filter( 'posts_request_ids', $rewrite_ids, 25 );
}

$disable_split = static fn() => false;
add_filter( 'split_the_query', $disable_split );
try {
	$unsplit = compare_count_strategy( array( 'fields' => '' ), 'Explicitly disabled ID split' );
	check( $unsplit['split'], false, 'Other plugins can still disable the ID-first split' );
} finally {
	remove_filter( 'split_the_query', $disable_split );
}

$adjust_count = static fn( $total ) => max( 0, $total - 1 );
add_filter( 'found_posts', $adjust_count );
try {
	compare_count_strategy( array(), 'Existing found_posts filter' );
} finally {
	remove_filter( 'found_posts', $adjust_count );
}

$replace_count = static fn() => 'SELECT 4';
add_filter( 'found_posts_query', $replace_count, 25 );
try {
	$custom_count = compare_count_strategy( array(), 'Existing found_posts_query filter', false );
	check( $custom_count['total'], 4, 'Custom count providers retain ownership of totals' );
} finally {
	remove_filter( 'found_posts_query', $replace_count, 25 );
}

$native_count_provider = static fn() => 'SELECT FOUND_ROWS() + 1';
add_filter( 'found_posts_query', $native_count_provider, 25 );
try {
	$custom_count = compare_count_strategy( array(), 'Count providers depending on FOUND_ROWS', false );
	check( $custom_count['total'], count( $fixture['posts_en'] ) + 1, 'Native FOUND_ROWS dependencies retain the full archive total' );
} finally {
	remove_filter( 'found_posts_query', $native_count_provider, 25 );
}

$late_where = static fn( $sql ) => str_replace( 'ORDER BY', 'AND ' . $wpdb->posts . '.ID <> ' . (int) $fixture['posts_en'][0] . ' ORDER BY', $sql );
foreach ( array( 'posts_request', 'posts_request_ids' ) as $hook ) {
	add_filter( $hook, $late_where, PHP_INT_MAX );
	try {
		$late = compare_count_strategy( array( 'fields' => '' ), 'Late WHERE change in ' . $hook, false );
		check( $late['total'], count( $fixture['posts_en'] ) - 1, 'Late WHERE changes preserve matching totals in ' . $hook );
	} finally {
		remove_filter( $hook, $late_where, PHP_INT_MAX );
	}
}

$warm = counted_query( array( 'corsivo_separate_count' => true ) );
$before_queries = $wpdb->num_queries;
$cached = new WP_Query( $warm['query']->query );
check( $wpdb->num_queries - $before_queries, 0, 'Cached IDs and separated totals require no SQL' );
check( (int) $cached->found_posts, $warm['total'], 'Native query cache retains the separated total' );

$counted_post = $fixture['cross_en'];
try {
	Corsivo\Multilingual\assign_language( 'post', $counted_post, 'fr' );
	$changed_language = new WP_Query( $warm['query']->query );
	check( (int) $changed_language->found_posts, $warm['total'] - 1, 'Language reassignment invalidates cached archive totals' );
} finally {
	Corsivo\Multilingual\assign_language( 'post', $counted_post, 'en' );
}
$warm = counted_query( array( 'corsivo_separate_count' => true ) );
try {
	wp_update_post( array( 'ID' => $counted_post, 'post_status' => 'draft' ) );
	$changed_status = new WP_Query( $warm['query']->query );
	check( (int) $changed_status->found_posts, $warm['total'] - 1, 'Publication changes invalidate cached archive totals' );
} finally {
	wp_update_post( array( 'ID' => $counted_post, 'post_status' => 'publish' ) );
}

$term_arguments = array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( $fixture['news_en'] ), 'include_children' => false ) ), 'corsivo_separate_count' => true );
$warm = counted_query( $term_arguments );
try {
	wp_remove_object_terms( $fixture['posts_en'][0], $fixture['news_en'], 'category' );
	$changed_term = new WP_Query( $warm['query']->query );
	check( (int) $changed_term->found_posts, $warm['total'] - 1, 'Term assignment changes invalidate cached archive totals' );
} finally {
	wp_set_post_terms( $fixture['posts_en'][0], array( $fixture['news_en'] ), 'category', true );
}

$reused = new WP_Query();
$reused->query( array( 'post_type' => 'post', 'corsivo_language' => 'en', 'corsivo_separate_count' => true, 'posts_per_page' => 3, 'fields' => 'ids' ) );
$reused->query( array( 'post_type' => 'post', 'corsivo_language' => 'en', 'corsivo_separate_count' => false, 'posts_per_page' => 2, 'fields' => 'ids' ) );
check( str_contains( $reused->request, 'SQL_CALC_FOUND_ROWS' ), true, 'Reusing a query instance clears the previous count strategy' );
check( (int) $reused->found_posts, count( $fixture['posts_en'] ), 'Reused query instances retain correct totals' );

$automatic = counted_query( array() );
check( $automatic['count_sql'], 'SELECT FOUND_ROWS()', 'Secondary-language first pages use the native count by default' );
$conservative_cases = array(
	'Default language with legacy support' => array( 'corsivo_language' => 'it' ),
	'Later archive pages' => array( 'paged' => 2 ),
	'Archive offsets' => array( 'offset' => 2 ),
	'Taxonomy archives' => array( 'tax_query' => array( array( 'taxonomy' => 'category', 'terms' => array( $fixture['news_en'] ) ) ) ),
	'Non-indexed ordering' => array( 'orderby' => 'title' ),
	'Search results' => array( 's' => 'Article' ),
);
foreach ( $conservative_cases as $label => $arguments ) {
	$automatic = counted_query( $arguments );
	check( $automatic['count_sql'], 'SELECT FOUND_ROWS()', $label . ' retain the native count automatically' );
}
