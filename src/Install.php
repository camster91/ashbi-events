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
	 * Option, set when deleting the plugin made its ticket products private. Coming back puts them on sale again.
	 */
	public const RESTORE = 'ashbev_restore_products';

	/**
	 * Hook the upgrade check. It runs on every request, but costs one autoloaded option.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 20 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_with_site' ) );
		add_action( 'wp_uninitialize_site', array( self::class, 'forget_site' ) );
	}

	/**
	 * The plugin was switched on. On a network, other sites set themselves up on their next visit.
	 */
	public static function activate(): void {
		// Setting up waits for the next visit. On this one WordPress is past the point where it learns about events, so their addresses wouldn't work.
		delete_option( 'ashbev_version' );
	}

	/**
	 * Our scheduled jobs.
	 *
	 * @return string[]
	 */
	public static function jobs(): array {
		return array( Dates\Sync::HOOK, Mail\Queue::HOOK, Mail\Reminders::HOOK, Guests\Privacy::HOOK );
	}

	/**
	 * The plugin was switched off. Switching it on again sets the jobs up again.
	 */
	public static function deactivate(): void {
		foreach ( self::jobs() as $job ) {
			wp_unschedule_hook( $job );
		}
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
		$tables[] = Tickets\Store::table();
		$tables[] = Mail\Queue::table();
		return $tables;
	}

	/**
	 * When a network deletes a site, each person's open question about emailing that site's guests goes too. Its
	 * options go with its tables.
	 *
	 * @param object $site The site (WP_Site).
	 */
	public static function forget_site( $site ): void {
		global $wpdb;
		$id = is_object( $site ) ? (int) ( $site->blog_id ?? 0 ) : 0;
		if ( $id ) {
			delete_metadata( 'user', 0, $wpdb->get_blog_prefix( $id ) . Admin\Ask::META, '', true );
		}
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
		// Waits for WooCommerce, if it's off when the plugin comes back.
		if ( get_option( self::RESTORE ) && Tickets\Shop::ready() ) {
			Tickets\Products::restore();
			delete_option( self::RESTORE );
		}
	}

	/**
	 * Everything a site needs. Safe to run again.
	 */
	private static function set_up(): void {
		Dates\Store::create_table();
		Guests\Store::create_table();
		Tickets\Store::create_table();
		Mail\Queue::create_table();
		if ( ! wp_next_scheduled( Dates\Sync::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Dates\Sync::HOOK );
		}
		if ( ! wp_next_scheduled( Mail\Reminders::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', Mail\Reminders::HOOK );
		}
		if ( ! wp_next_scheduled( Guests\Privacy::HOOK ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', Guests\Privacy::HOOK );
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
