<?php
/**
 * How many places a date has.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\Store as Tickets;
use Ashbi\Events\Tickets\Types;

defined( 'ABSPATH' ) || exit;

/**
 * Capacity, places left, and whether people can still sign up.
 */
final class Places {

	/**
	 * Counts looked up for a list, so each row doesn't look up its own.
	 *
	 * @var array<int,array>
	 */
	private static array $known = array();

	/**
	 * Tickets sold, by type, looked up for a list in the same way.
	 *
	 * @var array<int,array<string,int>>
	 */
	private static array $sold = array();

	/**
	 * Does this event take sign-ups?
	 *
	 * @param int $event_id Event.
	 */
	public static function takes( int $event_id ): bool {
		return 'rsvp' === get_post_meta( $event_id, Fields::META . 'join', true );
	}

	/**
	 * Does this event count places: sign-ups or tickets?
	 *
	 * @param int $event_id Event.
	 */
	public static function counted( int $event_id ): bool {
		return in_array( get_post_meta( $event_id, Fields::META . 'join', true ), array( 'rsvp', 'tickets' ), true );
	}

	/**
	 * Does this event sell tickets? True even while WooCommerce is off: sold tickets still count and check in.
	 *
	 * @param int $event_id Event.
	 */
	public static function sells( int $event_id ): bool {
		return 'tickets' === get_post_meta( $event_id, Fields::META . 'join', true );
	}

	/**
	 * Can people buy tickets for this date now?
	 *
	 * @param object $row Date.
	 */
	public static function on_sale( object $row ): bool {
		$post = get_post( $row->event_id );
		return $post && 'publish' === $post->post_status && '' === $post->post_password && 'on' === $row->status && self::sells( $row->event_id ) && ! self::started( $row ) && Shop::ready();
	}

	/**
	 * The most people a date holds, or null for no limit.
	 *
	 * @param object $row Date.
	 */
	public static function capacity( object $row ): ?int {
		$most = (int) ( $row->overrides['capacity'] ?? get_post_meta( $row->event_id, Fields::META . 'capacity', true ) );
		return $most > 0 ? $most : null;
	}

	/**
	 * Places left, or null for no limit.
	 *
	 * @param object $row  Date.
	 * @param bool   $sure Count again, whatever we know.
	 */
	public static function left( object $row, bool $sure = false ): ?int {
		$most = self::capacity( $row );
		if ( null === $most ) {
			return null;
		}
		$seats = $sure || ! isset( self::$known[ $row->id ] ) ? Store::seats( array( $row->id ) )[ $row->id ] : self::$known[ $row->id ];
		return max( 0, $most - $seats['booked'] );
	}

	/**
	 * Tickets that take a seat on a date, by type: valid ones, and held ones whose hold hasn't run out.
	 *
	 * @param object $row  Date.
	 * @param bool   $sure Count again, whatever we know.
	 * @return array<string,int>
	 */
	public static function sold( object $row, bool $sure = false ): array {
		if ( $sure || ! isset( self::$sold[ $row->id ] ) ) {
			self::$sold[ $row->id ] = Tickets::sold( $row->id );
		}
		return self::$sold[ $row->id ];
	}

	/**
	 * How many tickets a date can still sell, or null for no limit: the places left, and when every ticket type has a
	 * limit, no more than those limits leave. For other events, the places left.
	 *
	 * @param object $row  Date.
	 * @param bool   $sure Count again, whatever we know.
	 */
	public static function tickets_left( object $row, bool $sure = false ): ?int {
		$left = self::left( $row, $sure );
		if ( ! self::sells( $row->event_id ) ) {
			return $left;
		}
		$types = Types::get( $row->event_id );
		if ( ! $types ) {
			return 0;
		}
		if ( in_array( 0, array_column( $types, 'limit' ), true ) ) {
			return $left;
		}
		$sold = self::sold( $row, $sure );
		$room = 0;
		foreach ( $types as $id => $type ) {
			$room += max( 0, $type['limit'] - ( $sold[ (string) $id ] ?? 0 ) );
		}
		return null === $left ? $room : min( $left, $room );
	}

	/**
	 * Can people sign up for it now? Sign-ups only: for tickets, see on_sale().
	 *
	 * @param object $row Date.
	 */
	public static function is_open( object $row ): bool {
		$post = get_post( $row->event_id );
		return $post && 'publish' === $post->post_status && '' === $post->post_password && 'on' === $row->status && self::takes( $row->event_id ) && ! self::started( $row );
	}

	/**
	 * Is it too late to sign up? All-day events take people until their first day is over.
	 *
	 * @param object $row Date.
	 */
	public static function started( object $row ): bool {
		$end = $row->all_day ? Sync::utc( substr( $row->start_local, 0, 10 ) . ' 23:59' ) : $row->start_utc;
		return strtotime( $end . ' UTC' ) <= Sync::now();
	}

	/**
	 * Look up a whole list at once.
	 *
	 * @param object[] $rows Dates.
	 */
	public static function prime( array $rows ): void {
		$ids  = array();
		$sold = array();
		foreach ( $rows as $row ) {
			if ( ! isset( self::$known[ $row->id ] ) && self::counted( $row->event_id ) ) {
				$ids[] = $row->id;
			}
			// Only types with a limit need what each sold.
			if ( ! isset( self::$sold[ $row->id ] ) && self::sells( $row->event_id ) && array_filter( array_column( Types::get( $row->event_id ), 'limit' ) ) ) {
				$sold[] = $row->id;
			}
		}
		self::$known += Store::seats( $ids );
		self::$sold  += $sold ? Tickets::sold_on( $sold ) : array();
	}

	/**
	 * Something changed: look up again.
	 */
	public static function forget(): void {
		self::$known = array();
		self::$sold  = array();
	}
}
