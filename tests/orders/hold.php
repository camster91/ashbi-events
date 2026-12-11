<?php
/**
 * Holding seats while an order waits for payment. Run by orders-hpos.php and orders-posts.php, each from fresh().
 */

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Guests;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Cart;
use Ashbi\Events\Tickets\Orders;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

$hold_was = get_option( 'woocommerce_hold_stock_minutes' );
update_option( 'woocommerce_hold_stock_minutes', '' );
$later  = static fn( int $minutes ): string => gmdate( 'Y-m-d H:i:s', Sync::now() + $minutes * MINUTE_IN_SECONDS );
$errors = static fn(): string => implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
$mine   = static fn( WC_Order|WP_Error $order ): array => is_wp_error( $order ) ? array() : array_values( array_filter( Guests\Store::for_orders( array( $order->get_id() ) ), static fn( $g ) => 'held' === $g->status ) );
$taken  = 'Someone just took the last spot.';

$row = tickets( 3 );
Places::prime( array( $row ) );
same( 3, Places::left( $row ), 'counted once, and remembered' );
same( array(), Places::sold( $row ) );
$a = buy( $row, array( 'Adult' => 2 ) );
same( 1, Places::left( $row ), 'what this visit remembered is forgotten once seats are held' );
same( array( type_id( $row, 'Adult' ) => 2 ), Places::sold( $row ) );
same( 'held', Guests\Store::for_date( $row->id )[0]->status );
same( 1, Places::left( $row, true ) );
$guest = Guests\Store::for_date( $row->id )[0];
same( array( 'Sam', 'sam@x.test', 2, 'order', $a->get_id(), null ), array( $guest->name, $guest->email, $guest->seats, $guest->source, $guest->order_id, $guest->place_utc ) );
ok( abs( strtotime( $guest->until_utc . ' UTC' ) - ( Sync::now() + HOUR_IN_SECONDS ) ) <= 5, 'held for 60 minutes from when it was placed' );
same( array( 'held', 'held' ), wp_list_pluck( Tickets\Store::for_order( $a->get_id() ), 'status' ) );
same( array( Tickets\Store::for_order( $a->get_id() )[0]->item_id ), array_keys( $a->get_items() ), 'each ticket knows its order line' );
same( 'Only 1 spot left for ' . Details::when( $row ) . '. Change how many, then try again.', buy( $row, array( 'Adult' => 2 ) )->get_error_message() );
at( $later( 61 ) ); // Hold stock blank: 60 minutes.
same( 3, Places::left( $row, true ) );
update_option( 'woocommerce_hold_stock_minutes', '15' );
at( null );
same( 15, Orders::hold_minutes() );
$b = buy( $row, array( 'Child' => 1 ), 'bacs' );
$b->update_status( 'on-hold' );
same( array( null ), wp_list_pluck( $mine( $b ), 'until_utc' ), 'on-hold: no end' );
at( gmdate( 'Y-m-d H:i:s', Sync::now() + 30 * DAY_IN_SECONDS ) );
same( 2, Places::left( $row, true ), 'on-hold keeps its seat until the owner decides' );
$b->update_status( 'cancelled' );
same( 3, Places::left( $row, true ) );
same( array( 'cancelled' ), wp_list_pluck( Tickets\Store::for_order( $b->get_id() ), 'status' ) );
at( null );

// The last seat, from five processes at once: exactly one holds it.
for ( $race = 1; $race <= 10; $race++ ) { // TEMPORARY: ten times running, to prove it.
$started = microtime( true );
$one  = tickets( 1 );
$go   = array_map( static fn( $i ) => elsewhere( "require '" . dirname( __DIR__ ) . "/wp.php'; echo is_wp_error( buy( Ashbi\\Events\\Dates\\Store::get( {$one->id} ), array( 'Adult' => 1 ) ) ) ? 'no' : 'yes';" ), range( 1, 5 ) );
$said = array_count_values( array_map( static fn( $wait ) => trim( $wait() ), $go ) );
ksort( $said );
same( array( 'no' => 4, 'yes' => 1 ), $said, "race {$race}" );
same( 0, Places::left( $one, true ) );
fwrite( STDERR, sprintf( "RACE %d: %s in %.1fs\n", $race, wp_json_encode( $said ), microtime( true ) - $started ) );
}

// Hold stock 0 or blank: 60 minutes.
update_option( 'woocommerce_hold_stock_minutes', '0' );
same( 60, Orders::hold_minutes() );
update_option( 'woocommerce_hold_stock_minutes', '' );
same( 60, Orders::hold_minutes() );

// The block checkout's draft order holds nothing.
$row   = tickets( 3 );
$draft = order( $row, array( 'Adult' => 1 ) );
$draft->set_status( 'checkout-draft' );
$draft->save();
same( 'checkout-draft', wc_get_order( $draft->get_id() )->get_status() );
Orders::placed( $draft );
same( array(), Guests\Store::for_date( $row->id ) );
same( 3, Places::left( $row, true ) );

// Placing the same order again (the classic checkout does, on a retry) holds the new number, not both.
$c = buy( $row, array( 'Adult' => 3 ) );
same( 0, Places::left( $row, true ) );
Orders::placed( $c );
same( 0, Places::left( $row, true ), 'its own hold doesn\'t count against it' );
same( 1, count( $mine( $c ) ) );
foreach ( array_keys( $c->get_items() ) as $item_id ) {
	$c->remove_item( $item_id );
}
line( $c, $row, 'Child', 1 );
$c->calculate_totals();
$c->save();
Orders::placed( $c );
same( 2, Places::left( $row, true ) );
same( array( 1 ), wp_list_pluck( $mine( $c ), 'seats' ) );
same( array( type_id( $row, 'Child' ) ), wp_list_pluck( Tickets\Store::for_order( $c->get_id() ), 'type' ) );
same( 1, count( Guests\Store::for_date( $row->id ) ), 'one booking for the order' );

// An order for two dates, the second full, holds neither.
$x = tickets( 3 );
$y = tickets( 1 );
buy( $y, array( 'Adult' => 1 ) );
$two = order( $x, array( 'Adult' => 1 ) );
line( $two, $y, 'Adult', 1 );
$two->calculate_totals();
$two->save();
$said = '';
try {
	Orders::placed( $two );
} catch ( Exception $e ) {
	$said = $e->getMessage();
}
same( $taken, $said );
same( 3, Places::left( $x, true ), 'all or nothing' );
same( array(), Tickets\Store::for_order( $two->get_id() ) );

// Both checkouts stop an order for a full date before it's paid.
$api    = order( $y, array( 'Adult' => 1 ) );
$caught = null;
try {
	do_action( 'woocommerce_store_api_checkout_order_processed', $api );
} catch ( RouteException $e ) {
	$caught = array( $e->getErrorCode(), $e->getCode(), $e->getMessage() );
}
same( array( 'ashbev_full', 409, $taken ), $caught, 'the block checkout says why' );
$classic = order( $y, array( 'Adult' => 1 ) );
$said    = '';
try {
	do_action( 'woocommerce_checkout_order_processed', $classic->get_id(), array(), $classic );
} catch ( Exception $e ) {
	$said = $e->getMessage();
}
same( $taken, $said, 'the classic checkout says why' );
$fits = order( $x, array( 'Child' => 2 ) );
do_action( 'woocommerce_store_api_checkout_order_processed', $fits );
same( 1, Places::left( $x, true ), 'the block checkout holds' );

// Failing, trashing or deleting the order frees its seats.
$z = tickets( 2 );
$f = buy( $z, array( 'Adult' => 2 ) );
same( 0, Places::left( $z, true ) );
$f->update_status( 'failed' );
same( 2, Places::left( $z, true ), 'failed' );
same( array( 'cancelled', 'cancelled' ), wp_list_pluck( Tickets\Store::for_order( $f->get_id() ), 'status' ) );
$t = buy( $z, array( 'Adult' => 2 ) );
same( 0, Places::left( $z, true ) );
$t->delete( false );
same( 2, Places::left( $z, true ), 'trashed' );
$d = buy( $z, array( 'Adult' => 2 ) );
same( 0, Places::left( $z, true ) );
$d->delete( true );
same( 2, Places::left( $z, true ), 'deleted' );

// Paying a lapsed order from "Pay for this order" holds its seats again if there's room, or stops before paying.
wc_load_cart();
wc_clear_notices();
$p = buy( $z, array( 'Adult' => 1 ) );
at( $later( 61 ) );
same( 2, Places::left( $z, true ) );
do_action( 'woocommerce_before_pay_action', wc_get_order( $p->get_id() ) );
same( '', $errors() );
same( 1, Places::left( $z, true ), 'held again' );
same( 1, count( $mine( $p ) ) );
at( $later( 61 ) );
same( 2, Places::left( $z, true ) );
ok( ! is_wp_error( buy( $z, array( 'Adult' => 2 ) ) ), 'someone else takes both' );
do_action( 'woocommerce_before_pay_action', wc_get_order( $p->get_id() ) );
same( $taken, $errors(), 'told before paying' );
same( 0, Places::left( $z, true ) );
wc_clear_notices();
at( null );

// The cart doesn't count the seats the buyer's own order is holding.
$w = tickets( 2 );
WC()->cart->empty_cart();
Cart::answer( array( 'date' => $w->id, 'qty' => array( type_id( $w, 'Adult' ) => 2 ) ) );
same( 2, WC()->cart->get_cart_contents_count() );
$own = buy( $w, array( 'Adult' => 2 ) );
Cart::check();
has( $taken, $errors(), 'someone else\'s order counts' );
wc_clear_notices();
WC()->session->set( 'order_awaiting_payment', $own->get_id() );
Cart::check();
same( '', $errors(), 'the classic checkout\'s order waiting for payment doesn\'t' );
WC()->session->set( 'order_awaiting_payment', null );
WC()->session->set( 'store_api_draft_order', $own->get_id() );
Cart::check();
same( '', $errors(), 'nor does the block checkout\'s' );
WC()->session->set( 'store_api_draft_order', null );
// The classic checkout makes a new order when the cart changed: the one it was waiting on lets its seats go.
WC()->session->set( 'order_awaiting_payment', $own->get_id() );
$next = order( $w, array( 'Adult' => 1, 'Child' => 1 ) );
do_action( 'woocommerce_checkout_order_processed', $next->get_id(), array(), $next );
same( array(), $mine( $own ) );
same( 2, $mine( $next )[0]->seats ?? 0 );
same( 0, Places::left( $w, true ) );
WC()->session->set( 'order_awaiting_payment', null );
WC()->cart->empty_cart();

update_option( 'woocommerce_hold_stock_minutes', $hold_was );
