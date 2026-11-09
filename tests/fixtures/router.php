<?php

$site = __DIR__ . '/site';
$path = rawurldecode( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
$relative = preg_replace( '#^/site(?:/|$)#', '/', $path );
$candidate = realpath( $site . $relative );
if ( $candidate && is_dir( $candidate ) && is_file( $candidate . '/index.php' ) ) {
	$candidate = realpath( $candidate . '/index.php' );
	$relative = rtrim( $relative, '/' ) . '/index.php';
}
$site_path = realpath( $site );
$plugin_assets = realpath( $site . '/wp-content/plugins/corsivo-multilingual/assets' );
if ( $candidate && $plugin_assets && str_starts_with( $candidate, $plugin_assets . DIRECTORY_SEPARATOR ) && is_file( $candidate ) && in_array( pathinfo( $candidate, PATHINFO_EXTENSION ), array( 'js', 'css' ), true ) ) {
	header( 'Content-Type: ' . ( 'js' === pathinfo( $candidate, PATHINFO_EXTENSION ) ? 'application/javascript' : 'text/css' ) );
	readfile( $candidate );
	return true;
}
if ( $candidate && str_starts_with( $candidate, $site_path . DIRECTORY_SEPARATOR ) && is_file( $candidate ) ) {
	if ( 'php' === pathinfo( $candidate, PATHINFO_EXTENSION ) ) {
		$_SERVER['SCRIPT_FILENAME'] = $candidate;
		$_SERVER['SCRIPT_NAME'] = '/site' . $relative;
		$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
		require $candidate;
		return true;
	}
	return false;
}
$_SERVER['SCRIPT_NAME'] = '/site/index.php';
$_SERVER['PHP_SELF'] = '/site/index.php';
require $site . '/index.php';
