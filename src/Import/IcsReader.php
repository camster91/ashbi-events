<?php
/**
 * Reads calendar files.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Import;

use Ashbi\Events\Domain\Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Reads iCalendar files from Google, Apple, Outlook and the rest.
 */
final class IcsReader {

	private const DAYS = array(
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
		'SU' => 7,
	);

	/**
	 * The commonest Outlook time zones, for servers whose PHP can't look them up.
	 */
	private const OUTLOOK = array(
		'UTC'                             => 'UTC',
		'GMT Standard Time'               => 'Europe/London',
		'W. Europe Standard Time'         => 'Europe/Berlin',
		'Romance Standard Time'           => 'Europe/Paris',
		'Central Europe Standard Time'    => 'Europe/Budapest',
		'Central European Standard Time'  => 'Europe/Warsaw',
		'E. Europe Standard Time'         => 'Europe/Chisinau',
		'FLE Standard Time'               => 'Europe/Kiev',
		'GTB Standard Time'               => 'Europe/Bucharest',
		'South Africa Standard Time'      => 'Africa/Johannesburg',
		'India Standard Time'             => 'Asia/Kolkata',
		'Singapore Standard Time'         => 'Asia/Singapore',
		'China Standard Time'             => 'Asia/Shanghai',
		'Tokyo Standard Time'             => 'Asia/Tokyo',
		'W. Australia Standard Time'      => 'Australia/Perth',
		'E. Australia Standard Time'      => 'Australia/Brisbane',
		'AUS Eastern Standard Time'       => 'Australia/Sydney',
		'New Zealand Standard Time'       => 'Pacific/Auckland',
		'Newfoundland Standard Time'      => 'America/St_Johns',
		'Atlantic Standard Time'          => 'America/Halifax',
		'Eastern Standard Time'           => 'America/New_York',
		'Central Standard Time'           => 'America/Chicago',
		'Canada Central Standard Time'    => 'America/Regina',
		'Mountain Standard Time'          => 'America/Denver',
		'US Mountain Standard Time'       => 'America/Phoenix',
		'Pacific Standard Time'           => 'America/Los_Angeles',
		'Alaskan Standard Time'           => 'America/Anchorage',
		'Hawaiian Standard Time'          => 'Pacific/Honolulu',
		'E. South America Standard Time'  => 'America/Sao_Paulo',
		'Central America Standard Time'   => 'America/Guatemala',
		'Central Standard Time (Mexico)'  => 'America/Mexico_City',
		'Israel Standard Time'            => 'Asia/Jerusalem',
		'Arabian Standard Time'           => 'Asia/Dubai',
		'Russian Standard Time'           => 'Europe/Moscow',
		'Turkey Standard Time'            => 'Europe/Istanbul',
	);

	/**
	 * The site's time zone.
	 *
	 * @var \DateTimeZone
	 */
	private \DateTimeZone $site;

	/**
	 * Time zones in the file that nobody knows.
	 *
	 * @var array<string,bool>
	 */
	private array $unknown = array();

	/**
	 * Set up a read.
	 *
	 * @param \DateTimeZone $site Site's time zone.
	 */
	private function __construct( \DateTimeZone $site ) {
		$this->site = $site;
	}

	/**
	 * Read a file.
	 *
	 * @param string        $ics  What's in it.
	 * @param \DateTimeZone $site The site's time zone: every time becomes this site's clock.
	 * @return array{items:array<int,array>,warnings:string[]}
	 */
	public static function read( string $ics, \DateTimeZone $site ): array {
		return ( new self( $site ) )->all( $ics );
	}

	/**
	 * Read every event.
	 *
	 * @param string $ics File.
	 */
	private function all( string $ics ): array {
		$warnings = array();
		$plain    = array(); // Ordinary events.
		$changed  = array(); // One date of a repeating event that was changed or called off, by its event.
		$off      = 0;
		foreach ( self::events( $ics ) as $event ) {
			$uid = $event['UID'][0]['value'] ?? '';
			if ( isset( $event['RECURRENCE-ID'] ) && '' !== $uid ) {
				$changed[ $uid ][] = $event;
			} elseif ( 'CANCELLED' === strtoupper( $event['STATUS'][0]['value'] ?? '' ) ) {
				++$off;
			} else {
				$plain[] = $event;
			}
		}

		$items = array();
		foreach ( $plain as $event ) {
			$item = $this->item( $event );
			if ( ! $item ) {
				continue;
			}
			$uid    = $event['UID'][0]['value'] ?? '';
			$except = array();
			foreach ( $event['EXDATE'] ?? array() as $line ) {
				foreach ( explode( ',', $line['value'] ) as $value ) {
					$except[] = $this->day( $value, $line['args'] );
				}
			}
			$extra = array();
			foreach ( $changed[ $uid ] ?? array() as $one ) {
				$except[] = $this->day( $one['RECURRENCE-ID'][0]['value'], $one['RECURRENCE-ID'][0]['args'] );
				if ( 'CANCELLED' !== strtoupper( $one['STATUS'][0]['value'] ?? '' ) ) {
					$extra[] = $one;
				}
			}
			unset( $changed[ $uid ] );

			$rule         = $this->rule( $event, $item, array_values( array_filter( $except ) ) );
			$item['rule'] = $rule ?? array( 'freq' => 'none' );
			if ( null === $rule ) {
				/* translators: %s: an event's name. */
				$warnings[] = sprintf( __( '%s: We couldn\'t copy how this repeats. Check it after importing.', 'ashbi-events' ), $item['name'] );
			}
			$items[] = $item;
			foreach ( $extra as $one ) {
				$items[] = $this->changed( $one );
			}
		}
		// Changed dates whose own event isn't in the file.
		foreach ( $changed as $list ) {
			foreach ( $list as $one ) {
				if ( 'CANCELLED' !== strtoupper( $one['STATUS'][0]['value'] ?? '' ) ) {
					$items[] = $this->changed( $one );
				}
			}
		}

		if ( $off ) {
			/* translators: %d: how many events. */
			$warnings[] = sprintf( _n( '%d cancelled event was left out.', '%d cancelled events were left out.', $off, 'ashbi-events' ), $off );
		}
		foreach ( array_keys( $this->unknown ) as $name ) {
			/* translators: %s: a time zone. */
			$warnings[] = sprintf( __( 'We don\'t know the time zone "%s", so check those times after importing.', 'ashbi-events' ), $name );
		}
		return array(
			'items'    => array_values( array_filter( $items ) ),
			'warnings' => $warnings,
		);
	}

	/**
	 * Split a file into events, each a list of lines by name. Alarms and the like inside an event are left out.
	 *
	 * @param string $ics File.
	 */
	private static function events( string $ics ): array {
		$ics    = preg_replace( '/^\xEF\xBB\xBF/', '', $ics );
		$lines  = preg_split( '/\r\n|\r|\n/', preg_replace( '/(?:\r\n|\r|\n)[ \t]/', '', $ics ) );
		$out    = array();
		$event  = null;
		$inside = 0;
		foreach ( $lines as $line ) {
			if ( ! preg_match( '/^([A-Za-z0-9-]+)((?:;[^=:;]+=(?:"[^"]*"|[^":;]*))*):(.*)$/s', $line, $m ) ) {
				continue;
			}
			$name  = strtoupper( $m[1] );
			$value = trim( $m[3] );
			if ( 'BEGIN' === $name ) {
				if ( null !== $event ) {
					++$inside;
				} elseif ( 'VEVENT' === strtoupper( $value ) ) {
					$event = array();
				}
			} elseif ( 'END' === $name ) {
				if ( $inside > 0 ) {
					--$inside;
				} elseif ( null !== $event ) {
					$out[] = $event;
					$event = null;
				}
			} elseif ( null !== $event && 0 === $inside ) {
				$args = array();
				preg_match_all( '/;([^=]+)=(?:"([^"]*)"|([^;]*))/', $m[2], $found, PREG_SET_ORDER );
				foreach ( $found as $arg ) {
					$args[ strtoupper( $arg[1] ) ] = '' !== $arg[2] ? $arg[2] : ( $arg[3] ?? '' );
				}
				$event[ $name ][] = array(
					'value' => $value,
					'args'  => $args,
				);
			}
		}
		return $out;
	}

	/**
	 * One event, the way Fields wants it, but for how it repeats.
	 *
	 * @param array $event Lines.
	 */
	private function item( array $event ): ?array {
		$line  = $event['DTSTART'][0] ?? null;
		$start = $line ? $this->time( $line['value'], $line['args'] ) : null;
		if ( ! $start ) {
			return null;
		}
		$all_day = self::is_day( $line['value'] );
		$end     = null;
		if ( isset( $event['DTEND'][0] ) ) {
			$end = $this->time( $event['DTEND'][0]['value'], $event['DTEND'][0]['args'] );
			if ( $end && $all_day ) {
				$end = $end->modify( '-1 day' ); // Files give the day after.
			}
		} elseif ( isset( $event['DURATION'][0] ) ) {
			try {
				$end = $start->add( new \DateInterval( ltrim( $event['DURATION'][0]['value'], '+' ) ) );
				if ( $all_day ) {
					$end = $end->modify( '-1 day' );
				}
			} catch ( \Exception $e ) {
				$end = null;
			}
		} elseif ( $all_day ) {
			$end = $start;
		}
		if ( $end && $end < $start ) {
			$end = $start;
		}

		$format = $all_day ? 'Y-m-d' : 'Y-m-d H:i';
		$text   = static fn( string $name ): string => self::text( $event[ $name ][0]['value'] ?? '' );
		$place  = $text( 'LOCATION' );
		$online = 1 === preg_match( '#^https?://\S+$#i', $place );
		$link   = $text( 'URL' );
		$uid    = $event['UID'][0]['value'] ?? '';
		$name   = trim( preg_replace( '/\s+/', ' ', $text( 'SUMMARY' ) ) );

		$categories = array();
		foreach ( $event['CATEGORIES'] ?? array() as $list ) {
			foreach ( preg_split( '/(?<!\\\\),/', $list['value'] ) as $category ) {
				$categories[] = self::text( $category );
			}
		}

		return array(
			'key'         => 'ics:' . ( '' !== $uid ? $uid : md5( $name . $start->format( 'c' ) ) ),
			'name'        => '' !== $name ? $name : __( 'Untitled event', 'ashbi-events' ),
			'start'       => $start->format( $format ),
			'end'         => $end ? $end->format( $format ) : '',
			'all_day'     => $all_day,
			'rule'        => array( 'freq' => 'none' ),
			'online'      => $online,
			'online_url'  => $online ? $place : '',
			'place'       => $online ? '' : preg_replace( '/\s*\n\s*/', ', ', $place ),
			'description' => $text( 'DESCRIPTION' ),
			'join'        => preg_match( '#^https?://#i', $link ) ? 'link' : 'none',
			'join_url'    => preg_match( '#^https?://#i', $link ) ? $link : '',
			'join_label'  => preg_match( '#^https?://#i', $link ) ? __( 'More details', 'ashbi-events' ) : '',
			'categories'  => array_values( array_unique( array_filter( $categories, 'strlen' ) ) ),
		);
	}

	/**
	 * One date of a repeating event that was changed. It becomes an event of its own.
	 *
	 * @param array $event Lines.
	 */
	private function changed( array $event ): ?array {
		$item = $this->item( $event );
		if ( $item ) {
			$item['key'] .= ':' . $event['RECURRENCE-ID'][0]['value'];
		}
		return $item;
	}

	/**
	 * How an event repeats.
	 *
	 * @param array    $event  Lines.
	 * @param array    $item   What we have so far.
	 * @param string[] $except Days to leave out.
	 * @return array|null Null when it's a way we can't repeat.
	 */
	private function rule( array $event, array $item, array $except ): ?array {
		$line = $event['RRULE'] ?? array();
		if ( ! $line ) {
			$days = array();
			foreach ( $event['RDATE'] ?? array() as $more ) {
				foreach ( explode( ',', $more['value'] ) as $value ) {
					$days[] = $this->day( strtok( $value, '/' ), $more['args'] );
				}
			}
			$days = array_values( array_diff( array_filter( $days ), $except, array( substr( $item['start'], 0, 10 ) ) ) );
			return $days ? array(
				'freq'  => 'list',
				'dates' => $days,
			) : array( 'freq' => 'none' );
		}
		if ( count( $line ) > 1 || isset( $event['RDATE'] ) ) {
			return null;
		}

		$r = array();
		foreach ( explode( ';', strtoupper( $line[0]['value'] ) ) as $part ) {
			list( $key, $value ) = array_pad( explode( '=', $part, 2 ), 2, '' );
			$r[ trim( $key ) ]   = trim( $value );
		}
		$start = new \DateTimeImmutable( $item['start'], new \DateTimeZone( 'UTC' ) );
		$every = (int) ( $r['INTERVAL'] ?? 1 );
		// The day can differ from the file's, when its time zone isn't ours.
		$theirs = preg_replace( '/^(\d{4})(\d\d)(\d\d).*/', '$1-$2-$3', $event['DTSTART'][0]['value'] );
		$shift  = (int) ( new \DateTimeImmutable( $theirs, new \DateTimeZone( 'UTC' ) ) )->diff( $start->setTime( 0, 0 ) )->format( '%r%a' );
		$known  = array( 'FREQ', 'INTERVAL', 'UNTIL', 'COUNT', 'WKST', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'BYSETPOS', '' );
		if ( array_diff( array_keys( $r ), $known ) ) {
			return null;
		}

		$rule = self::kind( $r, $start, $every, $shift );
		if ( ! $rule ) {
			return null;
		}
		if ( isset( $r['UNTIL'] ) ) {
			$last = $this->time( $r['UNTIL'], array() );
			if ( ! $last ) {
				return null;
			}
			// A last moment before that day's start time means the day before was the last.
			$early = ! self::is_day( $r['UNTIL'] ) && ! $item['all_day'] && $last->format( 'H:i' ) < $start->format( 'H:i' );
			$rule['until'] = ( $early ? $last->modify( '-1 day' ) : $last )->format( 'Y-m-d' );
		}
		if ( isset( $r['COUNT'] ) ) {
			$rule['count'] = (int) $r['COUNT'];
		}
		if ( $except ) {
			$rule['except'] = $except;
		}
		try {
			return Rule::from_array( $rule )->to_array();
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Which of our repeats a file's rule is.
	 *
	 * @param array              $r     Its parts.
	 * @param \DateTimeImmutable $start When the event starts, by our clock.
	 * @param int                $every How many days, weeks, months or years apart.
	 * @param int                $shift How many days later our day is than the file's.
	 */
	private static function kind( array $r, \DateTimeImmutable $start, int $every, int $shift ): ?array {
		$freq = $r['FREQ'] ?? '';
		$days = array();
		$nth  = array();
		foreach ( array_filter( explode( ',', $r['BYDAY'] ?? '' ), 'strlen' ) as $day ) {
			if ( ! preg_match( '/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $day, $m ) ) {
				return null;
			}
			$days[] = ( self::DAYS[ $m[2] ] - 1 + $shift + 14 ) % 7 + 1;
			$nth[]  = (int) $m[1];
		}
		$date = isset( $r['BYMONTHDAY'] );
		$pos  = isset( $r['BYSETPOS'] );
		if ( isset( $r['BYMONTH'] ) && 'YEARLY' !== $freq ) {
			return null;
		}

		if ( 'DAILY' === $freq && 1 === $every && ! $date && ! $pos && ! array_filter( $nth ) ) {
			return $days ? array(
				'freq'     => 'weekly',
				'interval' => 1,
				'days'     => $days,
			) : array( 'freq' => 'daily' );
		}
		if ( 'WEEKLY' === $freq && ! $date && ! $pos && ! array_filter( $nth ) ) {
			// Every two weeks or more, which days share a week depends on the day it starts. Ours is Monday.
			if ( $every > 1 && count( $days ) > 1 && ( $shift || 'MO' !== ( $r['WKST'] ?? 'MO' ) ) ) {
				return null;
			}
			return array(
				'freq'     => 'weekly',
				'interval' => $every,
				'days'     => $days ? $days : array( (int) $start->format( 'N' ) ),
			);
		}
		if ( 1 !== $every || $shift ) {
			return null;
		}
		$same_day = ! $date || (int) $r['BYMONTHDAY'] === (int) $start->format( 'j' );
		if ( 'MONTHLY' === $freq && ! $days && ! $pos && $same_day && ! str_contains( $r['BYMONTHDAY'] ?? '', ',' ) ) {
			return array( 'freq' => 'monthly_date' );
		}
		if ( 'MONTHLY' === $freq && 1 === count( $days ) && ! $date ) {
			$which = $pos ? (int) $r['BYSETPOS'] : $nth[0];
			if ( $pos && ( $nth[0] || str_contains( $r['BYSETPOS'], ',' ) ) ) {
				return null;
			}
			return in_array( $which, array( 1, 2, 3, 4, -1 ), true ) ? array(
				'freq'    => 'monthly_weekday',
				'ordinal' => $which,
				'weekday' => $days[0],
			) : null;
		}
		$same_month = ! isset( $r['BYMONTH'] ) || $start->format( 'n' ) === ltrim( $r['BYMONTH'], '0' );
		if ( 'YEARLY' === $freq && ! $days && ! $pos && $same_day && $same_month && ( ! $date || isset( $r['BYMONTH'] ) ) ) {
			return array( 'freq' => 'yearly' );
		}
		return null;
	}

	/**
	 * Is this a whole day, rather than a time?
	 *
	 * @param string $value Value.
	 */
	private static function is_day( string $value ): bool {
		return 1 === preg_match( '/^\d{8}$/', $value );
	}

	/**
	 * A time in a file, by the site's clock.
	 *
	 * @param string $value Value.
	 * @param array  $args  What came with it.
	 */
	private function time( string $value, array $args ): ?\DateTimeImmutable {
		if ( ! preg_match( '/^(\d{4})(\d\d)(\d\d)(?:T([01]\d|2[0-3])([0-5]\d)(\d\d)?(Z)?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$clock = "$m[1]-$m[2]-$m[3] " . ( $m[4] ?? '00' ) . ':' . ( $m[5] ?? '00' );
		if ( empty( $m[4] ) ) {
			return new \DateTimeImmutable( $clock, $this->site );
		}
		$zone = isset( $m[7] ) ? new \DateTimeZone( 'UTC' ) : $this->zone( $args['TZID'] ?? '' );
		return ( new \DateTimeImmutable( $clock, $zone ) )->setTimezone( $this->site );
	}

	/**
	 * The day of a time in a file, by the site's clock, or ''.
	 *
	 * @param string $value Value.
	 * @param array  $args  What came with it.
	 */
	private function day( string $value, array $args ): string {
		$time = $this->time( trim( $value ), $args );
		return $time ? $time->format( 'Y-m-d' ) : '';
	}

	/**
	 * A time zone by name, or the site's own.
	 *
	 * @param string $name Name.
	 */
	private function zone( string $name ): \DateTimeZone {
		if ( '' === $name ) {
			return $this->site;
		}
		$tries = array( $name, self::OUTLOOK[ $name ] ?? '' );
		if ( preg_match( '#([A-Z][A-Za-z_]+/[A-Za-z_/+-]+)$#', $name, $m ) ) {
			$tries[] = $m[1];
		}
		if ( class_exists( '\IntlTimeZone' ) ) {
			$tries[] = (string) \IntlTimeZone::getIDForWindowsID( $name );
		}
		foreach ( array_filter( $tries ) as $try ) {
			try {
				return new \DateTimeZone( $try );
			} catch ( \Exception $e ) {
				continue;
			}
		}
		$this->unknown[ $name ] = true;
		return $this->site;
	}

	/**
	 * Undo a file's escaping.
	 *
	 * @param string $value Value.
	 */
	private static function text( string $value ): string {
		return trim( (string) preg_replace_callback( '/\\\\(.)/s', static fn( array $m ): string => 'n' === strtolower( $m[1] ) ? "\n" : $m[1], $value ) );
	}
}
