<?php
/**
 * Brings events in.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Import;

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Mutex;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a file, remembers what's in it while its owner looks, then adds it a few at a time, as drafts.
 */
final class Importer {

	public const MAX_BYTES = 2 * MB_IN_BYTES;

	private const MAX_EVENTS = 500;

	private const AT_ONCE = 25;

	/**
	 * Says where an event came from, so it's never added twice.
	 */
	private const KEY = 'ashbev_import_key';

	/**
	 * Holds what's been read, for one person.
	 */
	private const KEPT = 'ashbev_import_';

	/**
	 * Read a file. Nothing is saved.
	 *
	 * @param string $file   What's in it.
	 * @param bool   $coming Leave out events that are over.
	 * @return array{items:array<int,array>,warnings:string[]}|\WP_Error
	 */
	public static function read( string $file, bool $coming = false ): array|\WP_Error {
		if ( strlen( $file ) > self::MAX_BYTES ) {
			return new \WP_Error( 'big', __( 'That file is over 2 MB. Export fewer events, such as one year at a time, then try again.', 'ashbi-events' ) );
		}
		if ( '' === trim( $file ) ) {
			return new \WP_Error( 'empty', __( 'That file is empty. Export your events again, then try that file.', 'ashbi-events' ) );
		}
		if ( str_starts_with( $file, 'PK' ) ) {
			return new \WP_Error( 'workbook', __( 'We can\'t read Excel workbooks. In Excel, choose Save As, pick CSV, then upload that file.', 'ashbi-events' ) );
		}
		$read = stripos( substr( $file, 0, 1000 ), 'BEGIN:VCALENDAR' ) !== false
			? IcsReader::read( $file, wp_timezone() )
			: CsvReader::read( $file, 1 === preg_match( '/^[^FMmn]*[jd]/', (string) get_option( 'date_format' ) ) );
		if ( ! $read['items'] ) {
			return new \WP_Error( 'none', $read['warnings'] ? implode( ' ', array_slice( $read['warnings'], 0, 5 ) ) : __( 'We found no events in that file. Check it\'s a calendar file (.ics) or a spreadsheet saved as CSV.', 'ashbi-events' ) );
		}
		return self::within( $read, $coming );
	}

	/**
	 * Leave out old events if asked, then check there aren't too many.
	 *
	 * @param array $read   What was read.
	 * @param bool  $coming Leave out events that are over.
	 * @return array|\WP_Error
	 */
	public static function within( array $read, bool $coming ): array|\WP_Error {
		if ( $coming ) {
			$read['items'] = self::coming( $read['items'] );
			if ( ! $read['items'] ) {
				return new \WP_Error( 'over', __( 'Every event there is over. To bring them in anyway, untick "Leave out events that are over".', 'ashbi-events' ) );
			}
		}
		if ( count( $read['items'] ) > self::MAX_EVENTS ) {
			return new \WP_Error( 'many', __( 'That\'s more than 500 events. Export fewer, such as one year at a time, then try again.', 'ashbi-events' ) );
		}
		return $read;
	}

	/**
	 * Only the events that aren't over.
	 *
	 * @param array $items Events.
	 */
	public static function coming( array $items ): array {
		$today = wp_date( 'Y-m-d', Sync::now() );
		return array_values(
			array_filter(
				$items,
				static function ( array $item ) use ( $today ): bool {
					$rule = $item['rule'] ?? array();
					switch ( $rule['freq'] ?? 'none' ) {
						case 'none':
							return substr( max( $item['start'], $item['end'] ), 0, 10 ) >= $today;
						case 'list':
							return max( array_merge( array( substr( $item['start'], 0, 10 ) ), $rule['dates'] ?? array() ) ) >= $today;
						default:
							return ! isset( $rule['until'] ) || $rule['until'] >= $today;
					}
				}
			)
		);
	}

	/**
	 * Remember what was read, for this person.
	 *
	 * @param array $read What was read.
	 * @return bool Whether that worked.
	 */
	public static function keep( array $read ): bool {
		// As JSON, which is plain letters: some older databases can't hold emoji.
		$json = wp_json_encode( array( 'at' => time() ) + $read );
		self::forget();
		return $json && add_option( self::KEPT . get_current_user_id(), $json, '', false );
	}

	/**
	 * What this person read last, for a day.
	 */
	public static function kept(): ?array {
		$kept = get_current_user_id() ? json_decode( (string) get_option( self::KEPT . get_current_user_id() ), true ) : null;
		return is_array( $kept ) && isset( $kept['items'], $kept['at'] ) && $kept['at'] > time() - DAY_IN_SECONDS ? $kept : null;
	}

	/**
	 * Forget it.
	 */
	public static function forget(): void {
		delete_option( self::KEPT . get_current_user_id() );
	}

	/**
	 * Has this been added already? One in the bin counts.
	 *
	 * @param string $key Where it came from.
	 */
	public static function is_here( string $key ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress's own search leaves out the bin.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = %s LIMIT 1", self::KEY, $key, Type::POST ) );
	}

	/**
	 * Add some of them, as drafts.
	 *
	 * @param array $items  Every event.
	 * @param int   $offset Where to start.
	 * @return array{added:int,skipped:int,failed:int,next:?int} next is null when that's all of them.
	 */
	public static function run( array $items, int $offset ): array {
		$out = array(
			'added'   => 0,
			'skipped' => 0,
			'failed'  => 0,
			'next'    => $offset + self::AT_ONCE < count( $items ) ? $offset + self::AT_ONCE : null,
		);
		// Two at once, from two people or a double click, could add the same event twice.
		if ( ! Mutex::acquire( 'import', 120, 20000 ) ) {
			return array( 'next' => $offset ) + $out;
		}
		try {
			foreach ( array_slice( $items, $offset, self::AT_ONCE ) as $item ) {
				++$out[ self::add( $item ) ];
			}
		} finally {
			Mutex::release( 'import' );
		}
		return $out;
	}

	/**
	 * Add one.
	 *
	 * @param array $item Event.
	 * @return string 'added', 'skipped' or 'failed'.
	 */
	private static function add( array $item ): string {
		if ( self::is_here( $item['key'] ) ) {
			return 'skipped';
		}
		$category = array();
		foreach ( $item['categories'] ?? array() as $name ) {
			$name = sanitize_text_field( $name );
			$term = '' === $name ? null : term_exists( wp_slash( $name ), Type::CATEGORY );
			$term = $term || '' === $name ? $term : wp_insert_term( wp_slash( $name ), Type::CATEGORY );
			if ( is_array( $term ) ) {
				$category[] = (int) $term['term_id'];
			}
		}
		$raw   = array_diff_key( $item, array_flip( array( 'key', 'categories' ) ) );
		$saved = Fields::save( 0, $raw + array( 'category' => $category ), 'draft' );
		if ( is_wp_error( $saved ) && array_intersect( array( 'join_url', 'online_url' ), $saved->get_error_codes() ) ) {
			// A bad link shouldn't lose the event.
			$saved = Fields::save( 0, array( 'join' => 'none', 'online_url' => '', 'join_url' => '' ) + $raw + array( 'category' => $category ), 'draft' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		if ( is_wp_error( $saved ) ) {
			return 'failed';
		}
		update_post_meta( $saved, self::KEY, wp_slash( $item['key'] ) );
		return 'added';
	}
}
