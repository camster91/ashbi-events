<?php
/**
 * Setting up sign-ups.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Guests\Store;

fresh();
$basic = array( 'name' => 'Talk', 'start' => '2035-01-02 19:00', 'end' => '2035-01-02 21:00', 'join' => 'rsvp' );
$id    = Fields::save( 0, $basic + array( 'capacity' => '40', 'question' => 'Any <b>allergies</b>?' ), 'publish' );
$got   = Fields::get( $id );
same( array( 'rsvp', 40, 'Any allergies?' ), array( $got['join'], $got['capacity'], $got['question'] ) );
$copy = EventList::act( 'duplicate', $id );
same( array( 'rsvp', 40, 'Any allergies?' ), array( Fields::get( $copy )['join'], Fields::get( $copy )['capacity'], Fields::get( $copy )['question'] ), 'copied' );
same( 0, Fields::get( Fields::save( 0, $basic + array( 'capacity' => ' ' ) ) )['capacity'], 'blank is no limit' );
foreach ( array( 'abc', '-1', '0', '1.5', '1000000' ) as $bad ) {
	$error = Fields::check( $basic + array( 'capacity' => $bad ) );
	same( 'Type how many people can come, or leave it blank for no limit.', is_wp_error( $error ) ? $error->get_error_message( 'capacity' ) : '', "capacity $bad" );
}
ok( ! is_wp_error( Fields::check( array( 'join' => 'none', 'capacity' => 'abc' ) + $basic ) ), 'not asked for, not checked' );

// One date with its own capacity.
$id   = Fields::save( 0, array( 'start' => '2035-01-02 19:00', 'rule' => array( 'freq' => 'weekly', 'days' => array( 2 ), 'count' => 3 ), 'capacity' => '5' ) + $basic, 'publish' );
$rows = rows( $id );
Dates::edit_date( $rows[1]->id, array( 'capacity' => 9 ) );
Fields::save( $id, array( 'start' => '2035-01-02 18:00', 'rule' => array( 'freq' => 'weekly', 'days' => array( 2 ), 'count' => 3 ), 'capacity' => '6' ) + $basic, 'publish' );
same( array( 6, 9, 6 ), array_map( array( Places::class, 'capacity' ), rows( $id ) ) );
same( '2035-01-09 18:00', rows( $id )[1]->start_local, 'and follows the new time' );
Dates::edit_date( $rows[1]->id, array( 'capacity' => 0 ) );
same( null, Places::capacity( rows( $id )[1] ), 'no limit that day' );

// Once people have booked.
$row   = rsvp( 4 );
$id    = $row->event_id;
$day   = substr( $row->start_local, 0, 10 );
$event = array( 'name' => 'Event', 'start' => "$day 19:00", 'end' => "$day 21:00", 'rule' => array( 'freq' => 'none' ) );
$guest = book( $row, 'a@x.test', 3 );
$say   = 'People have already signed up, so this can\'t change. Cancel the upcoming dates first.';
same( $say, Fields::save( $id, $event + array( 'join' => 'none' ) )->get_error_message( 'join' ) );
same( 'rsvp', Fields::get( $id )['join'] );
same( $id, Fields::save( $id, $event + array( 'join' => 'rsvp', 'capacity' => '1' ) ), 'less room saves' );
same( 0, Places::left( rows( $id )[0] ) );
same( 'guests', EventList::act( 'trash', $id )->get_error_code() );
ok( ! wp_trash_post( $id ), 'not binned another way' );
ok( ! wp_delete_post( $id, true ), 'or deleted' );
same( 'publish', get_post_status( $id ) );

// More room, by saving or on one date, or a date back on: the line moves up.
$wait = Booking::request( $row->id, array( 'name' => 'W', 'email' => 'w@x.test', 'seats' => 1 ), true );
Fields::save( $id, $event + array( 'capacity' => '4' ) );
same( 'booked', Store::get( $wait->id )->status, 'the line moves' );
$wait = Booking::request( $row->id, array( 'name' => 'V', 'email' => 'v@x.test', 'seats' => 1 ), true );
EventList::act( 'cancel', $row->id );
Booking::cancel( $guest->id );
same( 'waiting', Store::get( $wait->id )->status );
EventList::act( 'restore', $row->id );
same( 'booked', Store::get( $wait->id )->status, 'back on' );

// With its dates cancelled, all of that's allowed.
EventList::act( 'cancel', $row->id );
same( $id, Fields::save( $id, $event + array( 'join' => 'none' ) ) );
same( $id, EventList::act( 'trash', $id ) );
ok( (bool) wp_delete_post( $id, true ), 'deleted' );

// An event with only past guests can go.
$row = rsvp( 4 );
book( $row, 'a@x.test' );
at( gmdate( 'Y-m-d H:i', time() + 5 * DAY_IN_SECONDS ) );
ok( (bool) wp_trash_post( $row->event_id ), 'old ones can go' );
fresh();
done();
