<?php
/**
 * Paid, so tickets: issued once, late payments, "Pay at the door", and "Issue tickets anyway". Run by orders-hpos.php
 * and orders-posts.php, each from fresh().
 */

use Ashbi\Events\Admin\Menu;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Guests;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Needs;
use Ashbi\Events\Tickets\Orders;
use Ashbi\Events\Tickets\Seats;

global $wpdb;
$hold_was = get_option( 'woocommerce_hold_stock_minutes' );
update_option( 'woocommerce_hold_stock_minutes', '' );
$later    = static fn( int $minutes ): string => gmdate( 'Y-m-d H:i:s', Sync::now() + $minutes * MINUTE_IN_SECONDS );
$statuses = static fn( WC_Order $order ): array => wp_list_pluck( Tickets\Store::for_order( $order->get_id() ), 'status' );
$notes    = static fn( WC_Order $order ): array => array_values( array_filter( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ), static fn( $text ) => str_contains( (string) $text, 'No tickets were issued' ) ) );
$queued   = static fn( array $guest_ids ): int => $guest_ids ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE guest_id IN (" . implode( ',', array_map( 'intval', $guest_ids ) ) . ')' ) : 0;
$mails    = array();
$catch    = static function ( $sent, $mail ) use ( &$mails ) {
	$mails[] = $mail;
	return true;
};
// Only ours: WooCommerce sends its own emails as orders are paid.
$ours = static fn( array $mails ): array => array_values( array_filter( $mails, static fn( $mail ) => str_contains( (string) ( $mail['subject'] ?? '' ), 'no tickets were issued' ) ) );

$heard  = array();
$listen = static function ( $guest, $kind ) use ( &$heard ): void {
	$heard[] = array( $guest->id, $kind, $guest->quiet ?? null );
};
add_action( 'ashbev_booking', $listen, 10, 2 );
$row = tickets( 2 );
$o   = buy( $row, array( 'Adult' => 2 ) );
$o->payment_complete( 'test-1' );
$guest = Guests\Store::for_date( $row->id )[0];
same( array( 'booked', 2, null ), array( $guest->status, $guest->seats, $guest->until_utc ) );
ok( null !== $guest->place_utc, 'booked now' );
same( array( 'valid', 'valid' ), wp_list_pluck( Tickets\Store::for_guest( $guest->id ), 'status' ) );
same( array( '', '' ), wp_list_pluck( Tickets\Store::for_guest( $guest->id ), 'pay' ) );
same( 0, $queued( array( $guest->id ) ), 'no "booked" email from us: WooCommerce\'s order email carries the link' );
same( array( array( $guest->id, 'booked', true ) ), $heard, 'told as booked, quietly' );
wc_get_order( $o->get_id() )->update_status( 'completed' );
same( 1, count( $heard ), 'once' );
remove_action( 'ashbev_booking', $listen, 10 );
same( 2, count( Tickets\Store::for_order( $o->get_id() ) ), 'issued once' );
same( array( 'valid', 'valid' ), $statuses( $o ) );
same( 1, count( Guests\Store::for_orders( array( $o->get_id() ) ) ), 'one booking' );
same( 0, Places::left( $row, true ) );

// A gateway that reports payment twice, and paid() run again by hand: still once.
$twice = buy( $two = tickets( 5 ), array( 'Adult' => 1, 'Child' => 1 ) );
$twice->payment_complete( 'test-a' );
wc_get_order( $twice->get_id() )->payment_complete( 'test-b' );
Orders::paid( $twice->get_id() );
same( array( 'valid', 'valid' ), $statuses( $twice ), 'issued once' );
same( array( 'already' ), array_values( Seats::issue( $twice->get_id(), Orders::lines( $twice ), array( 'name' => 'Sam', 'email' => 'sam@x.test' ) ) ) );
same( 3, Places::left( $two, true ) );

// Paid from several processes at once: issued once.
$race = buy( $two, array( 'Adult' => 2 ) );
remove_action( 'woocommerce_order_status_processing', array( Orders::class, 'paid' ), 5 );
$race->update_status( 'processing' );
add_action( 'woocommerce_order_status_processing', array( Orders::class, 'paid' ), 5 );
same( array( 'held', 'held' ), $statuses( $race ), 'not issued yet' );
$go = array_map( static fn( $i ) => elsewhere( "require '" . dirname( __DIR__ ) . "/wp.php'; Ashbi\\Events\\Tickets\\Orders::paid( {$race->get_id()} ); echo 'done';" ), range( 1, 4 ) );
foreach ( $go as $wait ) {
	has( 'done', $wait() );
}
same( array( 'valid', 'valid' ), $statuses( $race ), 'four at once: issued once' );
same( array( 'booked' ), wp_list_pluck( Guests\Store::for_orders( array( $race->get_id() ) ), 'status' ) );
same( 1, Places::left( $two, true ) );

// Paid late, into a full date.
$late = buy( $one = tickets( 1 ), array( 'Adult' => 1 ) );
at( $later( 61 ) );
buy( $one, array( 'Adult' => 1 ) )->payment_complete( 'test-2' );
add_filter( 'pre_wp_mail', $catch, 10, 2 );
$late->payment_complete( 'test-3' );
same( array( 'cancelled' ), $statuses( $late ), 'no valid ticket' );
same( 'late', Needs::all()[0]['kind'] );
same( $late->get_id(), Needs::all()[0]['order'] );
same( array( get_option( 'admin_email' ) ), array_column( $ours( $mails ), 'to' ), 'the admin address is told, once' );
$said = 'Paid after its seats were released, and ' . Details::when( $one ) . ' is full. No tickets were issued. Refund the order, or issue tickets anyway from Events → Guests.';
same( array( $said ), $notes( $late ), 'an order note' );
has( $said, (string) ( $ours( $mails )[0]['message'] ?? '' ) );
same( 'processing', wc_get_order( $late->get_id() )->get_status(), 'its status is left alone' );
// Completed later, and paid() again: still one entry, one email, one note.
wc_get_order( $late->get_id() )->update_status( 'completed' );
Orders::paid( $late->get_id() );
same( 1, count( Needs::all() ) );
same( 1, count( $ours( $mails ) ), 'one email for each order and kind' );
same( 1, count( $notes( $late ) ) );
same( array( 'cancelled' ), $statuses( $late ) );
same( 0, Places::left( $one, true ) );

// The owner sees it on the Events list and the guest list, with "Issue tickets anyway".
$panel = Needs::panel();
has( 'Order #' . $late->get_order_number(), $panel );
has( esc_html( $said ), $panel );
has( 'Issue tickets anyway', $panel );
has( 'name="action" value="ashbev_issue"', $panel );
has( esc_url( $late->get_edit_order_url() ), $panel, 'the order is linked for people who can edit orders' );
$manager = wp_insert_user( array( 'user_login' => 'evman' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => Access::ROLE ) );
wp_set_current_user( $manager );
ok( ! current_user_can( 'edit_shop_orders' ), 'an events manager can\'t edit orders' );
$panel = Needs::panel();
has( 'Order #' . $late->get_order_number(), $panel );
has( 'Issue tickets anyway', $panel );
lacks( esc_url( $late->get_edit_order_url() ), $panel, 'no order link for them' );
$subscriber = wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $subscriber );
same( '', Needs::panel(), 'nothing for people who can\'t look after events' );
wp_set_current_user( 1 );
ob_start();
Ashbi\Events\Admin\EventList::screen();
$list = (string) ob_get_clean();
has( 'Issue tickets anyway', $list, 'on the Events list' );
$_GET = array( 'page' => Ashbi\Events\Admin\GuestList::PAGE );
ob_start();
Ashbi\Events\Admin\GuestList::screen();
$guests = (string) ob_get_clean();
has( 'Issue tickets anyway', $guests, 'on the guest list' );
$_GET = array();

// "Issue tickets anyway", as pressed: a nonce, and only for people who look after events.
add_filter(
	'wp_redirect',
	$redirect = static function ( $to ) {
		throw new RuntimeException( 'redirect:' . $to );
	},
	0
);
add_filter(
	'wp_die_handler',
	$die = static fn() => static function ( $message ) {
		throw new RuntimeException( 'die:' . ( is_string( $message ) ? $message : 'error' ) );
	},
	PHP_INT_MAX
);
$press = static function ( array $post ): string {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = $post;
	$_REQUEST                  = $post;
	try {
		Needs::handle();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
$nonce = static fn( int $order_id ): string => wp_create_nonce( 'ashbev_issue_' . $order_id );
has( 'die:', $press( array( 'order' => (string) $late->get_id(), '_wpnonce' => 'nope' ) ), 'a forged press is refused' );
same( array( 'cancelled' ), $statuses( $late ) );
wp_set_current_user( $subscriber );
has( 'die:', $press( array( 'order' => (string) $late->get_id(), '_wpnonce' => $nonce( $late->get_id() ) ) ), 'only people who look after events' );
same( array( 'cancelled' ), $statuses( $late ) );
wp_set_current_user( $manager );
$got = $press( array( 'order' => (string) $late->get_id(), '_wpnonce' => $nonce( $late->get_id() ) ) );
has( 'redirect:', $got );
has( 'ashbev_said=issued', $got );
same( array( 'cancelled', 'valid' ), $statuses( $late ), 'issued, over capacity' );
same( 2, Places::sold( $one, true )[ type_id( $one, 'Adult' ) ] ?? 0, 'two tickets for one place' );
same( 0, Places::left( $one, true ) );
same( array(), Needs::all(), 'the entry is cleared' );
same( 1, count( array_filter( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $late->get_id() ) ), 'content' ), static fn( $text ) => str_contains( (string) $text, 'Tickets issued anyway' ) ) ), 'noted on the order' );
has( 'redirect:', $press( array( 'order' => (string) $late->get_id(), '_wpnonce' => $nonce( $late->get_id() ) ) ), 'pressed twice' );
same( array( 'cancelled', 'valid' ), $statuses( $late ), 'still once' );
$_GET = array( 'ashbev_said' => 'issued' );
has( 'Tickets issued.', Menu::notice() );
$_GET = array();
wp_set_current_user( 1 );
same( 1, count( $ours( $mails ) ), 'no more emails' );

// Paid late with room left: tickets issued.
$roomy = tickets( 3 );
$slow  = buy( $roomy, array( 'Adult' => 2 ) );
at( $later( 61 ) );
$slow->payment_complete( 'test-4' );
same( array( 'valid', 'valid' ), $statuses( $slow ) );
same( array( 'booked' ), wp_list_pluck( Guests\Store::for_orders( array( $slow->get_id() ) ), 'status' ) );
same( 1, Places::left( $roomy, true ) );
// Cancelled while waiting (its seats let go), then paid with room left: issued too.
$back = buy( $roomy, array( 'Child' => 1 ) );
$back->update_status( 'cancelled' );
same( 1, Places::left( $roomy, true ) );
wc_get_order( $back->get_id() )->payment_complete( 'test-5' );
same( array( 'cancelled', 'valid' ), $statuses( $back ) );
same( 0, Places::left( $roomy, true ) );
same( array(), Needs::all() );
same( 1, count( $ours( $mails ) ), 'nobody is told when there was room' );

// A refund clears the entry too.
$gone = buy( $roomy, array( 'Adult' => 1 ) );
same( true, is_wp_error( $gone ), 'full' );
$gone = order( $roomy, array( 'Adult' => 1 ) ); // Placed when there was room, and its seats let go since.
$gone->payment_complete( 'test-6' );
same( array(), $statuses( $gone ), 'no hold, no room: no tickets' );
same( array( 'late' ), array_column( Needs::all(), 'kind' ) );
wc_create_refund( array( 'order_id' => $gone->get_id(), 'amount' => 10 ) );
same( array(), Needs::all(), 'refunded: cleared' );

// A cancelled date: "off", and the owner is told.
$off = tickets( 3 );
$cut = buy( $off, array( 'Adult' => 1 ) );
Dates::set_status( $off->id, 'cancelled' );
same( array( $off->id => 'off' ), Seats::issue( $cut->get_id(), Orders::lines( $cut ), array( 'name' => 'Sam', 'email' => 'sam@x.test' ), '', true ), 'even anyway' );
same( array( 'cancelled' ), $statuses( $cut ) );
$cut->payment_complete( 'test-7' );
same( array( 'late' ), array_column( Needs::all(), 'kind' ) );
same( array( 'Paid for ' . Details::when( Dates::get( $off->id ) ) . ', which was cancelled. No tickets were issued. Refund the order.' ), $notes( $cut ) );
lacks( 'Issue tickets anyway', Needs::panel(), 'no tickets for a cancelled date' );
Needs::done( $cut->get_id(), 'late' );
same( array(), Needs::all() );

// Cash on delivery: "Pay at the door" until it's completed.
$door = tickets( 3 );
$cod  = buy( $door, array( 'Adult' => 2 ), 'cod' );
$cod->update_status( 'processing' );
same( array( 'valid', 'valid' ), $statuses( $cod ) );
same( array( 'door', 'door' ), wp_list_pluck( Tickets\Store::for_order( $cod->get_id() ), 'pay' ) );
wc_get_order( $cod->get_id() )->update_status( 'completed' );
same( array( '', '' ), wp_list_pluck( Tickets\Store::for_order( $cod->get_id() ), 'pay' ), 'settled' );
same( array( 'valid', 'valid' ), $statuses( $cod ) );

// Bank transfer: held while on-hold, however long, then valid when the owner marks it paid.
$bank = buy( $door, array( 'Child' => 1 ), 'bacs' );
$bank->update_status( 'on-hold' );
at( $later( 30 * 24 * 60 ) );
same( array( 'held' ), $statuses( $bank ) );
wc_get_order( $bank->get_id() )->update_status( 'processing' );
same( array( 'valid' ), $statuses( $bank ) );
same( array( '' ), wp_list_pluck( Tickets\Store::for_order( $bank->get_id() ), 'pay' ) );
same( 0, $queued( wp_list_pluck( Guests\Store::for_orders( array( $bank->get_id(), $cod->get_id() ) ), 'id' ) ), 'no "booked" emails' );

// The owner adds a ticket to an order waiting for a cheque, then marks it paid: every ticket it has now is issued,
// when there's room.
$grow = static function ( WC_Order $order, int $count ): WC_Order {
	$order = wc_get_order( $order->get_id() );
	$item  = current( $order->get_items() );
	$item->set_quantity( $count );
	$item->save();
	$order->calculate_totals();
	return $order;
};
$wide = tickets( 5 );
$more = buy( $wide, array( 'Adult' => 2 ) );
$more->update_status( 'on-hold' );
$grow( $more, 3 )->update_status( 'processing' );
same( array( 'valid', 'valid', 'valid' ), $statuses( $more ), 'three tickets for three' );
$booking = Guests\Store::for_orders( array( $more->get_id() ) );
same( array( array( 'booked', 3 ) ), array_map( static fn( $g ) => array( $g->status, $g->seats ), $booking ), 'one booking, three seats' );
same( 2, Places::left( $wide, true ) );
ok( ! Needs::get( $more->get_id(), 'late' ), 'nothing to ask' );
// A hold that ran out, then one more ticket added: both are issued, since there's room.
$lapse = buy( $wide, array( 'Child' => 1 ) );
at( $later( 61 ) );
$grow( $lapse, 2 )->payment_complete( 'test-8' );
same( array( 'valid', 'valid' ), $statuses( $lapse ), 'two tickets for two' );
same( 0, Places::left( $wide, true ) );

// The same on a date with no room for the extra ticket: the two it held are issued, and the owner is told.
$tight = tickets( 2 );
$short = buy( $tight, array( 'Adult' => 2 ) );
$short->update_status( 'on-hold' );
$mails = array();
$grow( $short, 3 )->update_status( 'processing' );
same( array( 'valid', 'valid' ), $statuses( $short ), 'the two it held' );
same( 0, Places::left( $tight, true ) );
same( 2, Guests\Store::for_orders( array( $short->get_id() ) )[0]->seats, 'not over capacity' );
$need = Needs::get( $short->get_id(), 'late' );
same( array( $tight->id => 'short' ), $need['data']['dates'] ?? null, 'a "Needs you" entry' );
$said = 'More tickets were added to it after it was placed, and ' . Details::when( $tight ) . ' is full, so the extra tickets weren\'t issued. Refund them, or issue them anyway from Events → Guests.';
same( $said, $need ? Needs::text( $need ) : '' );
same( 1, count( array_filter( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $short->get_id() ) ), 'content' ), static fn( $text ) => $said === $text ) ), 'an order note' );
$told = array_values( array_filter( $mails, static fn( $mail ) => str_contains( (string) ( $mail['subject'] ?? '' ), 'Order #' . $short->get_order_number() . ' was paid' ) ) );
same( array( get_option( 'admin_email' ) ), array_column( $told, 'to' ), 'the admin address is told, once' );
has( 'some tickets weren\'t issued', (string) ( $told[0]['subject'] ?? '' ) );
has( 'Issue tickets anyway', Needs::panel() );
// Completed later: still the same, told once.
wc_get_order( $short->get_id() )->update_status( 'completed' );
same( array( 'valid', 'valid' ), $statuses( $short ) );
ok( (bool) Needs::get( $short->get_id(), 'late' ), 'still waiting on the owner' );
same( 1, count( array_filter( $mails, static fn( $mail ) => str_contains( (string) ( $mail['subject'] ?? '' ), 'Order #' . $short->get_order_number() . ' was paid' ) ) ) );
// "Issue tickets anyway": the extra one, over capacity.
same( 'issued', Orders::anyway( $short->get_id() ) );
same( array( 'valid', 'valid', 'valid' ), $statuses( $short ) );
same( 3, Guests\Store::for_orders( array( $short->get_id() ) )[0]->seats );
ok( ! Needs::get( $short->get_id(), 'late' ), 'cleared' );
same( 'failed', Orders::anyway( $short->get_id() ), 'pressed again: nothing to do' );
same( 3, count( $statuses( $short ) ), 'still three' );

// A hold whose tickets no longer match the order's lines, as when the owner swapped a line for a new one, paid on a
// date with no room: no tickets, never over capacity.
$swap_on = tickets( 2 );
$swap    = buy( $swap_on, array( 'Adult' => 1 ) );
buy( $swap_on, array( 'Child' => 1 ) )->payment_complete( 'test-9' );
$swap = wc_get_order( $swap->get_id() );
$swap->remove_item( array_key_first( $swap->get_items() ) );
line( $swap, $swap_on, 'Adult', 2 );
$swap->calculate_totals();
$swap->payment_complete( 'test-10' );
same( array(), array_values( array_filter( $statuses( $swap ), static fn( $s ) => 'cancelled' !== $s ) ), 'no tickets' );
same( 1, Places::left( $swap_on, true ), 'never over capacity' );
same( array( $swap_on->id => 'full' ), Needs::get( $swap->get_id(), 'late' )['data']['dates'] ?? null, 'the owner is told' );

// Paid late into a full date, then a seat frees and it's completed: its tickets are issued, and "Needs you" lets it go.
$again = tickets( 1 );
$slow2 = buy( $again, array( 'Adult' => 1 ) );
at( $later( 61 ) );
$taker = buy( $again, array( 'Adult' => 1 ) );
$taker->payment_complete( 'test-11' );
$slow2->payment_complete( 'test-12' );
ok( (bool) Needs::get( $slow2->get_id(), 'late' ), 'late' );
wc_get_order( $taker->get_id() )->update_status( 'cancelled' );
wc_get_order( $slow2->get_id() )->update_status( 'completed' );
same( array( 'cancelled', 'valid' ), $statuses( $slow2 ), 'issued once there was room' );
ok( ! Needs::get( $slow2->get_id(), 'late' ), 'no longer waiting on the owner' );
at( null );

remove_filter( 'pre_wp_mail', $catch, 10 );
remove_filter( 'wp_redirect', $redirect, 0 );
remove_filter( 'wp_die_handler', $die, PHP_INT_MAX );
$_POST    = array();
$_REQUEST = array();
update_option( 'woocommerce_hold_stock_minutes', $hold_was );
