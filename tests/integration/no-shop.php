<?php
/**
 * Tickets with WooCommerce off: nothing about selling shows, nothing errors, and tickets already sold still show their
 * codes and check in. Runs only where WooCommerce is off.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\EventForm;
use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Admin\GuestList;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\EventPage;
use Ashbi\Events\Display\Listing;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Needs;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\TicketPage;
use Ashbi\Events\Tickets\Types;

if ( ! no_shop() ) {
	done();
	return;
}

global $wpdb;
fresh();
add_filter( 'pre_wp_mail', '__return_true' ); // Nothing leaves the machine.
at( '2027-03-03 12:00' );

/** The event form, as it shows. */
function form_for( int $id ): string {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'page' => EventForm::PAGE ) + ( $id ? array( 'event' => (string) $id ) : array() );
	foreach ( array( 'wrong' => array(), 'asks' => array(), 'typed' => null ) as $kept => $empty ) { // A new visit.
		( new ReflectionProperty( EventForm::class, $kept ) )->setValue( null, $empty );
	}
	ob_start();
	EventForm::screen();
	return ob_get_clean();
}

/** Visit an event's page. Gives what the theme's content area shows. */
function visit( int $id, array $address = array() ): string {
	$_GET                    = $address;
	$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $id, 'post_type' => 'ashbev_event', 'post_status' => 'any' ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	EventPage::restart();
	the_post();
	$html = (string) apply_filters( 'the_content', get_the_content() );
	wp_reset_postdata();
	return $html;
}

same( false, Shop::ready(), 'WooCommerce is off here' );

// No "Sell tickets" to choose.
$html = form_for( 0 );
lacks( 'Sell tickets', $html );
lacks( 'value="tickets"', $html );
lacks( 'WooCommerce is off', $html, 'nothing to say for a new event' );

// Asking for it anyway: refused, and no event is made.
$day   = '2027-03-05';
$gala  = array( 'name' => 'Gala', 'start' => "$day 19:00", 'end' => "$day 21:00", 'capacity' => '10' );
$types = array( array( 'name' => 'Adult', 'price' => '10', 'limit' => '' ) );
$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'ashbev_event'" );
$saved = Fields::save( 0, $gala + array( 'join' => 'tickets', 'tickets' => $types ), 'publish' );
ok( is_wp_error( $saved ), 'tickets refused' );
same( array( 'join' ), is_wp_error( $saved ) ? $saved->get_error_codes() : array() );
same( 'Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again.', is_wp_error( $saved ) ? $saved->get_error_message() : '' );
same( 0, $count(), 'no event made' );
// Nor can an event that takes sign-ups change to tickets.
$rsvp  = Fields::save( 0, $gala + array( 'join' => 'rsvp' ), 'publish' );
$again = Fields::save( $rsvp, $gala + array( 'join' => 'tickets', 'tickets' => $types ) );
same( 'Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again.', is_wp_error( $again ) ? $again->get_error_message() : '' );
same( 'rsvp', Fields::get( $rsvp )['join'], 'still sign-ups' );
same( array(), Types::get( $rsvp ), 'no ticket types saved' );

// A ticket event from before WooCommerce went off.
$sold  = array(
	array( 'id' => 'a1b2c3d4', 'name' => 'Adult', 'price' => '10', 'limit' => 0 ),
	array( 'id' => 'c0ffee01', 'name' => 'Child', 'price' => '5', 'limit' => 0 ),
);
$event = event( array( 'start' => "$day 19:00", 'end' => "$day 21:00", 'join' => 'tickets', 'capacity' => 10, 'tickets' => $sold ), array( 'post_title' => 'Spring gala', 'post_content' => 'About the gala.' ) );
$row   = rows( $event )[0];

// Its page: tickets aren't available, no form, no price, no button to buy.
$html = visit( $event );
has( 'Tickets aren&#039;t available right now.', $html );
same( 1, substr_count( $html, 'Tickets aren&#039;t available right now.' ), 'said once' );
lacks( '<form', $html, 'no form' );
lacks( 'ashbev_buy', $html );
lacks( 'Buy tickets', $html );
lacks( '$10', $html, 'no price' );
lacks( '$5', $html );
has( 'About the gala.', $html, 'the rest of the page is there' );
has( 'Add to calendar', $html );
same( array( '', '', '' ), array( Types::price_text( $event ), Details::for_date( $row )['price'], Details::for_date( $row )['spots'] ), 'no price, no spots' );
same( '', Details::for_date( $row )['join'], 'nothing to join with' );
ob_start();
EventPage::data();
$data = (string) ob_get_clean();
lacks( 'offers', $data, 'no offers for search engines' );
lacks( 'priceCurrency', $data );
$list = Listing::render( array() );
has( 'Spring gala', $list );
lacks( 'ashbev-item__price', $list, 'no price in lists' );
lacks( '$10', $list );
lacks( 'Buy tickets', $list );

// Not once the date is over or cancelled: the page says that instead.
at( '2027-03-06 12:00' );
$html = visit( $event );
has( 'This event is over.', $html );
lacks( 'Tickets aren', $html );
at( '2027-03-03 12:00' );
Ashbi\Events\Dates\Store::set_status( $row->id, 'cancelled' );
$html = visit( $event );
has( 'This date is cancelled.', $html );
lacks( 'Tickets aren', $html );
Ashbi\Events\Dates\Store::set_status( $row->id, 'on' );
$row = rows( $event )[0];

// The form for it keeps its choice and says why nothing sells, and it can still be saved.
$html = form_for( $event );
has( '<option value="tickets" selected', $html );
has( esc_html( 'WooCommerce is off, so tickets can\'t be sold. Turn it on in Plugins.' ), $html );
$kept = Fields::save( $event, array( 'name' => 'Spring gala!', 'start' => "$day 19:00", 'end' => "$day 21:00", 'join' => 'tickets', 'capacity' => '10', 'tickets' => $sold ) );
same( $event, $kept, 'a ticket event saves with WooCommerce off' );
same( 'Spring gala!', get_the_title( $event ) );
same( array( 'a1b2c3d4', 'c0ffee01' ), array_map( 'strval', array_keys( Types::get( $event ) ) ), 'its ticket types kept' );

// Duplicating it can't work until WooCommerce is back: the owner is told why, and no copy is made.
$before = $count();
$copy   = EventList::act( 'duplicate', $event );
same( array( 'shop' ), is_wp_error( $copy ) ? $copy->get_error_codes() : array(), 'refused' );
same( $before, $count(), 'no copy' );
add_filter(
	'wp_redirect',
	$redirect = static function ( $to ) {
		throw new RuntimeException( 'redirect:' . $to );
	},
	0
);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST                     = array( '_wpnonce' => wp_create_nonce( 'ashbev_act' ), 'do' => 'duplicate', 'event' => (string) $event );
$_REQUEST                  = $_POST;
$went                      = '';
try {
	EventList::handle();
} catch ( RuntimeException $e ) {
	$went = $e->getMessage();
}
remove_filter( 'wp_redirect', $redirect, 0 );
$_POST = $_REQUEST = array();
has( 'ashbev_said=shop', $went, 'pressed' );
same( $before, $count(), 'still no copy' );
$_GET = array( 'ashbev_said' => 'shop' );
has( esc_html( 'Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again.' ), Ashbi\Events\Admin\Menu::notice() );
lacks( 'Reload this page', Ashbi\Events\Admin\Menu::notice() );
$_GET = array();

// Tickets sold before: their pages show codes and check in.
$guest = Guests::add( array( 'date_id' => $row->id, 'event_id' => $event, 'name' => 'Sam Lee', 'email' => 'sam@x.test', 'seats' => 2, 'status' => 'booked', 'source' => 'order', 'order_id' => 4242, 'place_utc' => Guests::utc() ) );
$ids   = array_merge( Tickets\Store::add( $guest->id, 4242, 1, $row->id, 'a1b2c3d4', 1, 'valid' ), Tickets\Store::add( $guest->id, 4242, 2, $row->id, 'c0ffee01', 1, 'valid' ) );
[ $one, $kid ] = array_map( array( Tickets\Store::class, 'get' ), $ids );
wp_set_current_user( 0 );
$page = TicketPage::answer( $one->token, 'GET', array(), array() );
same( 200, $page['status'] );
has( '<svg', $page['html'], 'a code' );
has( 'Adult, 1 of 2', $page['html'] );
$html = BookingPage::answer( $guest->token, 'GET', array(), array() )['html'];
same( 2, substr_count( $html, '<svg' ), 'a code for each ticket' );
has( esc_url( TicketPage::url( $kid ) ), $html );
wp_set_current_user( 1 );
has( 'Check in', TicketPage::answer( $one->token, 'GET', array(), array() )['html'] );
at( '2027-03-05 19:04' );
$got = TicketPage::answer( $one->token, 'POST', array(), array( 'do' => 'in', '_wpnonce' => wp_create_nonce( 'ashbev_ticket_in_' . $one->id ) ) );
has( TicketPage::url( $one ), (string) $got['redirect'] );
same( '2027-03-05 19:04:00', Tickets\Store::get( $one->id )->checked_utc, 'checked in at the door' );
same( null, Tickets\Store::get( $kid->id )->checked_utc, 'one seat at a time' );
same( $kid->id, GuestList::act( 'in_ticket', $kid->id ), 'and from the guest list' );
ok( null !== Tickets\Store::get( $kid->id )->checked_utc, 'in' );
at( '2027-03-03 12:00' );

// The guest list: the order as plain text.
$html = GuestList::html( array( 'date' => $row->id ) );
has( 'Order #4242', $html );
lacks( 'post.php?post=4242', $html, 'no link to an order' );
lacks( 'page=wc-orders', $html );
has( '1 Adult, 1 Child', $html );
has( 'Refund in WooCommerce', $html );
same( '#4242', Shop::number( 4242 ) );
same( 'Order #4242', Shop::link( 4242, 'Order #4242' ), 'text, not a link' );

// Orders waiting on the owner wait for WooCommerce: nothing to act on without it.
Needs::add( 4242, 'late', array( 'number' => '4242', 'dates' => array( $row->id => 'full' ), 'some' => false ) );
Needs::add( 4243, 'refund', array( 'number' => '4243', 'total' => 10.0, 'amount' => '$10.00' ) );
same( 2, count( Needs::all() ), 'kept for when it\'s back' );
same( '', Needs::panel(), 'not shown' );
ob_start();
EventList::screen();
$html = (string) ob_get_clean();
lacks( 'Needs you', $html );
lacks( 'Issue tickets anyway', $html );

// No warning about WooCommerce's version, when there's none.
same( '', Shop::warning( null ), 'nothing said' );

done();
