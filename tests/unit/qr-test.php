<?php
/**
 * QR codes. Reading one back is in tests/browser/booking-page.cjs.
 */

require dirname( __DIR__ ) . '/lib.php';
define( 'ABSPATH', __DIR__ );
function __( $text ) {
	return $text;
}
function esc_attr( $text ) {
	return htmlspecialchars( $text, ENT_QUOTES );
}
require dirname( __DIR__, 2 ) . '/src/Vendor/QRCode.php';
require dirname( __DIR__, 2 ) . '/src/Qr.php';

use Ashbi\Events\Qr;

$svg = Qr::svg( 'https://example.org/?ashbev_booking=0123456789abcdef0123456789abcdef' );
ok( simplexml_load_string( $svg ) !== false, 'a picture' );
has( 'role="img"', $svg );
has( 'aria-label="', $svg );
ok( Qr::svg( 'a' ) !== Qr::svg( 'b' ), 'says different things' );
ok( strlen( Qr::svg( str_repeat( 'https://a-very-long-address.example.org/', 10 ) ) ) > 1000, 'long addresses fit' );
ok( ! class_exists( 'QRCode', false ) && ! defined( 'QR_PAD0' ), 'keeps to itself' );
done();
