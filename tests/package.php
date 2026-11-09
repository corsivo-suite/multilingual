<?php

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$root = dirname( __DIR__ );
$destination = $argv[1] ?? '';
if ( ! $destination || ! is_dir( dirname( $destination ) ) ) {
	throw new RuntimeException( 'Provide an existing output directory and a ZIP filename.' );
}
$zip = new ZipArchive();
if ( true !== $zip->open( $destination, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	throw new RuntimeException( 'The package could not be opened.' );
}
$files = array( 'corsivo-multilingual.php', 'readme.txt', 'uninstall.php', 'LICENSE' );
foreach ( array( 'includes', 'assets', 'blocks', 'languages' ) as $folder ) {
	if ( ! is_dir( $root . '/' . $folder ) ) {
		continue;
	}
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $folder, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->isFile() && ! $file->isLink() ) {
			$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
		}
	}
}
sort( $files );
foreach ( $files as $file ) {
	if ( is_file( $root . '/' . $file ) ) {
		$zip->addFile( $root . '/' . $file, 'corsivo-multilingual/' . $file );
	}
}
$zip->close();
echo json_encode( array( 'package' => $destination, 'files' => count( $files ), 'sha256' => hash_file( 'sha256', $destination ) ), JSON_PRETTY_PRINT ) . "\n";
