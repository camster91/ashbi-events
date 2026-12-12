<?php
/**
 * Each ticket's own page and code, and checking in one seat at a time. The tickets are made straight in the tables,
 * so this runs with or without WooCommerce; the order page and emails only with it.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Guests;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\TicketPage;

fresh();
wp_set_current_user( 0 );
at( '2027-03-03 12:00' );
$types = array(
	array( 'id' => 'a1b2c3d4', 'name' => 'Adult', 'price' => '10', 'limit' => 0 ),
	array( 'id' => 'c0ffee01', 'name' => 'Child', 'price' => '5', 'limit' => 0 ),
);
$event = event( array( 'start' => '2027-03-05 19:00', 'end' => '2027-03-05 21:00', 'join' => 'tickets', 'capacity' => 10, 'place' => 'The Mill', 'tickets' => $types ), array( 'post_title' => 'Gala' ) );
$row   = rows( $event )[0];
$guest = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $event, 'name' => 'Sam <b>Lee', 'email' => 'sam@x.test', 'seats' => 3, 'status' => 'booked', 'source' => 'order', 'order_id' => 0, 'place_utc' => Guests\Store::utc() ) );
$ids   = array_merge(
	Tickets\Store::add( $guest->id, 0, 0, $row->id, 'a1b2c3d4', 2, 'valid' ),
	Tickets\Store::add( $guest->id, 0, 0, $row->id, 'c0ffee01', 1, 'valid', 'door' )
);
[ $one, $two, $kid ] = array_map( array( Tickets\Store::class, 'get' ), $ids );
$page  = static fn( object $t, array $get = array() ) => TicketPage::answer( $t->token, 'GET', $get, array() );
$press = static fn( object $t, array $post ) => TicketPage::answer( $t->token, 'POST', array(), $post );
$in    = static fn( object $t ) => Tickets\Store::get( $t->id )->checked_utc;
$nonce = static fn( object $t ) => wp_create_nonce( 'ashbev_ticket_in_' . $t->id );

same( home_url( '/?ashbev_ticket=' . $one->token ), TicketPage::url( $one ) );
same( 'ashbev_ticket', TicketPage::KEY );
same( 0, has_action( 'template_redirect', array( TicketPage::class, 'visit' ) ), 'registered, with or without WooCommerce' );

// What a guest sees.
$got = $page( $one );
same( 200, $got['status'] );
same( 'Gala', $got['title'] );
foreach ( array( 'Gala', 'Fri, Mar 5, 7:00 pm – 9:00 pm', 'The Mill', 'Adult, 1 of 3', 'Sam &lt;b&gt;Lee', '<svg', 'Show this at the door.' ) as $bit ) {
	has( $bit, $got['html'] );
}
lacks( 'Sam <b>Lee', $got['html'], 'escaped' );
lacks( 'Check in', $got['html'], 'not for guests' );
lacks( 'Pay at the door', $got['html'] );
has( 'Adult, 2 of 3', $page( $two )['html'] );
$html = $page( $kid )['html'];
has( 'Child, 3 of 3', $html );
has( 'Pay at the door', $html );
lacks( $two->token, $html, 'one ticket\'s page doesn\'t show another\'s' );
lacks( $guest->token, $html, 'or the booking\'s' );

// Wrong links.
foreach ( array( '', 'nope', str_repeat( 'a', 32 ), str_repeat( "'", 32 ), $guest->token ) as $bad ) {
	$got = TicketPage::answer( $bad, 'GET', array(), array() );
	same( 404, $got['status'] );
	has( 'We couldn&#039;t find that ticket.', $got['html'] );
}

// Opening a link does nothing, whatever's in it.
foreach ( array( 'cancel', 'in', 'out' ) as $do ) {
	$page( $one, array( 'do' => $do, 'ashbev_do' => $do, '_wpnonce' => $nonce( $one ) ) );
	TicketPage::answer( $one->token, 'HEAD', array( 'do' => $do ), array( 'do' => $do, '_wpnonce' => $nonce( $one ) ) );
}
same( array( 'valid', null ), array( Tickets\Store::get( $one->id )->status, $in( $one ) ) );

// The booking's page: a code for each seat, each with its own address, and nothing that cancels.
$html = BookingPage::answer( $guest->token, 'GET', array(), array() )['html'];
same( 3, substr_count( $html, '<svg' ), 'three codes' );
foreach ( array( $one, $two, $kid ) as $t ) {
	has( esc_url( TicketPage::url( $t ) ), $html );
}
same( 3, count( array_unique( array( $one->token, $two->token, $kid->token ) ) ), 'three addresses' );
foreach ( array( 'Adult, 1 of 3', 'Adult, 2 of 3', 'Child, 3 of 3', 'Pay at the door', 'To cancel, contact ' . get_bloginfo( 'name' ) . '.' ) as $bit ) {
	has( $bit, $html );
}
same( 1, substr_count( $html, 'Pay at the door' ), 'only on the ticket paid at the door' );
lacks( 'Cancel my booking', $html );
lacks( 'value="cancel"', $html );
lacks( esc_url( BookingPage::url( $guest ) ), $html, 'no code for the whole booking' );
BookingPage::answer( $guest->token, 'POST', array(), array( 'do' => 'cancel' ) );
same( 'booked', Guests\Store::get( $guest->id )->status, 'ticket holders can\'t cancel themselves' );

// Checking in: only staff, one seat at a time, once.
wp_set_current_user( wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => 'x', 'role' => 'subscriber' ) ) );
lacks( 'Check in', $page( $one )['html'], 'a subscriber sees no button' );
$press( $one, array( 'do' => 'in', '_wpnonce' => $nonce( $one ) ) );
same( null, $in( $one ), 'not a subscriber' );
wp_set_current_user( 1 );
$html = $page( $one )['html'];
has( 'Check in', $html );
has( 'Adult, 1 of 3', $html );
has( 'This is for Fri, Mar 5, 7:00 pm – 9:00 pm, not today.', $html );
$press( $one, array( 'do' => 'in', '_wpnonce' => 'forged' ) );
$press( $one, array( 'do' => 'in', '_wpnonce' => wp_create_nonce( 'ashbev_in_' . $one->id ) ) );
same( null, $in( $one ), 'not a forgery, nor a booking\'s nonce' );
has( 'Pay at the door', $page( $kid )['html'], 'staff are told to take the money' );
at( '2027-03-05 19:04' );
lacks( 'not today', $page( $one )['html'] );
$got = $press( $one, array( 'do' => 'in', '_wpnonce' => $nonce( $one ) ) );
has( TicketPage::url( $one ), $got['redirect'] );
same( '2027-03-05 19:04:00', $in( $one ), 'in' );
same( array( null, null ), array( $in( $two ), $in( $kid ) ), 'the others stay unchecked' );
same( null, Guests\Store::get( $guest->id )->checked_utc, 'the booking is left alone' );
has( 'Checked in.', $page( $one, array( 'ashbev_in' => '1' ) )['html'] );
at( '2027-03-05 19:30' );
has( 'Already checked in at 7:04 pm', $page( $one )['html'] );
lacks( 'Already', $page( $two )['html'] );
$press( $one, array( 'do' => 'in', '_wpnonce' => $nonce( $one ) ) );
same( '2027-03-05 19:04:00', $in( $one ), 'the first time counts' );
$press( $one, array( 'do' => 'out', '_wpnonce' => $nonce( $one ) ) );
same( null, $in( $one ), 'undone' );
$press( $one, array( 'do' => 'in', '_wpnonce' => $nonce( $one ) ) );
ok( null !== $in( $one ), 'in again' );

// The booking's page doesn't check in the whole group: each ticket has its own code.
$html = BookingPage::answer( $guest->token, 'GET', array(), array() )['html'];
lacks( 'value="in"', $html );
BookingPage::answer( $guest->token, 'POST', array(), array( 'do' => 'in', '_wpnonce' => wp_create_nonce( 'ashbev_in_' . $guest->id ) ) );
same( null, Guests\Store::get( $guest->id )->checked_utc, 'no group check-in for tickets' );

// A ticket type removed later.
update_post_meta( $event, '_ashbev_tickets', array( $types[1] ) );
has( 'Ticket, 1 of 3', $page( $one )['html'] );
has( 'Child, 3 of 3', $page( $kid )['html'] );
update_post_meta( $event, '_ashbev_tickets', $types );

// Cancelled: no code, no button.
Tickets\Store::set( array( $two->id ), 'cancelled' );
$html = $page( $two )['html'];
has( 'Not valid: this ticket was cancelled.', $html );
lacks( 'value="in"', $html );
lacks( '<svg', $html );
$press( $two, array( 'do' => 'in', '_wpnonce' => $nonce( $two ) ) );
same( null, $in( $two ), 'cancelled, not checked in' );
wp_set_current_user( 0 );
has( 'This ticket is cancelled.', $page( $two )['html'] );
same( 2, substr_count( BookingPage::answer( $guest->token, 'GET', array(), array() )['html'], '<svg' ), 'a code for each valid ticket' );
wp_set_current_user( 1 );

// The date's off.
Dates::set_status( $row->id, 'cancelled' );
$html = $page( $kid )['html'];
has( 'This date is cancelled.', $html );
lacks( 'value="in"', $html );
lacks( '<svg', $html );
Dates::set_status( $row->id, 'on' );

// Held: not paid yet.
$held = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $event, 'name' => 'Hal', 'email' => 'h@x.test', 'seats' => 2, 'status' => 'held', 'source' => 'order', 'order_id' => 0, 'until_utc' => null ) );
[ $wait ] = array_map( array( Tickets\Store::class, 'get' ), Tickets\Store::add( $held->id, 0, 0, $row->id, 'a1b2c3d4', 2 ) );
$html = $page( $wait )['html'];
has( 'Not paid yet: no ticket to check in.', $html );
lacks( 'value="in"', $html );
lacks( '<svg', $html );
$press( $wait, array( 'do' => 'in', '_wpnonce' => $nonce( $wait ) ) );
same( null, $in( $wait ), 'held, not checked in' );
wp_set_current_user( 0 );
$html = BookingPage::answer( $held->token, 'GET', array(), array() )['html'];
has( 'Waiting for payment. Your tickets appear here once it&#039;s paid.', $html );
lacks( '<svg', $html );
lacks( 'value="cancel"', $html );
wp_set_current_user( 1 );

// With WooCommerce: the order page, My account and the emails.
if ( Tickets\Shop::ready() ) {
	fresh();
	at( '2027-03-03 12:00' );
	$mails = array();
	$catch = static function ( $sent, $mail ) use ( &$mails ) {
		$mails[] = $mail;
		return true;
	};
	$to    = static function ( string $who ) use ( &$mails ): string {
		return implode( "\n---\n", array_map( static fn( $m ) => (string) $m['message'], array_filter( $mails, static fn( $m ) => in_array( $who, (array) $m['to'], true ) ) ) );
	};
	add_filter( 'pre_wp_mail', $catch, 10, 2 );

	$sold = tickets( 10 );
	$o    = buy( $sold, array( 'Adult' => 2, 'Child' => 1 ) );
	$o->payment_complete( 'test-1' );
	$o      = wc_get_order( $o->get_id() );
	$booked = Guests\Store::for_orders( array( $o->get_id() ) )[0];
	$codes  = array_map( array( TicketPage::class, 'url' ), Tickets\Store::for_order( $o->get_id() ) );
	same( 3, count( $codes ) );

	// The order-received page: the codes, once.
	ob_start();
	wc_get_template( 'checkout/thankyou.php', array( 'order' => $o ) );
	$html = (string) ob_get_clean();
	same( 1, substr_count( $html, 'class="ashbev-receipt' ), 'once on the page' );
	same( 3, substr_count( Tickets\Receipt::order( $o ), '<svg' ) );
	foreach ( $codes as $url ) {
		has( esc_url( $url ), $html );
	}
	has( 'Adult, 1 of 3', $html );
	// My account's order.
	ob_start();
	wc_get_template( 'myaccount/view-order.php', array( 'order' => $o, 'order_id' => $o->get_id() ) );
	$html = (string) ob_get_clean();
	same( 1, substr_count( $html, 'class="ashbev-receipt' ), 'on My account\'s order' );
	has( esc_url( $codes[2] ), $html );

	// The processing email links the booking's page; the admin's doesn't.
	has( 'See your tickets', $to( 'sam@x.test' ) );
	has( esc_url( BookingPage::url( $booked ) ), $to( 'sam@x.test' ), 'the processing email has the link' );
	lacks( 'ashbev_booking', $to( get_option( 'admin_email' ) ), 'not in the admin\'s email' );
	ob_start();
	Tickets\Receipt::email( $o, false, false );
	$part = (string) ob_get_clean();
	has( esc_url( BookingPage::url( $booked ) ), $part );
	lacks( '<img', $part, 'no image: email programs block them' );
	lacks( '<svg', $part );
	ob_start();
	Tickets\Receipt::email( $o, true, false );
	same( '', (string) ob_get_clean(), 'nothing for the admin' );
	ob_start();
	Tickets\Receipt::email( $o, false, true );
	$plain = (string) ob_get_clean();
	has( BookingPage::url( $booked ), $plain, 'plain text has the address' );
	lacks( '<', $plain );
	// An apostrophe in the event's name reads as one in plain text.
	global $wpdb;
	$wpdb->update( $wpdb->posts, array( 'post_title' => 'St. Mary\'s Gala' ), array( 'ID' => $sold->event_id ) );
	clean_post_cache( $sold->event_id );
	ob_start();
	Tickets\Receipt::email( $o, false, true );
	$plain = (string) ob_get_clean();
	has( 'St. Mary\'s Gala, ', $plain, 'the name as it is' );
	lacks( '&#', $plain, 'no HTML entities' );
	lacks( '&amp;', $plain );
	has( BookingPage::url( $booked ), $plain );
	$wpdb->update( $wpdb->posts, array( 'post_title' => 'Gala' ), array( 'ID' => $sold->event_id ) );
	clean_post_cache( $sold->event_id );

	// The completed email, as plain text.
	$completed             = WC()->mailer()->emails['WC_Email_Customer_Completed_Order'];
	$type_was              = $completed->email_type;
	$completed->email_type = 'plain';
	$mails                 = array();
	$o->update_status( 'completed' );
	$completed->email_type = $type_was;
	has( BookingPage::url( $booked ), $to( 'sam@x.test' ), 'the plain-text email has the address' );
	lacks( '<a ', $to( 'sam@x.test' ) );

	// Waiting for a cheque: no link in the email; the order page says the tickets come once it's paid.
	$mails = array();
	$wait  = buy( $sold, array( 'Adult' => 1 ) );
	$wait->update_status( 'on-hold' );
	ok( '' !== $to( 'sam@x.test' ), 'the on-hold email went' );
	lacks( 'ashbev_booking', $to( 'sam@x.test' ), 'no link' );
	lacks( 'See your tickets', $to( 'sam@x.test' ) );
	lacks( '<svg', $to( 'sam@x.test' ) );
	$html = Tickets\Receipt::order( wc_get_order( $wait->get_id() ) );
	has( 'Waiting for payment. Your tickets appear here once it&#039;s paid.', $html );
	lacks( '<svg', $html );
	same( '', Tickets\Receipt::order( wc_create_order() ), 'nothing for an order without tickets' );
	remove_filter( 'pre_wp_mail', $catch, 10 );
}
fresh();
done();
