<?php

use function Corsivo\Multilingual\assign_language;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\get_translations;
use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\insert_term;
use function Corsivo\Multilingual\prime_relationships;
use function Corsivo\Multilingual\update_settings;
use function Corsivo\Multilingual\with_language;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'CORSIVO_MULTILINGUAL_TEST_RUNTIME' ) || ! CORSIVO_MULTILINGUAL_TEST_RUNTIME || ! str_starts_with( DB_NAME, 'corsivo_multilingual_phase1_' ) || $GLOBALS['wpdb']->prefix !== 'cmtest_' ) {
	throw new RuntimeException( 'An isolated Corsivo test runtime is required.' );
}

$GLOBALS['corsivo_phase1_checks'] = array();

function check( $actual, $expected, string $label ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label . ': expected ' . wp_json_encode( $expected ) . ', received ' . wp_json_encode( $actual ) );
	}
	$GLOBALS['corsivo_phase1_checks'][] = $label;
}

function valid_result( $result ) {
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_code() . ': ' . $result->get_error_message() );
	}
	return $result;
}

function fixture_post( string $name, string $language, string $slug, string $post_type = 'page', int $parent = 0, ?string $group = null, string $status = 'publish' ): int {
	return valid_result( insert_post( array( 'post_title' => 'Phase 1 ' . $name, 'post_name' => $slug, 'post_type' => $post_type, 'post_status' => $status, 'post_parent' => $parent, 'post_content' => '<!-- wp:paragraph --><p>' . $name . '</p><!-- /wp:paragraph -->' ), $language, $group ) );
}

function query_ids( array $arguments ): array {
	$query = new WP_Query( array_merge( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ), $arguments ) );
	return array_map( 'intval', $query->posts );
}

function group_for( string $type, int $id ): string {
	return get_relationship( $type, $id )['translation_group'];
}

$mode = $args[0] ?? 'seed';
$fixture = get_option( 'corsivo_phase1_fixture', array() );

if ( 'configure' === $mode ) {
	update_option( 'permalink_structure', '/%postname%/' );
	switch_theme( 'phase1' );
	valid_result( update_settings( array( 'url_mode' => 'directory', 'language_parameter' => 'lang', 'domains' => array(), 'translated_bases' => array(), 'prefix_default' => false ) ) );
} elseif ( 'seed' === $mode ) {
	wp_cache_flush();
	foreach ( get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true ) ) as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
		foreach ( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'corsivo_language' => 'all' ) ) as $term ) {
			if ( (int) get_option( 'default_category' ) !== $term->term_id ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
		}
	}
	valid_result( update_settings( array( 'languages' => array( 'it' => array( 'locale' => 'it_IT', 'name' => 'Italiano' ), 'en' => array( 'locale' => 'en_US', 'name' => 'English' ), 'fr' => array( 'locale' => 'fr_FR', 'name' => 'Français' ) ), 'default_language' => 'it', 'prefix_default' => false ) ) );
	update_option( 'permalink_structure', '/%postname%/' );
	update_option( 'posts_per_page', 3 );
	switch_theme( 'phase1' );
	flush_rewrite_rules( false );
	$fixture = array();
	$fixture['team_it'] = fixture_post( 'Team IT', 'it', 'team' );
	$fixture['team_en'] = fixture_post( 'Team EN', 'en', 'team', 'page', 0, group_for( 'post', $fixture['team_it'] ) );
	$fixture['child_it'] = fixture_post( 'People IT', 'it', 'people', 'page', $fixture['team_it'] );
	$fixture['child_en'] = fixture_post( 'People EN', 'en', 'people', 'page', $fixture['team_en'], group_for( 'post', $fixture['child_it'] ) );
	$fixture['solo_it'] = fixture_post( 'Solo IT', 'it', 'solo' );
	$fixture['draft_en'] = fixture_post( 'Draft EN', 'en', 'draft-only', 'page', 0, null, 'draft' );
	$fixture['news_it'] = valid_result( insert_term( 'News', 'category', 'it', null, array( 'slug' => 'news' ) ) )['term_id'];
	$fixture['news_en'] = valid_result( insert_term( 'News', 'category', 'en', group_for( 'term', $fixture['news_it'] ), array( 'slug' => 'news' ) ) )['term_id'];
	$fixture['local_it'] = valid_result( insert_term( 'Local', 'category', 'it', null, array( 'slug' => 'local', 'parent' => $fixture['news_it'] ) ) )['term_id'];
	$fixture['local_en'] = valid_result( insert_term( 'Local', 'category', 'en', group_for( 'term', $fixture['local_it'] ), array( 'slug' => 'local', 'parent' => $fixture['news_en'] ) ) )['term_id'];
	$fixture['posts_it'] = array();
	$fixture['posts_en'] = array();
	foreach ( range( 1, 8 ) as $position ) {
		$italian = fixture_post( 'Article ' . $position . ' IT', 'it', 'article-' . $position, 'post' );
		$english = fixture_post( 'Article ' . $position . ' EN', 'en', 'article-' . $position, 'post', 0, group_for( 'post', $italian ) );
		wp_set_post_terms( $italian, array( $fixture['news_it'], $fixture['local_it'] ), 'category' );
		wp_set_post_terms( $english, array( $fixture['news_en'], $fixture['local_en'] ), 'category' );
		$fixture['posts_it'][] = $italian;
		$fixture['posts_en'][] = $english;
	}
	$fixture['legacy'] = wp_insert_post( array( 'post_title' => 'Legacy article', 'post_name' => 'legacy', 'post_type' => 'post', 'post_status' => 'publish' ) );
	Corsivo\Multilingual\delete_relationship( 'post', $fixture['legacy'] );
	with_language( 'en', fn() => wp_update_post( array( 'ID' => $fixture['legacy'], 'post_title' => 'Edited legacy article' ) ) );
	check( Corsivo\Multilingual\object_language( 'post', $fixture['legacy'] ), 'it', 'Editing legacy content in another context preserves its default language' );
	Corsivo\Multilingual\delete_relationship( 'post', $fixture['legacy'] );
	$fixture['missing_cache'] = fixture_post( 'New later', 'it', 'new-later' );
	update_option( 'corsivo_phase1_fixture', $fixture, false );
	check( get_post_field( 'post_name', $fixture['team_en'] ), 'team', 'Published translated pages retain identical slugs' );
	check( get_post_field( 'post_name', $fixture['child_en'] ), 'people', 'Nested translated pages retain identical slugs' );
	check( get_post_field( 'post_name', $fixture['posts_en'][0] ), 'article-1', 'Published translated posts retain identical slugs' );
	check( get_term( $fixture['news_en'], 'category' )->slug, 'news', 'Translated categories retain identical slugs' );
	check( $fixture['news_it'] !== $fixture['news_en'], true, 'Translated categories remain distinct native terms' );
	$duplicate = fixture_post( 'Duplicate EN', 'en', 'team' );
	check( get_post_field( 'post_name', $duplicate ), 'team-2', 'Duplicate slugs within one language remain unique' );
	wp_delete_post( $duplicate, true );
	$duplicate_group = assign_language( 'post', $fixture['solo_it'], 'en', group_for( 'post', $fixture['team_it'] ) );
	check( is_wp_error( $duplicate_group ), true, 'A translation group rejects a second member in the same language' );
	check( get_relationship( 'post', $fixture['solo_it'] )['language'], 'it', 'Rejected group writes preserve the original relationship' );
	check( query_ids( array( 'corsivo_language' => 'en' ) ), $fixture['posts_en'], 'English queries contain only English posts' );
	check( ( new WP_Query( array( 'name' => 'article-1', 'corsivo_language' => 'en' ) ) )->post->ID, $fixture['posts_en'][0], 'Native post-name queries are not mistaken for hierarchical pages' );
	$expected_italian = array_merge( $fixture['posts_it'], array( $fixture['legacy'] ) );
	check( query_ids( array( 'corsivo_language' => 'it' ) ), $expected_italian, 'Default language includes unassigned legacy content' );
	check( query_ids( array( 'corsivo_language' => 'xx' ) ), array(), 'Unknown explicit languages return no posts' );
	$paginated = new WP_Query( array( 'post_type' => 'post', 'corsivo_language' => 'en', 'posts_per_page' => 3, 'paged' => 2, 'orderby' => 'ID', 'order' => 'ASC' ) );
	check( (int) $paginated->found_posts, 8, 'Pagination counts are computed after language filtering' );
	check( array_map( 'intval', wp_list_pluck( $paginated->posts, 'ID' ) ), array_slice( $fixture['posts_en'], 3, 3 ), 'Pagination returns the correct translated slice' );
	$or_query = array( 'relation' => 'OR', array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( $fixture['news_it'] ) ), array( 'taxonomy' => 'category', 'field' => 'term_id', 'terms' => array( $fixture['news_en'] ) ) );
	check( query_ids( array( 'corsivo_language' => 'en', 'tax_query' => $or_query ) ), $fixture['posts_en'], 'Language filtering preserves OR taxonomy semantics' );
	$slug_query = array( array( 'taxonomy' => 'category', 'field' => 'slug', 'terms' => array( 'news' ) ) );
	check( with_language( 'it', fn() => query_ids( array( 'corsivo_language' => 'en', 'tax_query' => $slug_query ) ) ), $fixture['posts_en'], 'Taxonomy slug resolution follows explicit query language rather than surrounding context' );
	check( with_language( 'en', fn() => query_ids( array() ) ), $fixture['posts_en'], 'Secondary queries inherit the explicit request context' );
	check( count( with_language( 'en', fn() => query_ids( array( 'corsivo_language' => 'all' ) ) ) ), 17, 'Explicit all-language queries bypass language filtering' );
	check( array_map( 'intval', get_posts( array( 'fields' => 'ids', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'corsivo_language' => 'en' ) ) ), $fixture['posts_en'], 'Explicit language works with get_posts default suppress_filters' );
	check( count( with_language( 'en', fn() => get_posts( array( 'numberposts' => -1 ) ) ) ), 17, 'Implicit get_posts suppression remains respected' );
	check( ( new WP_Query( array( 'pagename' => 'team/people', 'corsivo_language' => 'en' ) ) )->post->ID, $fixture['child_en'], 'Direct hierarchical queries resolve the correct language before core lookup' );
	$english_terms = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'corsivo_language' => 'en', 'fields' => 'ids', 'orderby' => 'term_id' ) );
	check( array_map( 'intval', $english_terms ), array( $fixture['news_en'], $fixture['local_en'] ), 'Term queries isolate the requested language' );
	delete_option( 'category_children' );
	check( array_map( 'intval', get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'child_of' => $fixture['news_en'], 'corsivo_language' => 'en', 'fields' => 'ids' ) ) ), array( $fixture['local_en'] ), 'Hierarchical term queries work with a cold hierarchy cache' );
	check( array_map( 'intval', get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'child_of' => $fixture['news_it'], 'corsivo_language' => 'it', 'fields' => 'ids' ) ) ), array( $fixture['local_it'] ), 'The hierarchy cache remains valid for another language' );
	wp_cache_flush();
	$before = $GLOBALS['wpdb']->num_queries;
	prime_relationships( 'post', array_merge( $fixture['posts_it'], $fixture['posts_en'] ) );
	$prime_queries = $GLOBALS['wpdb']->num_queries - $before;
	$before = $GLOBALS['wpdb']->num_queries;
	foreach ( array_merge( $fixture['posts_it'], $fixture['posts_en'] ) as $post_id ) {
		get_relationship( 'post', $post_id );
	}
	check( $prime_queries, 1, 'Relationship prefetch uses one SQL query for the result set' );
	check( $GLOBALS['wpdb']->num_queries - $before, 0, 'Primed relationship reads do not cause per-post SQL queries' );
	$before = $GLOBALS['wpdb']->num_queries;
	get_relationship( 'post', $fixture['legacy'] );
	get_relationship( 'post', $fixture['legacy'] );
	check( $GLOBALS['wpdb']->num_queries - $before, 1, 'Missing relationships are cached' );
	check( get_relationship( 'post', $fixture['legacy'] ), null, 'Legacy content really has no language relationship' );
	$before_ids = query_ids( array( 'corsivo_language' => 'en' ) );
	$before_italian = query_ids( array( 'corsivo_language' => 'it' ) );
	valid_result( assign_language( 'post', $fixture['legacy'], 'en' ) );
	check( query_ids( array( 'corsivo_language' => 'en' ) ), array_merge( $before_ids, array( $fixture['legacy'] ) ), 'Changing language invalidates cached destination queries' );
	check( query_ids( array( 'corsivo_language' => 'it' ) ), $fixture['posts_it'], 'Changing language invalidates cached source queries' );
	valid_result( assign_language( 'post', $fixture['legacy'], 'it' ) );
	check( get_translations( 'post', $fixture['team_it'] )['en'], $fixture['team_en'], 'Translation groups return native object IDs' );
	check( get_permalink( $fixture['team_it'] ), home_url( '/team/' ), 'Primary language URLs omit the prefix when configured' );
	check( get_permalink( $fixture['team_en'] ), home_url( '/en/team/' ), 'Translated permalinks include their own language' );
	check( with_language( 'en', fn() => get_permalink( $fixture['team_it'] ) ), home_url( '/team/' ), 'Permalinks follow object language independently of request context' );
	check( valid_result( get_term_link( $fixture['local_en'], 'category' ) ), home_url( '/en/category/news/local/' ), 'Translated term permalinks preserve their ancestry' );
	$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
	$request->set_param( 'corsivo_language', 'en' );
	$request->set_param( 'per_page', 100 );
	$request->set_param( 'orderby', 'id' );
	$request->set_param( 'order', 'asc' );
	$response = rest_do_request( $request );
	check( $response->get_status(), 200, 'REST accepts explicit language collection parameters' );
	check( wp_list_pluck( $response->get_data(), 'id' ), $fixture['posts_en'], 'REST post collections filter before pagination' );
	$request = new WP_REST_Request( 'GET', '/wp/v2/categories' );
	$request->set_param( 'corsivo_language', 'en' );
	$request->set_param( 'orderby', 'id' );
	$request->set_param( 'order', 'asc' );
	$response = rest_do_request( $request );
	check( wp_list_pluck( $response->get_data(), 'id' ), array( $fixture['news_en'], $fixture['local_en'] ), 'REST term collections respect language' );
	$singular = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/pages/' . $fixture['team_it'] ) );
	check( $singular->get_data()['id'], $fixture['team_it'], 'REST resource IDs are never implicitly remapped' );
	check( wp_using_ext_object_cache(), true, 'The isolated runtime uses a persistent test object cache' );
	$updated_term = wp_update_term( $fixture['news_en'], 'category', array( 'description' => 'Updated without a language context' ) );
	check( is_wp_error( $updated_term ), false, 'Native updates can edit a translated term sharing its slug' );
	check( get_term( $fixture['news_en'], 'category' )->description, 'Updated without a language context', 'Native term updates preserve the correct object identity' );
	$occupied_term = valid_result( insert_term( 'Occupied', 'category', 'en', null, array( 'slug' => 'occupied' ) ) )['term_id'];
	check( is_wp_error( wp_update_term( $fixture['news_en'], 'category', array( 'slug' => 'occupied' ) ) ), true, 'Native term updates reject a slug already occupied in the same language' );
	$unscoped_terms = get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false, 'fields' => 'ids' ) );
	check( in_array( $fixture['news_it'], array_map( 'intval', $unscoped_terms ), true ), true, 'Failed term updates do not leak their language context into subsequent queries' );
	wp_delete_term( $occupied_term, 'category' );
	valid_result( wp_update_post( array( 'ID' => $fixture['child_it'], 'post_parent' => $fixture['team_en'] ), true ) );
	check( (int) get_post_field( 'post_parent', $fixture['child_it'] ), $fixture['team_it'], 'Native post updates cannot move a child to another language' );
	valid_result( wp_update_term( $fixture['local_it'], 'category', array( 'parent' => $fixture['news_en'] ) ) );
	check( (int) get_term( $fixture['local_it'], 'category' )->parent, $fixture['news_it'], 'Native term updates cannot move a child to another language' );
	check( is_wp_error( assign_language( 'post', $fixture['team_it'], 'fr' ) ), true, 'Changing a parent language cannot strand its existing children' );
	check( is_wp_error( assign_language( 'term', $fixture['news_it'], 'fr' ) ), true, 'Changing a category language cannot strand its existing children' );
	stick_post( $fixture['posts_it'][0] );
	stick_post( $fixture['posts_en'][0] );
	check( ( new WP_Query( array( 'corsivo_language' => 'xx', 'posts_per_page' => 3 ) ) )->posts, array(), 'Invalid languages cannot recover posts through native sticky promotion' );
	$sticky_query = with_language( 'it', fn() => new WP_Query( array( 'corsivo_language' => 'en', 'posts_per_page' => 3, 'orderby' => 'ID', 'order' => 'DESC' ) ) );
	$sticky_ids = array_map( 'intval', wp_list_pluck( $sticky_query->posts, 'ID' ) );
	check( array_diff( $sticky_ids, $fixture['posts_en'] ), array(), 'Sticky post retrieval cannot introduce another language' );
	check( $sticky_ids[0], $fixture['posts_en'][0], 'A translated sticky outside the first page is still promoted' );
	unstick_post( $fixture['posts_it'][0] );
	unstick_post( $fixture['posts_en'][0] );
	$conflicting_page = fixture_post( 'Prefix collision', 'it', 'de' );
	$languages = Corsivo\Multilingual\get_languages();
	$languages['de'] = array( 'locale' => 'de_DE', 'name' => 'Deutsch' );
	check( is_wp_error( update_settings( array( 'languages' => $languages ) ) ), true, 'A new language cannot hijack an existing root page URL' );
	check( isset( Corsivo\Multilingual\get_languages()['de'] ), false, 'Rejected language configuration leaves settings unchanged' );
	wp_delete_post( $conflicting_page, true );
	$reserved_page = fixture_post( 'Reserved page', 'it', 'en' );
	check( get_post_field( 'post_name', $reserved_page ) !== 'en', true, 'New root pages cannot claim a language prefix' );
	wp_delete_post( $reserved_page, true );
	$reserved_post = fixture_post( 'Reserved post', 'it', 'en', 'post' );
	check( get_post_field( 'post_name', $reserved_post ) !== 'en', true, 'New root posts cannot claim a language prefix' );
	wp_delete_post( $reserved_post, true );
	$fixture['cross_it'] = fixture_post( 'Cross type IT', 'it', 'cross-type' );
	$fixture['cross_en'] = fixture_post( 'Cross type EN', 'en', 'cross-type', 'post' );
	$fixture['posts_en'][] = $fixture['cross_en'];
	$fixture['front_it'] = fixture_post( 'Home IT', 'it', 'home' );
	$fixture['front_en'] = fixture_post( 'Home EN', 'en', 'home', 'page', 0, group_for( 'post', $fixture['front_it'] ) );
	$fixture['blog_it'] = fixture_post( 'Blog IT', 'it', 'blog' );
	$fixture['blog_en'] = fixture_post( 'Blog EN', 'en', 'blog', 'page', 0, group_for( 'post', $fixture['blog_it'] ) );
	wp_insert_comment( array( 'comment_post_ID' => $fixture['posts_it'][0], 'comment_content' => 'CM_COMMENT_IT', 'comment_approved' => 1, 'comment_author' => 'Italian reader' ) );
	wp_insert_comment( array( 'comment_post_ID' => $fixture['posts_en'][0], 'comment_content' => 'CM_COMMENT_EN', 'comment_approved' => 1, 'comment_author' => 'English reader' ) );
	update_option( 'corsivo_phase1_fixture', $fixture, false );
} elseif ( 'counts' === $mode ) {
	require __DIR__ . '/counts.php';
} elseif ( 'prefix-on' === $mode || 'prefix-off' === $mode ) {
	valid_result( update_settings( array( 'prefix_default' => 'prefix-on' === $mode ) ) );
} elseif ( 'move-language' === $mode ) {
	valid_result( assign_language( 'post', $fixture['missing_cache'], 'en' ) );
} elseif ( 'rename-parent' === $mode ) {
	valid_result( wp_update_post( array( 'ID' => $fixture['team_en'], 'post_name' => 'crew' ), true ) );
} elseif ( 'trash-parent' === $mode ) {
	wp_trash_post( $fixture['team_en'] );
} elseif ( 'restore-parent' === $mode ) {
	wp_untrash_post( $fixture['team_en'] );
	valid_result( wp_update_post( array( 'ID' => $fixture['team_en'], 'post_status' => 'publish' ), true ) );
} elseif ( 'static-front' === $mode ) {
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $fixture['front_it'] );
	update_option( 'page_for_posts', $fixture['blog_it'] );
	check( with_language( 'it', fn() => get_permalink( $fixture['front_en'] ) ), home_url( '/en/' ), 'Translated front page permalinks do not inherit the caller language' );
	$blog_query = with_language( 'it', fn() => new WP_Query( array( 'pagename' => 'blog', 'corsivo_language' => 'en' ) ) );
	check( $blog_query->is_posts_page, true, 'Explicit language resolves the translated posts page' );
	check( array_diff( wp_list_pluck( $blog_query->posts, 'ID' ), $fixture['posts_en'] ), array(), 'Translated posts page queries remain isolated in another context' );
} elseif ( 'posts-front' === $mode ) {
	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', 0 );
	update_option( 'page_for_posts', 0 );
} elseif ( 'warm-cache' === $mode ) {
	wp_cache_set( 'phase1_persistence', 'retained', 'corsivo_multilingual' );
	query_ids( array( 'corsivo_language' => 'en' ) );
} elseif ( 'verify-cache' === $mode ) {
	check( wp_cache_get( 'phase1_persistence', 'corsivo_multilingual' ), 'retained', 'Object cache values survive separate PHP processes' );
	$before = $GLOBALS['wpdb']->num_queries;
	query_ids( array( 'corsivo_language' => 'en' ) );
	check( $GLOBALS['wpdb']->num_queries - $before, 0, 'Warm native query results are reused across PHP processes without SQL' );
} else {
	throw new RuntimeException( 'Unknown test mode.' );
}

echo '@@CM_REPORT@@' . wp_json_encode( array( 'mode' => $mode, 'checks' => $GLOBALS['corsivo_phase1_checks'], 'fixture' => $fixture ) ) . "\n";
