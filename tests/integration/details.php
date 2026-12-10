<?php
/**
 * How a date reads.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Display\Details;

fresh();
at( '2027-01-01 00:00' );
update_option( 'date_format', 'F j, Y' );
update_option( 'time_format', 'g:i a' );
$when = static function ( string $start, string $end, string $all_day = '' ): string {
	return Details::when( rows( event( array( 'start' => $start, 'end' => $end, 'all_day' => $all_day ) ) )[0] );
};
same( 'Fri, Jan 8, 7:00 pm – 10:00 pm', $when( '2027-01-08 19:00', '2027-01-08 22:00' ), 'same day' );
same( 'Fri, Jan 8, 6:00 pm – Sat, Jan 9, 12:00 pm', $when( '2027-01-08 18:00', '2027-01-09 12:00' ), 'until the next day names both' );
same( 'Fri, Jan 8, 10:00 pm – 2:00 am', $when( '2027-01-08 22:00', '2027-01-09 02:00' ), 'overnight names one day' );
same( 'Fri, Jan 8, 7:00 pm – Sun, Jan 10, 5:00 pm', $when( '2027-01-08 19:00', '2027-01-10 17:00' ), 'several days with times' );
same( 'Fri, Jan 8', $when( '2027-01-08 00:00', '2027-01-08 00:00', '1' ), 'all day' );
same( 'Jan 8 – 10', $when( '2027-01-08 00:00', '2027-01-10 00:00', '1' ), 'several days' );
same( 'Jan 30 – Feb 2', $when( '2027-01-30 00:00', '2027-02-02 00:00', '1' ), 'over a month end' );
same( 'Dec 30, 2027 – Jan 2, 2028', $when( '2027-12-30 00:00', '2028-01-02 00:00', '1' ), 'over a new year' );
same( 'Sat, Jan 8, 2028, 7:00 pm – 10:00 pm', $when( '2028-01-08 19:00', '2028-01-08 22:00' ), 'another year' );
same( 'Fri, Jan 8, 7:00 pm', $when( '2027-01-08 19:00', '2027-01-08 19:00' ), 'no length' );
update_option( 'date_format', 'j F Y' );
update_option( 'time_format', 'H:i' );
same( 'Fri 8 Jan, 19:00 – 22:00', $when( '2027-01-08 19:00', '2027-01-08 22:00' ), 'day first, 24 hours' );
same( '8 – 10 Jan', $when( '2027-01-08 00:00', '2027-01-10 00:00', '1' ), 'several days, day first' );
same( '30 Dec 2027 – 2 Jan 2028', $when( '2027-12-30 00:00', '2028-01-02 00:00', '1' ), 'new year, day first' );
update_option( 'date_format', 'F j, Y' );
update_option( 'time_format', 'g:i a' );

// A date's own time and place win.
$id  = event( array( 'start' => '2027-01-08 19:00', 'end' => '2027-01-08 22:00', 'place' => 'Hall', 'address' => '1 Main St', 'rule' => array( 'freq' => 'daily', 'count' => 2 ) ), array( 'post_title' => 'Tom &amp; Jo', 'post_content' => '<p>Come <b>along</b></p>' ) );
$two = rows( $id )[1];
Ashbi\Events\Dates\Store::edit_date( $two->id, array( 'place' => 'Park', 'address' => '' ) );
$got = Details::for_date( Ashbi\Events\Dates\Store::get( $two->id ) );
same( array( 'name', 'when', 'date', 'time', 'place', 'price', 'spots', 'photo', 'summary', 'link', 'join' ), array_keys( $got ), 'every detail' );
same( 'Park', $got['place'], 'own place' );
same( 'Hall, 1 Main St', Details::for_date( rows( $id )[0] )['place'], 'event place' );
same( 'Tom & Jo', $got['name'], 'name is plain text' );
same( 'Come along', $got['summary'], 'summary' );
same( 'January 9, 2027', $got['date'], 'date' );
same( '7:00 pm – 10:00 pm', $got['time'], 'time' );
has( 'ashbev_date=' . $two->id, $got['link'], 'link is to that date' );
same( array( '', '', '', '' ), array( $got['price'], $got['spots'], $got['photo'], $got['join'] ), 'nothing to show yet' );
$id = event( array( 'start' => '2027-01-08 19:00', 'end' => '2027-01-08 22:00', 'online' => '1', 'place' => 'Hall', 'join' => 'link', 'join_url' => 'https://x.test/' ) );
$got = Details::for_date( rows( $id )[0] );
same( 'Online', $got['place'], 'online' );
same( 'https://x.test/', $got['join'], 'join' );
lacks( 'ashbev_date', $got['link'], 'a one-off needs no date in its link' );
// Pushing and popping.
same( null, Details::current(), 'none' );
Details::push( $two );
same( $two->id, Details::current()->id, 'current' );
Details::pop();
same( null, Details::current(), 'none again' );
fresh();
done();
