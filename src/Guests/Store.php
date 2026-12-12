<?php
/**
 * The guests table.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Tickets\Store as Tickets;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- this class is the only one that touches our own table. The name in each query is ours, and every value goes through prepare().

/**
 * One row for each booking. A group that comes together is one booking.
 */
final class Store {

	/**
	 * The table's name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ashbev_guests';
	}

	/**
	 * Make the table, or bring it up to date.
	 */
	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			date_id bigint(20) unsigned NOT NULL,
			event_id bigint(20) unsigned NOT NULL,
			name varchar(191) NOT NULL,
			email varchar(191) NOT NULL,
			seats smallint(5) unsigned NOT NULL DEFAULT 1,
			status varchar(20) NOT NULL DEFAULT 'booked',
			source varchar(20) NOT NULL DEFAULT 'form',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			answer text NULL,
			token char(32) NOT NULL,
			place_utc datetime NULL,
			until_utc datetime NULL,
			checked_utc datetime NULL,
			reminded_for varchar(16) NOT NULL DEFAULT '',
			created_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY date_status (date_id,status),
			KEY event_id (event_id),
			KEY email (email),
			KEY order_id (order_id)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * One booking, or null.
	 *
	 * @param int $id Booking.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
		return $row ? self::row( $row ) : null;
	}

	/**
	 * The booking a private link opens, or null.
	 *
	 * @param string $token From the link.
	 */
	public static function by_token( string $token ): ?object {
		global $wpdb;
		if ( ! preg_match( '/^[0-9a-f]{32}$/', $token ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token = %s', $token ) );
		return $row ? self::row( $row ) : null;
	}

	/**
	 * Someone's booking for a date that isn't cancelled, or null.
	 *
	 * @param int    $date_id Date.
	 * @param string $email   Email.
	 */
	public static function find( int $date_id, string $email ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE date_id = %d AND email = %s AND status != 'cancelled' LIMIT 1", $date_id, $email ) );
		return $row ? self::row( $row ) : null;
	}

	/**
	 * Everyone coming to a date, by name, then everyone waiting, in line.
	 *
	 * @param int    $date_id Date.
	 * @param string $search  Part of a name or email.
	 * @return object[]
	 */
	public static function for_date( int $date_id, string $search = '' ): array {
		global $wpdb;
		$sql    = $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE date_id = %d AND status != 'cancelled'", $date_id );
		$search = trim( $search );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$sql .= $wpdb->prepare( ' AND (name LIKE %s OR email LIKE %s)', $like, $like );
		}
		return array_map( array( self::class, 'row' ), $wpdb->get_results( $sql . " ORDER BY status = 'waiting', IF(status = 'waiting', '', name), id" ) );
	}

	/**
	 * Every booking some orders made, any status, oldest first.
	 *
	 * @param int[] $order_ids Orders.
	 * @return object[]
	 */
	public static function for_orders( array $order_ids ): array {
		global $wpdb;
		$order_ids = array_values( array_filter( array_unique( array_map( 'intval', $order_ids ) ), static fn( int $id ): bool => $id > 0 ) );
		if ( ! $order_ids ) {
			return array();
		}
		return array_map( array( self::class, 'row' ), $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE order_id IN (' . implode( ',', $order_ids ) . ') ORDER BY id' ) );
	}

	/**
	 * The line for a date, front first.
	 *
	 * @param int $date_id Date.
	 * @return object[]
	 */
	public static function line( int $date_id ): array {
		global $wpdb;
		return array_map( array( self::class, 'row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE date_id = %d AND status = 'waiting' ORDER BY id", $date_id ) ) );
	}

	/**
	 * How many people each date has.
	 *
	 * @param int[] $date_ids Dates.
	 * @return array<int,array{booked:int,waiting:int,bookings:int}> People with a place, people waiting, and bookings.
	 */
	public static function seats( array $date_ids ): array {
		global $wpdb;
		$date_ids = array_values( array_unique( array_map( 'intval', $date_ids ) ) );
		$none     = array(
			'booked'   => 0,
			'waiting'  => 0,
			'bookings' => 0,
		);
		$out      = array_fill_keys( $date_ids, $none );
		if ( $date_ids ) {
			// Bookings take up places, and so do orders waiting to be paid ("held") until their hold runs out, if it does.
			// A hold that has run out frees its places by itself, so no job has to.
			$seated = $wpdb->prepare( "status = 'booked' OR ( status = 'held' AND ( until_utc IS NULL OR until_utc > %s ) )", self::utc() );
			$rows   = $wpdb->get_results( "SELECT date_id, SUM(IF({$seated}, seats, 0)) booked, SUM(IF(status = 'waiting', seats, 0)) waiting, COUNT(*) bookings FROM " . self::table() . " WHERE status != 'cancelled' AND date_id IN (" . implode( ',', $date_ids ) . ') GROUP BY date_id' );
			foreach ( $rows as $row ) {
				$out[ (int) $row->date_id ] = array(
					'booked'   => (int) $row->booked,
					'waiting'  => (int) $row->waiting,
					'bookings' => (int) $row->bookings,
				);
			}
		}
		return $out;
	}

	/**
	 * How many seats each date has held for orders waiting to be paid, leaving out holds that have run out.
	 *
	 * @param int[] $date_ids Dates.
	 * @return array<int,int>
	 */
	public static function paying( array $date_ids ): array {
		global $wpdb;
		$date_ids = array_values( array_filter( array_unique( array_map( 'intval', $date_ids ) ) ) );
		$out      = array_fill_keys( $date_ids, 0 );
		if ( $date_ids ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT date_id, SUM(seats) n FROM ' . self::table() . " WHERE status = 'held' AND ( until_utc IS NULL OR until_utc > %s ) AND date_id IN (" . implode( ',', $date_ids ) . ') GROUP BY date_id', self::utc() ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row->date_id ] = (int) $row->n;
			}
		}
		return $out;
	}

	/**
	 * Is this booking an order's, waiting to be paid, whose hold hasn't run out?
	 *
	 * @param object $guest Booking.
	 */
	public static function paying_for( object $guest ): bool {
		return 'held' === $guest->status && ( null === $guest->until_utc || $guest->until_utc > self::utc() );
	}

	/**
	 * Which of an event's dates are on and have bookings.
	 *
	 * @param int  $event_id Event.
	 * @param bool $coming   Only the ones that haven't ended.
	 * @return array<int,int> Bookings, by date.
	 */
	public static function dates( int $event_id, bool $coming = false ): array {
		global $wpdb;
		$sql = $wpdb->prepare( 'SELECT g.date_id, COUNT(*) n FROM ' . self::table() . ' g JOIN ' . Dates::table() . " d ON d.id = g.date_id WHERE g.event_id = %d AND g.status != 'cancelled' AND d.status = 'on'", $event_id );
		if ( $coming ) {
			$sql .= $wpdb->prepare( ' AND d.end_utc >= %s', self::utc() );
		}
		$out = array();
		foreach ( $wpdb->get_results( $sql . ' GROUP BY g.date_id' ) as $row ) {
			$out[ (int) $row->date_id ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * How many bookings an event's upcoming dates have.
	 *
	 * @param int $event_id Event.
	 */
	public static function upcoming( int $event_id ): int {
		return array_sum( self::dates( $event_id, true ) );
	}

	/**
	 * Bookings due a reminder: with a place, for a date that's on, of a published event, starting in the window, that
	 * got their place before $placed and haven't been reminded about that day.
	 *
	 * @param string $from   UTC, not including.
	 * @param string $to     UTC, including.
	 * @param string $placed UTC.
	 * @return object[] id, reminded_for and start_local.
	 */
	public static function due( string $from, string $to, string $placed ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT g.id, g.reminded_for, d.start_local FROM ' . self::table() . ' g JOIN ' . Dates::table() . " d ON d.id = g.date_id JOIN {$wpdb->posts} p ON p.ID = g.event_id
				WHERE g.status = 'booked' AND d.status = 'on' AND p.post_status = 'publish' AND d.start_utc > %s AND d.start_utc <= %s AND g.place_utc <= %s
				AND LEFT(g.reminded_for, 10) != LEFT(d.start_local, 10) ORDER BY g.id LIMIT 1000",
				$from,
				$to,
				$placed
			)
		);
	}

	/**
	 * Note that a booking was reminded about a date, if nobody else just did.
	 *
	 * @param int    $id    Booking.
	 * @param string $was   What reminded_for was.
	 * @param string $start The date's start_local.
	 */
	public static function reminded( int $id, string $was, string $start ): bool {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET reminded_for = %s WHERE id = %d AND reminded_for = %s', $start, $id, $was ) );
	}

	/**
	 * Every booking made with an email, oldest first, with when its date starts.
	 *
	 * @param string $email  Email.
	 * @param int    $most   How many.
	 * @param int    $offset After how many.
	 * @return object[]
	 */
	public static function for_email( string $email, int $most, int $offset = 0 ): array {
		global $wpdb;
		return array_map( array( self::class, 'row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT g.*, d.start_local FROM ' . self::table() . ' g LEFT JOIN ' . Dates::table() . ' d ON d.id = g.date_id WHERE g.email = %s ORDER BY g.id LIMIT %d OFFSET %d', strtolower( trim( $email ) ), $most, $offset ) ) );
	}

	/**
	 * Bookings for dates that ended before a time. A booking whose date is gone counts from when it was made.
	 *
	 * @param string $before UTC.
	 * @param int    $most   How many.
	 * @return int[]
	 */
	public static function old( string $before, int $most ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT g.id FROM ' . self::table() . ' g LEFT JOIN ' . Dates::table() . ' d ON d.id = g.date_id WHERE d.end_utc < %s OR ( d.id IS NULL AND g.created_utc < %s ) ORDER BY g.id LIMIT %d', $before, $before, $most ) ) );
	}

	/**
	 * Remove these bookings for good, with their tickets.
	 *
	 * @param int[] $ids Bookings.
	 */
	public static function remove( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return 0;
		}
		Places::forget();
		Tickets::remove_for( $ids );
		return (int) $wpdb->query( 'DELETE FROM ' . self::table() . ' WHERE id IN (' . implode( ',', $ids ) . ')' );
	}

	/**
	 * Add a booking.
	 *
	 * @param array $columns Columns.
	 */
	public static function add( array $columns ): ?object {
		global $wpdb;
		Places::forget();
		$columns += array(
			'token'       => bin2hex( random_bytes( 16 ) ),
			'created_utc' => self::utc(),
		);
		return $wpdb->insert( self::table(), $columns ) ? self::get( (int) $wpdb->insert_id ) : null;
	}

	/**
	 * Change a booking, if it's still as expected.
	 *
	 * @param int   $id    Booking.
	 * @param array $set   New columns.
	 * @param array $where What else must be true.
	 */
	public static function update( int $id, array $set, array $where = array() ): bool {
		global $wpdb;
		Places::forget();
		return (bool) $wpdb->update( self::table(), $set, array( 'id' => $id ) + $where );
	}

	/**
	 * Mark a booking as here, if it isn't yet.
	 *
	 * @param int $id Booking.
	 */
	public static function check_in( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET checked_utc = %s WHERE id = %d AND status = 'booked' AND checked_utc IS NULL", self::utc(), $id ) );
	}

	/**
	 * Remove bookings for good, with their tickets.
	 *
	 * @param string $column 'id', 'date_id' or 'event_id'.
	 * @param int    $value  Which.
	 */
	public static function delete( string $column, int $value ): void {
		global $wpdb;
		Places::forget();
		if ( ! in_array( $column, array( 'id', 'date_id', 'event_id' ), true ) ) {
			return;
		}
		// Their email rows and tickets first: if this dies part way, the bookings are still there to find them by.
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . " WHERE {$column} = %d", $value ) ) );
		\Ashbi\Events\Mail\Queue::forget( $ids );
		Tickets::remove_for( $ids );
		$wpdb->delete( self::table(), array( $column => $value ) );
	}

	/**
	 * The time now, for the database.
	 */
	public static function utc(): string {
		return gmdate( 'Y-m-d H:i:s', Sync::now() );
	}

	/**
	 * Tidy a row from the database.
	 *
	 * @param object $row Row.
	 */
	private static function row( object $row ): object {
		foreach ( array( 'id', 'date_id', 'event_id', 'seats', 'order_id' ) as $key ) {
			$row->$key = (int) $row->$key;
		}
		$row->answer = (string) $row->answer;
		return $row;
	}
}
