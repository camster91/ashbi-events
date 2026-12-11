<?php
/**
 * What to do with an event's dates when the event changes.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the dates an event has with the dates it should have. Changes nothing itself.
 */
final class SyncPlan {

	/**
	 * IDs to leave alone.
	 *
	 * @var int[]
	 */
	public array $keep = array();

	/**
	 * New time for each ID that moves.
	 *
	 * @var array<int,string>
	 */
	public array $move = array();

	/**
	 * Times to add.
	 *
	 * @var string[]
	 */
	public array $add = array();

	/**
	 * IDs to remove.
	 *
	 * @var int[]
	 */
	public array $remove = array();

	/**
	 * IDs with guests that the event no longer happens on. They stay until the owner decides.
	 *
	 * @var int[]
	 */
	public array $conflicts = array();

	/**
	 * Work out the plan.
	 *
	 * @param array    $rows    Dates it has: arrays of id, slot ('Y-m-d H:i') edited (by hand), pinned (the
	 *                          owner chose to keep it) and cancelled.
	 * @param string[] $wanted  Slots it should have.
	 * @param int[]    $guests  IDs of dates with guests.
	 * @param bool     $one_off It happens once, so a new day moves its date.
	 * @param bool     $was_one_off It happened once before this change too. Only then does a date with guests move to
	 *                          a new day by itself: a series made a one-off asks about each date with guests.
	 */
	public static function make( array $rows, array $wanted, array $guests = array(), bool $one_off = false, bool $was_one_off = true ): self {
		$plan   = new self();
		$wanted = array_combine( $wanted, $wanted );
		$left   = array();

		// Same time.
		foreach ( $rows as $row ) {
			if ( ! empty( $row['pinned'] ) ) {
				$plan->keep[] = $row['id'];
				unset( $wanted[ $row['slot'] ] );
			} elseif ( isset( $wanted[ $row['slot'] ] ) ) {
				$plan->keep[] = $row['id'];
				unset( $wanted[ $row['slot'] ] );
			} else {
				$left[ $row['id'] ] = $row;
			}
		}

		// Same day; or, for a one-off, the one date there is. One of several may move there too, but not one with guests
		// or a cancelled one, which may still list guests. A series' only date with guests is asked about too.
		// If a date with guests will be asked about, the day stays free, so the owner can move them there.
		$asking = $one_off && array_intersect( array_keys( $left ), $guests );
		$only   = 1 === count( $rows ) && ( $was_one_off || ! $asking );
		foreach ( $left as $id => $row ) {
			foreach ( $wanted as $slot ) {
				if ( ( $one_off && ( $only || ( ! $asking && self::free( $row, $guests ) ) ) ) || substr( $slot, 0, 10 ) === substr( $row['slot'], 0, 10 ) ) {
					$plan->move[ $id ] = $slot;
					unset( $wanted[ $slot ], $left[ $id ] );
					break;
				}
			}
		}

		foreach ( $left as $id => $row ) {
			if ( in_array( $id, $guests, true ) ) {
				$plan->conflicts[] = $id;
			} elseif ( $row['edited'] ) {
				$plan->keep[] = $id;
			} else {
				$plan->remove[] = $id;
			}
		}
		$plan->add = array_values( $wanted );
		return $plan;
	}

	/**
	 * May this date, one of several, become a one-off's only date? Not if anyone could be on it.
	 *
	 * @param array $row    Date, as make() takes it.
	 * @param int[] $guests IDs of dates with guests.
	 */
	private static function free( array $row, array $guests ): bool {
		return empty( $row['cancelled'] ) && ! in_array( $row['id'], $guests, true );
	}

	/**
	 * Where guests could move to: each old date with a new one in the same week, month or year.
	 *
	 * @param string[] $slots Old dates.
	 * @param string[] $adds  New dates nobody has yet.
	 * @param string   $freq  How it repeats now.
	 * @return array<string,string> Old to new. A date with nowhere to go isn't in it.
	 */
	public static function pair( array $slots, array $adds, string $freq ): array {
		$period = array(
			'daily'  => 'o-W',
			'weekly' => 'o-W',
			'yearly' => 'Y',
		)[ $freq ] ?? 'Y-m';
		$in     = static fn( string $slot ): string => ( new \DateTimeImmutable( $slot, new \DateTimeZone( 'UTC' ) ) )->format( $period );
		$pairs  = array();
		sort( $slots );
		sort( $adds );
		foreach ( $slots as $slot ) {
			$near = array_filter( $adds, static fn( string $add ): bool => $in( $add ) === $in( $slot ) );
			if ( $near ) {
				$next           = array_filter( $near, static fn( string $add ): bool => $add >= $slot );
				$pairs[ $slot ] = $next ? min( $next ) : max( $near );
				$adds           = array_diff( $adds, array( $pairs[ $slot ] ) );
			}
		}
		return $pairs;
	}
}
