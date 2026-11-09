<?php

use function Corsivo\Multilingual\get_settings;
use function Corsivo\Multilingual\register_language_query_var;
use function Corsivo\Multilingual\validate_settings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'CORSIVO_MULTILINGUAL_TEST_RUNTIME' ) || ! CORSIVO_MULTILINGUAL_TEST_RUNTIME || ! str_starts_with( DB_NAME, 'corsivo_multilingual_phase1_' ) || $GLOBALS['wpdb']->prefix !== 'cmtest_' ) {
	throw new RuntimeException( 'An isolated Corsivo test runtime is required.' );
}

$settings = array_replace( get_settings(), array(
	'languages' => array( 'it' => array( 'locale' => 'it_IT', 'name' => 'Italiano' ), 'en' => array( 'locale' => 'en_US', 'name' => 'English' ) ),
	'default_language' => 'it',
	'url_mode' => 'query',
	'language_parameter' => 'lang',
	'domains' => array(),
	'translated_bases' => array(),
) );
$checks = array();
$check = static function ( $actual, $expected, string $label ) use ( &$checks ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label . ': expected ' . wp_json_encode( $expected ) . ', received ' . wp_json_encode( $actual ) );
	}
	$checks[] = $label;
};
$expect_error = static function ( array $changes, string $code, string $label ) use ( $settings, $check ): void {
	$result = validate_settings( array_replace( $settings, $changes ) );
	$check( is_wp_error( $result ) ? $result->get_error_code() : $result, $code, $label );
};
$query_filter = static function ( array $variables ): array {
	$variables[] = 'cm_plugin_query';
	return $variables;
};
$current_parameter_filter = static function ( array $variables ): array {
	$variables[] = get_settings()['language_parameter'];
	return $variables;
};
$public_variables = $GLOBALS['wp']->public_query_vars;
$private_variables = $GLOBALS['wp']->private_query_vars;
$reserved_parameters = $GLOBALS['corsivo_multilingual_reserved_query_parameters'] ?? null;
$author_base = $GLOBALS['wp_rewrite']->author_base;
$endpoints = $GLOBALS['wp_rewrite']->endpoints;

try {
	$check( validate_settings( $settings ), true, 'The default language parameter remains available' );
	$core = new WP();
	foreach ( array_unique( array_merge( $core->public_query_vars, $core->private_query_vars, array( 'corsivo_language', 'rest_route' ) ) ) as $parameter ) {
		$expect_error( array( 'language_parameter' => $parameter ), 'invalid_url_mode', 'Reserved parameter: ' . $parameter );
	}
	add_filter( 'query_vars', $query_filter );
	$expect_error( array( 'language_parameter' => 'cm_plugin_query' ), 'invalid_url_mode', 'Parameters registered by another filter are reserved' );
	remove_filter( 'query_vars', $query_filter );
	$GLOBALS['wp']->add_query_var( 'cm_direct_query' );
	$expect_error( array( 'language_parameter' => 'cm_direct_query' ), 'invalid_url_mode', 'Parameters registered through WP::add_query_var are reserved' );
	$GLOBALS['wp']->private_query_vars[] = 'cm_private_query';
	$expect_error( array( 'language_parameter' => 'cm_private_query' ), 'invalid_url_mode', 'Additional private parameters are reserved' );
	register_language_query_var( $GLOBALS['wp']->public_query_vars );
	$GLOBALS['wp']->public_query_vars[] = get_settings()['language_parameter'];
	$check( validate_settings( array_replace( $settings, array( 'language_parameter' => get_settings()['language_parameter'] ) ) ), true, 'An already parsed language parameter does not reserve itself' );
	add_filter( 'query_vars', $current_parameter_filter );
	$expect_error( array( 'language_parameter' => get_settings()['language_parameter'] ), 'invalid_url_mode', 'Another plugin cannot claim the currently configured language parameter' );
	remove_filter( 'query_vars', $current_parameter_filter );
	register_language_query_var( $GLOBALS['wp']->public_query_vars );
	$expect_error( array( 'language_parameter' => get_settings()['language_parameter'] ), 'invalid_url_mode', 'A directly registered variable matching the current language parameter is reserved' );
	$GLOBALS['wp']->public_query_vars = $public_variables;
	register_language_query_var( $GLOBALS['wp']->public_query_vars );
	$check( false !== has_filter( 'query_vars', 'Corsivo\\Multilingual\\register_language_query_var' ), true, 'Language query filter remains installed after validation' );

	register_post_type( 'cm_settings_post', array( 'public' => true, 'query_var' => 'cm_custom_post', 'rewrite' => array( 'slug' => 'library' ) ) );
	register_taxonomy( 'cm_settings_tax', 'cm_settings_post', array( 'public' => true, 'query_var' => 'cm_custom_tax', 'rewrite' => array( 'slug' => 'subjects' ) ) );
	$expect_error( array( 'language_parameter' => 'cm_custom_post' ), 'invalid_url_mode', 'Custom post type query variables are reserved' );
	$expect_error( array( 'language_parameter' => 'cm_custom_tax' ), 'invalid_url_mode', 'Custom taxonomy query variables are reserved' );
	$route_settings = array_replace( $settings, array( 'url_mode' => 'directory' ) );
	$route_settings['languages']['library'] = array( 'locale' => 'en_US', 'name' => 'Library' );
	$result = Corsivo\Multilingual\validate_language_routes( $route_settings, array_keys( $route_settings['languages'] ) );
	$check( is_wp_error( $result ) ? $result->get_error_code() : $result, 'language_route_conflict', 'Existing language codes cannot hide a custom post type when directory mode is enabled' );
	unset( $route_settings['languages']['library'] );
	$route_settings['languages']['subjects'] = array( 'locale' => 'en_US', 'name' => 'Subjects' );
	$result = Corsivo\Multilingual\validate_language_routes( $route_settings, array_keys( $route_settings['languages'] ) );
	$check( is_wp_error( $result ) ? $result->get_error_code() : $result, 'language_route_conflict', 'Existing language codes cannot hide custom taxonomies' );
	unset( $route_settings['languages']['subjects'] );
	$GLOBALS['wp_rewrite']->endpoints[] = array( EP_ROOT, 'en', 'cm_language_endpoint' );
	$result = Corsivo\Multilingual\validate_language_routes( $route_settings, array_keys( $route_settings['languages'] ) );
	$check( is_wp_error( $result ) ? $result->get_error_code() : $result, 'language_route_conflict', 'Existing language codes cannot hide root endpoints' );
	array_pop( $GLOBALS['wp_rewrite']->endpoints );

	foreach ( array(
		array( array( 'en' => array( 'category' => 'tag' ) ), 'duplicate_translated_base', 'A translated category cannot use the native tag base' ),
		array( array( 'en' => array( 'category' => 'tag/news' ) ), 'duplicate_translated_base', 'A translated base cannot nest under another native base' ),
		array( array( 'it' => array( 'category' => 'archivio' ), 'en' => array( 'author' => 'archivio' ) ), 'duplicate_translated_base', 'Different routes cannot share a base across languages' ),
		array( array( 'it' => array( 'category' => 'archivio/news' ), 'en' => array( 'author' => 'archivio' ) ), 'duplicate_translated_base', 'Cross-language route prefixes cannot overlap' ),
		array( array( 'en' => array( 'category' => 'library' ) ), 'duplicate_translated_base', 'Native custom post type bases are reserved for their own route' ),
		array( array( 'en' => array( 'category' => 'subjects' ) ), 'duplicate_translated_base', 'Native custom taxonomy bases are reserved for their own route' ),
		array( array( 'en' => array( 'unknown_route' => 'topics' ) ), 'invalid_translated_base', 'Unknown route keys are rejected' ),
		array( array( 'en' => array( 'category' => '2026' ) ), 'invalid_translated_base', 'Numeric bases cannot replace date archives' ),
		array( array( 'fr' => array( 'category' => 'topics' ) ), 'invalid_translated_base', 'Unconfigured languages cannot define translated routes' ),
	) as list( $bases, $code, $label ) ) {
		$expect_error( array( 'translated_bases' => $bases ), $code, $label );
	}
	foreach ( array( 'en', 'en/news', 'feed', 'rss2', 'page', 'page/news', 'embed', 'comments', 'wp-admin', 'wp-json', 'wp-content', 'wp-includes' ) as $base ) {
		$expect_error( array( 'translated_bases' => array( 'en' => array( 'category' => $base ) ) ), 'reserved_translated_base', 'Reserved route base: ' . $base );
	}
	$GLOBALS['wp_rewrite']->endpoints[] = array( EP_ROOT, 'cm-root-endpoint', 'cm_root_endpoint' );
	$expect_error( array( 'translated_bases' => array( 'en' => array( 'category' => 'cm-root-endpoint' ) ) ), 'reserved_translated_base', 'Root endpoints registered by plugins are reserved' );
	foreach ( array(
		array( 'it' => array( 'category' => 'categoria' ), 'en' => array( 'category' => 'topics' ) ),
		array( 'it' => array( 'category' => 'topics' ), 'en' => array( 'category' => 'topics' ) ),
		array( 'en' => array( 'category' => 'category', 'post_tag' => 'labels' ) ),
		array( 'en' => array( 'category' => 'topic', 'author' => 'topics' ) ),
		array( 'en' => array( 'post_type:cm_settings_post' => 'books', 'cm_settings_tax' => 'themes' ) ),
	) as $index => $bases ) {
		$check( validate_settings( array_replace( $settings, array( 'translated_bases' => $bases ) ) ), true, 'Unambiguous translated bases are accepted: ' . $index );
	}
	$GLOBALS['wp_rewrite']->author_base = get_option( 'category_base' ) ?: 'category';
	$check( validate_settings( $settings ), true, 'Existing native route conflicts do not block settings without translations' );
	$expect_error( array( 'translated_bases' => array( 'en' => array( 'category' => 'topics' ) ) ), 'duplicate_translated_base', 'Translating an ambiguous native alias is rejected' );
	$check( validate_settings( array_replace( $settings, array( 'translated_bases' => array( 'en' => array( 'post_tag' => 'labels' ) ) ) ) ), true, 'An unrelated native conflict does not block a safe translation' );
	foreach ( array( 'attachment', 'revision', 'nav_menu_item', 'product_variation', 'shop_order', 'shop_order_refund', 'shop_coupon' ) as $post_type ) {
		$expect_error( array( 'post_types' => array( 'post', 'page', $post_type ) ), 'unsupported_post_type', 'Independent translations are forbidden for ' . $post_type );
	}
	$check( validate_settings( array_replace( $settings, array( 'post_types' => array( 'post', 'page', 'product' ) ) ) ), true, 'Products can use the commerce translation adapter' );

	echo '@@CM_SETTINGS_REPORT@@' . wp_json_encode( array( 'passed' => count( $checks ), 'checks' => $checks ) ) . "\n";
} finally {
	remove_filter( 'query_vars', $query_filter );
	remove_filter( 'query_vars', $current_parameter_filter );
	if ( post_type_exists( 'cm_settings_post' ) ) {
		unregister_post_type( 'cm_settings_post' );
	}
	if ( taxonomy_exists( 'cm_settings_tax' ) ) {
		unregister_taxonomy( 'cm_settings_tax' );
	}
	$GLOBALS['wp']->public_query_vars = $public_variables;
	$GLOBALS['wp']->private_query_vars = $private_variables;
	if ( null === $reserved_parameters ) {
		unset( $GLOBALS['corsivo_multilingual_reserved_query_parameters'] );
	} else {
		$GLOBALS['corsivo_multilingual_reserved_query_parameters'] = $reserved_parameters;
	}
	$GLOBALS['wp_rewrite']->author_base = $author_base;
	$GLOBALS['wp_rewrite']->endpoints = $endpoints;
}
