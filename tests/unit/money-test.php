<?php
/**
 * Money moved by us: never. No file in src/ refunds, calls a payment gateway or changes an order's status.
 */

require dirname( __DIR__ ) . '/lib.php';

$src   = dirname( __DIR__, 2 ) . '/src';
$files = 0;
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	if ( 'php' !== pathinfo( (string) $file, PATHINFO_EXTENSION ) ) {
		continue;
	}
	++$files;
	$code = (string) file_get_contents( (string) $file );
	foreach ( array( 'wc_create_refund', 'process_refund', 'update_status' ) as $call ) {
		ok( ! preg_match( '/\b' . $call . '\s*\(/i', $code ), substr( (string) $file, strlen( $src ) + 1 ) . " never calls {$call}" );
	}
}
ok( $files > 20, 'read every file in src' );

// The check itself catches a call.
ok( 1 === preg_match( '/\bupdate_status\s*\(/i', '$order->update_status( \'completed\' );' ), 'it would see a call' );

done();
