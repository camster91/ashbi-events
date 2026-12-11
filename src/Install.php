<?php
/**
 * Setting up and upgrading, one site at a time.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Activation and upgrades.
 */
final class Install {

	/**
	 * Hook the upgrade check. It runs on every request, but costs one autoloaded option.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 20 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_with_site' ) );
	}

	/**
	 * The plugin was switched on. On a network, other sites set themselves up on their next visit.
	 */
	public static function activate(): void {
		// Setting up waits for the next visit. On this one WordPress is past the point where it learns about events, so their addresses wouldn't work.
		delete_option( 'ashbev_version' );
	}

	/**
	 * The plugin was switched off.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Dates\Sync::HOOK );
		flush_rewrite_rules( false );
	}

	/**
	 * When a network deletes a site, our tables go too.
	 *
	 * @param string[] $tables Tables.
	 */
	public static function drop_with_site( array $tables ): array {
		$tables[] = Dates\Store::table();
		$tables[] = Guests\Store::table();
		$tables[] = Mail\Queue::table();
		return $tables;
	}

	/**
	 * Set this site up if it hasn't been set up for this version.
	 */
	public static function maybe_upgrade(): void {
		if ( ASHBEV_VERSION !== get_option( 'ashbev_version' ) ) {
			self::set_up();
			update_option( 'ashbev_version', ASHBEV_VERSION, true );
		} elseif ( Event\Type::slug() !== get_option( 'ashbev_slug' ) ) {
			self::refresh_addresses();
		}
	}

	/**
	 * Everything a site needs. Safe to run again.
	 */
	private static function set_up(): void {
		Dates\Store::create_table();
		Guests\Store::create_table();
		Mail\Queue::create_table();
		if ( ! wp_next_scheduled( Dates\Sync::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Dates\Sync::HOOK );
		}
		if ( ! wp_next_scheduled( Mail\Reminders::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', Mail\Reminders::HOOK );
		}
		Event\Access::add();
		self::refresh_addresses();
	}

	/**
	 * Make event addresses work.
	 */
	private static function refresh_addresses(): void {
		flush_rewrite_rules( false );
		update_option( 'ashbev_slug', Event\Type::slug(), true );
	}
}
