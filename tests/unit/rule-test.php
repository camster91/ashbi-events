<?php
/**
 * Repeat rules: which dates does a rule give?
 */

require dirname( __DIR__ ) . '/lib.php';
define( 'ABSPATH', __DIR__ );
function __( $text ) { return $text; }
require dirname( __DIR__, 2 ) . '/src/Domain/Rule.php';

use Ashbi\Events\Domain\Rule;

function clock( string $at ): DateTimeImmutable {
	return new DateTimeImmutable( $at, new DateTimeZone( 'UTC' ) );
}

function starts( array $rule, string $first, string $horizon, ?string $from = null, string $format = 'Y-m-d' ): array {
	return array_map( static fn( $d ) => $d->format( $format ), Rule::from_array( $rule )->starts( clock( $first ), clock( $horizon ), $from ? clock( $from ) : null ) );
}

function on( array $rule, string $first, string $horizon ): array {
	return starts( $rule, $first, $horizon );
}

function times( array $rule, string $first, string $horizon ): array {
	return starts( $rule, $first, $horizon, null, 'H:i' );
}

function throws( array $rule, string $says ): void {
	try {
		Rule::from_array( $rule );
		ok( false, "refuses: $says" );
	} catch ( InvalidArgumentException $e ) {
		has( $says, $e->getMessage() );
	}
}

same( array( '2027-01-01' ), on( array( 'freq' => 'none' ), '2027-01-01 19:00', '2029-01-01' ), 'one-off' );
same( array( '2027-01-01' ), on( array(), '2027-01-01 19:00', '2029-01-01' ), 'no rule is a one-off' );
// A one-off far ahead still gets its date.
same( array( '2035-01-01' ), on( array( 'freq' => 'none' ), '2035-01-01 19:00', '2029-01-01' ), 'one-off past the horizon' );
same( array( '2035-01-01', '2035-02-01' ), on( array( 'freq' => 'list', 'dates' => array( '2035-02-01' ) ), '2035-01-01 19:00', '2029-01-01' ), 'list past the horizon' );

same( array( '2027-01-01', '2027-01-08', '2027-01-15' ), on( array( 'freq' => 'weekly', 'days' => array( 5 ), 'count' => 3 ), '2027-01-01 19:00', '2029-01-01' ), 'weekly' );
// Start isn't a match: the first Tuesday after it is.
same( array( '2027-01-05' ), on( array( 'freq' => 'weekly', 'days' => array( 2 ), 'count' => 1 ), '2027-01-01 19:00', '2029-01-01' ), 'first match after start' );
// Every two weeks, two days: weeks count from the start's own week (Monday first).
same( array( '2027-01-04', '2027-01-06', '2027-01-18', '2027-01-20' ), on( array( 'freq' => 'weekly', 'interval' => 2, 'days' => array( 1, 3 ), 'count' => 4 ), '2027-01-04 09:00', '2029-01-01' ), 'two weeks' );
same( array( '2027-01-06', '2027-01-18' ), on( array( 'freq' => 'weekly', 'interval' => 2, 'days' => array( 3, 1 ), 'count' => 2 ), '2027-01-06 09:00', '2029-01-01' ), 'two weeks, midweek start, days out of order' );
// Months without a 31st are skipped.
same( array( '2027-01-31', '2027-03-31', '2027-05-31' ), on( array( 'freq' => 'monthly_date', 'count' => 3 ), '2027-01-31 10:00', '2029-01-01' ), 'the 31st' );
same( array( '2027-01-12', '2027-02-09' ), on( array( 'freq' => 'monthly_weekday', 'ordinal' => 2, 'weekday' => 2, 'count' => 2 ), '2027-01-01 10:00', '2029-01-01' ), 'second Tuesday' );
same( array( '2027-02-09' ), on( array( 'freq' => 'monthly_weekday', 'ordinal' => 2, 'weekday' => 2, 'count' => 1 ), '2027-01-13 10:00', '2029-01-01' ), 'second Tuesday already gone' );
same( array( '2027-01-29', '2027-02-26' ), on( array( 'freq' => 'monthly_weekday', 'ordinal' => -1, 'weekday' => 5, 'count' => 2 ), '2027-01-01 10:00', '2029-01-01' ), 'last Friday' );
// 29 February only in leap years.
same( array( '2028-02-29', '2032-02-29' ), on( array( 'freq' => 'yearly' ), '2028-02-29 10:00', '2033-01-01' ), 'leap day' );
// The end date counts; exceptions and repeats in a list drop out; lists are sorted.
same( array( '2027-01-01', '2027-01-02', '2027-01-04' ), on( array( 'freq' => 'daily', 'until' => '2027-01-04', 'except' => array( '2027-01-03' ) ), '2027-01-01 10:00', '2029-01-01' ), 'until and except' );
same( array( '2027-01-01', '2027-01-03' ), on( array( 'freq' => 'daily', 'count' => 3, 'except' => array( '2027-01-02' ) ), '2027-01-01 10:00', '2029-01-01' ), 'a skipped date still counts' );
same( array( '2027-02-01', '2027-03-01' ), on( array( 'freq' => 'list', 'dates' => array( '2027-03-01', '2027-02-01', '2027-03-01' ) ), '2027-02-01 10:00', '2029-01-01' ), 'list' );
same( array( '2027-02-01', '2027-02-08' ), on( array( 'freq' => 'list', 'dates' => array( '2027-02-08' ) ), '2027-02-01 10:00', '2029-01-01' ), 'a list keeps the start date' );
// 7 pm stays 7 pm across a clock change.
same( array( '19:00', '19:00' ), times( array( 'freq' => 'weekly', 'days' => array( 7 ), 'count' => 2 ), '2027-03-07 19:00', '2029-01-01' ), 'clock change' );
// Nothing past the horizon, never more than 1000, and a long-running event keeps going.
same( array( '2027-01-01', '2027-01-02' ), on( array( 'freq' => 'daily' ), '2027-01-01 10:00', '2027-01-03 09:00' ), 'horizon' );
same( 1000, count( on( array( 'freq' => 'daily' ), '2020-01-01 10:00', '2029-01-01' ) ), 'cap' );
same( array( '2028-12-30', '2028-12-31' ), starts( array( 'freq' => 'daily' ), '2020-01-01 10:00', '2029-01-01', '2028-12-29 11:00' ), 'from' );
same( array(), on( array( 'freq' => 'weekly', 'days' => array( 1 ), 'until' => '2026-01-01' ), '2027-01-01 10:00', '2029-01-01' ), 'ends before it starts' );

throws( array( 'freq' => 'weekly', 'days' => array() ), 'Pick at least one day' );
throws( array( 'freq' => 'weekly', 'days' => array( 9 ) ), 'Pick at least one day' );
throws( array( 'freq' => 'weekly', 'days' => array( 1 ), 'interval' => 99 ), '52' );
throws( array( 'freq' => 'daily', 'until' => '2027-13-40' ), 'end date' );
throws( array( 'freq' => 'daily', 'count' => 5000 ), '1000' );
throws( array( 'freq' => 'monthly_weekday', 'ordinal' => 5, 'weekday' => 1 ), 'which week' );
throws( array( 'freq' => 'monthly_weekday', 'ordinal' => 1, 'weekday' => 0 ), 'day of the week' );
throws( array( 'freq' => 'list', 'dates' => array( 'soon' ) ), '"soon" isn\'t a date' );
throws( array( 'freq' => 'sometimes' ), 'repeat' );

// There and back.
$weekly = array( 'freq' => 'weekly', 'interval' => 2, 'days' => array( 1, 3 ), 'until' => '2027-05-01', 'except' => array( '2027-02-01' ) );
same( $weekly, Rule::from_array( array( 'days' => array( '3', '1', '3' ), 'interval' => '2', 'nonsense' => 1 ) + $weekly )->to_array(), 'to_array' );
same( array( 'freq' => 'none' ), Rule::from_array( array( 'freq' => 'none', 'days' => array( 1 ), 'until' => '' ) )->to_array(), 'to_array one-off' );
same( array( 'freq' => 'daily', 'count' => 5 ), Rule::from_array( array( 'freq' => 'daily', 'count' => '5', 'until' => '', 'except' => '' ) )->to_array(), 'form text' );

done();
