<?php
/**
 * What an owner fills in for an event.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Event;

use Ashbi\Events\Domain\Rule;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves an event's details.
 */
final class Fields {

	public const META = '_ashbev_';

	/**
	 * When an event happens, or null when that hasn't been filled in.
	 *
	 * @param int $event_id Event.
	 * @return array{start:string,end:string,all_day:bool,rule:Rule}|null Times are the site's clock, 'Y-m-d H:i'.
	 */
	public static function schedule( int $event_id ): ?array {
		$start = (string) get_post_meta( $event_id, self::META . 'start', true );
		$end   = (string) get_post_meta( $event_id, self::META . 'end', true );
		if ( ! self::is_time( $start ) || ! self::is_time( $end ) ) {
			return null;
		}
		$rule = get_post_meta( $event_id, self::META . 'rule', true );
		try {
			$rule = Rule::from_array( is_array( $rule ) ? $rule : array() );
		} catch ( \InvalidArgumentException $e ) {
			$rule = Rule::from_array( array() );
		}
		return array(
			'start'   => $start,
			'end'     => max( $start, $end ),
			'all_day' => (bool) get_post_meta( $event_id, self::META . 'all_day', true ),
			'rule'    => $rule,
		);
	}

	/**
	 * Is this a real time, written Y-m-d H:i?
	 *
	 * @param string $time Time.
	 */
	public static function is_time( string $time ): bool {
		return 1 === preg_match( '/^(\S+) ([01]\d|2[0-3]):[0-5]\d$/', $time, $m ) && Rule::is_day( $m[1] );
	}
}
