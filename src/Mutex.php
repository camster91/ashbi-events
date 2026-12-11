<?php
/**
 * A short-lived lock so two requests cannot change the same event at once.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

defined( 'ABSPATH' ) || exit;

/**
 * One options row per held key, created with INSERT IGNORE (atomic on the unique option_name).
 * The value is "<unix time>:<token>"; only the holder's token can release it, and a row older
 * than its TTL (a crashed request) can be reclaimed.
 */
final class Mutex {

	private const PREFIX = '_ashbev_mutex_';

	/**
	 * Tokens held by this request, by key.
	 *
	 * @var array<string,string>
	 */
	private static array $held = array();

	/**
	 * Option name for a key. Keys are reduced to a-z, 0-9 and dashes.
	 *
	 * @param string $key Key, e.g. "event-42".
	 */
	public static function name( string $key ): string {
		return self::PREFIX . substr( (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( $key ) ), 0, 100 );
	}

	/**
	 * Take the lock, waiting up to $wait_ms for another holder to finish.
	 *
	 * @param string $key     Key.
	 * @param int    $ttl     Seconds after which an abandoned lock may be reclaimed.
	 * @param int    $wait_ms How long to keep trying.
	 */
	public static function acquire( string $key, int $ttl = 30, int $wait_ms = 2000 ): bool {
		global $wpdb;
		$name     = self::name( $key );
		$deadline = microtime( true ) + max( 0, $wait_ms ) / 1000;

		do {
			$token = time() . ':' . bin2hex( random_bytes( 8 ) );
			// Under load the database may refuse with "Deadlock found". That is just "not yet": try again, quietly.
			$quiet = $wpdb->suppress_errors( true );
			$rows  = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock.
				$wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $token )
			);
			$wpdb->suppress_errors( $quiet );
			if ( 1 === (int) $rows ) {
				self::$held[ $name ] = $token;
				wp_cache_delete( $name, 'options' );
				return true;
			}

			$current = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock.
				$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
			);
			if ( null !== $current && time() - (int) strtok( (string) $current, ':' ) > $ttl ) {
				// Abandoned: remove exactly that row (someone else may reclaim it first) and try again now.
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock.
					$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $current )
				);
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			usleep( 50000 );
		} while ( true );
	}

	/**
	 * Remove rows left behind by crashed requests (older than $older_than seconds). Every caller's TTL is far
	 * shorter, so such a row could be reclaimed by its next caller anyway; this stops them piling up when
	 * that key is never used again. Each delete matches the exact value read, so a row reclaimed meanwhile stays.
	 *
	 * @param int $older_than Seconds.
	 * @param int $limit      Rows to look at.
	 * @return int Rows removed.
	 */
	public static function prune( int $older_than = HOUR_IN_SECONDS, int $limit = 500 ): int {
		global $wpdb;
		$rows    = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock rows, hourly.
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d",
				$wpdb->esc_like( self::PREFIX ) . '%',
				max( 1, $limit )
			)
		);
		$removed = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$taken = (int) strtok( (string) $row->option_value, ':' );
			if ( isset( self::$held[ (string) $row->option_name ] ) || time() - $taken <= max( 60, $older_than ) ) {
				continue;
			}
			$removed += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lock row.
				$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", (string) $row->option_name, (string) $row->option_value )
			);
			wp_cache_delete( (string) $row->option_name, 'options' );
		}
		return $removed;
	}

	/**
	 * Release a lock this request holds. Does nothing for a lock held by someone else.
	 *
	 * @param string $key Key.
	 */
	public static function release( string $key ): void {
		global $wpdb;
		$name = self::name( $key );
		if ( ! isset( self::$held[ $name ] ) ) {
			return;
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock.
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, self::$held[ $name ] )
		);
		unset( self::$held[ $name ] );
		wp_cache_delete( $name, 'options' );
	}
}
