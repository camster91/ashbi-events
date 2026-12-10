<?php
/**
 * Keeps the dates table in step with each event.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Dates;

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
	 * @param int $event_id Event.
	 */
	public static function apply( int $event_id ): SyncPlan {
		$when = Fields::schedule( $event_id );
		if ( ! $when ) {
			return new SyncPlan();
		}

		$all     = Store::rows( $event_id );
		$now     = wp_date( 'Y-m-d H:i', self::now() );
		$one_off = ! $when['rule']->repeats();
		$open    = array(); // Dates this edit may change.
		$past    = array(); // Days taken by dates it may not. An event has one date a day.
		foreach ( $all as $row ) {
			if ( $row->start_local > $now || ( $one_off && 1 === count( $all ) ) ) {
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

		/**
		 * Filters which of an event's dates have guests.
		 *
		 * @param int[] $ids      Date IDs.
		 * @param int   $event_id Event.
		 */
		$guests = array_map( 'intval', (array) apply_filters( 'ashbev_dates_with_guests', array(), $event_id ) );

		$plan = SyncPlan::make(
			array_map(
				static fn( object $row ) => array(
					'id'     => $row->id,
					'slot'   => $row->slot,
					'edited' => $row->overrides || 'cancelled' === $row->status,
				),
				array_values( $open )
			),
			$wanted,
			$guests,
			$one_off
		);

		Store::together(
			static function () use ( $plan, $open, $one_off, $wanted, $when, $event_id ): void {
				foreach ( $plan->remove as $id ) {
					Store::delete( $id );
				}
				foreach ( array_merge( $plan->keep, array_keys( $plan->move ), $plan->conflicts ) as $id ) {
					$row = $open[ $id ];
					$set = array( 'slot' => $plan->move[ $id ] ?? $row->slot );
					if ( $one_off && $row->overrides && in_array( $set['slot'], $wanted, true ) ) {
						// This is the event's own date now, so nothing is special about it.
						$row->overrides   = array();
						$set['overrides'] = null;
					}
					Store::update( $row, $set + self::times( $set['slot'], $when, $row->overrides ) );
				}
				foreach ( $plan->add as $slot ) {
					Store::add( $event_id, array( 'slot' => $slot ) + self::times( $slot, $when, array() ) );
				}
			}
		);
		return $plan;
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
