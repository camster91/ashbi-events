<?php
/**
 * Reads events left by The Events Calendar.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what that plugin keeps in the database, so it works with it switched off.
 */
final class TecReader {

	private const WHERE = "post_type = 'tribe_events' AND post_status IN ('publish','draft','pending','future','private')";

	/**
	 * How many events there are.
	 */
	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE " . self::WHERE ); // phpcs:ignore WordPress.DB -- a fixed query, on one screen.
	}

	/**
	 * Read them.
	 *
	 * @return array{items:array<int,array>,warnings:string[]}
	 */
	public static function read(): array {
		global $wpdb;
		$out = array(
			'items'    => array(),
			'warnings' => array(),
		);
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE " . self::WHERE . ' ORDER BY ID' ); // phpcs:ignore WordPress.DB -- a fixed query, on one screen.
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$item = self::item( $id );
			if ( ! $item ) {
				continue;
			}
			$out['items'][] = $item;
			if ( get_post_meta( $id, '_EventRecurrence', true ) ) {
				/* translators: %s: an event's name. */
				$out['warnings'][] = sprintf( __( '%s: We couldn\'t copy how this repeats. Check it after importing.', 'ashbi-events' ), $item['name'] );
			}
		}
		return $out;
	}

	/**
	 * One event.
	 *
	 * @param int $id Post.
	 */
	private static function item( int $id ): ?array {
		$post = get_post( $id );
		$meta = static function ( int $of, string $key ): string {
			$value = get_post_meta( $of, $key, true );
			return is_scalar( $value ) ? trim( (string) $value ) : '';
		};
		$all_day = in_array( $meta( $id, '_EventAllDay' ), array( 'yes', '1', 'true' ), true );
		$start   = self::time( $meta( $id, '_EventStartDate' ), $all_day ? '' : $meta( $id, '_EventTimezone' ) );
		$end     = self::time( $meta( $id, '_EventEndDate' ), $all_day ? '' : $meta( $id, '_EventTimezone' ) );
		if ( '' === $start ) {
			return null;
		}

		$venue   = absint( $meta( $id, '_EventVenueID' ) );
		$place   = $venue && 'tribe_venue' === get_post_type( $venue ) ? wp_specialchars_decode( get_post_field( 'post_title', $venue ), ENT_QUOTES ) : '';
		$address = array();
		if ( '' !== $place ) {
			$state = $meta( $venue, '_VenueStateProvince' );
			foreach ( array( $meta( $venue, '_VenueAddress' ), $meta( $venue, '_VenueCity' ), '' !== $state ? $state : $meta( $venue, '_VenueState' ), $meta( $venue, '_VenueZip' ), $meta( $venue, '_VenueCountry' ) ) as $part ) {
				if ( '' !== $part ) {
					$address[] = $part;
				}
			}
		}
		$link = $meta( $id, '_EventURL' );
		return array(
			'key'         => 'tec:' . $id,
			'name'        => wp_specialchars_decode( $post->post_title, ENT_QUOTES ),
			'start'       => $start,
			'end'         => max( $start, $end ),
			'all_day'     => $all_day,
			'rule'        => array( 'freq' => 'none' ),
			'online'      => false,
			'online_url'  => '',
			'place'       => $place,
			'address'     => implode( ', ', $address ),
			'description' => $post->post_content,
			'photo'       => (int) get_post_thumbnail_id( $id ),
			'join'        => '' === $link ? 'none' : 'link',
			'join_url'    => $link,
			'join_label'  => '' === $link ? '' : __( 'More details', 'ashbi-events' ),
			'categories'  => self::categories( $id ),
		);
	}

	/**
	 * A time by the site's clock, 'Y-m-d H:i', or ''.
	 *
	 * @param string $time Time.
	 * @param string $zone Its time zone, or '' for the site's.
	 */
	private static function time( string $time, string $zone ): string {
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d/', $time ) ) {
			return '';
		}
		try {
			return ( new \DateTimeImmutable( $time, '' === $zone ? wp_timezone() : new \DateTimeZone( preg_replace( '/^UTC([+-]\d{1,2})(?:\.\d+)?$/', '$1:00', $zone ) ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' );
		} catch ( \Exception $e ) {
			return substr( $time, 0, 16 );
		}
	}

	/**
	 * Its categories' names. WordPress won't look these up while that plugin's off.
	 *
	 * @param int $id Post.
	 * @return string[]
	 */
	private static function categories( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- on one screen.
		return array_map( static fn( $name ): string => wp_specialchars_decode( $name, ENT_QUOTES ), $wpdb->get_col( $wpdb->prepare( "SELECT t.name FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x ON x.term_id = t.term_id JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = x.term_taxonomy_id WHERE x.taxonomy = 'tribe_events_cat' AND r.object_id = %d", $id ) ) );
	}
}
