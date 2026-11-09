<?php

use function Corsivo\Multilingual\get_settings;
use function Corsivo\Multilingual\update_settings;
use function Corsivo\Multilingual\get_language_url;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\insert_term;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'CORSIVO_MULTILINGUAL_TEST_RUNTIME' ) || ! CORSIVO_MULTILINGUAL_TEST_RUNTIME || ! str_starts_with( DB_NAME, 'corsivo_multilingual_phase1_' ) || $GLOBALS['wpdb']->prefix !== 'cmtest_' ) {
	throw new RuntimeException( 'An isolated Corsivo test runtime is required.' );
}

$original = get_settings();
$front = get_option( 'show_on_front' );
$front_page = (int) get_option( 'page_on_front' );
$posts_page = (int) get_option( 'page_for_posts' );
$posts = $terms = $checks = array();
$valid = static function ( $result ) {
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_code() . ': ' . $result->get_error_message() );
	}
	return $result;
};
$check = static function ( $actual, $expected, $label ) use ( &$checks ) {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label . ': expected ' . wp_json_encode( $expected ) . ', received ' . wp_json_encode( $actual ) );
	}
	$checks[] = $label;
};
$request = static function ( string $path, int $status, ?int $id = null, ?string $location = null, string $host = '127.0.0.1:8878' ) use ( $check ) {
	file_put_contents( CORSIVO_MULTILINGUAL_TEST_CACHE, serialize( $GLOBALS['wp_object_cache']->cache ), LOCK_EX );
	$curl = curl_init( 'http://127.0.0.1:8878/site' . $path );
	curl_setopt_array( $curl, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array( 'Host: ' . $host ) ) );
	$body = curl_exec( $curl );
	if ( curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) !== $status ) {
		throw new RuntimeException( $host . $path . ' expected ' . $status . ' received ' . curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) . ' body ' . $body . ' relevant rules ' . wp_json_encode( array_filter( get_option( 'rewrite_rules' ), static fn( $rule ) => str_contains( $rule, 'topics' ), ARRAY_FILTER_USE_KEY ) ) );
	}
	$check( curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ), $status, $host . $path . ' HTTP status' );
	if ( null !== $location ) {
		$check( curl_getinfo( $curl, CURLINFO_REDIRECT_URL ), $location, $path . ' redirect' );
	}
	if ( null !== $id ) {
		$check( json_decode( $body, true )['id'] ?? null, $id, $host . $path . ' object' );
	}
	curl_close( $curl );
};

try {
	wp_cache_flush();
	$valid( update_settings( array( 'url_mode' => 'directory', 'prefix_default' => false, 'translated_bases' => array() ) ) );
	update_option( 'show_on_front', 'posts' );
	$posts['it'] = $valid( insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'URL IT', 'post_name' => 'cm-url-team' ), 'it' ) );
	$posts['en'] = $valid( insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'URL EN', 'post_name' => 'cm-url-team' ), 'en', get_relationship( 'post', $posts['it'] )['translation_group'] ) );
	$terms['it'] = $valid( insert_term( 'CM URL News', 'category', 'it', null, array( 'slug' => 'cm-url-news' ) ) )['term_id'];
	$terms['en'] = $valid( insert_term( 'CM URL News', 'category', 'en', get_relationship( 'term', $terms['it'] )['translation_group'], array( 'slug' => 'cm-url-news' ) ) )['term_id'];
	$posts['article_it'] = $valid( insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'URL article IT' ), 'it' ) );
	$posts['article_en'] = $valid( insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'URL article EN' ), 'en' ) );
	wp_set_post_terms( $posts['article_it'], array( $terms['it'] ), 'category' );
	wp_set_post_terms( $posts['article_en'], array( $terms['en'] ), 'category' );
	$base = 'http://127.0.0.1:8878/site';
	$check( get_language_url( $base . '/cm-url-team/?x=1#section', 'en' ), $base . '/en/cm-url-team/?x=1#section', 'Directory keeps query and fragment' );
	$check( get_language_url( 'https://external.test/path', 'en' ), 'https://external.test/path', 'External URLs stay untouched' );
	$request( '/cm-url-team/', 200, $posts['it'] );
	$request( '/en/cm-url-team/', 200, $posts['en'] );
	$valid( update_settings( array( 'post_types' => array_values( array_diff( $original['post_types'], array( 'page' ) ) ) ) ) );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', $posts['it'] );
	update_option( 'page_for_posts', $posts['en'] );
	$check( Corsivo\Multilingual\with_language( 'en', static fn() => (int) get_option( 'page_on_front' ) ), $posts['it'], 'A shared homepage retains its native ID when pages are not translatable' );
	$check( Corsivo\Multilingual\with_language( 'it', static fn() => (int) get_option( 'page_for_posts' ) ), $posts['en'], 'A shared posts page retains its native ID when pages are not translatable' );
	$request( '/en/', 200, $posts['it'] );
	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', $front_page );
	update_option( 'page_for_posts', $posts_page );
	$valid( update_settings( array( 'post_types' => $original['post_types'] ) ) );
	$valid( update_settings( array( 'translated_bases' => array( 'it' => array( 'category' => 'categoria' ), 'en' => array( 'category' => 'topics' ) ) ) ) );
	$check( get_term_link( $terms['en'] ), $base . '/en/topics/cm-url-news/', 'Translated category permalink' );
	$request( '/en/topics/cm-url-news/', 200, $terms['en'] );
	$request( '/categoria/cm-url-news/', 200, $terms['it'] );
	$request( '/en/category/cm-url-news/', 301, null, $base . '/en/topics/cm-url-news/' );
	$cpt_settings = get_settings();
	$valid( register_post_type( 'cm_url_book', array( 'public' => true, 'rewrite' => array( 'slug' => 'cm-url-book', 'with_front' => false ), 'has_archive' => 'cm-url-library' ) ) );
	$cpt_bases = $cpt_settings['translated_bases'];
	$cpt_bases['en']['post_type:cm_url_book'] = 'cm-url-volume';
	$cpt_bases['en']['post_type_archive:cm_url_book'] = 'cm-url-catalog';
	$valid( update_settings( array( 'translated_bases' => $cpt_bases ) ) );
	$check( Corsivo\Multilingual\native_route_bases()['post_type_archive:cm_url_book'] ?? null, 'cm-url-library', 'Custom archive bases are available to language settings' );
	$check( Corsivo\Multilingual\with_language( 'en', static fn() => get_post_type_archive_link( 'cm_url_book' ) ), $base . '/en/cm-url-catalog/', 'Custom archive links use their separate translated base' );
	$check( get_language_url( $base . '/en/cm-url-catalog/page/2/', 'it' ), $base . '/cm-url-library/page/2/', 'Custom archive language switching preserves pagination' );
	$archive_rules = Corsivo\Multilingual\language_rewrite_rules( array( 'cm-url-library/?$' => 'index.php?post_type=cm_url_book' ) );
	$check( $archive_rules['en/cm-url-catalog/?$'] ?? null, 'index.php?post_type=cm_url_book', 'Translated custom archive rewrite resolves the original post type' );
	$valid( update_settings( $cpt_settings ) );
	unregister_post_type( 'cm_url_book' );
	$valid( update_settings( array( 'url_mode' => 'query' ) ) );
	$check( get_permalink( $posts['en'] ), $base . '/cm-url-team/?lang=en', 'Query language permalink' );
	$request( '/cm-url-team/?lang=en', 200, $posts['en'] );
	$request( '/cm-url-team/', 200, $posts['it'] );
	$request( '/cm-url-team/?lang=unknown', 404 );
	$request( '/cm-url-team/?lang=it', 301, null, $base . '/cm-url-team/' );
	$request( '/topics/cm-url-news/?lang=en', 200, $terms['en'] );
	$valid( update_settings( array( 'prefix_default' => true ) ) );
	$request( '/cm-url-team/', 301, null, $base . '/cm-url-team/?lang=it' );
	$domains = array();
	foreach ( array_keys( get_settings()['languages'] ) as $language ) {
		$domains[ $language ] = 'http://' . $language . '.example.test:8878/site';
	}
	$valid( update_settings( array( 'url_mode' => 'domain', 'domains' => $domains, 'prefix_default' => false ) ) );
	$check( get_permalink( $posts['en'] ), $domains['en'] . '/cm-url-team/', 'Domain language permalink' );
	$check( get_language_url( $domains['en'] . '/topics/cm-url-news/', 'it' ), $domains['it'] . '/categoria/cm-url-news/', 'Domain and translated base switch together' );
	$request( '/cm-url-team/', 200, $posts['en'], null, 'en.example.test:8878' );
	$request( '/cm-url-team/', 200, $posts['it'], null, 'it.example.test:8878' );
	$request( '/topics/cm-url-news/', 200, $terms['en'], null, 'en.example.test:8878' );
	$request( '/cm-url-team/', 301, null, $domains['it'] . '/cm-url-team/' );
	$check( is_wp_error( update_settings( array( 'domains' => array_merge( $domains, array( 'en' => 'http://user@en.example.test:8878/site' ) ) ) ) ), true, 'Domain credentials are rejected' );
	$check( is_wp_error( update_settings( array( 'language_parameter' => 'p' ) ) ), true, 'Core query parameter collisions are rejected' );
	$sitemap = new WP_Sitemaps_Posts();
	$entries = $sitemap->get_url_list( 1, 'page' );
	$urls = array_column( $entries, 'loc' );
	$check( in_array( get_permalink( $posts['it'] ), $urls, true ) && in_array( get_permalink( $posts['en'] ), $urls, true ), true, 'Core sitemap contains both languages and their domains' );
	echo '@@CM_URL_REPORT@@' . wp_json_encode( array( 'passed' => count( $checks ), 'checks' => $checks ) ) . "\n";
} finally {
	foreach ( $posts as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $terms as $id ) {
		wp_delete_term( $id, 'category' );
	}
	update_settings( $original );
	if ( post_type_exists( 'cm_url_book' ) ) {
		unregister_post_type( 'cm_url_book' );
	}
	update_option( 'show_on_front', $front );
	update_option( 'page_on_front', $front_page );
	update_option( 'page_for_posts', $posts_page );
}
