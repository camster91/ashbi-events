<?php
/**
 * Reads spreadsheets saved as CSV.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a spreadsheet with a row for each event. Columns can be in any order.
 */
final class CsvReader {

	/**
	 * What each column may be called.
	 */
	private const NAMES = array(
		'name'        => array( 'name', 'title', 'event', 'event name', 'subject', 'event title' ),
		'start'       => array( 'start', 'start date', 'date', 'event date', 'event start date', 'starts' ),
		'start_time'  => array( 'start time', 'time', 'event start time' ),
		'end'         => array( 'end', 'end date', 'event end date', 'ends' ),
		'end_time'    => array( 'end time', 'event end time' ),
		'place'       => array( 'place', 'venue', 'location', 'where', 'venue name', 'event venue name' ),
		'address'     => array( 'address', 'venue address' ),
		'description' => array( 'description', 'details', 'about', 'notes', 'event description' ),
		'category'    => array( 'category', 'categories', 'event category', 'type' ),
		'link'        => array( 'link', 'url', 'website', 'event website', 'tickets' ),
		'all_day'     => array( 'all day', 'all day event', 'all-day' ),
	);

	/**
	 * Read a file.
	 *
	 * @param string $csv       What's in it.
	 * @param bool   $day_first Is 3/4/2027 the 3rd of April?
	 * @return array{items:array<int,array>,warnings:string[]}
	 */
	public static function read( string $csv, bool $day_first = false ): array {
		$csv = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		if ( ! preg_match( '//u', $csv ) ) {
			// Older Excel.
			$csv = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $csv, 'UTF-8', 'Windows-1252' ) : (string) iconv( 'Windows-1252', 'UTF-8//IGNORE', $csv );
		}
		$rows = self::rows( $csv );
		$head = array_map( static fn( $cell ): string => strtolower( trim( (string) $cell ) ), $rows[0] ?? array() );

		$at = array();
		foreach ( self::NAMES as $key => $names ) {
			foreach ( $names as $name ) {
				$found = array_search( $name, $head, true );
				if ( false !== $found && ! isset( $at[ $key ] ) ) {
					$at[ $key ] = $found;
				}
			}
		}
		$out = array(
			'items'    => array(),
			'warnings' => array(),
		);
		foreach ( array( 'name', 'start' ) as $key ) {
			if ( ! isset( $at[ $key ] ) ) {
				/* translators: %s: a column's name: "name" or "start". */
				$out['warnings'][] = sprintf( __( 'Your file needs a column called "%s".', 'ashbi-events' ), $key );
			}
		}
		if ( $out['warnings'] ) {
			return $out;
		}

		foreach ( array_slice( $rows, 1, null, true ) as $i => $row ) {
			$cell = static fn( string $key ): string => isset( $at[ $key ] ) ? trim( (string) ( $row[ $at[ $key ] ] ?? '' ) ) : '';
			if ( '' === trim( implode( '', $row ) ) ) {
				continue;
			}
			$item = self::item( $cell, $day_first );
			if ( $item ) {
				$out['items'][] = $item;
			} else {
				/* translators: %d: a row's number. */
				$out['warnings'][] = sprintf( __( 'Row %d was left out. It needs a name and a start date, such as 2027-03-14.', 'ashbi-events' ), $i + 1 );
			}
		}
		return $out;
	}

	/**
	 * Split a file into rows.
	 *
	 * @param string $csv File.
	 */
	private static function rows( string $csv ): array {
		$first = (string) strtok( $csv, "\r\n" );
		$mark  = ',';
		foreach ( array( ';', "\t" ) as $other ) {
			if ( substr_count( $first, $other ) > substr_count( $first, $mark ) ) {
				$mark = $other;
			}
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- in memory, not a file.
		$file = fopen( 'php://temp', 'r+' );
		fwrite( $file, str_replace( array( "\r\n", "\r" ), "\n", $csv ) );
		rewind( $file );
		$rows = array();
		while ( false !== ( $row = fgetcsv( $file, null, $mark, '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition -- how fgetcsv is read.
			$rows[] = $row;
		}
		fclose( $file );
		// phpcs:enable
		return $rows;
	}

	/**
	 * One event.
	 *
	 * @param callable $cell      Reads a cell by name.
	 * @param bool     $day_first Is 3/4/2027 the 3rd of April?
	 */
	private static function item( callable $cell, bool $day_first ): ?array {
		$name  = trim( (string) preg_replace( '/\s+/', ' ', $cell( 'name' ) ) );
		$start = self::when( $cell( 'start' ), $cell( 'start_time' ), $day_first );
		if ( '' === $name || ! $start ) {
			return null;
		}
		$all_day = in_array( strtolower( $cell( 'all_day' ) ), array( '1', 'yes', 'y', 'true' ), true ) || ! $start[1];

		// An end time alone is that day, or the next when it's earlier.
		$end = self::when( '' !== $cell( 'end' ) ? $cell( 'end' ) : $start[0]->format( 'Y-m-d' ), $cell( 'end_time' ), $day_first );
		if ( '' === $cell( 'end' ) && '' === $cell( 'end_time' ) ) {
			$end = null;
		} elseif ( $end && ! $end[1] && ! $all_day ) {
			$end = null;
		} elseif ( $end && '' === $cell( 'end' ) && $end[0] < $start[0] ) {
			$end[0] = $end[0]->modify( '+1 day' );
		}
		$format = $all_day ? 'Y-m-d' : 'Y-m-d H:i';
		$link   = $cell( 'link' );
		$begins = $start[0]->format( $format );
		return array(
			'key'         => 'csv:' . md5( strtolower( $name ) . '|' . $begins ),
			'name'        => $name,
			'start'       => $begins,
			'end'         => $end && $end[0] >= $start[0] ? $end[0]->format( $format ) : '',
			'all_day'     => $all_day,
			'rule'        => array( 'freq' => 'none' ),
			'online'      => false,
			'online_url'  => '',
			'place'       => $cell( 'place' ),
			'address'     => $cell( 'address' ),
			'description' => $cell( 'description' ),
			'join'        => '' === $link ? 'none' : 'link',
			'join_url'    => $link,
			'join_label'  => '' === $link ? '' : __( 'More details', 'ashbi-events' ),
			'categories'  => array_values( array_filter( array_map( 'trim', explode( ',', $cell( 'category' ) ) ), 'strlen' ) ),
		);
	}

	/**
	 * Read a day, and a time if there is one.
	 *
	 * @param string $day       Day, perhaps with a time.
	 * @param string $time      Time.
	 * @param bool   $day_first Is 3/4/2027 the 3rd of April?
	 * @return array{0:\DateTimeImmutable,1:bool}|null The second says whether there's a time.
	 */
	private static function when( string $day, string $time, bool $day_first ): ?array {
		$clock = '';
		if ( preg_match( '/^(.*?)[T\s,]+((?:[01]?\d|2[0-3])(?::[0-5]\d){0,2}\s*(?:[ap]\.?m\.?)|(?:[01]?\d|2[0-3])(?::[0-5]\d){1,2})$/i', $day, $m ) ) {
			list( , $day, $clock ) = $m;
		}
		$clock = strtolower( str_replace( array( '.', ' ' ), '', '' !== $time ? $time : $clock ) );
		$day   = trim( $day, " \t," );
		if ( preg_match( '#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4}|\d{2})$#', $day, $m ) ) {
			$first = (int) $m[1];
			$next  = (int) $m[2];
			if ( $first > 12 || ( $day_first && $next <= 12 ) ) {
				list( $first, $next ) = array( $next, $first );
			}
			$year = (int) $m[3] + ( 2 === strlen( $m[3] ) ? 2000 : 0 );
			$day  = checkdate( $first, $next, $year ) ? sprintf( '%04d-%02d-%02d', $year, $first, $next ) : '';
		} elseif ( preg_match( '#^(\d{4})[/.-](\d{1,2})[/.-](\d{1,2})$#', $day, $m ) ) {
			$day = checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? sprintf( '%04d-%02d-%02d', $m[1], $m[2], $m[3] ) : '';
		} elseif ( ! preg_match( '/\d{4}/', $day ) || ! preg_match( '/(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/i', $day ) ) {
			$day = '';
		}
		if ( '' === $day || ( '' !== $clock && ! preg_match( '/^\d{1,2}(:\d\d){0,2}([ap]m?)?$/', $clock ) ) ) {
			return null;
		}
		try {
			$zone = new \DateTimeZone( 'UTC' );
			$date = new \DateTimeImmutable( $day, $zone );
			return array( '' === $clock ? $date->setTime( 0, 0 ) : new \DateTimeImmutable( $date->format( 'Y-m-d' ) . ' ' . ( preg_match( '/^\d{1,2}$/', $clock ) ? $clock . ':00' : $clock ), $zone ), '' !== $clock );
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
