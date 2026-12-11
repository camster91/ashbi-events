<?php
/**
 * Booking places.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Guests\Store;

global $wpdb;
fresh();
$said = array();
add_action(
	'ashbev_booking',
	static function ( $guest, $kind ) use ( &$said ) {
		$said[] = $kind . ' ' . $guest->email;
	},
	10,
	2
);

$row   = rsvp( 3 );
$first = book( $row, 'a@x.test', 2 );
same( 'booked', $first->status );
same( 32, strlen( $first->token ), 'a private link' );
same( 1, Places::left( $row ) );
$full = book( $row, 'b@x.test', 2 );
same( 'full', $full->get_error_code() );
has( 'Only 1 spot left', $full->get_error_message() );
$again = book( $row, ' A@X.test ' );
same( 'again', $again->get_error_code(), 'same email' );
same( $first->id, $again->get_error_data(), 'whose booking' );

// The line: the first group that fits.
$three = Booking::request( $row->id, array( 'name' => 'Three', 'email' => 'c@x.test', 'seats' => 3 ), true );
$two   = Booking::request( $row->id, array( 'name' => 'Two', 'email' => 'd@x.test', 'seats' => 2 ), true );
same( array( 'waiting', 'waiting' ), array( $three->status, $two->status ) );
same( 'seats', Booking::request( $row->id, array( 'name' => 'Big', 'email' => 'e@x.test', 'seats' => 4 ), true )->get_error_code(), 'can never fit' );
$said = array();
ok( Booking::cancel( $first->id ), 'cancelled' ); // 3 free: just enough for the front of the line.
same( array( 'booked', 'waiting' ), array( Store::get( $three->id )->status, Store::get( $two->id )->status ) );
same( array( 'cancelled a@x.test', 'place c@x.test' ), $said );
ok( null !== Store::get( $three->id )->place_utc, 'when they got it' );
ok( ! Booking::cancel( $first->id ), 'not twice' );
same( 'full', book( $row, 'a@x.test' )->get_error_code(), 'back of the line' );

// A group that can't fit doesn't hold up one that can.
$row = rsvp( 4 );
book( $row, 'a@x.test', 2 );
$big = Booking::request( $row->id, array( 'name' => 'Big', 'email' => 'b@x.test', 'seats' => 4 ), true );
same( 'booked', book( $row, 'c@x.test', 2 )->status );
same( 'waiting', Store::get( $big->id )->status );

// Asking to wait when there's room books them. No capacity means no limit.
same( 'booked', Booking::request( rsvp( 5 )->id, array( 'name' => 'Sam', 'email' => 'f@x.test', 'seats' => 1 ), true )->status );
$row = rsvp( 0 );
same( null, Places::left( $row ) );
for ( $i = 0; $i < 12; $i++ ) {
	book( $row, "n$i@x.test", 10 );
}
same( 120, Store::seats( array( $row->id ) )[ $row->id ]['booked'] );

// What's typed.
$row = rsvp( 9 );
$try = static fn( array $who ) => Booking::request( $row->id, $who + array( 'name' => 'Sam', 'email' => 's@x.test', 'seats' => 1 ) );
same( array( 'name' ), $try( array( 'name' => ' ' ) )->get_error_codes() );
same( array( 'email' ), $try( array( 'email' => 'nope' ) )->get_error_codes() );
same( array( 'seats' ), $try( array( 'seats' => 11 ) )->get_error_codes() );
same( array( 'seats' ), $try( array( 'seats' => 0 ) )->get_error_codes() );
same( array( 'name', 'email', 'seats' ), $try( array( 'name' => array(), 'email' => array(), 'seats' => 'x' ) )->get_error_codes() );
$nice = $try( array( 'name' => "O'Neil <b>\u{1F389}", 'email' => 'nice@x.test', 'answer' => "Nuts\nand \"milk\"" ) );
same( "O'Neil \u{1F389}", Store::get( $nice->id )->name );
same( "Nuts\nand \"milk\"", Store::get( $nice->id )->answer );
same( $nice->id, Store::by_token( $nice->token )->id );
same( null, Store::by_token( '' ) );
same( null, Store::by_token( 'x' ) );

// Closed.
foreach ( array( 'cancelled', 'started', 'draft', 'none', 'password' ) as $how ) {
	$row = rsvp( 9 );
	match ( $how ) {
		'cancelled' => Dates::set_status( $row->id, 'cancelled' ),
		'started'   => at( $row->start_utc ),
		'draft'     => wp_update_post( array( 'ID' => $row->event_id, 'post_status' => 'draft' ) ),
		'none'      => update_post_meta( $row->event_id, '_ashbev_join', 'none' ),
		'password'  => wp_update_post( array( 'ID' => $row->event_id, 'post_password' => 'x' ) ),
	};
	same( 'closed', book( $row, 'z@x.test' )->get_error_code(), $how );
	at( null );
}
same( 'closed', Booking::request( 999999, array( 'name' => 'S', 'email' => 'z@x.test', 'seats' => 1 ) )->get_error_code() );
$id  = event( array( 'start' => '2030-01-05 00:00', 'end' => '2030-01-06 23:59', 'all_day' => '1', 'join' => 'rsvp' ) );
at( '2030-01-05 20:00' );
ok( Places::is_open( rows( $id )[0] ), 'all day: open on the day' );
at( '2030-01-06 00:30' );
ok( ! Places::is_open( rows( $id )[0] ), 'all day: closed after the first' );
at( null );

// A cancelled date moves nobody up; one that's back on does.
$row = rsvp( 2 );
$in  = book( $row, 'a@x.test', 2 );
$out = Booking::request( $row->id, array( 'name' => 'W', 'email' => 'w@x.test', 'seats' => 1 ), true );
Dates::set_status( $row->id, 'cancelled' );
Booking::cancel( $in->id );
same( 'waiting', Store::get( $out->id )->status );
Dates::set_status( $row->id, 'on' );
Booking::refill( $row->event_id );
same( 'booked', Store::get( $out->id )->status );

// More room moves people up.
$row = rsvp( 1 );
book( $row, 'a@x.test' );
$out = Booking::request( $row->id, array( 'name' => 'W', 'email' => 'w@x.test', 'seats' => 1 ), true );
update_post_meta( $row->event_id, '_ashbev_capacity', 2 );
Booking::refill( $row->event_id );
same( 'booked', Store::get( $out->id )->status );
// Less room keeps everyone.
update_post_meta( $row->event_id, '_ashbev_capacity', 1 );
same( 0, Places::left( Dates::get( $row->id ) ) );
same( 2, Store::seats( array( $row->id ) )[ $row->id ]['booked'] );

// By hand.
$who = array( 'name' => 'Hand', 'email' => 'h@x.test', 'seats' => 1 );
same( 'full', Booking::add( $row->id, $who )->get_error_code() );
$hand = Booking::add( $row->id, $who, true );
same( array( 'booked', 'hand' ), array( $hand->status, $hand->source ) );
ok( Booking::check_in( $hand->id ), 'in' );
ok( ! Booking::check_in( $hand->id ), 'already' );
ok( null !== Store::get( $hand->id )->checked_utc, 'when' );
ok( Booking::check_in( $hand->id, false ), 'undo' );
same( null, Store::get( $hand->id )->checked_utc );
ok( ! Booking::check_in( $out->id + 9999 ), 'nobody' );

// The list: booked, then the line.
$row = rsvp( 2 );
book( $row, 'zed@x.test', 2 );
Booking::request( $row->id, array( 'name' => 'Late', 'email' => 'l@x.test', 'seats' => 1 ), true );
same( array( 'zed@x.test', 'l@x.test' ), array_column( Store::for_date( $row->id ), 'email' ) );
same( array( 'l@x.test' ), array_column( Store::for_date( $row->id, 'LATE' ), 'email' ) );
same( array( 'booked' => 2, 'waiting' => 1, 'bookings' => 2 ), Store::seats( array( $row->id ) )[ $row->id ] );
same( 2, Store::upcoming( $row->event_id ) );
same( array( $row->id ), apply_filters( 'ashbev_dates_with_guests', array(), $row->event_id ) );

// A busy database can refuse the lock's first try ("Deadlock found"). It tries again, quietly.
$failed_once = false;
$refuse      = static function ( $sql ) use ( &$failed_once ) {
	if ( ! $failed_once && str_contains( $sql, '_ashbev_mutex_' ) && str_starts_with( $sql, 'INSERT' ) ) {
		$failed_once = true;
		return 'INSERT INTO no_such_table_ashbev (x) VALUES (1)';
	}
	return $sql;
};
add_filter( 'query', $refuse );
$wpdb->show_errors();
ob_start();
$took = Ashbi\Events\Mutex::acquire( 'test-retry', 30, 1000 );
$said_out = ob_get_clean();
$wpdb->hide_errors();
remove_filter( 'query', $refuse );
Ashbi\Events\Mutex::release( 'test-retry' );
ok( $failed_once && $took, 'the lock is taken on a second try' );
same( '', $said_out, 'no database error is printed' );

// The last place, from five processes at once: exactly one gets it. Several times over.
for ( $round = 0; $round < 3; $round++ ) {
	$one = rsvp( 1 );
	$go  = array();
	for ( $i = 0; $i < 5; $i++ ) {
		$go[] = elsewhere( "\$g = Ashbi\\Events\\Guests\\Booking::request( {$one->id}, array( 'name' => 'S', 'email' => 'p{$i}@x.test', 'seats' => 1 ) ); echo is_wp_error( \$g ) ? 'no' : 'yes';" );
	}
	$got = array_count_values( array_map( static fn( $wait ) => $wait(), $go ) );
	ksort( $got );
	same( array( 'no' => 4, 'yes' => 1 ), $got, 'one place' );
}

// The event goes, so do its guests.
$gone = book( rsvp( 1 ), 'a@x.test' );
Dates::set_status( $gone->date_id, 'cancelled' );
wp_delete_post( $gone->event_id, true );
same( null, Store::get( $gone->id ) );
// Their email rows go with them, wherever bookings are removed.
global $wpdb;
$mails = static fn( int $guest_id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE guest_id = %d", $guest_id ) );
add_filter( 'pre_wp_mail', '__return_true' );
$gone = book( rsvp( 1 ), 'm@x.test' );
ok( $mails( $gone->id ) > 0, 'an email row to start with' );
Booking::cancel( $gone->id );
wp_delete_post( $gone->event_id, true );
same( 0, $mails( $gone->id ), 'event deleted' );
$gone = book( rsvp( 1 ), 'n@x.test' );
Booking::cancel( $gone->id );
Dates::delete( $gone->date_id );
same( null, Store::get( $gone->id ) );
same( 0, $mails( $gone->id ), 'date removed' );
remove_filter( 'pre_wp_mail', '__return_true' );
fresh();
done();
