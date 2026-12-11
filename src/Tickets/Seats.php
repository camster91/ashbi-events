<?php
/**
 * Holding seats for orders.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

/**
 * Counts and holds seats for orders, so no seat is sold twice. Each order has one booking ("held" guest row) for each
 * date, with a ticket row for each seat. Every change runs inside each of its events' locks, taken in id order so two
 * orders can't wait on each other, and reads the dates again inside them. Never calls WooCommerce: Orders turns orders
 * into plain lines for it.
 */
final class Seats {

	/**
	 * Hold seats for an order, all or none. Its own earlier holds are dropped first, so placing the same order again
	 * holds the new number, and they never count against it.
	 *
	 * @param int         $order_id Order.
	 * @param array       $lines    List of array{item:int,date:int,type:string,qty:int}.
	 * @param array       $who      name and email, from the order.
	 * @param string|null $until    When the hold runs out (UTC), or null for never.
	 * @return true|\WP_Error Error codes: full, type, most, closed and busy.
	 */
	public static function hold( int $order_id, array $lines, array $who, ?string $until ): true|\WP_Error {
		$want   = array();
		$items  = array();
		$events = array();
		foreach ( $lines as $line ) {
			$date  = (int) ( $line['date'] ?? 0 );
			$type  = (string) ( $line['type'] ?? '' );
			$count = (int) ( $line['qty'] ?? 0 );
			if ( $count < 1 ) {
				continue;
			}
			$row = Dates::get( $date );
			if ( ! $row ) {
				return self::closed( null );
			}
			$events[]               = $row->event_id;
			$want[ $date ][ $type ] = ( $want[ $date ][ $type ] ?? 0 ) + $count;
			$items[ $date ][]       = array( (int) ( $line['item'] ?? 0 ), $type, $count );
		}
		foreach ( self::held( $order_id ) as $guest ) {
			$events[] = $guest->event_id;
		}
		if ( ! $events ) {
			return true;
		}
		$who = array(
			'name'  => mb_substr( sanitize_text_field( (string) ( $who['name'] ?? '' ) ), 0, 100 ),
			'email' => mb_substr( strtolower( trim( (string) ( $who['email'] ?? '' ) ) ), 0, 191 ),
		);
		try {
			$out = self::under( $events, static fn() => self::holding( $order_id, $want, $items, $who, $until ) );
		} catch ( \RuntimeException $e ) {
			$out = self::busy();
		}
		Places::forget();
		return $out;
	}

	/**
	 * Keep an order's held seats with no end, as for an order paid by bank transfer, until the owner decides. A hold
	 * that has run out already is kept only if there's still room for it.
	 *
	 * @param int $order_id Order.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function keep( int $order_id ): void {
		$held = self::held( $order_id );
		if ( ! $held ) {
			return;
		}
		self::under(
			array_column( $held, 'event_id' ),
			static function () use ( $order_id ): void {
				$now = Guests::utc();
				foreach ( self::held( $order_id ) as $guest ) {
					if ( null === $guest->until_utc ) {
						continue;
					}
					if ( $guest->until_utc <= $now ) {
						$row = Dates::get( $guest->date_id );
						if ( ! $row || ! Places::on_sale( $row ) || self::problem( $row, self::types( $guest ) ) ) {
							continue; // Paying it checks for room again.
						}
					}
					Guests::update( $guest->id, array( 'until_utc' => null ), array( 'status' => 'held' ) );
				}
			}
		);
		Places::forget();
	}

	/**
	 * Let an order's held seats go. Seats it paid for stay.
	 *
	 * @param int $order_id Order.
	 * @return int How many seats.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function release( int $order_id ): int {
		$held = self::held( $order_id );
		if ( ! $held ) {
			return 0;
		}
		$freed = self::under(
			array_column( $held, 'event_id' ),
			static function () use ( $order_id ): int {
				$freed = 0;
				foreach ( self::held( $order_id ) as $guest ) {
					if ( Guests::update( $guest->id, array( 'status' => 'cancelled' ), array( 'status' => 'held' ) ) ) {
						$tickets = array_filter( Store::for_guest( $guest->id ), static fn( object $ticket ): bool => 'held' === $ticket->status );
						Store::set( array_column( $tickets, 'id' ), 'cancelled' );
						$freed += $guest->seats;
					}
				}
				return $freed;
			}
		);
		Places::forget();
		return $freed;
	}

	/**
	 * What's wrong with one order having these tickets for a date, counting again. Null when nothing is. Seats that
	 * the given orders hold now don't count, so a buyer's own order never stands in their way.
	 *
	 * @param object            $row    Date.
	 * @param array<string,int> $want   Ticket type id => how many.
	 * @param int[]             $orders The buyer's own orders.
	 * @return \WP_Error|null Codes: most, type and full (its data is the places left).
	 */
	public static function problem( object $row, array $want, array $orders = array() ): ?\WP_Error {
		return self::still( static fn(): ?\WP_Error => self::wrong( $row, $want, $orders ) );
	}

	/**
	 * Problem's work, at one moment.
	 *
	 * @param object            $row    Date.
	 * @param array<string,int> $want   Ticket type id => how many.
	 * @param int[]             $orders The buyer's own orders.
	 * @return \WP_Error|null
	 */
	private static function wrong( object $row, array $want, array $orders ): ?\WP_Error {
		$total = array_sum( $want );
		if ( $total > Booking::MOST ) {
			/* translators: %d: the most tickets, such as 10. */
			return new \WP_Error( 'most', sprintf( __( 'You can buy up to %d tickets for each date.', 'ashbi-events' ), Booking::MOST ) );
		}
		$own   = self::own( $row->id, $orders );
		$when  = Details::when( $row );
		$types = Types::get( $row->event_id );
		$sold  = Places::sold( $row, true );
		foreach ( $want as $id => $count ) {
			$type = $types[ $id ] ?? null;
			if ( ! $type || ! $type['limit'] ) {
				continue;
			}
			$room = max( 0, $type['limit'] - ( ( $sold[ $id ] ?? 0 ) - ( $own['types'][ $id ] ?? 0 ) ) );
			if ( $count > $room ) {
				return new \WP_Error(
					'type',
					$room
						/* translators: 1: how many. 2: a ticket type, such as Child. 3: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
						? sprintf( _n( 'Only %1$d %2$s ticket is left for %3$s. Change how many, then try again.', 'Only %1$d %2$s tickets are left for %3$s. Change how many, then try again.', $room, 'ashbi-events' ), $room, $type['name'], $when )
						/* translators: 1: a ticket type, such as Child. 2: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
						: sprintf( __( 'There are no %1$s tickets left for %2$s. Pick another ticket.', 'ashbi-events' ), $type['name'], $when )
				);
			}
		}
		$most = Places::capacity( $row );
		$left = null === $most ? null : max( 0, $most - ( Guests::seats( array( $row->id ) )[ $row->id ]['booked'] - $own['seats'] ) );
		if ( null !== $left && $total > $left ) {
			return new \WP_Error(
				'full',
				$left
					/* translators: 1: how many places. 2: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
					? sprintf( _n( 'Only %1$d spot left for %2$s. Change how many, then try again.', 'Only %1$d spots left for %2$s. Change how many, then try again.', $left, 'ashbi-events' ), $left, $when )
					: __( 'Someone just took the last spot.', 'ashbi-events' ),
				$left
			);
		}
		return null;
	}

	/**
	 * Hold's work, inside the locks.
	 *
	 * @param int                          $order_id Order.
	 * @param array<int,array<string,int>> $want     By date: ticket type id => how many.
	 * @param array<int,array>             $items    By date: order line, type and how many.
	 * @param array                        $who      name and email.
	 * @param string|null                  $until    When it runs out.
	 */
	private static function holding( int $order_id, array $want, array $items, array $who, ?string $until ): true|\WP_Error {
		$old  = self::held( $order_id );
		$paid = array();
		foreach ( Guests::for_orders( array( $order_id ) ) as $guest ) {
			if ( 'booked' === $guest->status ) {
				$paid[ $guest->date_id ] = true; // Its seats are already its own.
			}
		}
		$rows = array();
		foreach ( array_diff_key( $want, $paid ) as $date => $types ) {
			$row = Dates::get( $date ); // It may have changed while we waited.
			if ( ! $row || ! Places::on_sale( $row ) ) {
				return self::closed( $row );
			}
			if ( array_diff_key( $types, Types::get( $row->event_id ) ) ) {
				return new \WP_Error( 'type', __( 'Some of these tickets aren\'t on sale any more. Change your order, then try again.', 'ashbi-events' ) );
			}
			$wrong = self::problem( $row, $types, array( $order_id ) );
			if ( $wrong ) {
				return $wrong;
			}
			$rows[ $date ] = $row;
		}

		$made = array();
		foreach ( $rows as $date => $row ) {
			$guest = Guests::add(
				$who + array(
					'date_id'   => $row->id,
					'event_id'  => $row->event_id,
					'seats'     => array_sum( $want[ $date ] ),
					'status'    => 'held',
					'source'    => 'order',
					'order_id'  => $order_id,
					'until_utc' => $until,
				)
			);
			if ( $guest ) {
				$made[] = $guest->id;
				foreach ( $items[ $date ] as [ $item, $type, $count ] ) {
					if ( count( Store::add( $guest->id, $order_id, $item, $row->id, $type, $count ) ) !== $count ) {
						$guest = null;
						break;
					}
				}
			}
			if ( ! $guest ) {
				Guests::remove( $made ); // All or none.
				return self::busy();
			}
		}
		Guests::remove( array_column( $old, 'id' ) );
		return true;
	}

	/**
	 * An order's held bookings, whether or not their hold has run out.
	 *
	 * @param int $order_id Order.
	 * @return object[]
	 */
	private static function held( int $order_id ): array {
		return array_values( array_filter( Guests::for_orders( array( $order_id ) ), static fn( object $guest ): bool => 'held' === $guest->status ) );
	}

	/**
	 * The seats some orders hold on a date now: how many, and how many of each type.
	 *
	 * @param int   $date_id Date.
	 * @param int[] $orders  Orders.
	 * @return array{seats:int,types:array<string,int>}
	 */
	private static function own( int $date_id, array $orders ): array {
		$out = array(
			'seats' => 0,
			'types' => array(),
		);
		$now = Guests::utc();
		foreach ( Guests::for_orders( $orders ) as $guest ) {
			if ( $guest->date_id !== $date_id || 'held' !== $guest->status || ( null !== $guest->until_utc && $guest->until_utc <= $now ) ) {
				continue;
			}
			$out['seats'] += $guest->seats;
			foreach ( self::types( $guest ) as $type => $count ) {
				$out['types'][ $type ] = ( $out['types'][ $type ] ?? 0 ) + $count;
			}
		}
		return $out;
	}

	/**
	 * A booking's held tickets: type id => how many.
	 *
	 * @param object $guest Booking.
	 * @return array<string,int>
	 */
	private static function types( object $guest ): array {
		$out = array();
		foreach ( Store::for_guest( $guest->id ) as $ticket ) {
			if ( 'held' === $ticket->status ) {
				$out[ $ticket->type ] = ( $out[ $ticket->type ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * Do something while holding each event's lock, taken in id order, at one moment once it has them all.
	 *
	 * @param int[]    $events Events.
	 * @param callable $work   What to do.
	 * @return mixed What it returns.
	 * @throws \RuntimeException When a lock can't be had.
	 */
	private static function under( array $events, callable $work ): mixed {
		$events = array_values( array_unique( array_map( 'intval', $events ) ) );
		sort( $events );
		$next = static function ( int $i ) use ( &$next, $events, $work ): mixed {
			return isset( $events[ $i ] ) ? Sync::locked( $events[ $i ], static fn() => $next( $i + 1 ) ) : self::still( $work );
		};
		return $next( 0 );
	}

	/**
	 * Do something at one moment: while it runs, the time stands still, so a hold can't run out between two counts.
	 *
	 * @param callable $work What to do.
	 * @return mixed What it returns.
	 */
	private static function still( callable $work ): mixed {
		$now  = Sync::now();
		$stop = static fn(): int => $now;
		add_filter( 'ashbev_now', $stop, PHP_INT_MAX );
		try {
			return $work();
		} finally {
			remove_filter( 'ashbev_now', $stop, PHP_INT_MAX );
		}
	}

	/**
	 * Tickets for a date can't be bought any more.
	 *
	 * @param object|null $row Date, if it's still there.
	 */
	private static function closed( ?object $row ): \WP_Error {
		return new \WP_Error(
			'closed',
			$row
				/* translators: %s: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
				? sprintf( __( 'Ticket sales for %s have closed.', 'ashbi-events' ), Details::when( $row ) )
				: __( 'Ticket sales for this date have closed.', 'ashbi-events' )
		);
	}

	/**
	 * Too many people at once.
	 */
	private static function busy(): \WP_Error {
		return new \WP_Error( 'busy', __( 'Lots of people are buying tickets right now. Try again in a moment.', 'ashbi-events' ) );
	}
}
