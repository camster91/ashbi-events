<?php
/**
 * Reminders, the day before.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Mail;

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

/**
 * Every hour, everyone with a place at something that starts within a day gets a reminder, once for each day it's on.
 * Not people who got their place within the last day (they've just had an email), people waiting, or events that
 * aren't public.
 */
final class Reminders {

	public const HOOK = 'ashbev_remind';

	/**
	 * Option: 'yes' (the default) or 'no'.
	 */
	public const OPTION = 'ashbev_remind';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Are reminders on?
	 */
	public static function on(): bool {
		return 'no' !== get_option( self::OPTION, 'yes' );
	}

	/**
	 * Queue whoever's due.
	 */
	public static function run(): void {
		Queue::check();
		if ( ! self::on() ) {
			return;
		}
		$now = Sync::now();
		$day = static fn( int $time ): string => gmdate( 'Y-m-d H:i:s', $time );
		foreach ( Guests::due( $day( $now ), $day( $now + DAY_IN_SECONDS ), $day( $now - DAY_IN_SECONDS ) ) as $guest ) {
			// Claimed first, so two runs at once can't both queue it; given back if it couldn't be queued, to try next hour.
			if ( Guests::reminded( (int) $guest->id, $guest->reminded_for, $guest->start_local ) && ! Queue::add( array( (int) $guest->id ), 'reminder' ) ) {
				Guests::reminded( (int) $guest->id, $guest->start_local, $guest->reminded_for );
			}
		}
	}
}
