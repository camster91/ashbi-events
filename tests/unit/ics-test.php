<?php
/**
 * Calendar files.
 */

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/lib.php';
require dirname( __DIR__, 2 ) . '/src/Calendar/IcsWriter.php';

use Ashbi\Events\Calendar\IcsWriter;

$item = array(
	'uid'         => 'ashbev-7@x.test',
	'start'       => '2027-01-20 10:00:00', // UTC.
	'end'         => '2027-01-20 11:30:00',
	'all_day'     => false,
	'updated'     => '2027-01-01 09:00:00',
	'name'        => 'Talk, "chat"; more \\ less',
	'description' => "One\nTwo\r\nThree",
	'place'       => 'The Mill, High St',
	'url'         => 'https://x.test/?a=1&b=2',
	'cancelled'   => false,
);
$ics  = IcsWriter::calendar( array( $item ), 'My site' );
same( true, str_starts_with( $ics, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" ) );
same( true, str_ends_with( $ics, "END:VCALENDAR\r\n" ) );
same( substr_count( $ics, "\n" ), substr_count( $ics, "\r\n" ), 'CRLF only' );
has( "\r\nDTSTART:20270120T100000Z\r\n", $ics );
has( "\r\nDTEND:20270120T113000Z\r\n", $ics );
has( "\r\nDTSTAMP:20270101T090000Z\r\n", $ics );
has( "\r\nUID:ashbev-7@x.test\r\n", $ics );
has( 'SUMMARY:Talk\, "chat"\; more \\\\ less', $ics );
has( 'DESCRIPTION:One\nTwo\nThree', $ics );
has( 'LOCATION:The Mill\, High St', $ics );
has( "\r\nURL:https://x.test/?a=1&b=2\r\n", $ics );
has( "\r\nSTATUS:CONFIRMED\r\n", $ics );
has( "\r\nX-WR-CALNAME:My site\r\n", $ics );
has( "\r\nSTATUS:CANCELLED\r\n", IcsWriter::calendar( array( array( 'cancelled' => true ) + $item ), '' ) );

// All day: days, and the end is the day after.
$ics = IcsWriter::calendar( array( array( 'all_day' => true, 'start' => '2027-02-27', 'end' => '2027-02-28' ) + $item ), '' );
has( "\r\nDTSTART;VALUE=DATE:20270227\r\n", $ics );
has( "\r\nDTEND;VALUE=DATE:20270301\r\n", $ics );

// Long lines fold at 75 bytes, never inside a character.
$name = str_repeat( 'Café 🎉 ', 40 );
$ics  = IcsWriter::calendar( array( array( 'name' => $name ) + $item ), '' );
foreach ( explode( "\r\n", $ics ) as $line ) {
	ok( strlen( $line ) <= 75, 'short: ' . strlen( $line ) );
	ok( 1 === preg_match( '//u', $line ), 'whole characters' );
}
has( 'SUMMARY:' . trim( $name ), str_replace( "\r\n ", '', $ics ) );

// A line break can't start a new property.
lacks( "\r\nATTACH", IcsWriter::calendar( array( array( 'name' => "x\r\nATTACH:y", 'url' => "https://x.test/\r\nATTACH:z" ) + $item ), "a\r\nATTACH:b" ) );
has( "BEGIN:VCALENDAR", IcsWriter::calendar( array(), '' ) );
done();
