<?php
/**
 * Writes calendar files.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Calendar;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the kind of file every calendar app reads (iCalendar, RFC 5545).
 */
final class IcsWriter {

	/**
	 * A whole calendar.
	 *
	 * @param array  $items Each has uid, start, end (UTC 'Y-m-d H:i:s', or 'Y-m-d' for all day, the last day included),
	 *                      all_day, updated (UTC), name, description, place, url and cancelled.
	 * @param string $name  The calendar's name, or ''.
	 */
	public static function calendar( array $items, string $name ): string {
		$lines = array( 'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Ashbi//Ashbi Events//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH' );
		if ( '' !== $name ) {
			$lines[] = 'X-WR-CALNAME:' . self::text( $name );
			$lines[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT12H';
			$lines[] = 'X-PUBLISHED-TTL:PT12H';
		}
		foreach ( $items as $item ) {
			$lines = array_merge( $lines, self::event( $item ) );
		}
		$lines[] = 'END:VCALENDAR';
		return implode( '', array_map( static fn( string $line ): string => self::fold( $line ) . "\r\n", $lines ) );
	}

	/**
	 * One event.
	 *
	 * @param array $item As above.
	 * @return string[]
	 */
	private static function event( array $item ): array {
		$updated = strtotime( $item['updated'] . ' UTC' );
		$lines   = array(
			'BEGIN:VEVENT',
			'UID:' . self::text( $item['uid'] ),
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z', $updated ),
			'LAST-MODIFIED:' . gmdate( 'Ymd\THis\Z', $updated ),
			'SEQUENCE:' . max( 0, $updated - 1767225600 ), // Seconds since 2026: calendars take a change only if this goes up.
		);
		if ( $item['all_day'] ) {
			$lines[] = 'DTSTART;VALUE=DATE:' . gmdate( 'Ymd', strtotime( $item['start'] . ' UTC' ) );
			$lines[] = 'DTEND;VALUE=DATE:' . gmdate( 'Ymd', strtotime( $item['end'] . ' +1 day UTC' ) ); // The day after the last.
		} else {
			$lines[] = 'DTSTART:' . gmdate( 'Ymd\THis\Z', strtotime( $item['start'] . ' UTC' ) );
			$lines[] = 'DTEND:' . gmdate( 'Ymd\THis\Z', strtotime( $item['end'] . ' UTC' ) );
		}
		$lines[] = 'SUMMARY:' . self::text( $item['name'] );
		if ( '' !== $item['description'] ) {
			$lines[] = 'DESCRIPTION:' . self::text( $item['description'] );
		}
		if ( '' !== $item['place'] ) {
			$lines[] = 'LOCATION:' . self::text( $item['place'] );
		}
		$lines[] = 'URL:' . preg_replace( '/[\x00-\x20]+/', '', $item['url'] );
		$lines[] = 'STATUS:' . ( $item['cancelled'] ? 'CANCELLED' : 'CONFIRMED' );
		$lines[] = 'END:VEVENT';
		return $lines;
	}

	/**
	 * Escape text.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		$text = preg_replace( '/\r\n?/', "\n", trim( $text ) );
		$text = preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/', ' ', $text );
		return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\;', '\\,', '\\n' ), $text );
	}

	/**
	 * Break a line at 75 bytes, between characters. The rest goes on lines that start with a space.
	 *
	 * @param string $line Line.
	 */
	private static function fold( string $line ): string {
		$out  = '';
		$room = 75;
		while ( strlen( $line ) > $room ) {
			$cut = $room;
			while ( $cut > $room - 4 && 0x80 === ( ord( $line[ $cut ] ) & 0xC0 ) ) { // In the middle of a character.
				--$cut;
			}
			$part = substr( $line, 0, $cut );
			$out .= $part . "\r\n ";
			$line = substr( $line, strlen( $part ) );
			$room = 74; // The space counts.
		}
		return $out . $line;
	}
}
