<?php
/**
 * Booking places.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * Everything that changes a booking. Anything that gives out or frees places holds the event's lock, so no place goes twice.
 */
final class Booking {

	/**
	 * The biggest group.
	 */
	public const MOST = 10;

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_filter( 'ashbev_dates_with_guests', static fn( $ids, $event_id ) => array_merge( (array) $ids, array_keys( Store::dates( (int) $event_id ) ) ), 10, 2 );
		add_action(
			'deleted_post',
			static function ( $id, $post ): void {
				if ( Type::POST === $post->post_type ) {
					Store::delete( 'event_id', (int) $id );
				}
			},
			10,
			2
		);
	}

	/**
	 * Sign someone up.
	 *
	 * @param int   $date_id Date.
	 * @param array $who     name, email, seats and answer, as typed.
	 * @param bool  $wait    Join the waiting list if it's full.
	 * @return object|\WP_Error The booking. Error codes: name, email, seats, full, closed, again (its data is their first booking) and busy.
	 */
	public static function request( int $date_id, array $who, bool $wait = false ): object {
		$who = self::check( $who );
		if ( is_wp_error( $who ) ) {
			return $who;
		}
		return self::changing(
			$date_id,
			static function ( object $row, array &$news ) use ( $who, $wait ): object {
				if ( ! Places::is_open( $row ) ) {
					return new \WP_Error( 'closed', __( 'Sign-ups for this date are closed.', 'ashbi-events' ) );
				}
				$first = Store::find( $row->id, $who['email'] );
				if ( $first ) {
					return new \WP_Error( 'again', __( 'That email is already signed up. We\'ve sent its link again.', 'ashbi-events' ), $first->id );
				}
				$news = self::fill( $row ); // Whoever's waiting goes first.
				$left = Places::left( $row, true );
				if ( null === $left || $who['seats'] <= $left ) {
					return self::seat( $row, $who, 'booked', 'form', $news );
				}
				$most = (int) Places::capacity( $row );
				if ( $who['seats'] > $most ) {
					/* translators: %d: how many people. */
					return new \WP_Error( 'seats', sprintf( _n( 'This date only holds %d person.', 'This date only holds %d people.', $most, 'ashbi-events' ), $most ) );
				}
				return $wait ? self::seat( $row, $who, 'waiting', 'form', $news ) : self::full( $left );
			}
		);
	}

	/**
	 * Add someone by hand, even once it's started. At a ticket event it's a free booking, with no tickets, that
	 * checks in as a group; it takes places like any other.
	 *
	 * @param int   $date_id Date.
	 * @param array $who     As request().
	 * @param bool  $over    Even if it's full.
	 * @param bool  $send    Email them their booking. False tells ashbev_booking's listeners not to.
	 * @return object|\WP_Error As request().
	 */
	public static function add( int $date_id, array $who, bool $over = false, bool $send = true ): object {
		$who = self::check( $who );
		if ( is_wp_error( $who ) ) {
			return $who;
		}
		return self::changing(
			$date_id,
			static function ( object $row, array &$news ) use ( $who, $over, $send ): object {
				if ( 'on' !== $row->status || ! Places::counted( $row->event_id ) ) {
					return new \WP_Error( 'closed', __( 'Sign-ups for this date are closed.', 'ashbi-events' ) );
				}
				$first = Store::find( $row->id, $who['email'] );
				if ( $first ) {
					return new \WP_Error( 'again', __( 'That email is already on the list.', 'ashbi-events' ), $first->id );
				}
				$left = Places::left( $row, true );
				if ( ! $over && null !== $left && $who['seats'] > $left ) {
					return self::full( $left );
				}
				$guest = self::seat( $row, $who, 'booked', 'hand', $news );
				if ( ! $send && ! is_wp_error( $guest ) ) {
					$news[ count( $news ) - 1 ][] = 'quiet';
				}
				return $guest;
			}
		);
	}

	/**
	 * Cancel a booking, and give its places to whoever's next.
	 *
	 * @param int $id Booking.
	 */
	public static function cancel( int $id ): bool {
		$guest = Store::get( $id );
		if ( ! $guest ) {
			return false;
		}
		$done = self::changing(
			$guest->date_id,
			static function ( object $row, array &$news ) use ( $id ): bool {
				$guest = Store::get( $id );
				if ( ! $guest || 'cancelled' === $guest->status || ! Store::update( $id, array( 'status' => 'cancelled' ) ) ) {
					return false;
				}
				$news = array_merge( array( array( $id, 'cancelled' ) ), self::fill( $row ) );
				return true;
			}
		);
		return true === $done;
	}

	/**
	 * Remove a booking for good, as WordPress's erase tool asks, and give its places to whoever's next. A booking
	 * whose date is gone has no places to give.
	 *
	 * @param int $id Booking.
	 * @return bool It's gone.
	 */
	public static function erase( int $id ): bool {
		$guest = Store::get( $id );
		if ( ! $guest ) {
			return true;
		}
		if ( ! Dates::get( $guest->date_id ) ) {
			Store::delete( 'id', $id );
			return true;
		}
		$done = self::changing(
			$guest->date_id,
			static function ( object $row, array &$news ) use ( $id ): bool {
				Store::delete( 'id', $id );
				$news = self::fill( $row );
				return true;
			}
		);
		return true === $done;
	}

	/**
	 * Give an event's free places to whoever's waiting, after something about it changed.
	 *
	 * @param int $event_id Event.
	 */
	public static function refill( int $event_id ): void {
		foreach ( array_keys( Store::dates( $event_id, true ) ) as $date_id ) {
			if ( Store::line( $date_id ) ) {
				self::changing(
					$date_id,
					static function ( object $row, array &$news ): bool {
						$news = self::fill( $row );
						return true;
					}
				);
			}
		}
	}

	/**
	 * Check a booking in, or undo that.
	 *
	 * @param int  $id Booking.
	 * @param bool $in In, or out again.
	 */
	public static function check_in( int $id, bool $in = true ): bool {
		return $in ? Store::check_in( $id ) : Store::update( $id, array( 'checked_utc' => null ) );
	}

	/**
	 * Do something to a date's bookings while nobody else can, then say what happened.
	 *
	 * @param int      $date_id Date.
	 * @param callable $work    Gets the date, and a list to add news to: booking and kind.
	 * @return mixed What it returns, or an error.
	 */
	private static function changing( int $date_id, callable $work ): mixed {
		$row = Dates::get( $date_id );
		if ( ! $row ) {
			return new \WP_Error( 'closed', __( 'Sign-ups for this date are closed.', 'ashbi-events' ) );
		}
		$news = array();
		try {
			$out = Sync::locked(
				$row->event_id,
				static function () use ( $date_id, $work, &$news ): mixed {
					$row = Dates::get( $date_id ); // It may have changed while we waited.
					return $row ? $work( $row, $news ) : new \WP_Error( 'closed', __( 'Sign-ups for this date are closed.', 'ashbi-events' ) );
				}
			);
		} catch ( \RuntimeException $e ) {
			return self::busy();
		}
		foreach ( $news as $one ) {
			[ $id, $kind ] = $one;
			$guest         = Store::get( $id );
			if ( $guest ) {
				$guest->quiet = isset( $one[2] ); // The owner added them by hand, and chose not to email them.
				/**
				 * Something happened to a booking.
				 *
				 * @param object $guest Booking. Its quiet is true when nobody should be emailed about it.
				 * @param string $kind  booked, waiting, place (from the waiting list) or cancelled.
				 */
				do_action( 'ashbev_booking', $guest, $kind );
			}
		}
		return $out;
	}

	/**
	 * Give free places to the line: each group that fits, front first.
	 *
	 * @param object $row Date.
	 * @return array News.
	 */
	private static function fill( object $row ): array {
		$line = Places::is_open( $row ) ? Store::line( $row->id ) : array();
		$left = $line ? Places::left( $row, true ) : 0;
		$news = array();
		foreach ( $line as $guest ) {
			if ( null !== $left && $guest->seats > $left ) {
				continue;
			}
			$set = array(
				'status'    => 'booked',
				'place_utc' => Store::utc(),
			);
			if ( Store::update( $guest->id, $set ) ) {
				$news[] = array( $guest->id, 'place' );
				$left   = null === $left ? null : $left - $guest->seats;
			}
		}
		return $news;
	}

	/**
	 * Write a booking down.
	 *
	 * @param object $row    Date.
	 * @param array  $who    Checked.
	 * @param string $status booked or waiting.
	 * @param string $source form or hand.
	 * @param array  $news   News.
	 * @return object|\WP_Error Booking.
	 */
	private static function seat( object $row, array $who, string $status, string $source, array &$news ): object {
		$guest = Store::add(
			$who + array(
				'date_id'   => $row->id,
				'event_id'  => $row->event_id,
				'status'    => $status,
				'source'    => $source,
				'place_utc' => 'booked' === $status ? Store::utc() : null,
			)
		);
		if ( ! $guest ) {
			return self::busy();
		}
		$news[] = array( $guest->id, $status );
		return $guest;
	}

	/**
	 * Check what was typed.
	 *
	 * @param array $who As request().
	 * @return array|\WP_Error Every problem at once.
	 */
	private static function check( array $who ): array|\WP_Error {
		$text  = static fn( string $key ): string => is_scalar( $who[ $key ] ?? null ) ? trim( (string) $who[ $key ] ) : '';
		$error = new \WP_Error();
		$out   = array(
			'name'   => mb_substr( sanitize_text_field( $text( 'name' ) ), 0, 100 ),
			'email'  => strtolower( $text( 'email' ) ),
			'seats'  => (int) $text( 'seats' ),
			'answer' => mb_substr( sanitize_textarea_field( $text( 'answer' ) ), 0, 1000 ),
		);
		if ( '' === $out['name'] ) {
			$error->add( 'name', __( 'Type your name.', 'ashbi-events' ) );
		}
		if ( ! is_email( $out['email'] ) || sanitize_email( $out['email'] ) !== $out['email'] || strlen( $out['email'] ) > 191 ) {
			$error->add( 'email', __( 'That email doesn\'t look right. Check it, then try again.', 'ashbi-events' ) );
		}
		if ( $out['seats'] < 1 || $out['seats'] > self::MOST ) {
			/* translators: %d: the most people in a group. */
			$error->add( 'seats', sprintf( __( 'Pick how many people are coming, from 1 to %d.', 'ashbi-events' ), self::MOST ) );
		}
		return $error->has_errors() ? $error : $out;
	}

	/**
	 * There isn't room.
	 *
	 * @param int $left Places left.
	 */
	private static function full( int $left ): \WP_Error {
		return new \WP_Error(
			'full',
			$left
				/* translators: %d: how many places. */
				? sprintf( _n( 'Only %d spot left. Pick a smaller group, or join the waiting list.', 'Only %d spots left. Pick a smaller group, or join the waiting list.', $left, 'ashbi-events' ), $left )
				: __( 'This date is full. Join the waiting list?', 'ashbi-events' ),
			$left
		);
	}

	/**
	 * Too many people at once.
	 */
	private static function busy(): \WP_Error {
		return new \WP_Error( 'busy', __( 'Lots of people are signing up right now. Try again in a moment.', 'ashbi-events' ) );
	}
}
