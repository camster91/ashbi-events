<?php
/**
 * When an event changes, what happens to the dates it already has?
 */

require dirname( __DIR__ ) . '/lib.php';
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__, 2 ) . '/src/Domain/SyncPlan.php';

use Ashbi\Events\Domain\SyncPlan;

function row( int $id, string $slot, bool $edited = false ): array {
	return array( 'id' => $id, 'slot' => $slot, 'edited' => $edited );
}

function pinned( int $id, string $slot ): array {
	return array( 'pinned' => true ) + row( $id, $slot, true );
}

// Each: keep, move, add, remove, conflicts.
function plan( array $rows, array $wanted, array $guests = array(), bool $one_off = false, bool $was_one_off = true ): array {
	$p = SyncPlan::make( $rows, $wanted, $guests, $one_off, $was_one_off );
	return array( $p->keep, $p->move, $p->add, $p->remove, $p->conflicts );
}

$rows = array( row( 1, '2027-01-05 19:00' ), row( 2, '2027-01-12 19:00' ) );

same( array( array( 1, 2 ), array(), array(), array(), array() ), plan( $rows, array( '2027-01-05 19:00', '2027-01-12 19:00' ) ), 'nothing changed' );
same( array( array(), array( 1 => '2027-01-05 20:00', 2 => '2027-01-12 20:00' ), array(), array(), array() ), plan( $rows, array( '2027-01-05 20:00', '2027-01-12 20:00' ) ), 'a new time moves every date' );
same( array( array(), array(), array( '2027-01-06 19:00', '2027-01-13 19:00' ), array( 1, 2 ), array() ), plan( $rows, array( '2027-01-06 19:00', '2027-01-13 19:00' ) ), 'Tuesday to Wednesday' );
same( array( array( 1 ), array(), array( '2027-01-19 19:00' ), array( 2 ), array() ), plan( $rows, array( '2027-01-05 19:00', '2027-01-19 19:00' ) ), 'one in, one out' );
// Edited by hand: it stays, and still follows a new time.
$edited = array( row( 1, '2027-01-05 19:00', true ), row( 2, '2027-01-12 19:00' ) );
same( array( array( 1 ), array(), array( '2027-01-13 19:00' ), array( 2 ), array() ), plan( $edited, array( '2027-01-13 19:00' ) ), 'edited survives' );
same( array( array( 2 ), array( 1 => '2027-01-05 20:00' ), array(), array(), array() ), plan( $edited, array( '2027-01-05 20:00', '2027-01-12 19:00' ) ), 'edited follows a new time' );
// Guests: never removed.
same( array( array(), array(), array( '2027-01-13 19:00' ), array( 2 ), array( 1 ) ), plan( $rows, array( '2027-01-13 19:00' ), array( 1 ) ), 'guests are a conflict' );
same( array( array(), array(), array(), array(), array( 1 ) ), plan( array( row( 1, '2027-01-05 19:00', true ) ), array(), array( 1 ) ), 'edited, with guests, is still a conflict' );
// A one-off moves, whatever has happened to it.
same( array( array(), array( 1 => '2027-03-01 10:00' ), array(), array(), array() ), plan( array( row( 1, '2027-01-05 19:00' ) ), array( '2027-03-01 10:00' ), array(), true ), 'one-off moves' );
same( array( array(), array( 1 => '2027-03-01 10:00' ), array(), array(), array() ), plan( array( row( 1, '2027-01-05 19:00', true ) ), array( '2027-03-01 10:00' ), array( 1 ), true ), 'one-off with guests moves' );
// Repeating to one-off: the first date moves, the rest go.
same( array( array(), array( 1 => '2027-03-01 10:00' ), array(), array( 2 ), array() ), plan( $rows, array( '2027-03-01 10:00' ), array(), true ), 'repeating to one-off' );
same( array( array( 2 ), array(), array(), array( 1 ), array() ), plan( $rows, array( '2027-01-12 19:00' ), array(), true ), 'repeating to one-off on a date it had' );
// Two rows on one day (one was kept from an older rule): the exact one wins, the other isn't moved on top of it.
same( array( array( 2 ), array(), array(), array( 1 ), array() ), plan( array( row( 1, '2027-01-05 18:00' ), row( 2, '2027-01-05 19:00' ) ), array( '2027-01-05 19:00' ) ), 'exact match first' );
// New event; and running it again changes nothing.
same( array( array(), array(), array( '2027-01-05 19:00' ), array(), array() ), plan( array(), array( '2027-01-05 19:00', '2027-01-05 19:00' ) ), 'new' );
same( array( array( 9 ), array(), array(), array(), array() ), plan( array( row( 9, '2027-01-05 19:00' ) ), array( '2027-01-05 19:00' ) ), 'again' );

// Dates with guests. Tuesdays become Wednesdays.
same( array( '2027-01-05 19:00' => '2027-01-06 19:00' ), SyncPlan::pair( array( '2027-01-05 19:00' ), array( '2027-01-06 19:00', '2027-01-13 19:00' ), 'weekly' ) );
// Wednesdays become Tuesdays: the only one that week is the day before.
same( array( '2027-01-06 19:00' => '2027-01-05 19:00' ), SyncPlan::pair( array( '2027-01-06 19:00' ), array( '2027-01-05 19:00' ), 'weekly' ) );
// Two dates never share one. Nothing that week means no pair.
same( array( '2027-01-05 19:00' => '2027-01-06 19:00' ), SyncPlan::pair( array( '2027-01-05 19:00', '2027-01-07 19:00' ), array( '2027-01-06 19:00' ), 'weekly' ) );
same( array(), SyncPlan::pair( array( '2027-01-05 19:00' ), array( '2027-01-13 19:00' ), 'daily' ) );
// New Year's week is one week. Months and years.
same( array( '2026-12-31 19:00' => '2027-01-01 19:00' ), SyncPlan::pair( array( '2026-12-31 19:00' ), array( '2027-01-01 19:00' ), 'weekly' ) );
same( array( '2027-01-05 19:00' => '2027-01-28 19:00' ), SyncPlan::pair( array( '2027-01-05 19:00' ), array( '2027-01-01 19:00', '2027-01-28 19:00' ), 'monthly_date' ) );
same( array( '2027-01-05 19:00' => '2027-11-28 19:00' ), SyncPlan::pair( array( '2027-01-05 19:00' ), array( '2028-01-01 19:00', '2027-11-28 19:00' ), 'yearly' ) );
// A series made into a one-off never moves a date with guests by itself, even its only date left: the owner is asked,
// and the one-off's day is added, so they can move the guests there.
same( array( 1 ), SyncPlan::make( array( row( 1, '2027-01-05 19:00' ), row( 2, '2027-01-12 19:00' ) ), array( '2027-02-01 19:00' ), array( 1 ), true, false )->conflicts );
same( array( array(), array(), array( '2027-02-01 19:00' ), array(), array( 1 ) ), plan( array( row( 1, '2027-01-05 19:00' ) ), array( '2027-02-01 19:00' ), array( 1 ), true, false ), 'a series\' only date with guests is asked about' );
same( array( array(), array( 1 => '2027-02-01 19:00' ), array(), array(), array() ), plan( array( row( 1, '2027-01-05 19:00' ) ), array( '2027-02-01 19:00' ), array(), true, false ), 'a series\' only date without guests moves' );
// A one-off that was a one-off already: its date moves, guests and all.
same( array( 1 => '2027-02-01 19:00' ), SyncPlan::make( array( row( 1, '2027-01-05 19:00' ) ), array( '2027-02-01 19:00' ), array( 1 ), true, true )->move );
// A cancelled date, with guests or without, never takes the one-off's place: its guests would move without a word.
$off = array( array( 'cancelled' => true ) + row( 1, '2027-01-05 19:00', true ), row( 2, '2027-01-12 19:00' ) );
same( array( array( 1 ), array( 2 => '2027-02-01 19:00' ), array(), array(), array() ), plan( $off, array( '2027-02-01 19:00' ), array(), true ), 'cancelled stays where it is' );
same( array( array( 1 ), array(), array( '2027-02-01 19:00' ), array(), array( 3 ) ), plan( array( $off[0], row( 3, '2027-01-19 19:00' ) ), array( '2027-02-01 19:00' ), array( 3 ), true ), 'cancelled, and a date with guests: neither moves' );
// When a date with guests is asked about, the one-off's day is a new date, so its guests can be moved there.
same( array( array(), array(), array( '2027-01-20 19:00' ), array( 2 ), array( 1 ) ), plan( array( row( 1, '2027-01-05 19:00' ), row( 2, '2027-01-12 19:00' ) ), array( '2027-01-20 19:00' ), array( 1 ), true ), 'no guest-less date takes the day' );
// A date the owner chose to keep stays, and isn't asked about again.
same( array( array( 1 ), array(), array( '2027-01-06 19:00' ), array(), array() ), plan( array( pinned( 1, '2027-01-05 19:00' ) ), array( '2027-01-06 19:00' ), array( 1 ) ) );
same( array( array( 1 ), array(), array( '2027-01-05 20:00' ), array(), array() ), plan( array( pinned( 1, '2027-01-05 19:00' ) ), array( '2027-01-05 20:00' ), array( 1 ), true ) );

done();
