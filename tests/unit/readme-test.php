<?php
/**
 * The words on WordPress.org: true, short enough, and nothing promised that isn't here.
 */

require dirname( __DIR__ ) . '/lib.php';
$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
preg_match( '/^License URI:.*\n\n(.+)\n\n== Description ==/m', $readme, $short );
ok( isset( $short[1] ) && strlen( $short[1] ) <= 150, 'short description fits' );
preg_match( '/^Tags: (.+)$/m', $readme, $tags );
ok( count( explode( ',', $tags[1] ) ) <= 5, 'five tags at most' );
foreach ( array( '== Description ==', '== Installation ==', '== Frequently Asked Questions ==', '== External services ==', '== Changelog ==' ) as $heading ) {
	has( $heading, $readme );
}
// RSVPs and tickets, all of them, and nothing that isn't built.
foreach ( array( 'RSVP', 'waiting list', 'reminder', 'guest list', 'CSV', 'check in', 'QR code', 'export', 'erase', '12 months', '10 minutes' ) as $word ) {
	ok( false !== stripos( $readme, $word ), "says $word" );
}
// Tickets: through WooCommerce, which is optional, from 9.0; it keeps the orders, and we never move money. Deleting the
// plugin makes its ticket products private.
foreach ( array( 'Sell tickets', 'WooCommerce 9.0', 'optional', 'Pay at the door', 'refund', 'WooCommerce keeps', 'orders are never deleted', 'made private' ) as $word ) {
	ok( false !== stripos( $readme, $word ), "says $word" );
}
foreach ( array( 'stripe', 'paypal', 'aren\'t in yet', 'requires woocommerce', 'needs woocommerce to work' ) as $word ) {
	ok( false === stripos( $readme, $word ), "doesn't promise $word" );
}
// The QR code library, and its licence.
has( 'qrcode-generator', $readme );
has( 'Kazuhiko Arase', $readme );
has( 'MIT', $readme );
has( '== Credits ==', $readme );
has( 'only when someone clicks', $readme );
foreach ( array( '[ashbi_events]', '[ashbi_events_design]', '[ashbi_event ', 'Match my site', 'ticks "Delete' ) as $word ) {
	has( str_replace( 'ticks "Delete', 'Delete', $word ), $readme );
}
foreach ( array( 'upgrade to', 'pro version', 'premium', 'being built', 'coming soon' ) as $word ) {
	ok( false === stripos( $readme, $word ), "doesn't say $word" );
}
done();
