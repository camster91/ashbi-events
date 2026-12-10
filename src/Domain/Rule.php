<?php
/**
 * How an event repeats.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a repeat rule into dates.
 *
 * Every time here is a plain clock time held in UTC, never a real moment, so a clock change can't shift it.
 * Nothing but translation touches WordPress.
 */
final class Rule {

	private const FREQS = array( 'none', 'daily', 'weekly', 'monthly_date', 'monthly_weekday', 'yearly', 'list' );

	private const MAX = 1000;

	/**
	 * Made by from_array() only.
	 *
	 * @param string      $freq     One of FREQS.
	 * @param int         $interval Weeks between, for a weekly rule.
	 * @param int[]       $days     Days of the week, 1 Monday to 7 Sunday.
	 * @param int         $ordinal  Which one in the month: 1 to 4, or -1 for the last.
	 * @param int         $weekday  Day of the week, for that one.
	 * @param string      $until    Last day, or ''.
	 * @param int         $count    How many times, or 0.
	 * @param string[]    $dates    Hand-picked days.
	 * @param string[]    $except   Days to leave out.
	 */
	private function __construct(
		private string $freq,
		private int $interval,
		private array $days,
		private int $ordinal,
		private int $weekday,
		private string $until,
		private int $count,
		private array $dates,
		private array $except
	) {}

	/**
	 * Check a rule from a form, a file or the database.
	 *
	 * @param array $r Rule.
	 * @throws \InvalidArgumentException With a message the owner can act on.
	 */
	public static function from_array( array $r ): self {
		$freq = (string) ( $r['freq'] ?? 'none' );
		if ( ! in_array( $freq, self::FREQS, true ) ) {
			self::refuse( __( 'Pick how this event repeats.', 'ashbi-events' ) );
		}

		$interval = (int) ( $r['interval'] ?? 1 );
		if ( 'weekly' === $freq && ( $interval < 1 || $interval > 52 ) ) {
			self::refuse( __( 'Weeks between dates must be from 1 to 52.', 'ashbi-events' ) );
		}

		$days = array_values( array_unique( array_map( 'intval', (array) ( $r['days'] ?? array() ) ) ) );
		sort( $days );
		if ( 'weekly' === $freq && ( ! $days || $days[0] < 1 || end( $days ) > 7 ) ) {
			self::refuse( __( 'Pick at least one day of the week.', 'ashbi-events' ) );
		}

		$ordinal = (int) ( $r['ordinal'] ?? 1 );
		$weekday = (int) ( $r['weekday'] ?? 1 );
		if ( 'monthly_weekday' === $freq ) {
			if ( ! in_array( $ordinal, array( 1, 2, 3, 4, -1 ), true ) ) {
				self::refuse( __( 'Pick which week of the month.', 'ashbi-events' ) );
			}
			if ( $weekday < 1 || $weekday > 7 ) {
				self::refuse( __( 'Pick a day of the week.', 'ashbi-events' ) );
			}
		}

		$until = trim( (string) ( $r['until'] ?? '' ) );
		if ( '' !== $until && ! self::is_day( $until ) ) {
			self::refuse( __( 'Check the end date for the repeat.', 'ashbi-events' ) );
		}

		$count = (int) ( $r['count'] ?? 0 );
		if ( $count < 0 || $count > self::MAX ) {
			self::refuse( __( 'An event can repeat from 1 to 1000 times.', 'ashbi-events' ) );
		}

		return new self( $freq, $interval, $days, $ordinal, $weekday, $until, $count, self::days( $r['dates'] ?? array() ), self::days( $r['except'] ?? array() ) );
	}

	/**
	 * The rule in its shortest form, for saving.
	 */
	public function to_array(): array {
		$out = array( 'freq' => $this->freq );
		if ( 'none' === $this->freq ) {
			return $out;
		}
		if ( 'weekly' === $this->freq ) {
			$out['interval'] = $this->interval;
			$out['days']     = $this->days;
		}
		if ( 'monthly_weekday' === $this->freq ) {
			$out['ordinal'] = $this->ordinal;
			$out['weekday'] = $this->weekday;
		}
		if ( 'list' === $this->freq ) {
			$out['dates'] = $this->dates;
		} else {
			if ( '' !== $this->until ) {
				$out['until'] = $this->until;
			}
			if ( $this->count > 0 ) {
				$out['count'] = $this->count;
			}
		}
		if ( $this->except ) {
			$out['except'] = $this->except;
		}
		return $out;
	}

	/**
	 * Does it happen more than once?
	 */
	public function repeats(): bool {
		return 'none' !== $this->freq;
	}

	/**
	 * When the event starts, each time.
	 *
	 * @param \DateTimeImmutable      $first   The event's start. The first date is the first match on or after it.
	 * @param \DateTimeImmutable      $horizon Make nothing after this, unless the owner named the date.
	 * @param \DateTimeImmutable|null $from    Leave out anything before this, so a long-running event isn't cut short.
	 * @return \DateTimeImmutable[] At most 1000, soonest first.
	 */
	public function starts( \DateTimeImmutable $first, \DateTimeImmutable $horizon, ?\DateTimeImmutable $from = null ): array {
		$named = in_array( $this->freq, array( 'none', 'list' ), true );
		$out   = array();
		$made  = 0;
		foreach ( $named ? $this->named( $first ) : $this->matches( $first, $horizon ) as $start ) {
			if ( ! $named ) {
				++$made;
				if ( ( $this->count > 0 && $made > $this->count ) || ( '' !== $this->until && $start->format( 'Y-m-d' ) > $this->until ) ) {
					break;
				}
			}
			if ( ( $from && $start < $from ) || in_array( $start->format( 'Y-m-d' ), $this->except, true ) ) {
				continue;
			}
			$out[] = $start;
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Days the owner named: the event's own, and any picked by hand.
	 *
	 * @param \DateTimeImmutable $first Start.
	 * @return \DateTimeImmutable[]
	 */
	private function named( \DateTimeImmutable $first ): array {
		if ( 'none' === $this->freq ) {
			return array( $first );
		}
		$days = array_unique( array_merge( array( $first->format( 'Y-m-d' ) ), $this->dates ) );
		sort( $days );
		return array_map( static fn( string $day ) => self::on( $first, $day ), $days );
	}

	/**
	 * Days the rule gives, in order, up to the horizon.
	 *
	 * @param \DateTimeImmutable $first   Start.
	 * @param \DateTimeImmutable $horizon End.
	 */
	private function matches( \DateTimeImmutable $first, \DateTimeImmutable $horizon ): \Generator {
		$monday = $first->modify( '-' . ( (int) $first->format( 'N' ) - 1 ) . ' days' );
		$year   = (int) $first->format( 'Y' );
		$month  = (int) $first->format( 'n' );
		$day    = (int) $first->format( 'j' );

		for ( $n = 0; ; $n++ ) {
			$starts = array();
			$mark   = $first; // Once this passes the horizon, nothing later can match.
			switch ( $this->freq ) {
				case 'daily':
					$mark     = $first->modify( "+{$n} days" );
					$starts[] = $mark;
					break;

				case 'weekly':
					$mark = $monday->modify( '+' . ( $n * $this->interval ) . ' weeks' );
					foreach ( $this->days as $weekday ) {
						$starts[] = $mark->modify( '+' . ( $weekday - 1 ) . ' days' );
					}
					break;

				case 'monthly_date':
				case 'monthly_weekday':
					$mark = $first->setDate( $year, $month + $n, 1 );
					if ( 'monthly_date' === $this->freq ) {
						$starts[] = $day <= (int) $mark->format( 't' ) ? $mark->modify( '+' . ( $day - 1 ) . ' days' ) : null;
					} else {
						$starts[] = $this->weekday_in( $mark );
					}
					break;

				default: // Yearly.
					$mark     = $first->setDate( $year + $n, 1, 1 );
					$starts[] = checkdate( $month, $day, $year + $n ) ? $first->setDate( $year + $n, $month, $day ) : null;
			}
			if ( $mark > $horizon ) {
				return;
			}
			foreach ( $starts as $start ) {
				if ( $start && $start >= $first && $start <= $horizon ) {
					yield $start;
				}
			}
		}
	}

	/**
	 * Such as the second Tuesday of a month.
	 *
	 * @param \DateTimeImmutable $month The month's first day.
	 */
	private function weekday_in( \DateTimeImmutable $month ): \DateTimeImmutable {
		if ( $this->ordinal > 0 ) {
			$skip = ( $this->weekday - (int) $month->format( 'N' ) + 7 ) % 7;
			return $month->modify( '+' . ( $skip + 7 * ( $this->ordinal - 1 ) ) . ' days' );
		}
		$last = $month->modify( '+' . ( (int) $month->format( 't' ) - 1 ) . ' days' );
		return $last->modify( '-' . ( ( (int) $last->format( 'N' ) - $this->weekday + 7 ) % 7 ) . ' days' );
	}

	/**
	 * The same clock time on another day.
	 *
	 * @param \DateTimeImmutable $time Time.
	 * @param string             $day  Y-m-d.
	 */
	private static function on( \DateTimeImmutable $time, string $day ): \DateTimeImmutable {
		return new \DateTimeImmutable( $day . ' ' . $time->format( 'H:i' ), $time->getTimezone() );
	}

	/**
	 * Check, sort and tidy a list of days.
	 *
	 * @param mixed $days Days.
	 * @return string[]
	 * @throws \InvalidArgumentException When one isn't a date.
	 */
	private static function days( mixed $days ): array {
		$days = array_values( array_unique( array_filter( array_map( static fn( $d ) => is_scalar( $d ) ? trim( (string) $d ) : '', (array) $days ), 'strlen' ) ) );
		foreach ( $days as $day ) {
			if ( ! self::is_day( $day ) ) {
				/* translators: %s: what was typed. */
				self::refuse( sprintf( __( '"%s" isn\'t a date. Use the date picker.', 'ashbi-events' ), $day ) );
			}
		}
		sort( $days );
		return $days;
	}

	/**
	 * Stop, saying why.
	 *
	 * @param string $message For the owner.
	 * @throws \InvalidArgumentException Always.
	 */
	private static function refuse( string $message ): never {
		throw new \InvalidArgumentException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it's printed.
	}

	/**
	 * Is this a real day, written Y-m-d?
	 *
	 * @param string $day Day.
	 */
	public static function is_day( string $day ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
}
