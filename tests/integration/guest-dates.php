<?php
/**
 * Changing dates people have signed up for.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Store;

$weekly = static fn( int $day, string $time = '19:00', int $count = 4 ): array => array(
	'name'  => 'Class',
	'start' => "2035-01-01 $time",
	'end'   => '2035-01-01 22:00',
	'rule'  => array( 'freq' => 'weekly', 'days' => array( $day ), 'count' => $count ),
	'join'  => 'rsvp',
);
// Tuesdays 2, 9, 16 and 23 January, with guests on the first two.
$make = static function () use ( $weekly ): array {
	fresh();
	at( '2035-01-01 08:00' );
	$id = Fields::save( 0, $weekly( 2 ), 'publish' );
	foreach ( array_slice( rows( $id ), 0, 2 ) as $row ) {
		ok( ! is_wp_error( book( $row, 'a@x.test' ) ), 'booked' );
	}
	return array( $id, col( $id, 'id' ) );
};
$slots = static fn( int $id ) => array_map( static fn( $s ) => substr( $s, 5 ), col( $id, 'start_local' ) );

// Asks, and nothing has changed.
[ $id, $ids ] = $make();
$before       = array( rows( $id ), get_post_meta( $id ) );
$asked        = Fields::save( $id, array( 'name' => 'New name' ) + $weekly( 3 ) );
same( 'guests', $asked->get_error_code() );
$data = $asked->get_error_data();
same( array_slice( $ids, 0, 2 ), array_column( $data, 'id' ) );
same( array( 1, 1 ), array_column( $data, 'guests' ) );
same( array( '2035-01-03 19:00', '2035-01-10 19:00' ), array_column( $data, 'to' ) );
ok( $before == array( rows( $id ), get_post_meta( $id ) ), 'nothing changed' );
same( 'Class', get_post_field( 'post_title', $id ) );
// One answer isn't enough.
same( 'guests', Fields::save( $id, $weekly( 3 ), '', array( $ids[0] => 'move' ) )->get_error_code() );
same( 'guests', Fields::save( $id, $weekly( 3 ), '', array( $ids[0] => 'eat', $ids[1] => array() ) )->get_error_code() );

// Move one, cancel the other.
Dates::edit_date( $ids[0], array( 'start' => '2035-01-02 10:00', 'end' => '2035-01-02 11:00', 'place' => 'Hall' ) );
same( $id, Fields::save( $id, $weekly( 3 ), '', array( $ids[0] => 'move', $ids[1] => 'cancel' ) ) );
same( array( '01-03 19:00', '01-09 19:00', '01-10 19:00', '01-17 19:00', '01-24 19:00' ), $slots( $id ) );
$row = Dates::get( $ids[0] );
same( array( '2035-01-03 19:00', array( 'place' => 'Hall' ) ), array( $row->start_local, $row->overrides ), 'moved, with its own place but not its own time' );
same( 1, count( Store::for_date( $ids[0] ) ), 'guests came too' );
same( 'cancelled', Dates::get( $ids[1] )->status );
same( 1, count( Store::for_date( $ids[1] ) ), 'still listed' );
same( $id, Fields::save( $id, $weekly( 4 ), '', array( $ids[0] => 'move' ) ), 'the cancelled one isn\'t asked about' );

// A move is to the day the owner was shown. If the rule changed since, it asks again.
[ $id, $ids ] = $make();
$shown        = array_column( Fields::save( $id, $weekly( 3 ) )->get_error_data(), 'to', 'id' );
same( '2035-01-03 19:00', $shown[ $ids[0] ] );
$asked = Fields::save( $id, $weekly( 4 ), '', array( $ids[0] => 'move@' . $shown[ $ids[0] ], $ids[1] => 'move@' . $shown[ $ids[1] ] ) );
same( 'guests', is_wp_error( $asked ) ? $asked->get_error_code() : '', 'Thursdays now, not the Wednesdays shown' );
same( '2035-01-02 19:00', Dates::get( $ids[0] )->start_local, 'not moved' );
$shown = array_column( $asked->get_error_data(), 'to', 'id' );
same( '2035-01-04 19:00', $shown[ $ids[0] ] );
same( $id, Fields::save( $id, $weekly( 4 ), '', array( $ids[0] => 'move@' . $shown[ $ids[0] ], $ids[1] => 'keep' ) ) );
same( '2035-01-04 19:00', Dates::get( $ids[0] )->start_local, 'moved to the day shown' );

// The same, as the form sends it.
[ $id, $ids ] = $make();
add_filter(
	'wp_redirect',
	static function ( $to ) {
		throw new RuntimeException( (string) $to );
	},
	0
);
$post = static function ( int $day, array $guests = array(), array $to = array() ) use ( $id ): string {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET                      = array( 'page' => Ashbi\Events\Admin\EventForm::PAGE, 'event' => (string) $id );
	$_POST                     = array(
		'_wpnonce' => wp_create_nonce( 'ashbev_event_' . $id ),
		'save'     => 'publish',
		'ashbev'   => array( 'name' => 'Class', 'start_date' => '2035-01-01', 'start_time' => '19:00', 'end_time' => '22:00', 'join' => 'rsvp', 'repeat' => array( 'freq' => 'weekly', 'interval' => '1', 'days' => array( (string) $day ), 'ends' => 'after', 'count' => '4' ), 'guests' => $guests, 'guests_to' => $to ),
	);
	$_REQUEST = $_POST;
	foreach ( array( 'wrong', 'asks', 'typed' ) as $kept ) { // What one press left behind; each is a new visit.
		( new ReflectionProperty( Ashbi\Events\Admin\EventForm::class, $kept ) )->setValue( null, array() );
	}
	try {
		Ashbi\Events\Admin\EventForm::load();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	ob_start();
	Ashbi\Events\Admin\EventForm::screen();
	return ob_get_clean();
};
$html = $post( 3 );
has( 'Move guests to', $html, 'asked' );
has( 'name="ashbev[guests_to][' . $ids[0] . ']" value="2035-01-03 19:00"', $html, 'the day shown goes with the choice' );
// Changed to Thursdays on the same form, with "Move" still picked.
$html = $post( 4, array( $ids[0] => 'move', $ids[1] => 'keep' ), array( $ids[0] => '2035-01-03 19:00', $ids[1] => '2035-01-10 19:00' ) );
has( 'name="ashbev[guests_to][' . $ids[0] . ']" value="2035-01-04 19:00"', $html, 'asked again, with the new day' );
same( '2035-01-02 19:00', Dates::get( $ids[0] )->start_local, 'not moved to a day nobody was shown' );
has( 'ashbev_said=published', $post( 4, array( $ids[0] => 'move', $ids[1] => 'keep' ), array( $ids[0] => '2035-01-04 19:00', $ids[1] => '' ) ) );
same( '2035-01-04 19:00', Dates::get( $ids[0] )->start_local, 'moved to the day shown' );
$_POST = $_REQUEST = $_GET = array();
unset( $_SERVER['REQUEST_METHOD'] );

// Keep, and it isn't asked about again.
[ $id, $ids ] = $make();
same( $id, Fields::save( $id, $weekly( 3 ), '', array( $ids[0] => 'keep', $ids[1] => 'keep' ) ) );
same( array( '01-02 19:00', '01-03 19:00', '01-09 19:00', '01-10 19:00', '01-17 19:00', '01-24 19:00' ), $slots( $id ) );
same( $id, Fields::save( $id, array( 'description' => 'x' ) + $weekly( 5 ) ) );
same( '2035-01-02 19:00', Dates::get( $ids[0] )->start_local );

// A new time the same day doesn't ask. Neither does the daily top-up.
[ $id, $ids ] = $make();
same( $id, Fields::save( $id, $weekly( 2, '18:00' ) ) );
same( array( $ids, '2035-01-02 18:00' ), array( col( $id, 'id' ), rows( $id )[0]->start_local ) );
update_post_meta( $id, '_ashbev_rule', array( 'freq' => 'weekly', 'days' => array( 3 ), 'count' => 4 ) );
Sync::top_up();
same( '2035-01-02 18:00', Dates::get( $ids[0] )->start_local, 'left alone' );

// No date that week to move to.
[ $id, $ids ] = $make();
$asked = Fields::save( $id, array( 'start' => '2035-03-01 19:00', 'end' => '2035-03-01 22:00' ) + $weekly( 4 ) );
same( array( '', '' ), array_column( $asked->get_error_data(), 'to' ) );
same( 'guests', Fields::save( $id, array( 'start' => '2035-03-01 19:00', 'end' => '2035-03-01 22:00' ) + $weekly( 4 ), '', array( $ids[0] => 'move', $ids[1] => 'keep' ) )->get_error_code(), 'nowhere to move to' );

// A series turned into a one-off asks too.
[ $id, $ids ] = $make();
same( 'guests', Fields::save( $id, array( 'start' => '2035-02-01 19:00', 'end' => '2035-02-01 20:00', 'rule' => array( 'freq' => 'none' ) ) + $weekly( 2 ) )->get_error_code() );
// And offers to move guests to the one-off's day, the same month.
$one   = array( 'start' => '2035-01-20 19:00', 'end' => '2035-01-20 20:00', 'rule' => array( 'freq' => 'none' ) ) + $weekly( 2 );
$asked = Fields::save( $id, $one );
same( array( '2035-01-20 19:00', '' ), array_column( $asked->get_error_data(), 'to' ), 'move is offered' );
same( $id, Fields::save( $id, $one, '', array( $ids[0] => 'move', $ids[1] => 'keep' ) ) );
same( array( '01-09 19:00', '01-20 19:00' ), $slots( $id ) );
same( $ids[0], (int) rows( $id )[1]->id, 'moved' );
same( 1, count( Store::for_date( $ids[0] ) ), 'with its guest' );

// A series with only one date left, which has guests, made a one-off: it asks too, and offers to move them.
[ $id, $ids ] = $make();
book( Dates::get( $ids[3] ), 'last@x.test' );
at( '2035-01-20 08:00' ); // Only the 23rd is still to come.
$one   = array( 'start' => '2035-01-25 19:00', 'end' => '2035-01-25 20:00', 'rule' => array( 'freq' => 'none' ) ) + $weekly( 2 );
$asked = Fields::save( $id, $one );
same( 'guests', is_wp_error( $asked ) ? $asked->get_error_code() : '', 'asked, not moved without a word' );
same( '2035-01-23 19:00', Dates::get( $ids[3] )->start_local, 'not moved yet' );
same( array( array( $ids[3], '2035-01-25 19:00' ) ), array_map( static fn( $a ) => array( $a['id'], $a['to'] ), is_wp_error( $asked ) ? $asked->get_error_data() : array() ), 'move is offered' );
same( $id, Fields::save( $id, $one, '', array( $ids[3] => 'move' ) ) );
same( '2035-01-25 19:00', Dates::get( $ids[3] )->start_local, 'moved when the owner chose it' );
same( 1, count( Store::for_date( $ids[3] ) ), 'with its guest' );
same( 1, count( array_filter( rows( $id ), static fn( $r ) => '2035-01-25 19:00' === $r->start_local ) ), 'one date on the day' );

// A cancelled date that still lists guests isn't moved to the one-off's day (Review Focus 4).
fresh();
at( '2035-01-01 08:00' );
$id  = Fields::save( 0, $weekly( 2 ), 'publish' );
$ids = col( $id, 'id' );
book( Dates::get( $ids[0] ), 'a@x.test' );
Dates::set_status( $ids[0], 'cancelled' );
$saved = Fields::save( $id, array( 'start' => '2035-02-01 19:00', 'end' => '2035-02-01 20:00', 'rule' => array( 'freq' => 'none' ) ) + $weekly( 2 ) );
ok( ! is_wp_error( $saved ), 'saved' );
$old = Dates::get( $ids[0] );
same( array( '2035-01-02 19:00', 'cancelled' ), array( $old->start_local, $old->status ), 'left where it was' );
same( 1, count( Store::for_date( $ids[0] ) ), 'its guest with it' );
$new = array_values( array_filter( rows( $id ), static fn( $r ) => '2035-02-01 19:00' === $r->start_local ) );
same( 1, count( $new ), 'the one-off has its own date' );
same( array( 'on', 0 ), array( $new[0]->status ?? '', count( Store::for_date( (int) ( $new[0]->id ?? 0 ) ) ) ), 'on, with nobody moved onto it' );

// A one-off with guests just moves.
fresh();
at( '2035-01-01 08:00' );
$one = array( 'name' => 'Gala', 'start' => '2035-01-05 19:00', 'end' => '2035-01-05 22:00', 'rule' => array( 'freq' => 'none' ), 'join' => 'rsvp' );
$id  = Fields::save( 0, $one, 'publish' );
$old = rows( $id )[0];
book( $old, 'a@x.test' );
Fields::save( $id, array( 'start' => '2035-01-06 19:00', 'end' => '2035-01-06 22:00' ) + $one );
same( array( $old->id ), col( $id, 'id' ) );
// Next year, the same event gets a new date. Last year's guests stay with the old one.
at( '2036-01-01 08:00' );
Fields::save( $id, array( 'start' => '2036-01-05 19:00', 'end' => '2036-01-05 22:00' ) + $one );
same( array( '2035-01-06 19:00', '2036-01-05 19:00' ), col( $id, 'start_local' ), 'a new date' );
same( 1, count( Store::for_date( $old->id ) ) );
same( 0, count( Store::for_date( rows( $id )[1]->id ) ), 'with nobody on it yet' );
// Also when last year's was cancelled.
fresh();
at( '2035-01-01 08:00' );
$id  = Fields::save( 0, $one, 'publish' );
$old = rows( $id )[0];
book( $old, 'a@x.test' );
Dates::set_status( $old->id, 'cancelled' );
at( '2036-01-01 08:00' );
Fields::save( $id, array( 'start' => '2036-01-05 19:00', 'end' => '2036-01-05 22:00' ) + $one );
same( array( 'cancelled', 'on' ), col( $id, 'status' ) );

// Someone books between the question and the answer.
[ $id, $ids ] = $make();
book( Dates::get( $ids[2] ), 'late@x.test' );
$asked = Fields::save( $id, $weekly( 3 ), '', array( $ids[0] => 'move', $ids[1] => 'move' ) );
same( 3, count( $asked->get_error_data() ), 'asked again' );
fresh();
done();
