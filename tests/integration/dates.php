<?php
/**
 * The dates table, in a real database.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;

$weekly = array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 5 ) );

// Never ending: 24 months of Fridays, topped up as time passes.
fresh();
at( '2027-01-01 00:00' );
$id  = event( array( 'start' => '2027-01-01 19:00', 'end' => '2027-01-01 22:00', 'rule' => $weekly ) );
$had = col( $id, 'id' );
ok( in_array( count( $had ), array( 104, 105 ), true ), 'two years of Fridays: ' . count( $had ) );
ok( max( col( $id, 'start_local' ) ) <= '2029-01-01 00:00', 'none past 24 months' );
Sync::top_up();
Sync::top_up();
same( $had, col( $id, 'id' ), 'topping up twice changes nothing' );
at( '2027-01-08 00:00' );
Sync::top_up();
same( count( $had ) + 1, count( rows( $id ) ), 'a week later there is one more' );
same( $had, array_slice( col( $id, 'id' ), 0, -1 ), 'and the rest kept their IDs' );

// An edit leaves the past alone.
at( '2027-01-16 12:00' );
$past = array_slice( rows( $id ), 0, 3 );
meta( $id, array( 'start' => '2027-01-01 20:00', 'end' => '2027-01-01 22:00' ) );
same( array_map( 'get_object_vars', $past ), array_map( 'get_object_vars', array_slice( rows( $id ), 0, 3 ) ), 'past dates untouched' );
same( '2027-01-22 20:00', rows( $id )[3]->start_local, 'upcoming dates moved' );
same( '2027-01-22 22:00', rows( $id )[3]->end_local, 'with their end' );
same( $had[3], rows( $id )[3]->id, 'and kept their ID' );
// It stops repeating: the past stays, the future goes.
meta( $id, array( 'rule' => array( 'freq' => 'none' ) ) );
same( array_slice( $had, 0, 3 ), col( $id, 'id' ), 'stopped repeating' );

// One date, changed by hand, outlives a change to all dates.
at( '2027-01-01 00:00' );
$id  = event( array( 'start' => '2027-01-01 19:00', 'end' => '2027-01-01 22:00', 'rule' => array( 'count' => 4 ) + $weekly ) );
$two = rows( $id )[1];
Store::edit_date( $two->id, array( 'start' => '2027-01-09 12:00', 'end' => '2027-01-09 13:00', 'place' => 'The hall', 'nonsense' => 'x' ) );
$two = Store::get( $two->id );
same( array( '2027-01-09 12:00', '2027-01-09 13:00', '2027-01-09 12:00:00', '2027-01-08 19:00' ), array( $two->start_local, $two->end_local, $two->start_utc, $two->slot ), 'edited one date' );
same( array( 'start', 'end', 'place' ), array_keys( $two->overrides ), 'kept what it knows' );
Store::set_status( rows( $id )[2]->id, 'cancelled' );
meta( $id, array( 'start' => '2027-01-02 10:00', 'end' => '2027-01-02 11:00', 'rule' => array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 6 ), 'count' => 2 ) ) );
same( array( '2027-01-02 10:00', '2027-01-09 10:00', '2027-01-09 12:00', '2027-01-15 19:00' ), col( $id, 'start_local' ), 'hand-made changes survive' );
same( array( 'on', 'on', 'on', 'cancelled' ), col( $id, 'status' ), 'so does cancelling' );
Store::edit_date( $two->id, array() );
same( '2027-01-08 19:00', Store::get( $two->id )->start_local, 'an edit can be undone' );

// A one-off keeps its one date and ID, even out of the past.
at( '2027-06-01 00:00' );
$id  = event( array( 'start' => '2027-01-01 19:00', 'end' => '2027-01-01 22:00' ) );
$row = rows( $id )[0];
meta( $id, array( 'start' => '2027-07-01 08:00', 'end' => '2027-07-01 09:00' ) );
same( array( $row->id ), col( $id, 'id' ), 'one-off moved' );
same( array( '2027-07-01 08:00' ), col( $id, 'start_local' ), 'one-off moved to' );

// A weekly event that began years ago has recent and future dates, not just the first thousand.
$id = event( array( 'start' => '2001-01-05 19:00', 'end' => '2001-01-05 22:00', 'rule' => array( 'freq' => 'daily' ) ) );
ok( max( col( $id, 'start_local' ) ) > '2028-01-01', 'a long-running event keeps going' );
Sync::top_up();
ok( max( col( $id, 'start_local' ) ) > '2029-05-28', 'and is topped up in full' );

// A repeating event that starts years from now still has dates.
same( 3, count( rows( event( array( 'start' => '2035-03-02 19:00', 'end' => '2035-03-02 20:00', 'rule' => array( 'count' => 3 ) + $weekly ) ) ) ), 'far ahead' );

// Clock changes, and the site's time zone changing (Review Focus 1).
fresh( 'America/Toronto' );
at( '2027-03-01 00:00' );
$id = event( array( 'start' => '2027-03-07 19:00', 'end' => '2027-03-07 21:00', 'rule' => array( 'freq' => 'weekly', 'days' => array( 7 ), 'count' => 2 ) ) );
same( array( '2027-03-08 00:00:00', '2027-03-14 23:00:00' ), col( $id, 'start_utc' ), 'Toronto clock change' );
update_option( 'timezone_string', 'America/Vancouver' );
same( array( '2027-03-07 19:00', '2027-03-14 19:00' ), col( $id, 'start_local' ), 'still 7 pm' );
// Worked out with PHP's own time-zone data, which may or may not have British Columbia on permanent time.
$vancouver = static fn( string $local ): string => ( new DateTimeImmutable( $local, new DateTimeZone( 'America/Vancouver' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
same( array( $vancouver( '2027-03-07 19:00' ), $vancouver( '2027-03-14 19:00' ) ), col( $id, 'start_utc' ), 'Vancouver' );
same( array( $vancouver( '2027-03-07 21:00' ), $vancouver( '2027-03-14 21:00' ) ), col( $id, 'end_utc' ), 'Vancouver end' );

// Past midnight, it's still on (Review Focus 2). All day means the whole day.
fresh();
$id = event( array( 'start' => '2027-01-01 22:00', 'end' => '2027-01-02 02:00' ) );
at( '2027-01-02 01:00' );
same( 1, count( Store::find( array() ) ), 'still on at 1 am' );
at( '2027-01-02 02:01' );
same( 0, count( Store::find( array() ) ), 'over at 2:01' );
same( 1, count( Store::find( array( 'past' => true ) ) ), 'now in the past' );
$id = event( array( 'start' => '2027-01-03 00:00', 'end' => '2027-01-04 00:00', 'all_day' => '1' ) );
same( array( '2027-01-03 00:00', '2027-01-04 23:59', true ), array( rows( $id )[0]->start_local, rows( $id )[0]->end_local, rows( $id )[0]->all_day ), 'all day' );

// Who can be found.
fresh();
at( '2027-01-01 00:00' );
$day = array( 'start' => '2027-02-01 10:00', 'end' => '2027-02-01 11:00' );
$cat = wp_insert_term( 'Music' . wp_rand(), 'ashbev_category' );
$sub = wp_insert_term( 'Jazz' . wp_rand(), 'ashbev_category', array( 'parent' => $cat['term_id'] ) );
$a   = event( array( 'place' => 'Old Mill' ) + $day, array( 'post_title' => 'Alpha 100%' ) );
wp_set_object_terms( $a, array( $sub['term_id'] ), 'ashbev_category' );
$b = event( array( 'start' => '2027-01-20 10:00', 'end' => '2027-01-20 11:00' ), array( 'post_title' => 'Bravo' ) );
event( $day, array( 'post_status' => 'draft' ) );
event( $day, array( 'post_status' => 'private' ) );
event( $day, array( 'post_password' => 'x' ) );
$found = static fn( array $args ) => array_map( static fn( $r ) => $r->event_id, Store::find( $args ) );
same( array( $b, $a ), $found( array() ), 'published only, soonest first' );
same( 2, Store::count( array() ), 'count' );
same( 5, Store::count( array( 'any_status' => true ) ), 'any status' );
same( array( $a ), $found( array( 'category' => get_term( $cat['term_id'] )->slug ) ), 'category, with its children' );
same( array(), $found( array( 'category' => 'no-such-thing' ) ), 'unknown category finds nothing' );
same( array( $b, $a ), $found( array( 'category' => '' ) ), 'blank category finds all' );
same( array( $a ), $found( array( 'search' => 'alpha' ) ), 'search name' );
same( array( $a ), $found( array( 'search' => 'mill' ) ), 'search place' );
same( array( $a ), $found( array( 'search' => '100%' ) ), 'search is not a wildcard' );
same( array( $a ), $found( array( 'limit' => 1, 'offset' => 1 ) ), 'paging' );
same( array( $b ), $found( array( 'from' => '2027-01-20 00:00:00', 'to' => '2027-01-21 00:00:00' ) ), 'between' );
same( array( $a ), $found( array( 'event_id' => $a ) ), 'one event' );

// The bin.
wp_trash_post( $a );
same( array( $b ), $found( array() ), 'binned' );
same( 4, Store::count( array( 'any_status' => true ) ), 'binned is not any status' );
wp_untrash_post( $a );
wp_publish_post( $a );
same( array( $b, $a ), $found( array() ), 'restored' );
wp_delete_post( $a, true );
same( 0, count( rows( $a ) ), 'deleted for good' );

// A series that becomes a one-off: a date someone moved stays where they put it.
fresh();
at( '2027-01-01 12:00' );
$id  = event( array( 'start' => '2027-01-05 10:00', 'end' => '2027-01-05 11:00', 'rule' => array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 2 ), 'count' => 4 ) ) );
$own = rows( $id )[2];
Ashbi\Events\Dates\Store::edit_date( $own->id, array( 'start' => '2027-01-21 15:00', 'end' => '2027-01-21 16:00' ) );
meta( $id, array( 'rule' => array( 'freq' => 'none' ) ) );
same( array( '2027-01-05 10:00', '2027-01-21 15:00' ), col( $id, 'start_local' ), 'the moved date keeps its own day' );

// Two saves at once, from two processes (Review Focus 4).
$id = event( array( 'start' => '2027-01-01 19:00', 'end' => '2027-01-01 22:00' ) );
update_post_meta( $id, '_ashbev_rule', array( 'freq' => 'daily', 'count' => 300 ) );
$code  = 'add_filter( "ashbev_now", fn() => ' . strtotime( '2027-01-01 UTC' ) . ' ); Ashbi\Events\Dates\Sync::event( ' . $id . ' ); echo "done";';
$first = elsewhere( $code );
$other = elsewhere( $code );
has( 'done', $first(), 'first process' );
has( 'done', $other(), 'second process' );
same( 300, count( rows( $id ) ), 'no doubles' );
same( 300, count( array_unique( col( $id, 'slot' ) ) ), 'no doubles at all' );
global $wpdb;
same( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_ashbev\\_mutex%'" ), 'no locks left behind' );

// Guests hold a date in place until the owner decides.
$hold = rows( $id )[5]->id;
add_filter( 'ashbev_dates_with_guests', static fn( $ids, $event ) => $event === $id ? array( $hold ) : $ids, 10, 2 );
update_post_meta( $id, '_ashbev_rule', array( 'freq' => 'daily', 'count' => 2 ) );
same( array( $hold ), Sync::event( $id )->conflicts, 'conflict reported' );
same( 3, count( rows( $id ) ), 'and kept' );

ok( (bool) wp_next_scheduled( 'ashbev_top_up' ), 'topped up daily' );
fresh();
done();
