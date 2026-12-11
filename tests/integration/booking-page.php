<?php
/**
 * Each booking's private page.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\Store;

fresh();
wp_set_current_user( 0 );
at( '2035-01-08 12:00' );
$row   = rsvp( 2, array( 'online' => '1', 'online_url' => 'https://secret.test/x' ) ); // 10 January, 7 pm.
$guest = Booking::request( $row->id, array( 'name' => 'Sam <b>', 'email' => 'sam@x.test', 'seats' => 2 ) );
$wait  = Booking::request( $row->id, array( 'name' => 'Wanda', 'email' => 'w@x.test', 'seats' => 1 ), true );
$page  = static fn( object $who, array $get = array() ) => BookingPage::answer( $who->token, 'GET', $get, array() );
$press = static fn( object $who, array $post ) => BookingPage::answer( $who->token, 'POST', array(), $post );
$state = static fn( object $who ) => Store::get( $who->id )->status;

$html = $page( $guest )['html'];
foreach ( array( 'You&#039;re in', 'Event', 'Wed, Jan 10, 7:00 pm – 9:00 pm', '2 people', 'secret.test', '<svg', 'Add to calendar', 'Cancel my booking' ) as $bit ) {
	has( $bit, $html );
}
lacks( 'Wanda', $html );
lacks( 'Check in', $html, 'not for guests' );
$html = $page( $wait )['html'];
has( 'You&#039;re on the waiting list', $html );
lacks( 'secret.test', $html );
lacks( '<svg', $html );

// Wrong links.
foreach ( array( '', 'nope', str_repeat( 'a', 32 ), str_repeat( "'", 32 ) ) as $bad ) {
	$got = BookingPage::answer( $bad, 'GET', array(), array() );
	same( 404, $got['status'] );
	has( 'We couldn&#039;t find that booking.', $got['html'] );
}
same( 200, $page( $guest )['status'] );

// Opening a link does nothing, whatever's in it (Review Focus 2).
foreach ( array( 'cancel', 'in', 'out' ) as $do ) {
	$page( $guest, array( 'do' => $do, 'ashbev_do' => $do ) );
	BookingPage::answer( $guest->token, 'HEAD', array( 'do' => $do ), array( 'do' => $do ) );
}
same( array( 'booked', null ), array( $state( $guest ), Store::get( $guest->id )->checked_utc ) );

// Checking in: only staff, and only once.
wp_set_current_user( wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => 'x', 'role' => 'subscriber' ) ) );
lacks( 'Check in', $page( $guest )['html'] );
$press( $guest, array( 'do' => 'in', '_wpnonce' => wp_create_nonce( 'ashbev_in_' . $guest->id ) ) );
same( null, Store::get( $guest->id )->checked_utc, 'not a subscriber' );
wp_set_current_user( 1 );
$html = $page( $guest )['html'];
has( 'Check in', $html );
has( 'This is for Wed, Jan 10, 7:00 pm – 9:00 pm, not today.', $html );
$press( $guest, array( 'do' => 'in', '_wpnonce' => 'forged' ) );
same( null, Store::get( $guest->id )->checked_utc, 'not a forgery' );
at( '2035-01-10 19:04' );
lacks( 'not today', $page( $guest )['html'] );
$nonce = wp_create_nonce( 'ashbev_in_' . $guest->id );
$got   = $press( $guest, array( 'do' => 'in', '_wpnonce' => $nonce ) );
has( BookingPage::url( $guest ), $got['redirect'] );
ok( null !== Store::get( $guest->id )->checked_utc, 'in' );
at( '2035-01-10 19:30' );
has( 'Already checked in at 7:04 pm', $page( $guest )['html'] );
lacks( 'Already', $page( $guest, array( 'ashbev_in' => '1' ) )['html'] );
$press( $guest, array( 'do' => 'in', '_wpnonce' => $nonce ) );
same( '2035-01-10 19:04:00', Store::get( $guest->id )->checked_utc, 'the first time counts' );
$press( $guest, array( 'do' => 'out', '_wpnonce' => $nonce ) );
same( null, Store::get( $guest->id )->checked_utc, 'undone' );
has( 'waiting list', $page( $wait )['html'] );
$press( $wait, array( 'do' => 'in', '_wpnonce' => wp_create_nonce( 'ashbev_in_' . $wait->id ) ) );
same( null, Store::get( $wait->id )->checked_utc, 'no place, no check-in' );

// Cancelling: too late once it's started; before, it frees the place.
wp_set_current_user( 0 );
lacks( 'Cancel my booking', $page( $guest )['html'] );
$press( $guest, array( 'do' => 'cancel' ) );
same( 'booked', $state( $guest ), 'too late' );
at( '2035-01-09 12:00' );
$got = $press( $guest, array( 'do' => 'cancel' ) );
same( BookingPage::url( $guest ), $got['redirect'] );
same( array( 'cancelled', 'booked' ), array( $state( $guest ), $state( $wait ) ) );
$html = $page( $guest )['html'];
has( 'This booking is cancelled.', $html );
lacks( 'secret.test', $html );
lacks( '<svg', $html );

// The date's off; the event's a draft.
Dates::set_status( $row->id, 'cancelled' );
$html = $page( $wait )['html'];
has( 'This date is cancelled.', $html );
lacks( '<svg', $html );
Dates::set_status( $row->id, 'on' );
wp_update_post( array( 'ID' => $row->event_id, 'post_status' => 'draft' ) );
has( 'You&#039;re in', $page( $wait )['html'] );
fresh();
done();
