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
 * Counts, holds and cancels seats for orders, so no seat is sold twice. Each order has one booking ("held" guest row) for each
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
					$freed += self::drop( $guest ) ? $guest->seats : 0;
				}
				return $freed;
			}
		);
		Places::forget();
		return $freed;
	}

	/**
	 * An order is paid: its tickets become valid, once. A hold that hasn't run out becomes a booking. One that ran out
	 * or was let go, or an order that never held, gets tickets only if there's still room, unless $over says to go over
	 * capacity. A hold gets as many tickets as its lines ask for now and lets the rest go, as when some were refunded
	 * before it was paid. When its lines ask for more than it held, as when the owner added a ticket to the order, the
	 * extra ones are issued if there's room; if not, it gets what it held and the date is "short". With $over, a date
	 * that's short gets the rest. A date that's gone or cancelled gets none, and its held seats are let go. What
	 * happened is decided inside the locks from the bookings and tickets themselves, so paying twice, or from two places
	 * at once, issues once.
	 *
	 * @param int    $order_id Order.
	 * @param array  $lines    List of array{item:int,date:int,type:string,qty:int}. Lines with no type are skipped.
	 * @param array  $who      name and email, from the order.
	 * @param string $pay      '' or 'door' (pay at the door).
	 * @param bool   $over     Issue them even if the date is full.
	 * @return array<int,string> By date: issued, already, full, short or off.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function issue( int $order_id, array $lines, array $who, string $pay = '', bool $over = false ): array {
		$want   = array();
		$items  = array();
		$events = array();
		$out    = array();
		foreach ( $lines as $line ) {
			$date  = (int) ( $line['date'] ?? 0 );
			$type  = (string) ( $line['type'] ?? '' );
			$count = (int) ( $line['qty'] ?? 0 );
			if ( $count < 1 || '' === $type || $date < 1 ) {
				continue;
			}
			$row = Dates::get( $date );
			if ( $row ) {
				$events[] = $row->event_id;
			}
			$want[ $date ][ $type ] = ( $want[ $date ][ $type ] ?? 0 ) + $count;
			$items[ $date ][]       = array( (int) ( $line['item'] ?? 0 ), $type, $count );
		}
		foreach ( Guests::for_orders( array( $order_id ) ) as $guest ) {
			$events[] = $guest->event_id;
		}
		if ( ! $want ) {
			return $out;
		}
		if ( ! $events ) {
			return array_fill_keys( array_keys( $want ), 'off' ); // None of its dates are here any more.
		}
		$who  = array(
			'name'  => mb_substr( sanitize_text_field( (string) ( $who['name'] ?? '' ) ), 0, 100 ),
			'email' => mb_substr( strtolower( trim( (string) ( $who['email'] ?? '' ) ) ), 0, 191 ),
		);
		$pay  = 'door' === $pay ? 'door' : '';
		$news = array();
		$out  = self::under(
			$events,
			static function () use ( $order_id, $want, $items, $who, $pay, $over, &$news ): array {
				return self::issuing( $order_id, $want, $items, $who, $pay, $over, $news );
			}
		);
		Places::forget();
		foreach ( $news as $id ) {
			$guest = Guests::get( $id );
			if ( $guest ) {
				$guest->quiet = true; // WooCommerce's own order email carries the link.
				do_action( 'ashbev_booking', $guest, 'booked' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- ours, explained in Booking.
			}
		}
		return $out;
	}

	/**
	 * An order is fully paid now, as a cash-on-delivery order is once it's completed: its tickets aren't "pay at the
	 * door" any more. Changes no seats.
	 *
	 * @param int $order_id Order.
	 */
	public static function settled( int $order_id ): void {
		Store::paid( $order_id );
	}

	/**
	 * Cancel tickets and free their seats. Each booking's seats drop to the tickets it has left, and a booking with
	 * none left is cancelled. Tickets already cancelled stay as they are, so cancelling twice cancels once.
	 *
	 * @param int[] $ticket_ids Tickets.
	 * @return int How many were cancelled.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function cancel( array $ticket_ids ): int {
		$ids    = array_values( array_unique( array_filter( array_map( 'intval', $ticket_ids ) ) ) );
		$events = array();
		foreach ( $ids as $id ) {
			$ticket = Store::get( $id );
			$guest  = $ticket ? Guests::get( $ticket->guest_id ) : null;
			if ( $guest ) {
				$events[] = $guest->event_id;
			}
		}
		return self::cancelling( $events, static fn(): array => array_filter( array_map( array( Store::class, 'get' ), $ids ) ) );
	}

	/**
	 * Cancel all of an order's tickets, checked in or not, and free their seats.
	 *
	 * @param int $order_id Order.
	 * @return int How many were cancelled.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function cancel_order( int $order_id ): int {
		return self::cancelling( array_column( Guests::for_orders( array( $order_id ) ), 'event_id' ), static fn(): array => Store::for_order( $order_id ) );
	}

	/**
	 * Cancel some of an order's valid tickets for each order line, as a refund of so many of that line says: unused
	 * ones first, newest first, then checked-in ones if more must go. Asking for more than are left cancels what's left.
	 *
	 * @param int            $order_id Order.
	 * @param array<int,int> $items    Order line => how many.
	 * @return int How many were cancelled.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function cancel_items( int $order_id, array $items ): int {
		return self::cancelling(
			array_column( Guests::for_orders( array( $order_id ) ), 'event_id' ),
			static function () use ( $order_id, $items ): array {
				$valid = array_filter( Store::for_order( $order_id ), static fn( object $ticket ): bool => 'valid' === $ticket->status );
				usort( $valid, static fn( object $a, object $b ): int => array( null !== $a->checked_utc, $b->id ) <=> array( null !== $b->checked_utc, $a->id ) );
				$out = array();
				foreach ( $items as $item => $count ) {
					$line = array_filter( $valid, static fn( object $ticket ): bool => $ticket->item_id === (int) $item );
					$out  = array_merge( $out, array_slice( array_values( $line ), 0, max( 0, (int) $count ) ) );
				}
				return $out;
			}
		);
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
	 * Issue's work, inside the locks.
	 *
	 * @param int                          $order_id Order.
	 * @param array<int,array<string,int>> $want     By date: ticket type id => how many.
	 * @param array<int,array>             $items    By date: order line, type and how many.
	 * @param array                        $who      name and email.
	 * @param string                       $pay      '' or 'door'.
	 * @param bool                         $over     Don't check for room.
	 * @param int[]                        $news     Bookings made, to tell about once the locks are let go.
	 * @return array<int,string>
	 */
	private static function issuing( int $order_id, array $want, array $items, array $who, string $pay, bool $over, array &$news ): array {
		$now   = Guests::utc();
		$mine  = array();
		$valid = array();
		foreach ( Guests::for_orders( array( $order_id ) ) as $guest ) {
			$mine[ $guest->date_id ][] = $guest;
		}
		foreach ( Store::for_order( $order_id ) as $ticket ) {
			if ( 'valid' === $ticket->status ) {
				$valid[ $ticket->date_id ] = true;
			}
		}
		$out = array();
		foreach ( $want as $date => $types ) {
			$guests = $mine[ $date ] ?? array();
			// A booking it had once, cancelled since (refunded, or the order cancelled), counts too: never issued again.
			$once = array_filter( $guests, static fn( object $guest ): bool => 'cancelled' === $guest->status && null !== $guest->place_utc );
			if ( isset( $valid[ $date ] ) || $once || in_array( 'booked', array_column( $guests, 'status' ), true ) ) {
				$out[ $date ] = $over && ! $once ? self::top_up( $order_id, $date, $guests, $items[ $date ], $pay ) : 'already';
				continue;
			}
			$held = null;
			foreach ( $guests as $guest ) {
				$held = 'held' === $guest->status ? $guest : $held;
			}
			$row = Dates::get( $date ); // It may have changed while we waited.
			if ( ! $row || 'on' !== $row->status ) {
				$out[ $date ] = 'off';
				if ( $held ) {
					self::drop( $held );
				}
				continue;
			}
			[ $keep, $spare, $short ] = $held ? self::trim( $held, $items[ $date ] ) : array( array(), array(), $items[ $date ] );
			if ( $held && ! $keep ) {
				// None of its held tickets fit its lines now: let them go, and count again as for an order that never held.
				self::drop( $held );
				$held  = null;
				$short = $items[ $date ];
			}
			$live = $held && ( null === $held->until_utc || $held->until_utc > $now );
			// A hold that hasn't run out has room for what it held. Anything more, or a hold that ran out, needs room now.
			$fits = $over || ( $live && ! $short ) || ! self::wrong( $row, $types, array( $order_id ) );
			if ( ! $fits && ! $live ) {
				$out[ $date ] = 'full';
				if ( $held ) {
					self::drop( $held );
				}
				continue;
			}
			if ( ! $fits ) {
				$short = array(); // It gets what it held. The rest is the owner's to decide.
			}
			$booked = array(
				'status'    => 'booked',
				'place_utc' => $now,
				'until_utc' => null,
				'seats'     => count( $keep ) + array_sum( array_column( $short, 2 ) ),
			);
			if ( $held ) {
				if ( ! Guests::update( $held->id, $booked, array( 'status' => 'held' ) ) ) {
					throw new \RuntimeException( 'busy' ); // Changed under us, which the lock should make impossible.
				}
				Store::set( $keep, 'valid', $pay );
				Store::set( $spare, 'cancelled' ); // It held more than it gets, as when some were refunded before it was paid.
				$guest_id = $held->id;
			} else {
				$guest = Guests::add(
					$who + $booked + array(
						'date_id'  => $row->id,
						'event_id' => $row->event_id,
						'source'   => 'order',
						'order_id' => $order_id,
					)
				);
				if ( ! $guest ) {
					throw new \RuntimeException( 'busy' );
				}
				$guest_id = $guest->id;
			}
			foreach ( $short as [ $item, $type, $count ] ) {
				Store::add( $guest_id, $order_id, $item, $row->id, $type, $count, 'valid', $pay );
			}
			$news[]       = $guest_id;
			$out[ $date ] = $fits ? 'issued' : 'short';
		}
		// Seats it held for dates it no longer has: paid, it won't let them go by itself.
		foreach ( array_diff_key( $mine, $want ) as $guests ) {
			foreach ( $guests as $guest ) {
				if ( 'held' === $guest->status ) {
					self::drop( $guest );
				}
			}
		}
		return $out;
	}

	/**
	 * Cancel tickets inside their events' locks: which ones is read again once the locks are had, and a ticket whose
	 * event isn't locked is left alone. Bookings that lose every ticket are cancelled, and told about once the locks are
	 * let go.
	 *
	 * @param int[]    $events Events.
	 * @param callable $pick   Gives the tickets to cancel, read inside the locks.
	 * @return int How many were cancelled.
	 * @throws \RuntimeException When a lock can't be had.
	 */
	private static function cancelling( array $events, callable $pick ): int {
		$events = array_values( array_unique( array_map( 'intval', $events ) ) );
		if ( ! $events ) {
			return 0;
		}
		$news  = array();
		$count = self::under(
			$events,
			static function () use ( $events, $pick, &$news ): int {
				$seats = array( 'valid', 'held' );
				$by    = array();
				foreach ( $pick() as $ticket ) {
					$guest = Guests::get( $ticket->guest_id );
					if ( $guest && in_array( $guest->event_id, $events, true ) && in_array( $ticket->status, $seats, true ) ) {
						$by[ $guest->id ][] = $ticket->id;
					}
				}
				$count = 0;
				foreach ( $by as $guest_id => $ids ) {
					$count += Store::set( $ids, 'cancelled' );
					$guest  = Guests::get( $guest_id );
					$left   = count( array_filter( Store::for_guest( $guest_id ), static fn( object $ticket ): bool => in_array( $ticket->status, $seats, true ) ) );
					if ( $left ) {
						Guests::update( $guest_id, array( 'seats' => $left ) );
					} elseif ( Guests::update( $guest_id, array( 'status' => 'cancelled' ), array( 'status' => $guest->status ) ) && 'booked' === $guest->status ) {
						$news[] = $guest_id;
					}
				}
				return $count;
			}
		);
		Places::forget();
		foreach ( $news as $id ) {
			$guest = Guests::get( $id );
			if ( $guest ) {
				do_action( 'ashbev_booking', $guest, 'cancelled' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- ours, explained in Booking.
			}
		}
		return $count;
	}

	/**
	 * Which of a held booking's tickets to issue for its order lines: for each line, as many as it asks for, oldest
	 * first. The rest are spare. A line that asks for more than it held is short of the rest.
	 *
	 * @param object $held  Booking.
	 * @param array  $items Order line, type and how many.
	 * @return array{0:int[],1:int[],2:array} Tickets to issue, spare ones, and the lines' tickets it didn't hold (order
	 *                                        line, type and how many).
	 */
	private static function trim( object $held, array $items ): array {
		$want = array();
		foreach ( $items as [ $item, , $count ] ) {
			$want[ $item ] = ( $want[ $item ] ?? 0 ) + $count;
		}
		$keep  = array();
		$spare = array();
		foreach ( Store::for_guest( $held->id ) as $ticket ) {
			if ( 'held' !== $ticket->status ) {
				continue;
			}
			if ( ( $want[ $ticket->item_id ] ?? 0 ) > 0 ) {
				$keep[] = $ticket->id;
				--$want[ $ticket->item_id ];
			} else {
				$spare[] = $ticket->id;
			}
		}
		return array( $keep, $spare, self::lacking( $items, $want ) );
	}

	/**
	 * "Issue tickets anyway" for a date an order has a booking on already: the tickets its lines ask for that it didn't
	 * get, because it was paid for more than it held when the date was full. Over capacity.
	 *
	 * @param int      $order_id Order.
	 * @param int      $date     Date.
	 * @param object[] $guests   The order's bookings for it.
	 * @param array    $items    Order line, type and how many.
	 * @param string   $pay      '' or 'door'.
	 * @return string issued, or already when it has them all.
	 */
	private static function top_up( int $order_id, int $date, array $guests, array $items, string $pay ): string {
		$booked = null;
		foreach ( $guests as $guest ) {
			$booked = 'booked' === $guest->status ? $guest : $booked;
		}
		if ( ! $booked ) {
			return 'already';
		}
		$want = array();
		foreach ( $items as [ $item, , $count ] ) {
			$want[ $item ] = ( $want[ $item ] ?? 0 ) + $count;
		}
		foreach ( Store::for_guest( $booked->id ) as $ticket ) {
			if ( 'valid' === $ticket->status && isset( $want[ $ticket->item_id ] ) ) {
				--$want[ $ticket->item_id ];
			}
		}
		$short = self::lacking( $items, $want );
		if ( ! $short ) {
			return 'already';
		}
		foreach ( $short as [ $item, $type, $count ] ) {
			Store::add( $booked->id, $order_id, $item, $date, $type, $count, 'valid', $pay );
		}
		Guests::update( $booked->id, array( 'seats' => $booked->seats + array_sum( array_column( $short, 2 ) ) ) );
		return 'issued';
	}

	/**
	 * What's still wanted of each order line.
	 *
	 * @param array          $items Order line, type and how many.
	 * @param array<int,int> $left  Order line => how many it still wants.
	 * @return array Order line, type and how many, for each line that still wants some.
	 */
	private static function lacking( array $items, array $left ): array {
		$out = array();
		foreach ( $items as [ $item, $type ] ) {
			$count = $left[ $item ] ?? 0;
			if ( $count > 0 ) {
				$out[]         = array( $item, $type, $count );
				$left[ $item ] = 0;
			}
		}
		return $out;
	}

	/**
	 * Let one held booking's seats go.
	 *
	 * @param object $guest Booking.
	 * @return bool Whether it was still held.
	 */
	private static function drop( object $guest ): bool {
		if ( ! Guests::update( $guest->id, array( 'status' => 'cancelled' ), array( 'status' => 'held' ) ) ) {
			return false;
		}
		$tickets = array_filter( Store::for_guest( $guest->id ), static fn( object $ticket ): bool => 'held' === $ticket->status );
		Store::set( array_column( $tickets, 'id' ), 'cancelled' );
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
