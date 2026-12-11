<?php
/**
 * The plugin hangs together: versions agree, the kit is built, nothing calls out, and the zip is clean.
 */

require dirname( __DIR__ ) . '/lib.php';

$repo = dirname( __DIR__, 2 );
$main = (string) @file_get_contents( "$repo/ashbi-events.php" );
if ( '' === $main ) {
	ok( false, 'ashbi-events.php exists' );
	done();
}

// Versions.
exec( 'bash ' . escapeshellarg( "$repo/scripts/check-versions.sh" ) . ' 2>&1', $out, $status );
same( 0, $status, 'versions agree: ' . implode( ' ', $out ) );
has( 'Requires at least: 6.6', $main );
has( 'Requires PHP:      8.2', $main );

// The kit.
foreach ( array( 'front.css', 'admin.css', 'studio.js', 'looks.php' ) as $file ) {
	$kit = (string) @file_get_contents( "$repo/assets/ashbi-ui/$file" );
	ok( '' !== $kit, "kit has $file" );
	lacks( '__P__', $kit, "kit $file is built" );
}

// No calls to outside services.
foreach ( array( 'src', 'assets', 'blocks' ) as $dir ) {
	if ( ! is_dir( "$repo/$dir" ) ) {
		continue;
	}
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$repo/$dir", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		$code = (string) file_get_contents( (string) $file );
		foreach ( array( 'wp_remote_', "fetch('http", 'fetch( \'http', 'fetch("http', 'curl_', '@import url(http' ) as $call ) {
			lacks( $call, $code, basename( (string) $file ) . " has no $call" );
		}
	}
}

// Every PHP file refuses to run on its own.
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$repo/src", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	has( "defined( 'ABSPATH' ) || exit;", (string) file_get_contents( (string) $file ), basename( (string) $file ) . ' is guarded' );
}

// The zip, built from a copy that also holds things a release must never ship.
$scratch = sys_get_temp_dir() . '/ashbev-package-' . getmypid();
register_shutdown_function( static fn() => exec( 'rm -rf ' . escapeshellarg( $scratch ) ) );
exec( 'mkdir -p ' . escapeshellarg( "$scratch/repo" ) . ' && cd ' . escapeshellarg( $repo ) . ' && tar --exclude=./.git --exclude=./dist --exclude=./build --exclude=./node_modules -cf - . | tar -xf - -C ' . escapeshellarg( "$scratch/repo" ) );
foreach ( array( 'assets/js/x.js.map', 'assets/.DS_Store', 'node_modules/x/index.js', 'docs/x.md', 'tests/x.php', '.env' ) as $junk ) {
	@mkdir( dirname( "$scratch/repo/$junk" ), 0777, true );
	file_put_contents( "$scratch/repo/$junk", 'x' );
}
$out = array();
exec( 'bash ' . escapeshellarg( "$scratch/repo/scripts/build-plugin.sh" ) . ' ' . escapeshellarg( "$scratch/dist" ) . ' 2>&1', $out, $status );
same( 0, $status, 'the zip builds: ' . implode( ' ', $out ) );
$files = array();
exec( 'zipinfo -1 ' . escapeshellarg( (string) end( $out ) ), $files );
foreach ( array( 'ashbi-events.php', 'uninstall.php', 'readme.txt', 'src/Plugin.php', 'assets/ashbi-ui/looks.php' ) as $need ) {
	ok( in_array( "ashbi-events/$need", $files, true ), "zip has $need" );
}
// The QR code library's licence travels with it, in the repository and in the zip.
$zip = (string) end( $out );
foreach ( array( (string) file_get_contents( "$repo/LICENSE" ), (string) shell_exec( 'unzip -p ' . escapeshellarg( $zip ) . ' ashbi-events/LICENSE' ) ) as $where => $licence ) {
	foreach ( array( 'Third-party code', 'qrcode-generator', 'kazuhikoarase', '83b7e8fe', 'Copyright (c) 2009 Kazuhiko Arase', 'MIT license', 'Permission is hereby granted, free of charge' ) as $bit ) {
		has( $bit, $licence, ( $where ? 'zip' : 'repository' ) . " LICENSE credits the QR code library: $bit" );
	}
}
foreach ( $files as $file ) {
	ok( str_starts_with( $file, 'ashbi-events/' ), "$file sits in ashbi-events/" );
	ok( ! preg_match( '#/\.|^ashbi-events/(tests|docs|design|scripts|node_modules|dist|build)/|\.(map|md)$#', $file ), "$file belongs in the zip" );
}

done();
