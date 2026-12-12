<?php
/**
 * Is WooCommerce here, and new enough to sell tickets?
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Admin\Menu;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce is optional. Without it, or with one too old, nothing about selling tickets shows or runs.
 */
final class Shop {

	/**
	 * The oldest WooCommerce that tickets work with.
	 */
	public const MIN = '9.0';

	/**
	 * The parts of ticket sales that need WooCommerce, hooked in only when it's ready.
	 *
	 * @var string[]
	 */
	private const PARTS = array( Products::class, Cart::class, Orders::class, Refunds::class, Receipt::class );

	/**
	 * Hook in. Safe without WooCommerce: nothing here touches it until it says it's loading.
	 */
	public static function register(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'compatible' ) );
		add_action( 'plugins_loaded', array( self::class, 'load' ), 20 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * Is this version of WooCommerce new enough?
	 *
	 * @param string|null $version Its version, or null when it isn't on.
	 */
	public static function fits( ?string $version ): bool {
		return null !== $version && '' !== $version && version_compare( $version, self::MIN, '>=' );
	}

	/**
	 * Can tickets be sold now?
	 */
	public static function ready(): bool {
		return defined( 'WC_VERSION' ) && self::fits( (string) WC_VERSION ) && function_exists( 'WC' );
	}

	/**
	 * Tell WooCommerce we work with its order tables and its block cart and checkout.
	 */
	public static function compatible(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ASHBEV_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ASHBEV_FILE, true );
		}
	}

	/**
	 * Hook in ticket sales, once every plugin is loaded, if WooCommerce is ready.
	 */
	public static function load(): void {
		if ( ! self::ready() ) {
			return;
		}
		foreach ( self::PARTS as $part ) {
			$part::register();
		}
	}

	/**
	 * What to tell the owner about this version of WooCommerce: nothing, unless it's on but too old.
	 *
	 * @param string|null $version Its version, or null when it isn't on.
	 */
	public static function warning( ?string $version ): string {
		if ( null === $version || self::fits( $version ) ) {
			return '';
		}
		/* translators: %s: the oldest WooCommerce version that works, such as 9.0. */
		return sprintf( __( 'Ticket sales need WooCommerce %s or newer. Update WooCommerce in Plugins.', 'ashbi-events' ), self::MIN );
	}

	/**
	 * Say so on our own screens when WooCommerce is too old.
	 */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! ( Menu::ours( (string) $screen->id ) || Type::POST === $screen->post_type ) ) {
			return;
		}
		$warning = self::warning( defined( 'WC_VERSION' ) ? (string) WC_VERSION : null );
		if ( '' !== $warning ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $warning ) );
		}
	}

	/**
	 * An order as people know it: "#123". WooCommerce's own number for it when WooCommerce is on, which a plugin may
	 * change; its id otherwise, so it still reads with WooCommerce off.
	 *
	 * @param int $order_id Order.
	 */
	public static function number( int $order_id ): string {
		$order = self::ready() ? wc_get_order( $order_id ) : null;
		return '#' . ( $order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $order_id );
	}

	/**
	 * Some HTML as a link to an order's page in WooCommerce, for someone who can edit orders. For anyone else, or with
	 * WooCommerce off or the order gone, it stays as it is.
	 *
	 * @param int    $order_id Order.
	 * @param string $html     Escaped HTML.
	 * @param string $class    A class for the link.
	 */
	public static function link( int $order_id, string $html, string $class = '' ): string {
		$order = self::ready() && current_user_can( 'edit_shop_orders' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return $html;
		}
		return sprintf( '<a href="%s"%s>%s</a>', esc_url( $order->get_edit_order_url() ), '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '', $html );
	}
}
