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
	 * @param array    $rows    Dates it has: arrays of id, slot ('Y-m-d H:i') and edited (by hand).
	 * @param string[] $wanted  Slots it should have.
	 * @param int[]    $guests  IDs of dates with guests.
	 * @param bool     $one_off It happens once, so a new day moves its date.
	 */
	public static function make( array $rows, array $wanted, array $guests = array(), bool $one_off = false ): self {
		$plan   = new self();
		$wanted = array_combine( $wanted, $wanted );
		$left   = array();

		// Same time.
		foreach ( $rows as $row ) {
			if ( isset( $wanted[ $row['slot'] ] ) ) {
				$plan->keep[] = $row['id'];
				unset( $wanted[ $row['slot'] ] );
			} else {
				$left[ $row['id'] ] = $row;
			}
		}

		// Same day; or, for a one-off, the one date there is.
		foreach ( $left as $id => $row ) {
			foreach ( $wanted as $slot ) {
				if ( $one_off || substr( $slot, 0, 10 ) === substr( $row['slot'], 0, 10 ) ) {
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
}
