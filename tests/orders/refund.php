<?php
/**
 * Refunds cancel tickets: unused ones first, newest first; an amount-only refund asks the owner which; a fully
 * refunded or cancelled order cancels them all; and nothing brings them back. Run by orders-hpos.php and
 * orders-posts.php, each from fresh().
 */

use Ashbi\Events\Guests;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Needs;
use Ashbi\Events\Tickets\Orders;
use Ashbi\Events\Tickets\Refunds;
use Ashbi\Events\Tickets\Seats;
use Ashbi\Events\Tickets\TicketPage;

$statuses = static fn( WC_Order $order ): array => wp_list_pluck( Tickets\Store::for_order( $order->get_id() ), 'status' );
$notes    = static fn( WC_Order $order, string $about ): array => array_values( array_filter( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ), static fn( $text ) => str_contains( (string) $text, $about ) ) );
$mails    = array();
$catch    = static function ( $sent, $mail ) use ( &$mails ) {
	$mails[] = $mail;
	return true;
};
add_filter( 'pre_wp_mail', $catch, 10, 2 );
// Only ours: WooCommerce sends its own emails about refunds.
$ours  = static fn( array $mails ): array => array_values( array_filter( $mails, static fn( $mail ) => str_contains( (string) ( $mail['subject'] ?? '' ), 'choose which tickets to cancel' ) ) );
$heard = array();
add_action(
	'ashbev_booking',
	$listen = static function ( $guest, $kind ) use ( &$heard ): void {
		if ( 'cancelled' === $kind ) {
			$heard[] = array( $guest->id, $kind );
		}
	},
	10,
	2
);
$booking = static fn( WC_Order $order ): object => Guests\Store::for_orders( array( $order->get_id() ) )[0];

// Three tickets, one checked in; the owner refunds one of them. The checked-in one stays valid; an unused one, the
// newest, is cancelled, and its seat frees.
$row = tickets( 5 );
$o   = buy( $row, array( 'Adult' => 3 ) );
$o->payment_complete( 'test-1' );
[ $t1, $t2, $t3 ] = Tickets\Store::for_order( $o->get_id() );
ok( Tickets\Store::check_in( $t1->id ), 'checked in' );
same( 2, Places::left( $row, true ) );
$item = array_key_first( $o->get_items() );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 10, 'line_items' => array( $item => array( 'qty' => 1, 'refund_total' => 10 ) ) ) );
same( array( 'valid', 'valid', 'cancelled' ), $statuses( $o ), 'unused first, newest first' );
same( 3, Places::left( $row, true ) );
same( array( 'booked', 3 - 1 ), array( $booking( $o )->status, $booking( $o )->seats ), 'its booking has two seats now' );
ok( null !== Tickets\Store::get( $t1->id )->checked_utc, 'the checked-in ticket is still checked in' );
same( array(), Needs::all(), 'it said which tickets: nothing to ask' );
same( array(), $heard, 'the booking still stands: nobody is told it was cancelled' );
same( 1, count( $notes( $o, '1 ticket cancelled' ) ), 'noted on the order' );

// An amount-only refund asks the owner, once.
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 5 ) );
same( array( 'refund' ), array_column( Needs::all(), 'kind' ) );
same( $o->get_id(), Needs::all()[0]['order'] );
same( array( 'valid', 'valid', 'cancelled' ), $statuses( $o ), 'nothing cancelled without asking' );
$said = 'Order #' . $o->get_order_number() . ' was refunded $5.00 but didn\'t say which tickets. Choose which to cancel.';
same( $said, Needs::text( Needs::all()[0] ) );
same( array( $said ), $notes( $o, 'Choose which to cancel' ), 'an order note' );
same( array( get_option( 'admin_email' ) ), array_column( $ours( $mails ), 'to' ), 'the admin address is told' );
has( $said, (string) ( $ours( $mails )[0]['message'] ?? '' ) );
lacks( '&#36;', (string) ( $ours( $mails )[0]['message'] ?? '' ), 'plain text' );
// Another one before the owner chose: the amounts add up, and nobody is told again.
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 2 ) );
same( 1, count( Needs::all() ) );
has( 'was refunded $7.00', Needs::text( Needs::all()[0] ) );
same( 1, count( $ours( $mails ) ), 'one email' );
same( 1, count( $notes( $o, 'Choose which to cancel' ) ), 'one note' );

// The owner sees a box for each valid ticket, on the Events list and the guest list.
$panel = Needs::panel();
has( 'Order #' . $o->get_order_number(), $panel );
has( 'Choose which to cancel', $panel );
has( 'name="action" value="ashbev_choose"', $panel );
has( 'name="tickets[]" value="' . $t1->id . '"', $panel );
has( 'name="tickets[]" value="' . $t2->id . '"', $panel );
lacks( 'name="tickets[]" value="' . $t3->id . '"', $panel, 'no box for a cancelled ticket' );
has( 'Checked in', $panel );
has( 'Adult, 1 of 3', $panel );
$_GET = array( 'page' => Ashbi\Events\Admin\GuestList::PAGE );
ob_start();
Ashbi\Events\Admin\GuestList::screen();
has( 'name="tickets[]" value="' . $t2->id . '"', (string) ob_get_clean(), 'on the guest list' );
$_GET = array();

// Choosing, as pressed: a nonce, and only for people who look after events.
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
		Refunds::handle();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
$nonce = static fn( int $order_id ): string => wp_create_nonce( 'ashbev_choose_' . $order_id );
$pick  = static fn( WC_Order $order, array $tickets, string $do = 'cancel', ?string $nonce_was = null ): array => array(
	'order'    => (string) $order->get_id(),
	'do'       => $do,
	'tickets'  => array_map( 'strval', $tickets ),
	'_wpnonce' => $nonce_was ?? $nonce( $order->get_id() ),
);
has( 'die:', $press( $pick( $o, array( $t2->id ), 'cancel', 'nope' ) ), 'a forged press is refused' );
$subscriber = wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $subscriber );
has( 'die:', $press( $pick( $o, array( $t2->id ) ) ), 'only people who look after events' );
wp_set_current_user( 1 );
same( array( 'valid', 'valid', 'cancelled' ), $statuses( $o ), 'still nothing cancelled' );
has( 'ashbev_said=pick', $press( $pick( $o, array() ) ), 'none ticked' );
same( 1, count( Needs::all() ), 'still asking' );
$manager = wp_insert_user( array( 'user_login' => 'evman' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => Ashbi\Events\Event\Access::ROLE ) );
wp_set_current_user( $manager );
$got = $press( $pick( $o, array( $t2->id, 99999999 ) ) );
wp_set_current_user( 1 );
has( 'ashbev_said=chosen', $got );
same( array( 'valid', 'cancelled', 'cancelled' ), $statuses( $o ), 'the picked ticket is cancelled, and nothing else' );
same( 4, Places::left( $row, true ), 'its seat is free' );
same( 1, $booking( $o )->seats );
same( array(), Needs::all(), 'the entry is cleared' );
same( 1, count( $notes( $o, 'cancelled by' ) ), 'noted on the order, with who chose' );
has( 'redirect:', $press( $pick( $o, array( $t1->id ) ) ), 'pressed again' );
same( array( 'valid', 'cancelled', 'cancelled' ), $statuses( $o ), 'nothing more once it\'s dealt with' );
$_GET = array( 'ashbev_said' => 'chosen' );
has( 'cancelled', Ashbi\Events\Admin\Menu::notice() );
$_GET = array();

// Keeping them all clears the entry and cancels nothing.
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 1 ) );
same( array( 'refund' ), array_column( Needs::all(), 'kind' ) );
has( 'ashbev_said=kept', $press( $pick( $o, array( $t1->id ), 'keep' ) ) );
same( array(), Needs::all() );
same( array( 'valid', 'cancelled', 'cancelled' ), $statuses( $o ) );

// Refunding the rest marks the order refunded and cancels every ticket, checked in or not.
$rest = (float) $o->get_total() - (float) wc_get_order( $o->get_id() )->get_total_refunded();
same( 12.0, $rest );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => $rest ) );
same( 'refunded', wc_get_order( $o->get_id() )->get_status() );
same( array( 'cancelled', 'cancelled', 'cancelled' ), $statuses( $o ), 'all of them' );
same( 5, Places::left( $row, true ) );
same( 'cancelled', $booking( $o )->status );
same( array( array( $booking( $o )->id, 'cancelled' ) ), $heard, 'told as cancelled, once' );
same( array(), Needs::all(), 'nothing to ask' );
has( 'This ticket is cancelled.', TicketPage::answer( $t1->token, 'GET', array(), array() )['html'], 'a cancelled ticket\'s page says so' );
wp_set_current_user( $manager );
has( 'Not valid: this ticket was cancelled.', TicketPage::answer( $t1->token, 'GET', array(), array() )['html'] );
wp_set_current_user( 1 );
// Nothing brings them back: marked completed, or paid again.
wc_get_order( $o->get_id() )->update_status( 'completed' );
Orders::paid( $o->get_id() );
same( array( 'cancelled', 'cancelled', 'cancelled' ), $statuses( $o ), 'no new tickets' );
same( 1, count( Guests\Store::for_orders( array( $o->get_id() ) ) ), 'no new booking' );
same( 5, Places::left( $row, true ) );
same( array(), Needs::all() );

// Two kinds of ticket: a refund of one line cancels that line's tickets.
$mix = buy( $two = tickets( 10 ), array( 'Adult' => 2, 'Child' => 1 ) );
$mix->payment_complete( 'test-2' );
$child = 0;
foreach ( $mix->get_items() as $item_id => $line ) {
	$child = type_id( $two, 'Child' ) === $line->get_meta( Orders::TYPE ) ? $item_id : $child;
}
wc_create_refund( array( 'order_id' => $mix->get_id(), 'amount' => 5, 'line_items' => array( $child => array( 'qty' => 1, 'refund_total' => 5 ) ) ) );
$gone = array_values( array_filter( Tickets\Store::for_order( $mix->get_id() ), static fn( $t ) => 'cancelled' === $t->status ) );
same( array( type_id( $two, 'Child' ) ), wp_list_pluck( $gone, 'type' ), 'the child ticket' );
same( 8, Places::left( $two, true ) );

// A refund naming more tickets than are left cancels what's left.
$many = buy( $two, array( 'Adult' => 3 ) );
$many->payment_complete( 'test-3' );
wc_create_refund( array( 'order_id' => $many->get_id(), 'amount' => 10 ) );
[ $m1 ] = Tickets\Store::for_order( $many->get_id() );
same( 1, Refunds::choose( $many->get_id(), array( $m1->id ) ) );
same( 0, Refunds::choose( $many->get_id(), array( $m1->id ) ), 'once' );
$adult = array_key_first( $many->get_items() );
wc_create_refund( array( 'order_id' => $many->get_id(), 'amount' => 10, 'line_items' => array( $adult => array( 'qty' => 3, 'refund_total' => 10 ) ) ) );
same( array( 'cancelled', 'cancelled', 'cancelled' ), $statuses( $many ) );
same( 'processing', wc_get_order( $many->get_id() )->get_status(), 'part refunded: its status is left alone' );
same( 8, Places::left( $two, true ) );
same( 'cancelled', $booking( $many )->status );

// Cancelled after its tickets were issued: they're all cancelled, and paying again issues none.
$cut = buy( $three = tickets( 4 ), array( 'Adult' => 2 ) );
$cut->payment_complete( 'test-4' );
Tickets\Store::check_in( Tickets\Store::for_order( $cut->get_id() )[0]->id );
wc_get_order( $cut->get_id() )->update_status( 'cancelled' );
same( array( 'cancelled', 'cancelled' ), $statuses( $cut ) );
same( 4, Places::left( $three, true ) );
wc_get_order( $cut->get_id() )->update_status( 'processing' );
same( array( 'cancelled', 'cancelled' ), $statuses( $cut ), 'no new tickets' );
same( 4, Places::left( $three, true ) );

// A late payment that was refunded stays dealt with when the order is completed later.
$late = buy( $one = tickets( 1 ), array( 'Adult' => 1 ) );
at( gmdate( 'Y-m-d H:i:s', Ashbi\Events\Dates\Sync::now() + 61 * MINUTE_IN_SECONDS ) );
buy( $one, array( 'Adult' => 1 ) )->payment_complete( 'test-5' );
$late->payment_complete( 'test-6' );
same( array( 'late' ), array_column( Needs::all(), 'kind' ) );
wc_create_refund( array( 'order_id' => $late->get_id(), 'amount' => 4 ) );
same( array(), Needs::all(), 'refunded in part: dealt with' );
wc_get_order( $late->get_id() )->update_status( 'completed' );
same( array(), Needs::all(), 'not opened again' );
same( array( 'cancelled' ), $statuses( $late ), 'no ticket' );
at( null );

// Seats::cancel by itself: once.
$self = buy( $three, array( 'Child' => 1 ) );
$self->payment_complete( 'test-7' );
$only = Tickets\Store::for_order( $self->get_id() )[0]->id;
same( 1, Seats::cancel( array( $only ) ) );
same( 0, Seats::cancel( array( $only ) ), 'once' );
same( 4, Places::left( $three, true ) );

// Waiting for a bank transfer, refunded in part before it's paid, then marked paid: tickets for what wasn't refunded.
// The refunded ones get none, and the seats they held are free again.
$four = tickets( 6 );
$wait = buy( $four, array( 'Adult' => 3, 'Child' => 1 ), 'bacs' );
$wait->update_status( 'on-hold' );
same( 2, Places::left( $four, true ) );
$by = array();
foreach ( $wait->get_items() as $item_id => $line ) {
	$by[ $line->get_meta( Orders::TYPE ) ] = $item_id;
}
wc_create_refund(
	array(
		'order_id'   => $wait->get_id(),
		'amount'     => 15,
		'line_items' => array(
			$by[ type_id( $four, 'Adult' ) ] => array( 'qty' => 1, 'refund_total' => 10 ),
			$by[ type_id( $four, 'Child' ) ] => array( 'qty' => 1, 'refund_total' => 5 ),
		),
	)
);
same( 'on-hold', wc_get_order( $wait->get_id() )->get_status(), 'refunded in part' );
wc_get_order( $wait->get_id() )->update_status( 'processing' );
same( array( 'valid', 'valid', 'cancelled', 'cancelled' ), $statuses( $wait ), 'two adult tickets; the refunded adult and the child get none' );
same( 4, Places::left( $four, true ), 'the refunded ones\' seats are free' );
same( array( 'booked', 2 ), array( $booking( $wait )->status, $booking( $wait )->seats ) );
same( 1, count( $notes( $wait, 'tickets weren\'t issued, because they were refunded before the order was paid' ) ), 'noted on the order' );
wc_get_order( $wait->get_id() )->update_status( 'completed' );
same( array( 'valid', 'valid', 'cancelled', 'cancelled' ), $statuses( $wait ), 'completed later: the same tickets' );
same( 1, count( $notes( $wait, 'refunded before the order was paid' ) ), 'noted once' );
ok( ! Needs::get( $wait->get_id(), 'late' ), 'nothing to ask' );

// Every ticket refunded before it's paid, though not the whole order: no tickets, and its held seats go.
$fees = static function ( WC_Order $order, string $total ): int {
	$fee = new WC_Order_Item_Fee();
	$fee->set_props( array( 'name' => 'Booking fee', 'tax_status' => 'none', 'total' => $total ) );
	$order->add_item( $fee );
	$order->calculate_totals( false );
	$order->save();
	return $fee->get_id();
};
$all = order( $four, array( 'Child' => 2 ), 'bacs' );
$fees( $all, '3' );
Orders::placed( $all );
wc_get_order( $all->get_id() )->update_status( 'on-hold' );
same( 13.0, (float) wc_get_order( $all->get_id() )->get_total() );
same( 2, Places::left( $four, true ) );
wc_create_refund( array( 'order_id' => $all->get_id(), 'amount' => 10, 'line_items' => array( array_key_first( $all->get_items() ) => array( 'qty' => 2, 'refund_total' => 10 ) ) ) );
same( 'on-hold', wc_get_order( $all->get_id() )->get_status(), 'the fee wasn\'t refunded' );
wc_get_order( $all->get_id() )->update_status( 'processing' );
same( array( 'cancelled', 'cancelled' ), $statuses( $all ), 'no tickets' );
same( 4, Places::left( $four, true ), 'its seats are free' );
same( 'cancelled', $booking( $all )->status );
same( 1, count( $notes( $all, 'every ticket in it was refunded before the order was paid' ) ), 'noted on the order' );

// A refund of an amount on a ticket line, beside a quantity of something else: it didn't say how many tickets, so
// it asks. A fee alone doesn't.
$mug = new WC_Product_Simple();
$mug->set_props( array( 'name' => 'Mug', 'regular_price' => '7' ) );
$mug->save();
$five = tickets( 10 ); // A date of its own, so what's above can't fill it.
$feed = order( $five, array( 'Child' => 1 ) );
$feed->add_product( $mug, 2 );
$fee = $fees( $feed, '2' );
Orders::placed( $feed );
wc_get_order( $feed->get_id() )->payment_complete( 'test-8' );
same( 21.0, (float) wc_get_order( $feed->get_id() )->get_total() );
same( array( 'valid' ), $statuses( $feed ) );
$child = 0;
$other = 0;
foreach ( wc_get_order( $feed->get_id() )->get_items() as $item_id => $line ) {
	if ( $line->get_meta( Orders::DATE ) ) {
		$child = $item_id;
	} else {
		$other = $item_id;
	}
}
wc_create_refund( array( 'order_id' => $feed->get_id(), 'amount' => 1, 'line_items' => array( $fee => array( 'qty' => 0, 'refund_total' => 1 ) ) ) );
ok( ! Needs::get( $feed->get_id(), 'refund' ), 'only the fee: nothing to ask' );
wc_create_refund(
	array(
		'order_id'   => $feed->get_id(),
		'amount'     => 11,
		'line_items' => array(
			$child => array( 'qty' => 0, 'refund_total' => 4 ),
			$other => array( 'qty' => 1, 'refund_total' => 7 ),
		),
	)
);
ok( (bool) Needs::get( $feed->get_id(), 'refund' ), 'an amount on its tickets: it asks' );
$need = Needs::get( $feed->get_id(), 'refund' );
has( 'was refunded $11.00', $need ? Needs::text( $need ) : '' );
same( array( 'valid' ), $statuses( $feed ), 'nothing cancelled without asking' );
has( 'ashbev_said=kept', $press( $pick( $feed, array(), 'keep' ) ) );

// A stale form: its ticket was cancelled meanwhile. Nothing is cancelled, so it keeps asking while there's a valid
// ticket left to choose, and stops once there's none.
$stale = buy( $five, array( 'Adult' => 2 ) );
$stale->payment_complete( 'test-9' );
wc_create_refund( array( 'order_id' => $stale->get_id(), 'amount' => 10 ) );
ok( (bool) Needs::get( $stale->get_id(), 'refund' ), 'asked' );
[ $s1, $s2 ] = Tickets\Store::for_order( $stale->get_id() );
Seats::cancel( array( $s1->id ) );
has( 'ashbev_said=failed', $press( $pick( $stale, array( $s1->id ) ) ), 'nothing cancelled' );
ok( (bool) Needs::get( $stale->get_id(), 'refund' ), 'still asking' );
same( array( 'cancelled', 'valid' ), $statuses( $stale ) );
Seats::cancel( array( $s2->id ) );
same( 0, Refunds::choose( $stale->get_id(), array( $s2->id ) ) );
ok( ! Needs::get( $stale->get_id(), 'refund' ), 'nothing left to choose: it stops asking' );

// Refunded an amount only while it waits for a cheque, then marked paid: every ticket is issued, and the owner is asked
// which the refund was for, once.
$early = buy( tickets( 10 ), array( 'Adult' => 3 ) );
$early->update_status( 'on-hold' );
$mails = array();
wc_create_refund( array( 'order_id' => $early->get_id(), 'amount' => 10 ) );
ok( (bool) Needs::get( $early->get_id(), 'refund' ), 'asked before it\'s paid' );
wc_get_order( $early->get_id() )->update_status( 'processing' );
same( array( 'valid', 'valid', 'valid' ), $statuses( $early ), 'nothing cancelled without asking' );
same( array( 'refund' ), array_column( array_filter( Needs::all(), static fn( $need ) => $need['order'] === $early->get_id() ), 'kind' ), 'one entry' );
same( array( get_option( 'admin_email' ) ), array_column( $ours( $mails ), 'to' ), 'the admin address is told, once' );
same( 1, count( $notes( $early, 'Choose which to cancel' ) ), 'one note' );
same( 'processing', wc_get_order( $early->get_id() )->get_status(), 'its status is left alone' );
has( 'name="tickets[]" value="' . Tickets\Store::for_order( $early->get_id() )[2]->id . '"', Needs::panel(), 'a box for each ticket now' );

remove_action( 'ashbev_booking', $listen, 10 );
remove_filter( 'pre_wp_mail', $catch, 10 );
remove_filter( 'wp_redirect', $redirect, 0 );
remove_filter( 'wp_die_handler', $die, PHP_INT_MAX );
$_POST    = array();
$_REQUEST = array();
