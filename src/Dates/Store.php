<?php
/**
 * The dates table.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Dates;

use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- this class is the only one that touches our own table. The name in each query is ours, and every value goes through prepare().

/**
 * One row for each date an event happens. A row's ID never changes.
 */
final class Store {

	/**
	 * Every status but the bin.
	 */
	public const STATUSES = array( 'publish', 'draft', 'pending', 'future', 'private' );

	/**
	 * How many dates each event has, as far as this visit knows.
	 *
	 * @var array<int,int>
	 */
	private static array $counted = array();

	/**
	 * Events of the dates find() gave last, so a list asks how many dates they have once, not once a row.
	 *
	 * @var int[]
	 */
	private static array $listed = array();

	/**
	 * The table's name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ashbev_dates';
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
			event_id bigint(20) unsigned NOT NULL,
			slot char(16) NOT NULL,
			start_local char(16) NOT NULL,
			end_local char(16) NOT NULL,
			start_utc datetime NOT NULL,
			end_utc datetime NOT NULL,
			all_day tinyint(1) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'on',
			overrides longtext NULL,
			updated_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_slot (event_id,slot),
			KEY start_utc (start_utc),
			KEY end_utc (end_utc)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Dates to show, soonest first. With 'past', the ones that have ended, latest first.
	 *
	 * @param array $args from and to (UTC, 'Y-m-d H:i:s'), category (slugs, comma between), search, event_id, past,
	 *                    any_status, status (a list), guests (only dates people sign up for or buy tickets for, or that have guests),
	 *                    limit, offset.
	 * @return object[]
	 */
	public static function find( array $args ): array {
		global $wpdb;
		$order = ! empty( $args['past'] ) ? 'DESC' : 'ASC';
		$sql   = 'SELECT d.*' . self::matching( $args ) . " ORDER BY d.start_utc {$order}, d.id {$order}";
		if ( isset( $args['limit'] ) ) {
			$sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', max( 0, (int) $args['limit'] ), max( 0, (int) ( $args['offset'] ?? 0 ) ) );
		}
		$rows         = array_map( array( self::class, 'row' ), $wpdb->get_results( $sql ) );
		self::$listed = array_values( array_unique( array_column( $rows, 'event_id' ) ) );
		_prime_post_caches( self::$listed );
		return $rows;
	}

	/**
	 * How many dates an event has, whenever they are.
	 *
	 * @param int $event_id Event.
	 */
	public static function how_many( int $event_id ): int {
		global $wpdb;
		if ( ! isset( self::$counted[ $event_id ] ) ) {
			$ids = array_values( array_unique( array_merge( array( $event_id ), array_diff( self::$listed, array_keys( self::$counted ) ) ) ) );
			foreach ( $ids as $id ) {
				self::$counted[ $id ] = 0;
			}
			$found = $wpdb->get_results( $wpdb->prepare( 'SELECT event_id, COUNT(*) n FROM ' . self::table() . ' WHERE event_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY event_id', $ids ) );
			foreach ( $found as $row ) {
				self::$counted[ (int) $row->event_id ] = (int) $row->n;
			}
		}
		return self::$counted[ $event_id ];
	}

	/**
	 * How many dates find() would give without a limit.
	 *
	 * @param array $args As find().
	 */
	public static function count( array $args ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*)' . self::matching( $args ) );
	}

	/**
	 * The part of the query that says which dates.
	 *
	 * @param array $args As find().
	 */
	private static function matching( array $args ): string {
		global $wpdb;
		$table = self::table();
		$where = array( $wpdb->prepare( 'p.post_type = %s', Type::POST ) );

		if ( empty( $args['any_status'] ) && empty( $args['status'] ) ) {
			$where[] = "p.post_status = 'publish' AND p.post_password = ''";
		} elseif ( empty( $args['status'] ) ) {
			$args['status'] = self::STATUSES;
		}
		if ( ! empty( $args['status'] ) ) {
			$where[] = $wpdb->prepare( 'p.post_status IN (' . implode( ',', array_fill( 0, count( $args['status'] ), '%s' ) ) . ')', $args['status'] );
		}

		if ( isset( $args['from'] ) ) {
			$where[] = $wpdb->prepare( 'd.end_utc >= %s', $args['from'] );
		}
		if ( isset( $args['to'] ) ) {
			$where[] = $wpdb->prepare( 'd.start_utc < %s', $args['to'] );
		}
		if ( ! isset( $args['from'] ) && ! isset( $args['to'] ) ) {
			$where[] = $wpdb->prepare( ! empty( $args['past'] ) ? 'd.end_utc < %s' : 'd.end_utc >= %s', gmdate( 'Y-m-d H:i:s', Sync::now() ) );
		}

		if ( ! empty( $args['guests'] ) ) {
			$where[] = $wpdb->prepare(
				"(d.event_id IN (SELECT pm.post_id FROM {$wpdb->postmeta} pm WHERE pm.meta_key = %s AND pm.meta_value IN ('rsvp','tickets')) OR d.id IN (SELECT g.date_id FROM " . Guests::table() . " g WHERE g.status != 'cancelled'))",
				Fields::META . 'join'
			);
		}

		if ( ! empty( $args['event_id'] ) ) {
			$where[] = $wpdb->prepare( 'd.event_id = %d', $args['event_id'] );
		}

		$slugs = array_filter( array_map( 'sanitize_title', explode( ',', (string) ( $args['category'] ?? '' ) ) ) );
		if ( $slugs ) {
			$terms = array( 0 ); // So an unknown category finds nothing.
			foreach ( $slugs as $slug ) {
				$term = get_term_by( 'slug', $slug, Type::CATEGORY );
				if ( $term ) {
					$terms = array_merge( $terms, array( $term->term_id ), get_term_children( $term->term_id, Type::CATEGORY ) );
				}
			}
			$where[] = $wpdb->prepare(
				"d.event_id IN (SELECT tr.object_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tt.term_id IN (" . implode( ',', array_map( 'intval', $terms ) ) . '))',
				Type::CATEGORY
			);
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = $wpdb->prepare(
				"(p.post_title LIKE %s OR p.post_content LIKE %s OR d.event_id IN (SELECT pm.post_id FROM {$wpdb->postmeta} pm WHERE pm.meta_key IN (%s, %s) AND pm.meta_value LIKE %s))",
				$like,
				$like,
				Fields::META . 'place',
				Fields::META . 'address',
				$like
			);
		}

		return " FROM {$table} d JOIN {$wpdb->posts} p ON p.ID = d.event_id WHERE " . implode( ' AND ', $where );
	}

	/**
	 * One date, or null.
	 *
	 * @param int $id Date.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
		return $row ? self::row( $row ) : null;
	}

	/**
	 * Every date of one event, past and future.
	 *
	 * @param int $event_id Event.
	 * @return object[]
	 */
	public static function rows( int $event_id ): array {
		global $wpdb;
		return array_map( array( self::class, 'row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE event_id = %d ORDER BY start_local, id', $event_id ) ) );
	}

	/**
	 * Every date there is, a few hundred at a time.
	 */
	public static function every(): \Generator {
		global $wpdb;
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id > %d ORDER BY id LIMIT 500', $last ) );
			foreach ( $rows as $row ) {
				$last = (int) $row->id;
				yield self::row( $row );
			}
		} while ( $rows );
	}

	/**
	 * Give one date its own time or place. An empty list puts it back to normal.
	 *
	 * @param int   $id        Date.
	 * @param array $overrides Any of start and end ('Y-m-d H:i'), place, address, capacity (0 for no limit)
	 *                         and pinned (kept when the event moved).
	 */
	public static function edit_date( int $id, array $overrides ): bool {
		$row  = self::get( $id );
		$when = $row ? Fields::schedule( $row->event_id ) : null;
		if ( ! $when ) {
			return false;
		}
		$overrides = array_map( 'strval', array_intersect_key( $overrides, array_flip( array( 'start', 'end', 'place', 'address', 'capacity', 'pinned' ) ) ) );
		self::update( $row, array( 'overrides' => $overrides ? wp_json_encode( $overrides ) : null ) + Sync::times( $row->slot, $when, $overrides ) );
		return true;
	}

	/**
	 * Cancel a date, or put it back on.
	 *
	 * @param int    $id     Date.
	 * @param string $status 'on' or 'cancelled'.
	 */
	public static function set_status( int $id, string $status ): bool {
		$row = self::get( $id );
		if ( ! $row || ! in_array( $status, array( 'on', 'cancelled' ), true ) ) {
			return false;
		}
		self::update( $row, array( 'status' => $status ) );
		return true;
	}

	/**
	 * Make several changes at once: much faster, and all of them happen or none do.
	 *
	 * @param callable $work The changes.
	 */
	public static function together( callable $work ): void {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		try {
			$work();
			$wpdb->query( 'COMMIT' );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
	}

	/**
	 * Add a date. Does nothing if the event already has one at that time.
	 *
	 * @param int   $event_id Event.
	 * @param array $columns  slot, and the columns from Sync::times().
	 */
	public static function add( int $event_id, array $columns ): void {
		global $wpdb;
		self::$counted = array();
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (event_id, slot, start_local, end_local, start_utc, end_utc, all_day, updated_utc) VALUES (%d, %s, %s, %s, %s, %s, %d, %s)',
				$event_id,
				$columns['slot'],
				$columns['start_local'],
				$columns['end_local'],
				$columns['start_utc'],
				$columns['end_utc'],
				$columns['all_day'],
				gmdate( 'Y-m-d H:i:s', Sync::now() )
			)
		);
	}

	/**
	 * Change a date, if there's anything to change.
	 *
	 * @param object $row The date as it was.
	 * @param array  $set New columns.
	 */
	public static function update( object $row, array $set ): void {
		global $wpdb;
		$changed = array();
		foreach ( $set as $key => $value ) {
			$old = 'overrides' === $key ? ( $row->overrides_raw ) : $row->$key;
			if ( 'all_day' === $key ? (bool) $old !== (bool) $value : $old !== $value ) {
				$changed[ $key ] = $value;
			}
		}
		if ( $changed ) {
			$wpdb->update( self::table(), $changed + array( 'updated_utc' => gmdate( 'Y-m-d H:i:s', Sync::now() ) ), array( 'id' => $row->id ) );
		}
	}

	/**
	 * Remove one date.
	 *
	 * @param int $id Date.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		self::$counted = array();
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		\Ashbi\Events\Guests\Store::delete( 'date_id', $id ); // Only cancelled bookings: a date with any others is kept.
	}

	/**
	 * Remove an event's dates.
	 *
	 * @param int $event_id Event.
	 */
	public static function delete_event( int $event_id ): void {
		global $wpdb;
		self::$counted = array();
		$wpdb->delete( self::table(), array( 'event_id' => $event_id ) );
	}

	/**
	 * Tidy a row from the database.
	 *
	 * @param object $row Row.
	 */
	private static function row( object $row ): object {
		$row->id            = (int) $row->id;
		$row->event_id      = (int) $row->event_id;
		$row->all_day       = (bool) $row->all_day;
		$row->overrides_raw = $row->overrides;
		$overrides          = json_decode( (string) $row->overrides, true );
		$row->overrides     = is_array( $overrides ) ? $overrides : array();
		return $row;
	}
}
