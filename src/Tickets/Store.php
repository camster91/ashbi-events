<?php
/**
 * The tickets table.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- this class is the only one that touches our own table. The name in each query is ours, and every value goes through prepare().

/**
 * One row for each seat sold. Each belongs to a booking (a guest row) and an order line. Needs no WooCommerce, so
 * sold tickets still check in without it.
 */
final class Store {

	/**
	 * The table's name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ashbev_tickets';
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
			guest_id bigint(20) unsigned NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			item_id bigint(20) unsigned NOT NULL DEFAULT 0,
			date_id bigint(20) unsigned NOT NULL,
			type varchar(32) NOT NULL DEFAULT '',
			token char(32) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'held',
			pay varchar(10) NOT NULL DEFAULT '',
			checked_utc datetime NULL,
			created_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY guest_id (guest_id),
			KEY order_id (order_id),
			KEY date_status (date_id,status)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Add tickets, one a seat: held, unless said otherwise.
	 *
	 * @param int    $guest_id The booking.
	 * @param int    $order_id The order.
	 * @param int    $item_id  The order line.
	 * @param int    $date_id  The date.
	 * @param string $type     The ticket type's id.
	 * @param int    $count    How many.
	 * @param string $status   'held' or 'valid'.
	 * @param string $pay      '' or 'door' (pay at the door).
	 * @return int[] The new tickets.
	 */
	public static function add( int $guest_id, int $order_id, int $item_id, int $date_id, string $type, int $count, string $status = 'held', string $pay = '' ): array {
		global $wpdb;
		$ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$made = $wpdb->insert(
				self::table(),
				array(
					'guest_id'    => $guest_id,
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'date_id'     => $date_id,
					'type'        => $type,
					'token'       => bin2hex( random_bytes( 16 ) ),
					'status'      => 'valid' === $status ? 'valid' : 'held',
					'pay'         => 'door' === $pay ? 'door' : '',
					'created_utc' => Guests::utc(),
				),
				array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( $made ) {
				$ids[] = (int) $wpdb->insert_id;
			}
		}
		return $ids;
	}

	/**
	 * One ticket, or null.
	 *
	 * @param int $id Ticket.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
		return $row ? self::row( $row ) : null;
	}

	/**
	 * The ticket a private link opens, or null.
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
	 * A booking's tickets, oldest first.
	 *
	 * @param int $guest_id Booking.
	 * @return object[]
	 */
	public static function for_guest( int $guest_id ): array {
		global $wpdb;
		return array_map( array( self::class, 'row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE guest_id = %d ORDER BY id', $guest_id ) ) );
	}

	/**
	 * Several bookings' tickets, oldest first, by booking. A booking with none isn't there.
	 *
	 * @param int[] $guest_ids Bookings.
	 * @return array<int,object[]>
	 */
	public static function for_guests( array $guest_ids ): array {
		global $wpdb;
		$guest_ids = self::ids( $guest_ids );
		$out       = array();
		if ( ! $guest_ids ) {
			return $out;
		}
		foreach ( $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' WHERE guest_id IN (' . implode( ',', $guest_ids ) . ') ORDER BY id' ) as $row ) {
			$row                      = self::row( $row );
			$out[ $row->guest_id ][] = $row;
		}
		return $out;
	}

	/**
	 * An order's tickets, oldest first.
	 *
	 * @param int $order_id Order.
	 * @return object[]
	 */
	public static function for_order( int $order_id ): array {
		global $wpdb;
		return array_map( array( self::class, 'row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id', $order_id ) ) );
	}

	/**
	 * Change tickets' status, and how they're paid for if given.
	 *
	 * @param int[]       $ids    Tickets.
	 * @param string      $status 'held', 'valid' or 'cancelled'.
	 * @param string|null $pay    '' or 'door' (pay at the door). Null leaves it.
	 * @return int How many changed.
	 */
	public static function set( array $ids, string $status, ?string $pay = null ): int {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids || ! in_array( $status, array( 'held', 'valid', 'cancelled' ), true ) ) {
			return 0;
		}
		$sql = $wpdb->prepare( 'UPDATE ' . self::table() . ' SET status = %s', $status );
		if ( null !== $pay ) {
			$sql .= $wpdb->prepare( ', pay = %s', 'door' === $pay ? 'door' : '' );
		}
		return (int) $wpdb->query( $sql . ' WHERE id IN (' . implode( ',', $ids ) . ')' );
	}

	/**
	 * An order's tickets are paid for now: none is "pay at the door" any more.
	 *
	 * @param int $order_id Order.
	 * @return int How many changed.
	 */
	public static function paid( int $order_id ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET pay = '' WHERE order_id = %d AND pay = 'door'", $order_id ) );
	}

	/**
	 * Mark a valid ticket as here, or as not here after all. Each happens once.
	 *
	 * @param int  $id Ticket.
	 * @param bool $in Here, or not.
	 */
	public static function check_in( int $id, bool $in = true ): bool {
		global $wpdb;
		$sql = $in
			? $wpdb->prepare( 'UPDATE ' . self::table() . " SET checked_utc = %s WHERE id = %d AND status = 'valid' AND checked_utc IS NULL", Guests::utc(), $id )
			: $wpdb->prepare( 'UPDATE ' . self::table() . " SET checked_utc = NULL WHERE id = %d AND status = 'valid' AND checked_utc IS NOT NULL", $id );
		return (bool) $wpdb->query( $sql );
	}

	/**
	 * Tickets that take a seat on a date, by type: valid ones, and held ones whose hold hasn't run out.
	 *
	 * @param int $date_id Date.
	 * @return array<string,int>
	 */
	public static function sold( int $date_id ): array {
		return self::sold_on( array( $date_id ) )[ $date_id ];
	}

	/**
	 * The same for several dates at once, by date.
	 *
	 * @param int[] $date_ids Dates.
	 * @return array<int,array<string,int>>
	 */
	public static function sold_on( array $date_ids ): array {
		global $wpdb;
		$date_ids = array_values( array_unique( array_map( 'intval', $date_ids ) ) );
		$out      = array_fill_keys( $date_ids, array() );
		if ( ! $date_ids ) {
			return $out;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.date_id, t.type, COUNT(*) n FROM ' . self::table() . ' t JOIN ' . Guests::table() . " g ON g.id = t.guest_id
				WHERE t.date_id IN (" . implode( ',', $date_ids ) . ") AND ( t.status = 'valid' OR ( t.status = 'held' AND g.status != 'cancelled' AND ( g.until_utc IS NULL OR g.until_utc > %s ) ) )
				GROUP BY t.date_id, t.type ORDER BY t.date_id, t.type",
				Guests::utc()
			)
		);
		foreach ( $rows as $row ) {
			$out[ (int) $row->date_id ][ (string) $row->type ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Remove bookings' tickets for good.
	 *
	 * @param int[] $guest_ids Bookings.
	 */
	public static function remove_for( array $guest_ids ): void {
		global $wpdb;
		$guest_ids = self::ids( $guest_ids );
		if ( $guest_ids ) {
			$wpdb->query( 'DELETE FROM ' . self::table() . ' WHERE guest_id IN (' . implode( ',', $guest_ids ) . ')' );
		}
	}

	/**
	 * Whole, positive, different numbers.
	 *
	 * @param array $ids Numbers.
	 * @return int[]
	 */
	private static function ids( array $ids ): array {
		return array_values( array_filter( array_unique( array_map( 'intval', $ids ) ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Tidy a row from the database.
	 *
	 * @param object $row Row.
	 */
	private static function row( object $row ): object {
		foreach ( array( 'id', 'guest_id', 'order_id', 'item_id', 'date_id' ) as $key ) {
			$row->$key = (int) $row->$key;
		}
		return $row;
	}
}
