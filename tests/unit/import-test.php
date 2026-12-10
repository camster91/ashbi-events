<?php
/**
 * Reading calendar files and spreadsheets.
 */

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/lib.php';
foreach ( array( 'Domain/Rule', 'Import/Text', 'Import/IcsReader', 'Import/CsvReader' ) as $file ) {
	require dirname( __DIR__, 2 ) . "/src/$file.php";
}

function __( $text ) { return $text; }
function _n( $one, $many, $n ) { return 1 === $n ? $one : $many; }
use Ashbi\Events\Import\CsvReader;
use Ashbi\Events\Import\IcsReader;

$zone = static fn( string $name ): DateTimeZone => new DateTimeZone( $name );
$file = static fn( string $name ): string => file_get_contents( dirname( __DIR__ ) . "/fixtures/$name" );
/** Items by name. */
function named( array $read ): array {
	return array_column( $read['items'], null, 'name' );
}

// Google.
$read = IcsReader::read( $file( 'google.ics' ), $zone( 'Europe/London' ) );
$all  = named( $read );
same( array( 'Talk, with tea', 'Choir', 'Choir (late)', 'Festival' ), array_keys( $all ) );
$talk = $all['Talk, with tea'];
same( array( '2027-01-20 19:00', '2027-01-20 21:00', 'The Mill, High St', 'ics:one@google.com' ), array( $talk['start'], $talk['end'], $talk['place'], $talk['key'] ) );
same( "First line\nSecond line that is long enough that Google folds it over two", $talk['description'] );
same( array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 2, 4 ), 'until' => '2027-04-01', 'except' => array( '2027-01-12', '2027-01-21' ) ), $all['Choir']['rule'] );
same( '2027-01-21 20:00', $all['Choir (late)']['start'] );
same( array( true, '2027-05-01', '2027-05-03' ), array( $all['Festival']['all_day'], $all['Festival']['start'], $all['Festival']['end'] ) );
same( 1, count( $read['warnings'] ), 'the cancelled one' );
same( 4, count( array_unique( array_column( $read['items'], 'key' ) ) ), 'a key each' );

// The same file on a site somewhere else.
$all = named( IcsReader::read( $file( 'google.ics' ), $zone( 'America/Toronto' ) ) );
same( '2027-01-20 14:00', $all['Talk, with tea']['start'] );
same( '2027-01-05 14:00', $all['Choir']['start'] );
$all = named( IcsReader::read( $file( 'google.ics' ), $zone( 'Australia/Sydney' ) ) );
same( '2027-01-06 06:00', $all['Choir']['start'], 'the next morning' );
same( array( 3, 5 ), $all['Choir']['rule']['days'], 'so on the next day of the week' );
same( '2027-05-01', $all['Festival']['start'], 'all day stays put' );

// Apple.
$read = IcsReader::read( $file( 'apple.ics' ), $zone( 'America/New_York' ) );
$all  = named( $read );
same( array( '2027-01-12 18:00', '2027-01-12 19:30' ), array( $all['Book club']['start'], $all['Book club']['end'] ) );
same( array( 'freq' => 'monthly_weekday', 'ordinal' => 2, 'weekday' => 2, 'count' => 6 ), $all['Book club']['rule'] );
same( array( 'link', 'https://books.test/club' ), array( $all['Book club']['join'], $all['Book club']['join_url'] ) );
same( array( 'freq' => 'yearly' ), $all['Fireworks']['rule'] );
same( '2027-07-04', $all['Fireworks']['end'] );
same( array( 'freq' => 'monthly_weekday', 'ordinal' => -1, 'weekday' => 5 ), $all['Last Friday']['rule'] );
same( array( 'freq' => 'daily', 'count' => 5 ), $all['Stretch']['rule'] );
same( array( 'freq' => 'none' ), $all['Quarterly']['rule'] );
same( array( 'Quarterly: We couldn\'t copy how this repeats. Check it after importing.' ), $read['warnings'] );

// Outlook.
$read = IcsReader::read( $file( 'outlook.ics' ), $zone( 'America/Chicago' ) );
$all  = named( $read );
same( '2027-07-15 18:30', $all['Jazz']['start'], 'an Outlook time zone' );
same( array( 'Music', 'Talks' ), $all['Jazz']['categories'] );
same( array( true, 'https://meet.test/abc', '' ), array( $all['Jazz']['online'], $all['Jazz']['online_url'], $all['Jazz']['place'] ), 'a link is online' );
same( '2027-07-16 19:30', $all['Odd']['start'] );
same( 1, count( $read['warnings'] ), 'a time zone nobody knows' );

// More repeats.
$rule = static function ( string $rrule, string $start = 'DTSTART:20270105T190000', string $more = '' ) use ( $zone ): array {
	return IcsReader::read( "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:x\nSUMMARY:X\n$start\nRRULE:$rrule\n{$more}END:VEVENT\nEND:VCALENDAR", $zone( 'America/Toronto' ) )['items'][0]['rule'];
};
same( array( 'freq' => 'weekly', 'interval' => 2, 'days' => array( 2 ) ), $rule( 'FREQ=WEEKLY;INTERVAL=2' ) );
same( array( 'freq' => 'monthly_date' ), $rule( 'FREQ=MONTHLY;BYMONTHDAY=5' ) );
same( array( 'freq' => 'none' ), $rule( 'FREQ=MONTHLY;BYMONTHDAY=9' ) );
same( array( 'freq' => 'yearly', 'until' => '2030-01-05' ), $rule( 'FREQ=YEARLY;BYMONTH=1;BYMONTHDAY=5;UNTIL=20300105' ) );
same( array( 'freq' => 'none' ), $rule( 'FREQ=YEARLY;BYMONTH=3;BYDAY=1SU' ) );
same( array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 1, 2, 3, 4, 5 ) ), $rule( 'FREQ=DAILY;BYDAY=MO,TU,WE,TH,FR' ) );
same( array( 'freq' => 'none' ), $rule( 'FREQ=HOURLY' ) );
same( array( 'freq' => 'none' ), $rule( 'FREQ=DAILY;COUNT=99999' ) );
same( array( 'freq' => 'daily', 'until' => '2027-01-09' ), $rule( 'FREQ=DAILY;UNTIL=20270110T000000Z' ), 'until, by our clock' );
$list = IcsReader::read( "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:x\nSUMMARY:X\nDTSTART:20270105T190000\nRDATE:20270107T190000,20270110T190000\nEND:VEVENT\nEND:VCALENDAR", $zone( 'UTC' ) );
same( array( 'freq' => 'list', 'dates' => array( '2027-01-07', '2027-01-10' ) ), $list['items'][0]['rule'] );

// Files that aren't right.
foreach ( array( '', 'x', "BEGIN:VCALENDAR\nEND:VCALENDAR", "BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:No start\nEND:VEVENT", "BEGIN:VCALENDAR\nBEGIN:VEVENT\nDTSTART:99999999T999999\nEND:VEVENT\nEND:VCALENDAR" ) as $bad ) {
	same( array(), IcsReader::read( $bad, $zone( 'UTC' ) )['items'], 'nothing in it' );
}

// Spreadsheets.
$read = CsvReader::read( $file( 'events.csv' ) );
$all  = named( $read );
same( array( 'Two lines', 'All day thing' ), array_keys( $all ) );
same( array( '2027-01-20 19:30', '2027-01-20 21:00', 'Hall; "B"', array( 'Music' ), false ), array( $all['Two lines']['start'], $all['Two lines']['end'], $all['Two lines']['place'], $all['Two lines']['categories'], $all['Two lines']['all_day'] ) );
same( array( '2027-03-03', true ), array( $all['All day thing']['start'], $all['All day thing']['all_day'] ) );
same( 2, count( $read['warnings'] ) );
has( 'Row 4', $read['warnings'][0] );
has( 'Row 5', $read['warnings'][1] );
$one = static fn( string $csv, bool $day_first = false ): array => CsvReader::read( $csv, $day_first )['items'][0] ?? array();
same( '2027-03-04', $one( "Name,Start\nX,3/4/2027" )['start'], 'month first' );
same( '2027-04-03', $one( "Name,Start\nX,3/4/2027", true )['start'], 'day first' );
same( '2027-04-23', $one( "Name,Start\nX,23/4/2027" )['start'], 'can only be one way' );
same( '2027-03-04 19:00', $one( "Name\tStart\nX\t3/4/2027 7pm" )['start'], 'tabs' );
same( array( '2027-01-20 22:00', '2027-01-21 02:00' ), array_values( array_intersect_key( $one( "Name,Start date,Start time,End time\nX,2027-01-20,22:00,02:00" ), array( 'start' => 1, 'end' => 1 ) ) ), 'past midnight' );
same( array( '2027-01-20 19:00', 'Hall', 'https://x.test' ), array_values( array_intersect_key( $one( "Subject,Start Date,Start Time,All Day Event,Location,Link\nX,01/20/2027,07:00 PM,FALSE,Hall,https://x.test" ), array( 'start' => 1, 'place' => 1, 'join_url' => 1 ) ) ), 'Google\'s own' );
same( "Caf\u{e9}", $one( "Name,Start\nCaf\xe9,2027-01-20" )['name'], 'old Excel' );
same( array( array(), array( 'Your file needs a column called "start".' ) ), array_values( CsvReader::read( "Name,When\nX,y" ) ) );
same( array( 'Your file needs a column called "name".', 'Your file needs a column called "start".' ), CsvReader::read( "a,b\nX,y" )['warnings'] );
same( array(), CsvReader::read( '' )['items'] );
done();
