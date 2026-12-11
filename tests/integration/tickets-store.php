<?php
/**
 * The tickets table, and the WooCommerce check. Runs with or without WooCommerce.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Guests;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Install;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Shop;

fresh();

// Is WooCommerce new enough?
same( array( true, false, false ), array( Shop::fits( '9.0.0' ), Shop::fits( '8.9.3' ), Shop::fits( null ) ) );
same( array( true, true ), array( Shop::fits( '9.0' ), Shop::fits( '10.4.1' ) ) );
same( class_exists( 'WooCommerce' ), Shop::ready(), 'ready when WooCommerce is on' );
has( 'Ticket sales need WooCommerce 9.0 or newer. Update WooCommerce in Plugins.', Shop::warning( '8.9.3' ) );
same( array( '', '' ), array( Shop::warning( null ), Shop::warning( '9.1.0' ) ), 'nothing to say when it is off or new enough' );

// A placed order holds its seats until its hold ends.
$row  = rsvp( 5 );
$held = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'S', 'email' => 's@x.test', 'seats' => 2, 'status' => 'held', 'source' => 'order', 'order_id' => 7, 'until_utc' => gmdate( 'Y-m-d H:i:s', Sync::now() + HOUR_IN_SECONDS ) ) );
same( 3, Places::left( $row, true ) );
$ids = Tickets\Store::add( $held->id, 7, 70, $row->id, 'a1b2c3d4', 2 );
same( 2, count( $ids ), 'one ticket a seat' );
same( array( 'a1b2c3d4' => 2 ), Tickets\Store::sold( $row->id ) );
$one = Tickets\Store::get( $ids[0] );
same( array( $held->id, 7, 70, $row->id, 'a1b2c3d4', 'held', '' ), array( $one->guest_id, $one->order_id, $one->item_id, $one->date_id, $one->type, $one->status, $one->pay ) );
ok( (bool) preg_match( '/^[0-9a-f]{32}$/', $one->token ), 'a private link' );
ok( $one->token !== Tickets\Store::get( $ids[1] )->token, 'each its own' );
same( $ids[0], Tickets\Store::by_token( $one->token )->id );
same( array( null, null ), array( Tickets\Store::by_token( 'nope' ), Tickets\Store::by_token( str_repeat( 'a', 32 ) ) ) );
same( $ids, array_map( static fn( $t ) => $t->id, Tickets\Store::for_guest( $held->id ) ) );
same( $ids, array_map( static fn( $t ) => $t->id, Tickets\Store::for_order( 7 ) ) );
same( array(), Tickets\Store::for_order( 8 ) );
same( array(), Tickets\Store::add( $held->id, 7, 70, $row->id, 'a1b2c3d4', 0 ), 'none, none made' );

at( gmdate( 'Y-m-d H:i:s', Sync::now() + HOUR_IN_SECONDS + 1 ) );
same( 5, Places::left( $row, true ), 'a lapsed hold frees its seats by itself' );
same( array(), Tickets\Store::sold( $row->id ), 'and its tickets' );
Guests\Store::update( $held->id, array( 'until_utc' => null ) );
same( 3, Places::left( $row, true ), 'no end: held until someone decides' );
same( array( 'a1b2c3d4' => 2 ), Tickets\Store::sold( $row->id ) );
same( false, Tickets\Store::check_in( $ids[0] ), 'held tickets do not check in' );

// Paid: valid tickets check in once, and can be checked out again.
same( 2, Tickets\Store::set( $ids, 'valid', 'door' ) );
same( array( 'valid', 'door' ), array( Tickets\Store::get( $ids[0] )->status, Tickets\Store::get( $ids[0] )->pay ) );
same( 1, Tickets\Store::set( array( $ids[1] ), 'valid', '' ), 'pay changes on its own' );
same( 'door', Tickets\Store::get( $ids[0] )->pay, 'left alone when not given' );
same( true, Tickets\Store::check_in( $ids[0] ) );
same( false, Tickets\Store::check_in( $ids[0] ), 'once' );
ok( null !== Tickets\Store::get( $ids[0] )->checked_utc, 'with the time' );
same( true, Tickets\Store::check_in( $ids[0], false ), 'checked out again' );
same( null, Tickets\Store::get( $ids[0] )->checked_utc );
same( false, Tickets\Store::check_in( $ids[0], false ) );
Guests\Store::update( $held->id, array( 'status' => 'booked' ) );
same( array( 'a1b2c3d4' => 2 ), Tickets\Store::sold( $row->id ), 'valid tickets count' );
same( 1, Tickets\Store::set( array( $ids[1] ), 'cancelled' ) );
same( array( 'a1b2c3d4' => 1 ), Tickets\Store::sold( $row->id ), 'cancelled ones do not' );
same( false, Tickets\Store::check_in( $ids[1] ), 'and do not check in' );

// Bookings take their tickets with them.
Guests\Store::remove( array( $held->id ) );
same( null, Tickets\Store::get( $ids[0] ) );
same( array(), Tickets\Store::for_order( 7 ) );
$other = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'T', 'email' => 't@x.test', 'seats' => 1, 'status' => 'held', 'source' => 'order', 'order_id' => 9 ) );
$keep  = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'U', 'email' => 'u@x.test', 'seats' => 1, 'status' => 'held', 'source' => 'order', 'order_id' => 10 ) );
$gone  = Tickets\Store::add( $other->id, 9, 90, $row->id, 'a1b2c3d4', 1 );
$kept  = Tickets\Store::add( $keep->id, 10, 100, $row->id, 'a1b2c3d4', 1 );
Guests\Store::delete( 'id', $other->id );
same( null, Tickets\Store::get( $gone[0] ), 'deleted with its booking' );
ok( null !== Tickets\Store::get( $kept[0] ), 'nobody else\'s' );
Tickets\Store::remove_for( array( $keep->id ) );
same( null, Tickets\Store::get( $kept[0] ) );

// A site deleted from a network takes the table with it.
ok( in_array( Tickets\Store::table(), Install::drop_with_site( array() ), true ), 'goes with the site' );
done();
