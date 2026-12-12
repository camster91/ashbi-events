<?php
/**
 * Ticket buyers on the guest list, in emails, and when a date is cancelled. The first part makes its tickets straight in
 * the tables, so it runs without WooCommerce too. The rest buys real orders, with orders kept in WooCommerce's own
 * tables and then as posts.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\Ask;
use Ashbi\Events\Admin\GuestList;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Store;
use Ashbi\Events\Mail\Message;
use Ashbi\Events\Tickets;
use Automattic\WooCommerce\Utilities\OrderUtil;

global $wpdb;
fresh();
add_filter( 'pre_wp_mail', '__return_true' ); // Nothing leaves the machine.
delete_user_meta( 1, Ask::meta_key() );
delete_option( Message::OPTION );

$who = static fn( string $name, string $email, int $seats = 1 ): array => array( 'name' => $name, 'email' => $email, 'seats' => $seats );
// One guest's part of the list: from its row to the next guest's.
$part = static function ( string $html, int $guest_id ): string {
	foreach ( explode( 'id="ashbev-guest-', $html ) as $piece ) {
		if ( str_starts_with( $piece, $guest_id . '"' ) ) {
			return $piece;
		}
	}
	return '';
};
$csv = static function ( int $date_id ): array {
	$lines = array_map( static fn( string $l ): array => str_getcsv( $l, ',', '"', '' ), explode( "\r\n", rtrim( substr( GuestList::csv( $date_id ), 3 ), "\r\n" ) ) );
	$head  = array_shift( $lines );
	return array( $head, array_map( static fn( array $l ): array => array_combine( $head, $l ), $lines ) );
};

// Buttons, as pressed.
add_filter(
	'wp_redirect',
	static function ( $to ) {
		throw new RuntimeException( 'redirect:' . $to );
	},
	0
);
add_filter( 'wp_die_handler', static fn() => static function ( $message ) {
	throw new RuntimeException( 'die:' . ( is_string( $message ) ? $message : 'error' ) );
}, PHP_INT_MAX );
$press = static function ( array $post, int $date ): string {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET                      = array( 'page' => GuestList::PAGE, 'date' => (string) $date );
	$_POST                     = $post;
	$_REQUEST                  = $post;
	try {
		GuestList::load();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
$nonce = static fn(): string => wp_create_nonce( 'ashbev_guests' );

require_once ABSPATH . 'wp-admin/includes/user.php';
$manager = wp_insert_user( array( 'user_login' => 'tgm' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => Access::ROLE ) );
$sub     = wp_insert_user( array( 'user_login' => 'tgs' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );

/*
 * Straight in the tables: works with or without WooCommerce.
 */
at( '2035-01-08 12:00' );
$id = event(
	array(
		'start'    => '2035-01-10 19:00',
		'end'      => '2035-01-10 21:00',
		'join'     => 'tickets',
		'capacity' => 10,
		'tickets'  => array(
			array( 'id' => 'a1b2c3d4', 'name' => 'Adult', 'price' => '10', 'limit' => 0 ),
			array( 'id' => 'b2c3d4e5', 'name' => 'Child', 'price' => '5', 'limit' => 0 ),
		),
	),
	array( 'post_title' => 'Spring gala' )
);
$row  = rows( $id )[0];
$add  = static fn( array $cols ) => Store::add( $cols + array( 'date_id' => $row->id, 'event_id' => $id, 'source' => 'order', 'place_utc' => Store::utc() ) );
$sam  = $add( array( 'name' => 'Sam Lee', 'email' => 'sam@x.test', 'seats' => 3, 'status' => 'booked', 'order_id' => 987654 ) );
$t    = array_merge( Tickets\Store::add( $sam->id, 987654, 1, $row->id, 'a1b2c3d4', 2, 'valid' ), Tickets\Store::add( $sam->id, 987654, 2, $row->id, 'b2c3d4e5', 1, 'valid' ) );
$pat  = $add( array( 'name' => 'Pat Paying', 'email' => 'pat@x.test', 'seats' => 1, 'status' => 'held', 'order_id' => 987655, 'until_utc' => '2035-01-08 13:00:00', 'place_utc' => null ) );
$pt   = Tickets\Store::add( $pat->id, 987655, 3, $row->id, 'a1b2c3d4', 1 );
$lee  = $add( array( 'name' => 'Lee Late', 'email' => 'lee@x.test', 'seats' => 2, 'status' => 'held', 'order_id' => 987656, 'until_utc' => '2035-01-08 11:00:00', 'place_utc' => null ) );
Tickets\Store::add( $lee->id, 987656, 4, $row->id, 'b2c3d4e5', 2 );
$door = $add( array( 'name' => 'Dee Door', 'email' => 'dee@x.test', 'seats' => 1, 'status' => 'booked', 'order_id' => 987657 ) );
$dt   = Tickets\Store::add( $door->id, 987657, 5, $row->id, 'a1b2c3d4', 1, 'valid', 'door' );

$html = GuestList::html( array( 'date' => $row->id ) );
has( '4 of 10 people, 1 waiting for payment, 0 checked in', $html, 'paid seats, and seats waiting for payment' );
$mine = $part( $html, $sam->id );
has( 'Order #987654', $mine );
lacks( '<a href', $mine, 'no WooCommerce order to link to: plain text' );
has( '2 Adult, 1 Child', $mine );
has( '3 tickets', $mine );
same( 3, substr_count( $mine, 'value="in_ticket"' ), 'a check-in button for each seat' );
has( 'Adult, 1 of 3', $mine );
has( 'Child, 3 of 3', $mine );
lacks( 'value="in"', $mine, 'no check-in for the whole group' );
lacks( 'value="remove"', $mine, 'no Remove' );
has( 'Refund in WooCommerce', $mine );
lacks( 'Pay at the door', $mine );
has( 'Pay at the door', $part( $html, $door->id ) );
has( 'Cancel in WooCommerce', $part( $html, $door->id ), 'nothing was paid: cancel, not refund' );
lacks( 'Refund in WooCommerce', $part( $html, $door->id ) );
lacks( 'Cancel in WooCommerce', $mine );
same( 1, substr_count( $part( $html, $door->id ), 'value="in_ticket"' ) );
$waits = $part( $html, $pat->id );
has( 'Waiting for payment', $waits );
has( '1 Adult', $waits );
lacks( 'value="in_ticket"', $waits, 'nothing to check in yet' );
lacks( 'value="remove"', $waits );
has( 'Payment time ran out', $part( $html, $lee->id ) );
lacks( 'Waiting for payment', $part( $html, $lee->id ) );

// One seat at a time.
same( $t[0], GuestList::act( 'in_ticket', $t[0] ), 'check in one seat' );
ok( null !== Tickets\Store::get( $t[0] )->checked_utc, 'that seat is in' );
same( null, Tickets\Store::get( $t[1] )->checked_utc, 'the next isn\'t' );
same( null, Store::get( $sam->id )->checked_utc, 'the booking itself isn\'t marked' );
same( $t[0], GuestList::act( 'in_ticket', $t[0] ), 'twice is fine' );
$html = GuestList::html( array( 'date' => $row->id ) );
has( '4 of 10 people, 1 waiting for payment, 1 checked in', $html, 'counted by seat' );
$mine = $part( $html, $sam->id );
same( 1, substr_count( $mine, 'value="out_ticket"' ), 'Undo for that seat' );
same( 2, substr_count( $mine, 'value="in_ticket"' ) );
has( 'Checked in at', $mine );
same( $t[0], GuestList::act( 'out_ticket', $t[0] ), 'undo' );
same( null, Tickets\Store::get( $t[0] )->checked_utc, 'undone' );
ok( is_wp_error( GuestList::act( 'in_ticket', $pt[0] ) ), 'a seat waiting for payment can\'t be checked in' );
ok( is_wp_error( GuestList::act( 'in', $sam->id ) ), 'nor a ticket booking as a group' );
ok( is_wp_error( GuestList::act( 'remove', $sam->id ) ), 'a ticket booking can\'t be removed here' );
same( 'booked', Store::get( $sam->id )->status );
same( array( 'valid', 'valid', 'valid' ), wp_list_pluck( Tickets\Store::for_guest( $sam->id ), 'status' ), 'its tickets stay valid' );
ok( is_wp_error( GuestList::act( 'in_ticket', 999999 ) ), 'no such ticket' );
Tickets\Store::set( array( $t[2] ), 'cancelled' );
ok( is_wp_error( GuestList::act( 'in_ticket', $t[2] ) ), 'a cancelled ticket' );
same( 2, substr_count( $part( GuestList::html( array( 'date' => $row->id ) ), $sam->id ), 'value="in_ticket"' ), 'a cancelled seat has no button' );
Tickets\Store::set( array( $t[2] ), 'valid' );

// Pressed: the nonce, and the focus comes back to that seat.
has( 'die:', $press( array( 'do' => 'in_ticket', 'ticket' => (string) $t[1] ), $row->id ), 'no nonce' );
same( null, Tickets\Store::get( $t[1] )->checked_utc );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'in_ticket', 'ticket' => (string) $t[1] ), $row->id );
has( 'ashbev_said=in', $got );
has( 'ashbev_ticket=' . $t[1], $got, 'focus comes back to that seat' );
ok( null !== Tickets\Store::get( $t[1] )->checked_utc, 'checked in, pressed' );
$_GET = array( 'ashbev_ticket' => (string) $t[1] );
ok( (bool) preg_match( '~name="ticket" value="' . $t[1] . '"><button[^>]*value="out_ticket"[^>]*autofocus~', GuestList::html( array( 'date' => $row->id ) ) ), 'Undo has the focus' );
$_GET = array();
has( 'ashbev_said=out', $press( array( '_wpnonce' => $nonce(), 'do' => 'out_ticket', 'ticket' => (string) $t[1] ), $row->id ) );
same( null, Tickets\Store::get( $t[1] )->checked_utc );
has( 'ashbev_said=failed', $press( array( '_wpnonce' => $nonce(), 'do' => 'remove', 'guest' => (string) $sam->id ), $row->id ), 'Remove, forced: refused' );
same( 'booked', Store::get( $sam->id )->status );

// Who may.
wp_set_current_user( $sub );
ok( is_wp_error( GuestList::act( 'in_ticket', $t[0] ) ), 'subscriber: no' );
same( null, Tickets\Store::get( $t[0] )->checked_utc );
wp_set_current_user( $manager );
same( $t[0], GuestList::act( 'in_ticket', $t[0] ), 'events manager: yes' );
same( $t[0], GuestList::act( 'out_ticket', $t[0] ) );
wp_set_current_user( 1 );

// The download.
[ $head, $lines ] = $csv( $row->id );
same( array( 'Name', 'Email', 'People', 'Order', 'Tickets', 'Status', 'Checked in', 'Signed up' ), $head, 'Order and Tickets columns' );
$by = array_column( $lines, null, 'Email' );
same( array( '3', '#987654', '2 Adult, 1 Child', 'Coming' ), array( $by['sam@x.test']['People'], $by['sam@x.test']['Order'], $by['sam@x.test']['Tickets'], $by['sam@x.test']['Status'] ) );
same( 'Waiting for payment', $by['pat@x.test']['Status'] );
same( 'Payment time ran out', $by['lee@x.test']['Status'] );
GuestList::act( 'in_ticket', $t[2] );
[ , $lines ] = $csv( $row->id );
same( '2035-01-08 12:00', array_column( $lines, null, 'Email' )['sam@x.test']['Checked in'], 'when a seat came' );
GuestList::act( 'out_ticket', $t[2] );

// Emails: tickets, not people, and the order.
update_option( Message::OPTION, array( 'changed' => array( 'subject' => '', 'message' => 'For {people}.' ) ) );
$mail = Message::make( Store::get( $sam->id ), 'changed' ) ?? array( 'html' => '' );
has( 'For 3 tickets.', $mail['html'] );
has( 'Sam Lee · 3 tickets', $mail['html'] );
has( '#987654', $mail['html'], 'names the order' );
has( 'For 1 ticket.', Message::make( Store::get( $door->id ), 'changed' )['html'] ?? '' );
delete_option( Message::OPTION );

// Hand-adding to a ticket event: a free booking, checked in as a group, with Stage 2's warning when it's full.
$html = GuestList::html( array( 'date' => $row->id ) );
has( 'Add someone by hand', $html );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( 'Hana Hand', 'hana@x.test', 6 ) ), $row->id );
same( '', $got, 'too many: stays on the page' );
$html = GuestList::html( array( 'date' => $row->id ) );
has( 'Only 5 spots left. Add them anyway?', $html, 'Stage 2\'s warning' );
has( 'Add anyway', $html );
has( 'ashbev_said=added', $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'over' => '1', 'ashbev' => $who( 'Hana Hand', 'hana@x.test', 6 ) ), $row->id ) );
$hana = Store::find( $row->id, 'hana@x.test' );
same( array( 'booked', 'hand', 6 ), array( $hana->status, $hana->source, $hana->seats ) );
same( array(), Tickets\Store::for_guest( $hana->id ), 'no tickets' );
$hers = $part( GuestList::html( array( 'date' => $row->id ) ), $hana->id );
has( 'value="in"', $hers, 'checked in as a group' );
has( 'value="remove"', $hers, 'and removed as usual' );
lacks( 'Order #', $hers );
same( $hana->id, GuestList::act( 'in', $hana->id ) );
has( '10 of 10 people, 1 waiting for payment, 6 checked in', GuestList::html( array( 'date' => $row->id ) ) );
$full = Booking::add( $row->id, $who( 'Fay Full', 'fay@x.test' ) );
ok( is_wp_error( $full ) && 'full' === $full->get_error_code(), 'full' );

// The list of dates counts the same way.
has( '10 of 10 people, 1 waiting for payment', GuestList::html( array() ) );

// Cancelling the date: only paid seats are emailed; every order is listed. Without WooCommerce there's nothing to link.
same( array( 987654 => 'paid', 987655 => 'unpaid', 987656 => 'unpaid', 987657 => 'door' ), Ask::orders( $row->id ), 'paid at the door is its own kind' );
Ask::watch( $id, static fn() => Sync::locked( $id, static fn() => Dates::set_status( $row->id, 'cancelled' ) ) );
$panel = wp_strip_all_tags( Ask::panel() );
has( '#987654, #987655 (not paid), #987656 (not paid), #987657 (pay at the door)', $panel, 'listed as paying at the door' );
Ask::answer( get_user_meta( 1, Ask::meta_key(), true )['key'], false );

if ( ! shop() ) {
	wp_delete_user( $manager );
	wp_delete_user( $sub );
	$_POST = $_REQUEST = $_GET = array();
	wp_clear_scheduled_hook( 'ashbev_mail' );
	at( null );
	fresh();
	done();
	return;
}

/*
 * Real orders, in both kinds of order storage.
 */
$was      = OrderUtil::custom_orders_table_usage_is_enabled();
$hold_was = get_option( 'woocommerce_hold_stock_minutes' );
foreach ( array( 'hpos', 'posts' ) as $kind ) {
	fresh();
	storage( $kind );
	update_option( 'woocommerce_hold_stock_minutes', '' );
	delete_user_meta( 1, Ask::meta_key() );
	$k = " ($kind)";

	at( '2035-01-08 12:00' );
	$row  = tickets( 40 );
	$late = buy( $row, array( 'Child' => 1 ) ); // Never paid: its hold runs out.
	at( '2035-01-08 13:01' );
	$paid = buy( $row, array( 'Adult' => 2, 'Child' => 1 ) );
	$paid->payment_complete( 'test-1' );
	$cod = buy( $row, array( 'Adult' => 2 ), 'cod' );
	$cod->update_status( 'processing' );
	$wait = buy( $row, array( 'Adult' => 3 ) );
	Booking::add( $row->id, $who( 'Hal Hand', 'hal@x.test', 10 ) );
	Booking::add( $row->id, $who( 'Ivy Hand', 'ivy@x.test', 8 ) );
	$guest = static fn( WC_Order $order ): object => Store::for_orders( array( $order->get_id() ) )[0];

	$html = GuestList::html( array( 'date' => $row->id ) );
	has( '23 of 40 people, 3 waiting for payment', $html, 'the numbers' . $k );
	$mine = $part( $html, $guest( $paid )->id );
	has( 'Order #' . $paid->get_order_number(), $mine );
	has( '<a href="' . esc_url( $paid->get_edit_order_url() ) . '">Order #' . $paid->get_order_number() . '</a>', $mine, 'linked for whoever can edit orders' . $k );
	has( '2 Adult, 1 Child', $mine );
	has( 'Cancel in WooCommerce', $part( $html, $guest( $cod )->id ), 'cash on delivery, not paid yet: cancel' . $k );
	lacks( 'Refund in WooCommerce', $part( $html, $guest( $cod )->id ) );
	has( 'Refund in WooCommerce', $mine );
	same( 3, substr_count( $mine, 'value="in_ticket"' ), 'a button for each seat' . $k );
	has( 'Refund in WooCommerce', $mine );
	ok( (bool) preg_match( '~<a[^>]*href="' . preg_quote( esc_url( $paid->get_edit_order_url() ), '~' ) . '"[^>]*>Refund in WooCommerce~', $mine ), 'Refund in WooCommerce goes to the order' . $k );
	lacks( 'value="remove"', $mine );
	$theirs = $part( $html, $guest( $cod )->id );
	has( 'Pay at the door', $theirs );
	same( 2, substr_count( $theirs, 'value="in_ticket"' ) );
	has( 'Waiting for payment', $part( $html, $guest( $wait )->id ) );
	has( 'Payment time ran out', $part( $html, $guest( $late )->id ) );
	same( 2, substr_count( $html, 'value="remove"' ), 'Remove only for people added by hand' . $k );

	// Someone who can't edit orders sees the order's number, not a link.
	wp_set_current_user( $manager );
	ok( ! current_user_can( 'edit_shop_orders' ), 'an events manager can\'t edit orders' );
	$html = GuestList::html( array( 'date' => $row->id ) );
	$mine = $part( $html, $guest( $paid )->id );
	has( 'Order #' . $paid->get_order_number(), $mine );
	lacks( esc_url( $paid->get_edit_order_url() ), $html, 'no link to the order' . $k );
	has( 'Refund in WooCommerce', $mine );
	$seat = Tickets\Store::for_order( $paid->get_id() )[0]->id;
	same( $seat, GuestList::act( 'in_ticket', $seat ), 'checks in a seat' . $k );
	has( '1 checked in', GuestList::html( array( 'date' => $row->id ) ) );
	wp_set_current_user( 1 );

	// The download.
	[ $head, $lines ] = $csv( $row->id );
	ok( in_array( 'Order', $head, true ) && in_array( 'Tickets', $head, true ), 'Order and Tickets columns' . $k );
	$by = array_column( $lines, null, 'Order' );
	same( '2 Adult, 1 Child', $by[ '#' . $paid->get_order_number() ]['Tickets'] ?? '' );
	same( 'Waiting for payment', $by[ '#' . $wait->get_order_number() ]['Status'] ?? '' );
	same( 'Payment time ran out', $by[ '#' . $late->get_order_number() ]['Status'] ?? '' );

	// Cancelling a date with 2 paid orders and 1 unpaid: asks about 2 guests, lists every order, refunds nothing.
	$off = tickets( 10 );
	$a   = buy( $off, array( 'Adult' => 1 ) );
	$a->payment_complete( 'test-a' );
	$b = buy( $off, array( 'Adult' => 2, 'Child' => 1 ) );
	$b->payment_complete( 'test-b' );
	$u = buy( $off, array( 'Child' => 1 ) );
	Ask::watch( $off->event_id, static fn() => Sync::locked( $off->event_id, static fn() => Dates::set_status( $off->id, 'cancelled' ) ) );
	$panel = Ask::panel();
	has( 'Email 2 guests about this?', $panel, 'only the paid' . $k );
	has( 'Orders to refund or cancel in WooCommerce: #' . $a->get_order_number() . ', #' . $b->get_order_number() . ', #' . $u->get_order_number() . ' (not paid)', wp_strip_all_tags( $panel ), 'every order' . $k );
	has( esc_url( $u->get_edit_order_url() ), $panel, 'each linked' );
	same( array( $a->get_id() => 'paid', $b->get_id() => 'paid', $u->get_id() => 'unpaid' ), Ask::orders( $off->id ) );
	$key = get_user_meta( 1, Ask::meta_key(), true )['key'];
	same( 2, Ask::answer( $key, true ), 'two emails' . $k );
	$queued = $wpdb->get_col( $wpdb->prepare( "SELECT m.guest_id FROM {$wpdb->prefix}ashbev_mail m JOIN {$wpdb->prefix}ashbev_guests g ON g.id = m.guest_id WHERE g.date_id = %d AND m.kind = 'off' ORDER BY m.id", $off->id ) );
	same( array( $guest( $a )->id, $guest( $b )->id ), array_map( 'intval', $queued ), 'to the paid orders\' guests' );
	same( array( 'processing', 'processing', 'pending' ), array( wc_get_order( $a->get_id() )->get_status(), wc_get_order( $b->get_id() )->get_status(), wc_get_order( $u->get_id() )->get_status() ), 'no order changed' . $k );
	same( 0, count( wc_get_order( $a->get_id() )->get_refunds() ) + count( wc_get_order( $b->get_id() )->get_refunds() ), 'nothing refunded' );
	same( array( 'valid', 'valid', 'valid' ), wp_list_pluck( Tickets\Store::for_order( $b->get_id() ), 'status' ), 'tickets as they were' );
	$mail = Message::make( Store::get( $guest( $b )->id ), 'off' ) ?? array( 'html' => '' );
	has( '#' . $b->get_order_number(), $mail['html'], 'the cancelled email names the order' . $k );
	has( 'Sam · 3 tickets', $mail['html'] );
	update_option( Message::OPTION, array( 'off' => array( 'subject' => '', 'message' => '{people} for {event}.' ) ) );
	has( '3 tickets for Gala.', Message::make( Store::get( $guest( $b )->id ), 'off' )['html'] ?? '' );
	delete_option( Message::OPTION );

	// A cancelled date with only unpaid orders: nobody to email, but the orders are still listed.
	$none = tickets( 5 );
	$p    = buy( $none, array( 'Adult' => 1 ) );
	Ask::watch( $none->event_id, static fn() => Sync::locked( $none->event_id, static fn() => Dates::set_status( $none->id, 'cancelled' ) ) );
	$panel = Ask::panel();
	lacks( 'Email', strip_tags( $panel ) );
	has( 'Orders to refund or cancel in WooCommerce: #' . $p->get_order_number() . ' (not paid)', wp_strip_all_tags( $panel ) );
	same( 0, Ask::answer( get_user_meta( 1, Ask::meta_key(), true )['key'], true ), 'nobody emailed' );
	same( '', Ask::panel(), 'answered' );

	// Hand-adding to a ticket event that's sold out.
	$small = tickets( 2 );
	buy( $small, array( 'Adult' => 2 ) )->payment_complete( 'test-s' );
	$no = GuestList::add( $small->id, $who( 'Gus Guest', 'gus@x.test' ), false );
	ok( is_wp_error( $no ) && 'full' === $no->get_error_code(), 'full' . $k );
	same( '', $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( 'Gus Guest', 'gus@x.test' ) ), $small->id ) );
	has( 'This date is full. Add them anyway?', GuestList::html( array( 'date' => $small->id ) ), 'Stage 2\'s warning' . $k );
	$gus = GuestList::add( $small->id, $who( 'Gus Guest', 'gus@x.test' ), true );
	same( array( 'booked', 'hand' ), array( $gus->status ?? '', $gus->source ?? '' ), 'added anyway' . $k );
	has( '3 of 2 people', GuestList::html( array( 'date' => $small->id ) ) );
	at( null );
}

wp_delete_user( $manager );
wp_delete_user( $sub );
$_POST = $_REQUEST = $_GET = array();
wp_clear_scheduled_hook( 'ashbev_mail' );
at( null );
fresh();
storage( $was ? 'hpos' : 'posts' );
update_option( 'woocommerce_hold_stock_minutes', $hold_was );
done();
