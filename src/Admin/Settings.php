<?php
/**
 * The settings screen.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One box: what happens to your events if you delete the plugin.
 */
final class Settings {

	public const PAGE = 'ashbev-settings';

	/**
	 * Read by uninstall.php.
	 */
	private const OPTION = 'ashbev_delete_data';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action(
			'admin_init',
			static fn() => register_setting(
				'ashbev_settings',
				self::OPTION,
				array(
					'type'              => 'string',
					'sanitize_callback' => array( self::class, 'clean' ),
				)
			)
		);
	}

	/**
	 * Tidy the box.
	 *
	 * @param mixed $value What was sent.
	 */
	public static function clean( mixed $value ): string {
		return in_array( $value, array( '1', 'yes' ), true ) ? 'yes' : '';
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		echo '<div class="wrap ashbev-studio ashbev-admin"><div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>' . esc_html__( 'Events settings', 'ashbi-events' ) . '</h1></div></div>';
		settings_errors();
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" class="ashbev-panel">';
		settings_fields( 'ashbev_settings' );
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		echo '<button class="button button-primary">' . esc_html__( 'Save', 'ashbi-events' ) . '</button></form></div>';
	}

	/**
	 * The box.
	 */
	public static function html(): string {
		return sprintf(
			'<h2>%s</h2><p><label><input type="checkbox" name="%s" value="1"%s> %s</label></p><p>%s</p>',
			esc_html__( 'If you delete this plugin', 'ashbi-events' ),
			esc_attr( self::OPTION ),
			checked( get_option( self::OPTION ), 'yes', false ),
			esc_html__( 'Delete all events and settings too', 'ashbi-events' ),
			esc_html__( 'Leave this off and your events will be here if you come back. Your pages and photos are always kept.', 'ashbi-events' )
		);
	}
}
