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
	}

	/**
	 * The plugin was switched on. On a network, other sites set themselves up on their next visit.
	 */
	public static function activate(): void {
		delete_option( 'ashbev_version' );
		if ( did_action( 'init' ) ) {
			self::maybe_upgrade();
		}
	}

	/**
	 * The plugin was switched off.
	 */
	public static function deactivate(): void {
		flush_rewrite_rules( false );
	}

	/**
	 * Set this site up if it hasn't been set up for this version.
	 */
	public static function maybe_upgrade(): void {
		if ( ASHBEV_VERSION === get_option( 'ashbev_version' ) ) {
			return;
		}
		self::set_up();
		update_option( 'ashbev_version', ASHBEV_VERSION, true );
	}

	/**
	 * Everything a site needs. Safe to run again.
	 */
	private static function set_up(): void {
		flush_rewrite_rules( false );
	}
}
