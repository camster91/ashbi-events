<?php
/**
 * Keeps the dates table in step with each event.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Dates;

use Ashbi\Events\Display\Details;
use Ashbi\Events\Domain\SyncPlan;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Mutex;

defined( 'ABSPATH' ) || exit;

/**
 * Saves an event's dates, tops them up, and follows the site's time zone.
 */
final class Sync {

	public const HOOK = 'ashbev_top_up';

	private const AHEAD = '+24 months';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'top_up' ) );
		add_action( 'update_option_timezone_string', array( self::class, 'rezone' ), 10, 0 );
		add_action( 'update_option_gmt_offset', array( self::class, 'rezone' ), 10, 0 );
		add_action( 'deleted_post', array( self::class, 'deleted' ), 10, 2 );
		add_action( 'untrashed_post', array( self::class, 'untrashed' ) );
	}

	/**
	 * The time now, as a moment.
	 */
	public static function now(): int {
		/**
		 * Filters the current time, for tests.
		 *
		 * @param int $now Unix time.
		 */
		return (int) apply_filters( 'ashbev_now', time() );
	}

	/**
	 * Bring one event's dates up to date.
	 *
	 * @param int $event_id Event.
	 * @throws \RuntimeException When someone else is saving the same event.
	 */
	public static function event( int $event_id ): SyncPlan {
		return self::locked( $event_id, static fn() => self::apply( $event_id ) );
	}

	/**
	 * Do something to an event while nobody else can.
	 *
	 * @param int      $event_id Event.
	 * @param callable $work     What to do.
	 * @return mixed What it returns.
	 * @throws \RuntimeException When someone else is saving the same event.
	 */
	public static function locked( int $event_id, callable $work ): mixed {
		$key = 'event-' . $event_id;
		if ( ! Mutex::acquire( $key, 60, 10000 ) ) {
			throw new \RuntimeException( __( 'Someone else is saving this event. Wait a few seconds, then try again.', 'ashbi-events' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it's printed.
		}
		try {
			wp_cache_delete( $event_id, 'post_meta' ); // It may have changed while we waited.
			return $work();
		} finally {
			Mutex::release( $key );
		}
	}

	/**
	 * The work of event(), for callers that hold the lock already.
	 *
	 * @param int               $event_id    Event.
	 * @param array<int,string> $choices     For dates with guests that the event no longer happens on: 'move', 'keep'
	 *                                       or 'cancel', by date. The rest stay as they are.
	 * @param bool|null         $was_one_off Whether it happened once before this change. Null: as it does now.
	 */
	public static function apply( int $event_id, array $choices = array(), ?bool $was_one_off = null ): SyncPlan {
		$when = Fields::schedule( $event_id );
		if ( ! $when ) {
			return new SyncPlan();
		}
		[ $plan, $open, $one_off, $wanted ] = self::work_out( $event_id, $when, $was_one_off );

		$pairs  = self::pairs( $plan, $open, $when );
		$moving = array();
		$pinned = array();
		$off    = array();
		foreach ( $plan->conflicts as $id ) {
			$choice = $choices[ $id ] ?? '';
			if ( 'move' === $choice && isset( $pairs[ $id ] ) ) {
				$moving[ $id ] = $pairs[ $id ];
			} elseif ( 'keep' === $choice ) {
				$pinned[] = $id;
			} elseif ( 'cancel' === $choice ) {
				$off[] = $id;
			}
		}

		Store::together(
			static function () use ( $plan, $open, $one_off, $wanted, $when, $event_id, $moving, $pinned, $off ): void {
				foreach ( $plan->remove as $id ) {
					Store::delete( $id );
				}
				foreach ( array_merge( $plan->keep, array_keys( $plan->move ), $plan->conflicts ) as $id ) {
					$row = $open[ $id ];
					$set = array( 'slot' => $moving[ $id ] ?? $plan->move[ $id ] ?? $row->slot );
					$own = $row->overrides;
					if ( $one_off && in_array( $set['slot'], $wanted, true ) ) {
						$own = array(); // This is the event's own date now, so nothing is special about it.
					}
					if ( isset( $moving[ $id ] ) ) {
						unset( $own['start'], $own['end'] ); // Those were for the old day.
					}
					if ( in_array( $id, $pinned, true ) ) {
						$own['pinned'] = '1';
					}
					if ( in_array( $id, $off, true ) ) {
						$set['status'] = 'cancelled';
					}
					if ( $own !== $row->overrides ) {
						$set['overrides'] = $own ? wp_json_encode( $own ) : null;
					}
					Store::update( $row, $set + self::times( $set['slot'], $when, $own ) );
				}
				foreach ( array_diff( $plan->add, $moving ) as $slot ) {
					Store::add( $event_id, array( 'slot' => $slot ) + self::times( $slot, $when, array() ) );
				}
			}
		);
		return $plan;
	}

	/**
	 * Dates with guests that the event would no longer happen on. Changes nothing.
	 *
	 * @param int       $event_id    Event.
	 * @param array     $when        The schedule it would have, as Fields::schedule().
	 * @param bool|null $was_one_off Whether it happens once now, before the change. Null: as it would after.
	 * @return array Each has id, when (words), guests (bookings), to (a slot, or '') and to_when (words).
	 */
	public static function questions( int $event_id, array $when, ?bool $was_one_off = null ): array {
		[ $plan, $open ] = self::work_out( $event_id, $when, $was_one_off );

		$pairs = self::pairs( $plan, $open, $when );
		$count = \Ashbi\Events\Guests\Store::dates( $event_id );
		$out   = array();
		foreach ( $plan->conflicts as $id ) {
			$to    = $pairs[ $id ] ?? '';
			$out[] = array(
				'id'      => $id,
				'when'    => Details::when( $open[ $id ] ),
				'guests'  => $count[ $id ] ?? 0,
				'to'      => $to,
				'to_when' => '' === $to ? '' : Details::when( (object) self::times( $to, $when, array() ) ),
			);
		}
		return $out;
	}

	/**
	 * Where the guests of each date in question could move to.
	 *
	 * @param SyncPlan $plan Plan.
	 * @param object[] $open Dates, by ID.
	 * @param array    $when Schedule.
	 * @return array<int,string> New slots, by date.
	 */
	private static function pairs( SyncPlan $plan, array $open, array $when ): array {
		$slots = array();
		foreach ( $plan->conflicts as $id ) {
			$slots[ $id ] = $open[ $id ]->slot;
		}
		$to = SyncPlan::pair( array_values( $slots ), $plan->add, $when['rule']->to_array()['freq'] );
		return array_filter( array_map( static fn( string $slot ): string => $to[ $slot ] ?? '', $slots ) );
	}

	/**
	 * Work out what to do with an event's dates.
	 *
	 * @param int       $event_id    Event.
	 * @param array     $when        Schedule.
	 * @param bool|null $was_one_off Whether it happened once before this change. Null: as it does now.
	 * @return array The plan; the dates it's about, by ID; whether it happens once; and the slots it should have.
	 */
	private static function work_out( int $event_id, array $when, ?bool $was_one_off = null ): array {
		/**
		 * Filters which of an event's dates have guests.
		 *
		 * @param int[] $ids      Date IDs.
		 * @param int   $event_id Event.
		 */
		$guests = array_map( 'intval', (array) apply_filters( 'ashbev_dates_with_guests', array(), $event_id ) );

		$all     = Store::rows( $event_id );
		$now     = wp_date( 'Y-m-d H:i', self::now() );
		$one_off = ! $when['rule']->repeats();
		$only    = $one_off && 1 === count( $all );
		if ( $only && $all[0]->start_local <= $now ) {
			// An old one-off can be given a new day, unless people came: last year's guests aren't this year's.
			$only = ! in_array( $all[0]->id, $guests, true ) && ! \Ashbi\Events\Guests\Store::for_date( $all[0]->id );
		}
		$open = array(); // Dates this edit may change.
		$past = array(); // Days taken by dates it may not. An event has one date a day.
		foreach ( $all as $row ) {
			if ( $row->start_local > $now || $only ) {
				$open[ $row->id ] = $row;
			} else {
				$past[] = substr( $row->slot, 0, 10 );
			}
		}

		// A new event may have begun in the past, so it gets a year of history. An old one is only added to from now on.
		$from = self::clock( $now );
		if ( ! $all ) {
			$from = $one_off ? null : $from->modify( '-12 months' );
		} elseif ( $one_off ) {
			$from = null;
		}
		$wanted = array_map(
			static fn( \DateTimeImmutable $at ) => $at->format( 'Y-m-d H:i' ),
			$when['rule']->starts( self::clock( $when['start'] ), self::clock( max( $now, $when['start'] ) )->modify( self::AHEAD ), $from )
		);
		$wanted = array_values( array_filter( $wanted, static fn( string $slot ) => ! in_array( substr( $slot, 0, 10 ), $past, true ) ) );

		$plan = SyncPlan::make(
			array_map(
				static fn( object $row ) => array(
					'id'        => $row->id,
					'slot'      => $row->slot,
					'edited'    => $row->overrides || 'cancelled' === $row->status,
					'pinned'    => ! empty( $row->overrides['pinned'] ),
					'cancelled' => 'cancelled' === $row->status,
				),
				array_values( $open )
			),
			$wanted,
			$guests,
			$one_off,
			$was_one_off ?? $one_off
		);
		return array( $plan, $open, $one_off, $wanted );
	}

	/**
	 * When one date starts and ends, as columns of the table.
	 *
	 * @param string $slot      When the rule puts it.
	 * @param array  $when      The event's schedule.
	 * @param array  $overrides This date's own start and end, if any.
	 */
	public static function times( string $slot, array $when, array $overrides ): array {
		$start = $overrides['start'] ?? $slot;
		if ( isset( $overrides['end'] ) ) {
			$end = $overrides['end'];
		} else {
			$length = self::clock( $when['start'] )->diff( self::clock( $when['end'] ) );
			$end    = self::clock( $start )->add( $length )->format( 'Y-m-d H:i' );
		}
		if ( $when['all_day'] ) {
			$start = substr( $start, 0, 10 ) . ' 00:00';
			$end   = substr( $end, 0, 10 ) . ' 23:59';
		}
		$end = max( $start, $end );
		return array(
			'start_local' => $start,
			'end_local'   => $end,
			'start_utc'   => self::utc( $start ),
			'end_utc'     => self::utc( $end ),
			'all_day'     => $when['all_day'] ? 1 : 0,
		);
	}

	/**
	 * A clock time, held in UTC so clock changes can't shift it.
	 *
	 * @param string $local Y-m-d H:i.
	 */
	public static function clock( string $local ): \DateTimeImmutable {
		return new \DateTimeImmutable( $local, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * The moment the site's clock shows a time, as UTC.
	 *
	 * @param string $local Y-m-d H:i.
	 */
	public static function utc( string $local ): string {
		return ( new \DateTimeImmutable( $local, wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Daily: make the next dates for events that repeat.
	 */
	public static function top_up(): void {
		$ids = get_posts(
			array(
				'post_type'   => Type::POST,
				'post_status' => Store::STATUSES,
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			$when = Fields::schedule( $id );
			if ( ! $when || ! $when['rule']->repeats() ) {
				continue;
			}
			try {
				self::event( $id );
			} catch ( \RuntimeException $e ) {
				continue; // Being saved right now, which tops it up too.
			}
		}
		Mutex::prune();
	}

	/**
	 * The site's time zone changed. Every event keeps the time on its clock.
	 */
	public static function rezone(): void {
		Store::together(
			static function (): void {
				foreach ( Store::every() as $row ) {
					Store::update(
						$row,
						array(
							'start_utc' => self::utc( $row->start_local ),
							'end_utc'   => self::utc( $row->end_local ),
						)
					);
				}
			}
		);
	}

	/**
	 * An event was deleted for good.
	 *
	 * @param int      $id   Post.
	 * @param \WP_Post $post Post.
	 */
	public static function deleted( int $id, \WP_Post $post ): void {
		if ( Type::POST === $post->post_type ) {
			Store::delete_event( $id );
		}
	}

	/**
	 * An event came back from the bin. It missed its top-ups.
	 *
	 * @param int $id Post.
	 */
	public static function untrashed( $id ): void {
		if ( Type::POST === get_post_type( $id ) ) {
			try {
				self::event( (int) $id );
			} catch ( \RuntimeException $e ) {
				return; // The next daily top-up gets it.
			}
		}
	}
}
