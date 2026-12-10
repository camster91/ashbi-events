<?php
/**
 * The month calendar.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * A grid of days, which becomes a list of the days with something on when there's little room.
 */
final class Month {

	/**
	 * Draw a month.
	 *
	 * @param string   $asked The month asked for, 'Y-m'. Anything odd or too far off gives this month.
	 * @param array    $find  What to find.
	 * @param int      $level Heading level.
	 * @param callable $url   Gives the address for a month.
	 */
	public static function html( string $asked, array $find, int $level, callable $url ): string {
		$now   = Sync::clock( wp_date( 'Y-m-01', Sync::now() ) );
		$first = $now->modify( '-12 months' );
		$last  = $now->modify( '+24 months' );
		$month = $now;
		if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $asked ) ) {
			$month = Sync::clock( $asked . '-01' );
			$month = $month < $first || $month > $last ? $now : $month;
		}
		$next = $month->modify( '+1 month' );

		$rows = Store::find(
			$find + array(
				'from'  => Sync::utc( $month->format( 'Y-m-d' ) . ' 00:00' ),
				'to'    => Sync::utc( $next->format( 'Y-m-d' ) . ' 00:00' ),
				'limit' => 1000,
			)
		);
		$days = array();
		foreach ( $rows as $row ) {
			foreach ( self::days( $row ) as $day ) {
				$days[ $day ][] = $row;
			}
		}

		$html  = '<div class="ashbev-month"><div class="ashbev-month__head">';
		$html .= $month > $first ? self::step( $month->modify( '-1 month' ), $url, '‹', __( 'Earlier:', 'ashbi-events' ) ) : '<span></span>';
		$html .= sprintf( '<h%1$d class="ashbev-month__name">%2$s</h%1$d>', $level, esc_html( self::show( 'F Y', $month ) ) );
		$html .= $month < $last ? self::step( $next, $url, '›', __( 'Later:', 'ashbi-events' ) ) : '<span></span>';
		$html .= '</div>' . self::grid( $month, $days, $level + 1 );
		if ( ! array_filter( array_keys( $days ), static fn( string $day ): bool => str_starts_with( $day, $month->format( 'Y-m' ) ) ) ) {
			$html .= '<p class="ashbev-list__none">' . esc_html__( 'Nothing on this month.', 'ashbi-events' ) . '</p>';
		}
		return $html . '</div>';
	}

	/**
	 * The days.
	 *
	 * @param \DateTimeImmutable        $month Month.
	 * @param array<string,object[]>    $days  Dates on each day.
	 * @param int                       $level Heading level.
	 */
	private static function grid( \DateTimeImmutable $month, array $days, int $level ): string {
		global $wp_locale;
		$start = (int) get_option( 'start_of_week' ) % 7;
		$head  = '';
		for ( $i = 0; $i < 7; $i++ ) {
			$head .= '<span>' . esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( ( $start + $i ) % 7 ) ) ) . '</span>';
		}

		$today = wp_date( 'Y-m-d', Sync::now() );
		$cells = str_repeat( '<li class="ashbev-month__gap" aria-hidden="true"></li>', ( (int) $month->format( 'w' ) - $start + 7 ) % 7 );
		$count = (int) $month->format( 't' );
		for ( $n = 0; $n < $count; $n++ ) {
			$day  = $month->modify( "+$n days" );
			$on   = $days[ $day->format( 'Y-m-d' ) ] ?? array();
			$list = '';
			foreach ( $on as $row ) {
				$list .= self::entry( $row );
			}
			$cells .= sprintf(
				'<li class="ashbev-month__day%s%s" data-ashbev-day="%d"%s><span class="ashbev-month__date"><span class="ashbev-month__weekday">%s </span>%s</span>%s</li>',
				$on ? '' : ' is-empty',
				$today === $day->format( 'Y-m-d' ) ? ' is-today' : '',
				$n + 1,
				$today === $day->format( 'Y-m-d' ) ? ' aria-current="date"' : '',
				esc_html( self::show( 'D', $day ) ),
				esc_html( self::show( 'j', $day ) ),
				$list ? '<ul role="list">' . $list . '</ul>' : ''
			);
		}
		return '<div class="ashbev-month__week" aria-hidden="true">' . $head . '</div><ol class="ashbev-month__days" role="list">' . $cells . '</ol>';
	}

	/**
	 * One event on a day.
	 *
	 * @param object $row Date.
	 */
	private static function entry( object $row ): string {
		$off  = 'cancelled' === $row->status;
		$time = $row->all_day ? '' : self::show( (string) get_option( 'time_format', 'g:i a' ), Sync::clock( $row->start_local ) );
		return sprintf(
			'<li class="ashbev-month__event%s"><a href="%s">%s%s<span class="ashbev-month__title" data-ashbev-name>%s</span></a></li>',
			$off ? ' is-off' : '',
			esc_url( Details::link( $row ) ),
			$off ? '<strong class="ashbev-off">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong> ' : '',
			'' === $time ? '' : '<span class="ashbev-month__time">' . esc_html( $time ) . '</span> ',
			esc_html( wp_specialchars_decode( get_post_field( 'post_title', $row->event_id ), ENT_QUOTES ) )
		);
	}

	/**
	 * The days a date shows on. One that runs past midnight is only on the day it starts.
	 *
	 * @param object $row Date.
	 * @return string[]
	 */
	private static function days( object $row ): array {
		$day  = Sync::clock( substr( $row->start_local, 0, 10 ) );
		$end  = Details::overnight( $row ) ? $day : Sync::clock( substr( $row->end_local, 0, 10 ) );
		$days = array();
		while ( $day <= $end && count( $days ) < 366 ) {
			$days[] = $day->format( 'Y-m-d' );
			$day    = $day->modify( '+1 day' );
		}
		return $days;
	}

	/**
	 * A link to another month.
	 *
	 * @param \DateTimeImmutable $month Month.
	 * @param callable           $url   Gives its address.
	 * @param string             $arrow Arrow.
	 * @param string             $way   Earlier or later, for screen readers.
	 */
	private static function step( \DateTimeImmutable $month, callable $url, string $arrow, string $way ): string {
		return sprintf(
			'<a class="ashbev-pill" href="%s" rel="nofollow" aria-label="%s"><span aria-hidden="true">%s</span></a>',
			esc_url( $url( $month->format( 'Y-m' ) ) ),
			esc_attr( $way . ' ' . self::show( 'F Y', $month ) ),
			$arrow
		);
	}

	/**
	 * Show a day, in the site's language.
	 *
	 * @param string             $format Format.
	 * @param \DateTimeImmutable $time   Time.
	 */
	private static function show( string $format, \DateTimeImmutable $time ): string {
		return (string) wp_date( $format, $time->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}
}
