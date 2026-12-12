<?php
/**
 * Runs when the plugin is deleted. Keeps every event unless the site ticked "Delete all events and settings too"
 * (Events → Settings). On a network, each site decides for itself. WooCommerce's orders and ticket products always stay.
 *
 * @package AshbiEvents
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Autoloader.php';
\Ashbi\Events\Autoloader::register( __DIR__ . '/src' );

$ashbev_clean_up = static function (): void {
	global $wpdb;
	foreach ( \Ashbi\Events\Install::jobs() as $ashbev_job ) {
		wp_unschedule_hook( $ashbev_job );
	}
	if ( 'yes' !== get_option( 'ashbev_delete_data' ) ) {
		return;
	}

	// Events and categories. WordPress needs to know about them to take everything that goes with them.
	\Ashbi\Events\Event\Type::add_types();
	// Everything goes, guests too, so an event with guests coming isn't kept back. (Only when the plugin's code is loaded.)
	remove_filter( 'pre_delete_post', array( \Ashbi\Events\Event\Type::class, 'keep' ), 10 );
	do {
		$ashbev_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 100", \Ashbi\Events\Event\Type::POST ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup.
		$ashbev_got = 0;
		foreach ( $ashbev_ids as $ashbev_id ) {
			$ashbev_got += wp_delete_post( (int) $ashbev_id, true ) ? 1 : 0;
		}
	} while ( $ashbev_ids && $ashbev_got );
	$ashbev_terms = get_terms(
		array(
			'taxonomy'   => \Ashbi\Events\Event\Type::CATEGORY,
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);
	foreach ( is_array( $ashbev_terms ) ? $ashbev_terms : array() as $ashbev_term ) {
		wp_delete_term( (int) $ashbev_term, \Ashbi\Events\Event\Type::CATEGORY );
	}

	\Ashbi\Events\Event\Access::remove();
	// Tickets go with their guests. Orders and ticket products are WooCommerce's, and are never deleted.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . \Ashbi\Events\Tickets\Store::table() ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, one-time cleanup.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . \Ashbi\Events\Mail\Queue::table() ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, one-time cleanup.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . \Ashbi\Events\Guests\Store::table() ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, one-time cleanup.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . \Ashbi\Events\Dates\Store::table() ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table, one-time cleanup.

	// Settings, and short-lived notes such as the sign-up spam counts.
	foreach ( array( 'ashbev_', '_ashbev_', '_transient_ashbev_', '_transient_timeout_ashbev_' ) as $ashbev_start ) {
		$ashbev_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $ashbev_start ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup.
		foreach ( $ashbev_names as $ashbev_name ) {
			delete_option( $ashbev_name );
		}
	}
	delete_option( \Ashbi\Events\Event\Type::CATEGORY . '_children' );
	delete_metadata( 'user', 0, \Ashbi\Events\Admin\Ask::meta_key(), '', true ); // Questions about emailing guests.
};

if ( is_multisite() ) {
	$ashbev_after = 0;
	do {
		$ashbev_sites = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $ashbev_after,
				'orderby' => 'id',
			)
		);
		foreach ( $ashbev_sites as $ashbev_site ) {
			switch_to_blog( (int) $ashbev_site );
			try {
				$ashbev_clean_up();
			} finally {
				restore_current_blog();
			}
		}
		$ashbev_after += 100;
	} while ( $ashbev_sites );
} else {
	$ashbev_clean_up();
}
