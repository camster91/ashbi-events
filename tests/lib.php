<?php
/**
 * Tiny test helpers shared by the unit tests (plain PHP) and the integration tests (wp eval-file).
 * A failure is printed at once and the script exits 1 at the end.
 */

$GLOBALS['ashbev_t'] = array( 'pass' => 0, 'fail' => 0 );

set_error_handler(
	static function ( $no, $message, $file, $line ) {
		// In WordPress, only our own code's warnings count.
		if ( ! ( error_reporting() & $no ) || false === strpos( $file, 'ashbi-events' ) ) {
			return false;
		}
		ok( false, "PHP said: {$message} ({$file}:{$line})" );
		return true;
	}
);

function ok( $condition, string $name ): void {
	if ( $condition ) {
		++$GLOBALS['ashbev_t']['pass'];
		return;
	}
	++$GLOBALS['ashbev_t']['fail'];
	$at = '';
	foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
		if ( isset( $frame['file'] ) && __FILE__ !== $frame['file'] ) {
			$at = basename( $frame['file'] ) . ':' . $frame['line'];
			break;
		}
	}
	fwrite( STDERR, "FAIL {$name} ({$at})\n" );
}

function same( $expected, $actual, string $name = 'same' ): void {
	$good = $expected === $actual;
	ok( $good, $name );
	if ( ! $good ) {
		fwrite( STDERR, '  expected ' . var_export( $expected, true ) . "\n  actual   " . var_export( $actual, true ) . "\n" );
	}
}

function has( string $needle, string $haystack, string $name = '' ): void {
	$good = str_contains( $haystack, $needle );
	ok( $good, $name ?: "has {$needle}" );
	if ( ! $good ) {
		fwrite( STDERR, '  in: ' . substr( $haystack, 0, 1500 ) . "\n" );
	}
}

function lacks( string $needle, string $haystack, string $name = '' ): void {
	$good = ! str_contains( $haystack, $needle );
	ok( $good, $name ?: "lacks {$needle}" );
	if ( ! $good ) {
		fwrite( STDERR, '  in: ' . substr( $haystack, 0, 1500 ) . "\n" );
	}
}

function done(): void {
	$t = $GLOBALS['ashbev_t'];
	// A test that found nothing to check fails, unless it skipped itself (see shop() in wp.php).
	$skipped = 0 === $t['pass'] && 0 === $t['fail'] && ! empty( $t['skip'] );
	echo $skipped ? "skipped\n" : "{$t['pass']} passed, {$t['fail']} failed\n";
	exit( $t['fail'] > 0 || ( 0 === $t['pass'] && ! $skipped ) ? 1 : 0 );
}
