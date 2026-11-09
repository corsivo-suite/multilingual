<?php

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$core = $argv[1] ?? dirname( __DIR__, 4 );
define( 'ABSPATH', rtrim( $core, '/\\' ) . '/' );
define( 'EP_ROOT', 64 );
require_once ABSPATH . 'wp-includes/class-wp-error.php';
require_once ABSPATH . 'wp-includes/class-wp.php';
require_once ABSPATH . 'wp-includes/plugin.php';
define( 'Corsivo\\Multilingual\\SETTINGS_OPTION', 'corsivo_multilingual_settings' );

$options = array( 'home' => 'https://example.test', 'WPLANG' => 'it_IT' );
$post_types = $taxonomies = array();
$wp = new WP();
$wp_rewrite = new class {
	public $permalink_structure = '/%postname%/';
	public $front = '/';
	public $root = '';
	public $author_base = 'author';
	public $search_base = 'search';
	public $comments_base = 'comments';
	public $pagination_base = 'page';
	public $comments_pagination_base = 'comment-page';
	public $feed_base = 'feed';
	public $feeds = array( 'feed', 'rdf', 'rss', 'rss2', 'atom' );
	public $endpoints = array();
	public function using_permalinks() { return '' !== $this->permalink_structure; }
};
$wpdb = new class {
	public $posts = 'test_posts';
	public $conflicts = array();
	public function prepare( $sql, ...$arguments ) { return array( $sql, $arguments ); }
	public function get_var( $query ) { return $this->conflicts[ $query[1][0] ] ?? null; }
};

function __( $text, $domain = '' ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function get_post_types( $arguments = array(), $output = 'names' ) { return $GLOBALS['post_types']; }
function get_taxonomies( $arguments = array(), $output = 'names' ) { return $GLOBALS['taxonomies']; }
function get_post_type_object( $name ) { return $GLOBALS['post_types'][ $name ] ?? null; }
function get_taxonomy( $name ) { return $GLOBALS['taxonomies'][ $name ] ?? null; }
function rest_get_url_prefix() { return 'wp-json'; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }

require dirname( __DIR__ ) . '/includes/languages.php';
require dirname( __DIR__ ) . '/includes/urls.php';

$settings = array_replace( Corsivo\Multilingual\default_settings(), array(
	'languages' => array( 'it' => array( 'locale' => 'it_IT', 'name' => 'Italiano' ), 'en' => array( 'locale' => 'en_US', 'name' => 'English' ) ),
) );
$options[ Corsivo\Multilingual\SETTINGS_OPTION ] = $settings;
$checks = array();
$check = static function ( $actual, $expected, string $label ) use ( &$checks ): void {
	$actual = is_wp_error( $actual ) ? $actual->get_error_code() : $actual;
	if ( $actual !== $expected ) {
		throw new RuntimeException( $label . ': ' . json_encode( $actual ) );
	}
	$checks[] = $label;
};
$validate = static fn( $changes = array() ) => Corsivo\Multilingual\validate_language_routes( array_replace( $settings, $changes ), array( 'it', 'en' ) );
$check( Corsivo\Multilingual\validate_settings( $settings ), true, 'Valid settings remain accepted' );
$check( $validate(), true, 'Unambiguous directories remain accepted' );
$wpdb->conflicts['en'] = 123;
$check( $validate(), 'language_content_conflict', 'Existing languages are checked when enabling directory mode' );
$check( $validate( array( 'url_mode' => 'query' ) ), true, 'Query mode can share a slug with a language code' );
$check( $validate( array( 'url_mode' => 'domain' ) ), true, 'Domain mode can share a slug with a language code' );
$wpdb->conflicts = array();
$wp_rewrite->search_base = 'en';
$check( $validate(), 'language_route_conflict', 'Previously configured languages cannot hide native search routes' );
$wp_rewrite->search_base = 'search';
$wp_rewrite->endpoints = array( array( EP_ROOT, 'en', 'en' ) );
$check( $validate(), 'language_route_conflict', 'Root endpoints remain reachable' );
$wp_rewrite->endpoints = array();
$post_types['book'] = (object) array( 'query_var' => 'book', 'rewrite' => array( 'slug' => 'en/books', 'with_front' => false ), 'has_archive' => true );
$check( $validate(), 'language_route_conflict', 'Custom post type routes cannot be language prefixes' );
$post_types['book']->rewrite['slug'] = 'books';
$post_types['book']->has_archive = 'en';
$check( $validate(), 'language_route_conflict', 'Distinct custom archive routes cannot be language prefixes' );
$post_types = array();
$taxonomies['subject'] = (object) array( 'query_var' => 'subject', 'rewrite' => array( 'slug' => 'en/subjects', 'with_front' => false ) );
$check( $validate(), 'language_route_conflict', 'Custom taxonomy routes cannot be language prefixes' );
$taxonomies = array();
$wp_rewrite->front = '/en/';
$check( $validate(), 'language_route_conflict', 'Permalink front cannot be consumed as a language prefix' );
$wp_rewrite->front = '/';
$wp_rewrite->root = 'en/';
$check( $validate(), 'language_route_conflict', 'Permalink root cannot be consumed as a language prefix' );
$wp_rewrite->root = '';
foreach ( array( 'wp-content', 'wp-includes', 'rss2' ) as $language ) {
	$collision = $settings;
	$collision['languages'][ $language ] = array( 'locale' => 'en_US', 'name' => 'Test' );
	$check( Corsivo\Multilingual\validate_language_routes( $collision ), 'language_route_conflict', 'Reserved WordPress path: ' . $language );
}
$wp_rewrite->permalink_structure = '';
$check( $validate(), 'pretty_permalinks_required', 'Directory mode still requires pretty permalinks' );
echo json_encode( array( 'passed' => count( $checks ), 'checks' => $checks ), JSON_PRETTY_PRINT ) . "\n";
