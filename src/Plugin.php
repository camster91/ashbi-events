<?php
/**
 * Hooks everything up.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin entry.
 */
final class Plugin {

	/**
	 * Start the plugin. Runs as the main file loads.
	 */
	public static function boot(): void {
		Install::register();
	}
}
