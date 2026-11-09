<?php

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$arguments = getopt( '', array( 'site:', 'wp-cli:', 'url:', 'report::' ) );
$site = realpath( $arguments['site'] ?? '' );
$wp_cli = realpath( $arguments['wp-cli'] ?? '' );
$url = rtrim( $arguments['url'] ?? '', '/' );
$report_path = $arguments['report'] ?? dirname( $site ?: __DIR__ ) . '/verification.json';
$checks = array();

if ( ! $site || ! $wp_cli || ! preg_match( '#^http://127\.0\.0\.1:\d+/site$#', $url ) || ! is_file( dirname( $site ) . '/runtime.json' ) ) {
	fwrite( STDERR, "Provide --site, --wp-cli and the isolated loopback --url.\n" );
	exit( 1 );
}

function wordpress_test( string $mode ): array {
	global $site, $wp_cli, $checks;
	$command = array( PHP_BINARY, $wp_cli, '--path=' . $site, 'eval-file', __DIR__ . '/integration.php', $mode );
	$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, null, array( 'bypass_shell' => true ) );
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] );
	$errors = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$status = proc_close( $process );
	if ( 0 !== $status || ! preg_match( '/@@CM_REPORT@@([^\r\n]+)/', $output, $matches ) ) {
		throw new RuntimeException( $mode . " failed:\n" . $output . $errors );
	}
	$result = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
	$checks = array_merge( $checks, $result['checks'] );
	return $result;
}

function request_test( string $path, int $status, ?int $id = null, ?string $redirect = null ): array {
	global $url, $checks;
	$request = curl_init( $url . $path );
	curl_setopt_array( $request, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true ) );
	$response = curl_exec( $request );
	if ( false === $response ) {
		throw new RuntimeException( curl_error( $request ) );
	}
	$received_status = curl_getinfo( $request, CURLINFO_RESPONSE_CODE );
	$headers = substr( $response, 0, curl_getinfo( $request, CURLINFO_HEADER_SIZE ) );
	$body = substr( $response, curl_getinfo( $request, CURLINFO_HEADER_SIZE ) );
	$location = curl_getinfo( $request, CURLINFO_REDIRECT_URL );
	curl_close( $request );
	if ( $status !== $received_status || ( null !== $redirect && $url . $redirect !== $location ) ) {
		throw new RuntimeException( $path . ': expected HTTP ' . $status . ' redirect ' . $redirect . ', received ' . $received_status . ' ' . $location . "\n" . $headers . substr( $body, 0, 1200 ) );
	}
	$content = json_decode( $body, true );
	if ( null !== $id && ( $content['id'] ?? null ) !== $id ) {
		throw new RuntimeException( $path . ': expected object ' . $id . ', received ' . substr( $body, 0, 1200 ) );
	}
	$checks[] = 'HTTP ' . $status . ' ' . $path . ( null !== $id ? ' -> ' . $id : '' );
	return $content ?? array( '_body' => $body, '_redirect' => $location );
}

try {
	wordpress_test( 'configure' );
	$fixture = wordpress_test( 'seed' )['fixture'];
	wordpress_test( 'counts' );
	request_test( '/team/', 200, $fixture['team_it'] );
	request_test( '/en/team/', 200, $fixture['team_en'] );
	request_test( '/team/people/', 200, $fixture['child_it'] );
	request_test( '/en/team/people/', 200, $fixture['child_en'] );
	request_test( '/article-1/', 200, $fixture['posts_it'][0] );
	request_test( '/en/article-1/', 200, $fixture['posts_en'][0] );
	request_test( '/cross-type/', 200, $fixture['cross_it'] );
	request_test( '/en/cross-type/', 200, $fixture['cross_en'] );
	request_test( '/en/category/news/', 200, $fixture['news_en'] );
	request_test( '/category/news/', 200, $fixture['news_it'] );
	request_test( '/en/category/news/local/', 200, $fixture['local_en'] );
	request_test( '/it/team/', 301, null, '/team/' );
	request_test( '/en/team', 301, null, '/en/team/' );
	request_test( '/en/solo/', 404 );
	request_test( '/en/draft-only/', 404 );
	request_test( '/xx/team/', 404 );
	request_test( '/en/team/?corsivo_language=it', 200, $fixture['team_en'] );
	$archive = request_test( '/en/', 200 );
	if ( array_diff( $archive['ids'], $fixture['posts_en'] ) || (int) $archive['found'] !== count( $fixture['posts_en'] ) ) {
		throw new RuntimeException( 'English HTTP archive mixed languages or returned incorrect counts.' );
	}
	request_test( '/en/page/2/', 200 );
	wordpress_test( 'warm-cache' );
	wordpress_test( 'verify-cache' );
	request_test( '/en/new-later/', 404 );
	wordpress_test( 'move-language' );
	request_test( '/en/new-later/', 200, $fixture['missing_cache'] );
	request_test( '/new-later/', 404 );
	wordpress_test( 'prefix-on' );
	request_test( '/it/team/', 200, $fixture['team_it'] );
	request_test( '/team/', 301, null, '/it/team/' );
	request_test( '/en/team/', 200, $fixture['team_en'] );
	request_test( '/robots.txt', 404 );
	request_test( '/?robots=1', 200 );
	$favicon = request_test( '/?favicon=1', 302 );
	if ( str_contains( $favicon['_redirect'], '/it/' ) ) {
		throw new RuntimeException( 'The language prefix must not redirect favicon requests.' );
	}
	wordpress_test( 'prefix-off' );
	request_test( '/team/', 200, $fixture['team_it'] );
	request_test( '/it/team/', 301, null, '/team/' );
	wordpress_test( 'rename-parent' );
	request_test( '/en/crew/', 200, $fixture['team_en'] );
	request_test( '/en/team/people/', 404 );
	$feed = request_test( '/en/comments/feed/', 200 );
	if ( ! str_contains( $feed['_body'], 'CM_COMMENT_EN' ) || str_contains( $feed['_body'], 'CM_COMMENT_IT' ) ) {
		throw new RuntimeException( 'The translated comment feed mixed languages or lost comments.' );
	}
	wordpress_test( 'static-front' );
	request_test( '/', 200, $fixture['front_it'] );
	request_test( '/en/', 200, $fixture['front_en'] );
	request_test( '/fr/', 404 );
	request_test( '/en/blog/', 200, $fixture['blog_en'] );
	wordpress_test( 'posts-front' );
	request_test( '/en/crew/people/', 200, $fixture['child_en'] );
	request_test( '/team/people/', 200, $fixture['child_it'] );
	wordpress_test( 'trash-parent' );
	request_test( '/en/crew/', 404 );
	request_test( '/en/crew/people/', 404 );
	wordpress_test( 'restore-parent' );
	request_test( '/en/crew/', 200, $fixture['team_en'] );
	$report = array( 'passed' => count( $checks ), 'checks' => $checks, 'url' => $url, 'cache' => 'Core object cache persisted to a test-only file; no Redis or Memcached integration is claimed.', 'timestamp' => gmdate( 'c' ) );
	file_put_contents( $report_path, json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	echo json_encode( array( 'passed' => count( $checks ), 'report' => $report_path ), JSON_UNESCAPED_SLASHES ) . "\n";
} catch ( Throwable $error ) {
	file_put_contents( $report_path, json_encode( array( 'passed_before_failure' => count( $checks ), 'checks' => $checks, 'failure' => $error->getMessage() ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}
