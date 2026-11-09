<?php

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$arguments = getopt( '', array( 'source:', 'config:', 'runtime:', 'port::' ) );
$source = realpath( $arguments['source'] ?? '' );
$configuration = realpath( $arguments['config'] ?? '' );
$runtime = $arguments['runtime'] ?? '';
$port = (int) ( $arguments['port'] ?? 8878 );

if ( ! $source || ! is_file( $source . '/wp-includes/version.php' ) || ! $configuration || ! $runtime || is_dir( $runtime ) ) {
	fwrite( STDERR, "Provide an existing WordPress core/config and a new runtime directory.\n" );
	exit( 1 );
}

function read_database_literal( string $source, string $constant ): string {
	$pattern = '/define\s*\(\s*[\'\"]' . preg_quote( $constant, '/' ) . '[\'\"]\s*,\s*(\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*")\s*\)/';
	if ( ! preg_match( $pattern, $source, $matches ) ) {
		throw new RuntimeException( 'Database configuration must use literal strings: ' . $constant );
	}
	$literal = $matches[1];
	$value = substr( $literal, 1, -1 );
	return "'" === $literal[0] ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $value ) : stripcslashes( $value );
}

function copy_core_directory( string $source, string $destination ): void {
	if ( ! is_dir( $destination ) ) {
		mkdir( $destination, 0777, true );
	}
	foreach ( new DirectoryIterator( $source ) as $entry ) {
		if ( $entry->isDot() || $entry->isLink() ) {
			continue;
		}
		$target = $destination . '/' . $entry->getFilename();
		if ( $entry->isDir() ) {
			copy_core_directory( $entry->getPathname(), $target );
		} else {
			copy( $entry->getPathname(), $target );
		}
	}
}

$configuration_source = file_get_contents( $configuration );
$host = read_database_literal( $configuration_source, 'DB_HOST' );
$username = read_database_literal( $configuration_source, 'DB_USER' );
$password = read_database_literal( $configuration_source, 'DB_PASSWORD' );
$host_parts = explode( ':', $host, 2 );
$database = 'corsivo_multilingual_phase1_' . bin2hex( random_bytes( 5 ) );
$connection = new mysqli( $host_parts[0], $username, $password, '', isset( $host_parts[1] ) ? (int) $host_parts[1] : 3306 );
$connection->query( 'CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
$connection->close();

$site = $runtime . '/site';
mkdir( $site . '/wp-content/plugins', 0777, true );
mkdir( $site . '/wp-content/themes/phase1', 0777, true );
copy_core_directory( $source . '/wp-admin', $site . '/wp-admin' );
copy_core_directory( $source . '/wp-includes', $site . '/wp-includes' );
foreach ( glob( $source . '/*.php' ) as $filename ) {
	if ( 'wp-config.php' !== basename( $filename ) ) {
		copy( $filename, $site . '/' . basename( $filename ) );
	}
}

$constants = array(
	'DB_NAME' => $database,
	'DB_USER' => $username,
	'DB_PASSWORD' => $password,
	'DB_HOST' => $host,
	'DB_CHARSET' => 'utf8mb4',
	'DB_COLLATE' => '',
	'WP_HOME' => 'http://127.0.0.1:' . $port . '/site',
	'WP_SITEURL' => 'http://127.0.0.1:' . $port . '/site',
	'DISABLE_WP_CRON' => true,
	'WP_DEBUG' => true,
	'WP_DEBUG_DISPLAY' => false,
	'WP_DEBUG_LOG' => $runtime . '/debug.log',
	'AUTOMATIC_UPDATER_DISABLED' => true,
	'CORSIVO_MULTILINGUAL_TEST_RUNTIME' => true,
	'CORSIVO_MULTILINGUAL_TEST_CACHE' => $runtime . '/cache.bin',
);
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $salt ) {
	$constants[ $salt ] = bin2hex( random_bytes( 32 ) );
}
$config = "<?php\n";
foreach ( $constants as $constant => $value ) {
	$config .= 'define( ' . var_export( $constant, true ) . ', ' . var_export( $value, true ) . " );\n";
}
$config .= "\$table_prefix = 'cmtest_';\nif ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }\nrequire_once ABSPATH . 'wp-settings.php';\n";
file_put_contents( $site . '/wp-config.php', $config );
file_put_contents( $site . '/wp-content/themes/phase1/style.css', "/* Theme Name: Multilingual Phase 1 Test */\n" );
file_put_contents( $site . '/wp-content/themes/phase1/index.php', '<?php header( \'Content-Type: application/json; charset=utf-8\' ); echo wp_json_encode( array( \'language\' => \\Corsivo\\Multilingual\\current_language(), \'id\' => get_queried_object_id(), \'ids\' => wp_list_pluck( $GLOBALS[\'wp_query\']->posts, \'ID\' ), \'found\' => $GLOBALS[\'wp_query\']->found_posts, \'is_404\' => is_404(), \'canonical\' => is_singular() ? get_permalink() : null ) );' );
copy( __DIR__ . '/fixtures/router.php', $runtime . '/router.php' );

$cache = file_get_contents( $source . '/wp-includes/cache.php' );
$initialization = '$GLOBALS[\'wp_object_cache\'] = new WP_Object_Cache();';
$replacement = $initialization . "\n\tif ( is_file( CORSIVO_MULTILINGUAL_TEST_CACHE ) ) {\n\t\t\$stored = unserialize( file_get_contents( CORSIVO_MULTILINGUAL_TEST_CACHE ) );\n\t\tif ( is_array( \$stored ) ) { \$GLOBALS['wp_object_cache']->cache = \$stored; }\n\t}\n\tregister_shutdown_function( function () { file_put_contents( CORSIVO_MULTILINGUAL_TEST_CACHE, serialize( \$GLOBALS['wp_object_cache']->cache ), LOCK_EX ); } );";
$cache = str_replace( $initialization, $replacement, $cache, $replacements );
if ( 1 !== $replacements ) {
	throw new RuntimeException( 'Unexpected core object cache initialization.' );
}
file_put_contents( $site . '/wp-content/object-cache.php', $cache );
file_put_contents( $runtime . '/runtime.json', json_encode( array( 'purpose' => 'corsivo-multilingual-phase1', 'database' => $database, 'prefix' => 'cmtest_', 'site' => $site, 'url' => $constants['WP_HOME'], 'plugin' => dirname( __DIR__ ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo json_encode( array( 'site' => $site, 'url' => $constants['WP_HOME'], 'isolated_database_created' => true ), JSON_UNESCAPED_SLASHES ) . "\n";
