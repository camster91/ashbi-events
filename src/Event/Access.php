<?php
/**
 * Who can look after events.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Event;

defined( 'ABSPATH' ) || exit;

/**
 * The "Events manager" role, and what it and the others can do.
 */
final class Access {

	/**
	 * Needed for every Events screen.
	 */
	public const CAP = 'edit_ashbev_events';

	public const ROLE = 'ashbev_manager';

	private const CAPS = array(
		'edit_ashbev_events',
		'edit_others_ashbev_events',
		'edit_published_ashbev_events',
		'edit_private_ashbev_events',
		'publish_ashbev_events',
		'read_private_ashbev_events',
		'delete_ashbev_events',
		'delete_others_ashbev_events',
		'delete_published_ashbev_events',
		'delete_private_ashbev_events',
	);

	/**
	 * Hook in.
	 */
	public static function register(): void {
		// WooCommerce keeps people who aren't shop staff out of wp-admin. Events managers belong there.
		add_filter( 'woocommerce_prevent_admin_access', array( self::class, 'let_in' ) );
		add_filter( 'woocommerce_disable_admin_bar', array( self::class, 'let_in' ) );
	}

	/**
	 * Let people who look after events into wp-admin.
	 *
	 * @param mixed $kept_out Is WooCommerce keeping this person out?
	 * @return mixed
	 */
	public static function let_in( mixed $kept_out ): mixed {
		return current_user_can( self::CAP ) ? false : $kept_out;
	}

	/**
	 * Add the role, and let editors and administrators do the same.
	 */
	public static function add(): void {
		remove_role( self::ROLE );
		add_role( self::ROLE, __( 'Events manager', 'ashbi-events' ), array_fill_keys( array_merge( array( 'read', 'upload_files' ), self::CAPS ), true ) );
		foreach ( array( 'administrator', 'editor' ) as $name ) {
			$role = get_role( $name );
			foreach ( $role ? self::CAPS : array() as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	/**
	 * Take it all away again.
	 */
	public static function remove(): void {
		remove_role( self::ROLE );
		foreach ( array( 'administrator', 'editor' ) as $name ) {
			$role = get_role( $name );
			foreach ( $role ? self::CAPS : array() as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}
}
