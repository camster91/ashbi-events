<?php
/**
 * Choosing tickets on an event's page, and the cart. Skipped without WooCommerce.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\EventPage;
use Ashbi\Events\Guests;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Cart;

if ( ! shop() ) {
	done();
	return;
}

/** Visit an event's page. Gives what the theme's content area shows. */
function visit( int $id, array $address = array() ): string {
	$_GET                    = $address;
	$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $id, 'post_type' => 'ashbev_event', 'post_status' => 'any' ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	EventPage::restart();
	the_post();
	return (string) apply_filters( 'the_content', get_the_content() );
}

/** Tickets straight into the tables: paid ones, or held ones until a time. */
function taken( object $row, string $type, int $count, ?string $until = null ): void {
	static $n = 0;
	++$n;
	$guest = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'S', 'email' => "taken{$n}@x.test", 'seats' => $count, 'status' => null === $until ? 'booked' : 'held', 'source' => 'order', 'order_id' => $n, 'until_utc' => $until ) );
	$ids   = Tickets\Store::add( $guest->id, $n, $n * 10, $row->id, $type, $count );
	if ( null === $until ) {
		Tickets\Store::set( $ids, 'valid' );
	}
	Places::forget();
}

/** The cart's error notices, together. */
function errors(): string {
	return implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
}

/** Start over with an empty cart and no notices. */
function clean(): void {
	fresh();
	wc_load_cart();
	WC()->cart->empty_cart();
	wc_clear_notices();
	wp_set_current_user( 0 );
}

/** The dates in the cart, line by line. */
function in_cart(): array {
	return array_values( array_map( static fn( $l ) => $l['ashbev_date'], WC()->cart->get_cart() ) );
}

clean();
$closed = 'Ticket sales for this date have closed.';

// The form, and buying from it.
$row  = tickets( 3 );
$page = Cart::form( $row );
has( 'id="ashbev-tickets"', $page );
has( 'Adult', $page );
has( '$10.00', $page );
has( '$5.00', $page );
has( '3 spots left', $page );
lacks( '_wpnonce', $page );
has( 'action="' . esc_url( home_url( '/?ashbev_buy=1' ) ) . '"', $page );
has( 'type="number"', $page, 'a number box for each type' );
same( 2, substr_count( $page, 'type="number"' ) );
has( 'max="3"', $page, 'no more than there\'s room for' );
$went = Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Adult' ) => 2, type_id( $row, 'Child' ) => 1 ) ) );
same( wc_get_cart_url(), $went['redirect'] ?? null );
same( array( $row->id, $row->id ), in_cart() );
same( 3, WC()->cart->get_cart_contents_count() );
has( 'Pick how many tickets you want.', Cart::answer( array( 'date' => $row->id, 'qty' => array() ) )['html'] ?? '' );
has( 'Pick how many tickets you want.', Cart::answer( array( 'date' => (string) $row->id, 'qty' => array( type_id( $row, 'Adult' ) => '-2', 'nope' => '4', type_id( $row, 'Child' ) => 'x' ) ) )['html'] ?? '', 'not a number, or not a type' );
WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 3 ); // Now 4 for 3 places.
Cart::check();
has( 'Only 3 spots left', errors() );
same( 2, count( WC()->cart->get_cart() ), 'too many stays, to be changed' );
wc_clear_notices();
WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 2 );
Cart::check();
same( '', errors(), 'fits' );

// What the cart and the order say.
$line = WC()->cart->get_cart()[ array_key_first( WC()->cart->get_cart() ) ];
$data = apply_filters( 'woocommerce_get_item_data', array(), $line );
same( array( 'Date' ), array_column( $data, 'key' ) );
same( Details::starts( $row ), $data[0]['value'] ?? null );
ok( str_contains( Details::starts( $row ), '7:00 pm' ) && ! str_contains( Details::starts( $row ), '9:00 pm' ), 'when it starts' );
$order = wc_create_order();
WC()->checkout()->create_order_line_items( $order, WC()->cart );
$order->save();
$items = array_values( wc_get_order( $order->get_id() )->get_items() );
same( 2, count( $items ) );
same( array( (string) $row->id, type_id( $row, 'Adult' ), Details::starts( $row ) ), array( (string) $items[0]->get_meta( '_ashbev_date' ), (string) $items[0]->get_meta( '_ashbev_type' ), (string) $items[0]->get_meta( 'Date' ) ) );
same( type_id( $row, 'Child' ), (string) $items[1]->get_meta( '_ashbev_type' ) );

// Spots held by an order waiting for payment count; the form and the cart say so.
WC()->cart->empty_cart();
taken( $row, type_id( $row, 'Adult' ), 2, gmdate( 'Y-m-d H:i:s', Sync::now() + HOUR_IN_SECONDS ) );
has( '1 spot left', Cart::form( $row ) );
has( 'Only 1 spot left', Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Child' ) => 2 ) ) )['html'] ?? '' );
same( array(), in_cart(), 'nothing added' );
taken( $row, type_id( $row, 'Child' ), 1 );
$full = Cart::form( $row );
has( 'Sold out', $full );
lacks( '<form', $full );
has( 'Someone just took the last spot.', Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Child' ) => 1 ) ) )['html'] ?? '' );

// Up to 10 for each date in one order, counting what's already in the cart.
clean();
$big = tickets( 0 );
has( 'max="10"', Cart::form( $big ) );
has( 'You can buy up to 10 tickets for each date.', Cart::answer( array( 'date' => $big->id, 'qty' => array( type_id( $big, 'Adult' ) => 11 ) ) )['html'] ?? '' );
same( array(), in_cart() );
Cart::answer( array( 'date' => $big->id, 'qty' => array( type_id( $big, 'Adult' ) => 6 ) ) );
has( 'You can buy up to 10 tickets for each date.', Cart::answer( array( 'date' => $big->id, 'qty' => array( type_id( $big, 'Child' ) => 5 ) ) )['html'] ?? '', 'with what\'s in the cart' );
same( 6, WC()->cart->get_cart_contents_count() );
WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 11 );
Cart::check();
has( 'You can buy up to 10 tickets for each date.', errors() );
WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 10 );
wc_clear_notices();
Cart::check();
same( '', errors() );

// A type's limit, for each date: one at its limit isn't offered.
clean();
$kids = tickets( 0, array( array( 'name' => 'Adult', 'price' => '10', 'limit' => '' ), array( 'name' => 'Child', 'price' => '0', 'limit' => '2' ) ) );
$page = Cart::form( $kids );
has( 'Free', $page );
has( 'max="2"', $page );
has( 'Only 2 Child tickets are left', Cart::answer( array( 'date' => $kids->id, 'qty' => array( type_id( $kids, 'Child' ) => 3 ) ) )['html'] ?? '' );
taken( $kids, type_id( $kids, 'Child' ), 2 );
$page = Cart::form( $kids );
has( 'Adult', $page );
lacks( 'Child', $page, 'at its limit' );
same( 1, substr_count( $page, 'type="number"' ) );
lacks( 'Sold out', $page, 'Adults still on sale' );
has( 'There are no Child tickets left', Cart::answer( array( 'date' => $kids->id, 'qty' => array( type_id( $kids, 'Child' ) => 1 ) ) )['html'] ?? '' );
$only = tickets( 0, array( array( 'name' => 'Seat', 'price' => '10', 'limit' => '1' ) ) );
same( 1, Places::tickets_left( $only ) );
taken( $only, type_id( $only, 'Seat' ), 1 );
same( 0, Places::tickets_left( $only ), 'every type at its limit' );
has( 'Sold out', Cart::form( $only ) );
same( 'Sold out', Details::for_date( $only )['spots'] );

// Closed: started, cancelled, or the event isn't published. No form, and the cart lets them go.
clean();
$row = tickets( 5 );
Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Adult' ) => 1 ) ) );
same( 1, count( in_cart() ) );
at( gmdate( 'Y-m-d H:i:s', strtotime( $row->start_utc . ' UTC' ) + 60 ) );
$page = Cart::form( $row );
has( $closed, $page );
lacks( '<form', $page );
has( $closed, Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Adult' ) => 1 ) ) )['html'] ?? '' );
Cart::check();
same( array(), in_cart(), 'dropped' );
has( $closed, errors() );
at( null );
wc_clear_notices();
Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Adult' ) => 1 ) ) );
Dates::set_status( $row->id, 'cancelled' );
$off = Dates::get( $row->id );
has( $closed, Cart::form( $off ) );
lacks( '<form', Cart::form( $off ) );
Cart::check();
same( array(), in_cart(), 'cancelled: dropped' );
Dates::set_status( $row->id, 'on' );
Cart::answer( array( 'date' => $row->id, 'qty' => array( type_id( $row, 'Adult' ) => 1 ) ) );
wp_update_post( array( 'ID' => $row->event_id, 'post_status' => 'draft' ) );
has( $closed, Cart::form( $row ) );
lacks( '<form', Cart::form( $row ) );
Cart::check();
same( array(), in_cart(), 'draft: dropped' );
wc_clear_notices();
has( $closed, Cart::answer( array( 'date' => 999999, 'qty' => array( 'x' => 1 ) ) )['html'] ?? '', 'no such date' );
has( $closed, Cart::answer( array( 'date' => array( 'x' ), 'qty' => 'x' ) )['html'] ?? '', 'nonsense' );

// A line whose date has gone, or belongs to another event, goes too.
clean();
$a = tickets( 5 );
$b = tickets( 5 );
WC()->cart->add_to_cart( Tickets\Products::of( $a->event_id, type_id( $a, 'Adult' ) ), 1, 0, array(), array( 'ashbev_date' => $b->id ) );
WC()->cart->add_to_cart( Tickets\Products::of( $a->event_id, type_id( $a, 'Child' ) ), 1, 0, array(), array( 'ashbev_date' => 999999 ) );
WC()->cart->add_to_cart( Tickets\Products::of( $a->event_id, type_id( $a, 'Child' ) ), 1, 0, array(), array() );
same( 3, count( WC()->cart->get_cart() ) );
Cart::check();
same( 0, count( WC()->cart->get_cart() ) );

// The event's page: a button to the form, the form, and what search engines are told.
clean();
$row  = tickets( 3 );
$html = visit( $row->event_id );
has( 'href="#ashbev-tickets"', $html );
has( 'Buy tickets', $html );
has( 'id="ashbev-tickets"', $html );
ok( wp_script_is( 'ashbev-tickets', 'enqueued' ), 'the total script, where the form is' );
$d = Details::for_date( $row );
same( '$5 to $10', $d['price'] );
same( '3 spots left', $d['spots'] );
same( Details::link( $row ) . '#ashbev-tickets', $d['join'] );
same( 'Buy tickets', Details::join_label( $row, Ashbi\Events\Event\Fields::get( $row->event_id ) ) );
ob_start();
EventPage::data();
preg_match( '#<script[^>]*>(.*?)</script>#s', (string) ob_get_clean(), $m );
$offer = json_decode( $m[1] ?? '', true )['@graph'][0]['offers'] ?? array();
same( array( 'Offer', '5', 'USD', 'https://schema.org/InStock' ), array( $offer['@type'] ?? '', $offer['price'] ?? '', $offer['priceCurrency'] ?? '', $offer['availability'] ?? '' ) );
taken( $row, type_id( $row, 'Adult' ), 3 );
$html = visit( $row->event_id );
has( 'Sold out', $html );
same( 'Sold out', Details::join_label( $row, Ashbi\Events\Event\Fields::get( $row->event_id ) ) );
same( 'Sold out', Details::for_date( $row )['spots'] );
ob_start();
EventPage::data();
preg_match( '#<script[^>]*>(.*?)</script>#s', (string) ob_get_clean(), $m );
same( 'https://schema.org/SoldOut', json_decode( $m[1] ?? '', true )['@graph'][0]['offers']['availability'] ?? '' );

// A list shows the price, and asks about all its ticket dates at once.
has( '$5 to $10', do_shortcode( '[ashbi_events]' ) );
$ask = static function (): int {
	wp_cache_flush();
	Places::forget();
	$before = get_num_queries();
	do_shortcode( '[ashbi_events limit="100"]' );
	return get_num_queries() - $before;
};
clean();
$ids = array();
for ( $i = 0; $i < 50; $i++ ) {
	$ids[] = rsvp( 5, array( 'join' => 'none' ) )->event_id;
}
$plain = $ask();
foreach ( $ids as $id ) {
	update_post_meta( $id, '_ashbev_join', 'tickets' );
	update_post_meta(
		$id,
		'_ashbev_tickets',
		array(
			array( 'id' => 'aaaaaaa1', 'name' => 'Adult', 'price' => '10', 'limit' => 0 ),
			array( 'id' => 'aaaaaaa2', 'name' => 'Child', 'price' => '5', 'limit' => 4 ),
		)
	);
}
$tickets = $ask();
ok( $tickets <= $plain + 2, "no more than two extra questions ($plain, then $tickets)" );

clean();
done();
