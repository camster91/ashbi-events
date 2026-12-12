<?php
/**
 * One hidden WooCommerce product for each ticket type.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * The event form owns each product's name and price. Whatever else the owner sets in WooCommerce, such as the tax
 * class, stays. Products are only made and changed through WooCommerce's own product classes.
 */
final class Products {

	/**
	 * Product meta: the event, and the ticket type's id.
	 */
	public const EVENT = '_ashbev_event';
	public const TYPE  = '_ashbev_type';

	/**
	 * Event meta, set while its products couldn't be brought up to date.
	 */
	private const STUCK = '_ashbev_products_failed';

	/**
	 * Each event's products, as all() found them on this visit.
	 *
	 * @var array<int,array<string,int>>
	 */
	private static array $found = array();

	/**
	 * Hook in. Only when WooCommerce is ready (see Shop).
	 */
	public static function register(): void {
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'refuse' ), 10, 2 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( self::class, 'refuse_api' ) );
	}

	/**
	 * Bring an event's products up to date with its ticket types: one published, hidden, virtual product each. Types
	 * that have gone, or all of them when the event no longer sells tickets, go private. Call it outside the event's
	 * lock: WooCommerce runs its own hooks as products save. If it goes wrong, problem() says so until it works.
	 *
	 * @param int $event_id Event.
	 */
	public static function sync( int $event_id ): ?\WP_Error {
		if ( ! Shop::ready() ) {
			return null;
		}
		unset( self::$found[ $event_id ] );
		try {
			$stop = self::bring( $event_id );
		} catch ( \Exception $e ) {
			$stop = self::failed();
		}
		unset( self::$found[ $event_id ] );
		if ( $stop ) {
			update_post_meta( $event_id, self::STUCK, '1' );
		} else {
			delete_post_meta( $event_id, self::STUCK );
		}
		return $stop;
	}

	/**
	 * Put ticket products back on sale when the plugin comes back. Deleting it made them private, so no one could buy a
	 * ticket without its date. Each event that's still here and sells tickets is synced: its types' products go back on
	 * sale, and those of types taken away stay private. Nothing happens without WooCommerce.
	 */
	public static function restore(): void {
		global $wpdb;
		if ( ! Shop::ready() ) {
			return;
		}
		$after = 0;
		do {
			$events = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT CAST( m.meta_value AS UNSIGNED ) AS event FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = 'product' AND p.post_status = 'private' AND CAST( m.meta_value AS UNSIGNED ) > %d ORDER BY event LIMIT 100", self::EVENT, $after ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- once, when the plugin comes back.
			foreach ( $events as $event_id ) {
				$after = $event_id;
				$event = get_post( $event_id );
				if ( $event && Type::POST === $event->post_type && 'trash' !== $event->post_status && 'tickets' === Fields::get( $event_id )['join'] ) {
					self::sync( $event_id );
				}
			}
		} while ( $events );
	}

	/**
	 * What to tell the owner when an event's products couldn't be brought up to date, or ''.
	 *
	 * @param int $event_id Event.
	 */
	public static function problem( int $event_id ): string {
		return $event_id && Shop::ready() && get_post_meta( $event_id, self::STUCK, true ) ? self::failed()->get_error_message() : '';
	}

	/**
	 * Sync's work.
	 *
	 * @param int $event_id Event.
	 * @throws \WC_Data_Exception When WooCommerce won't take a value.
	 */
	private static function bring( int $event_id ): ?\WP_Error {
		$event = Fields::get( $event_id );
		$types = 'tickets' === $event['join'] ? $event['tickets'] : array();
		$have  = self::all( $event_id );

		foreach ( $types as $id => $type ) {
			$product = isset( $have[ $id ] ) ? wc_get_product( $have[ $id ] ) : null;
			if ( ! $product instanceof \WC_Product_Simple ) {
				$product = new \WC_Product_Simple();
				$product->set_manage_stock( false );
				$product->set_reviews_allowed( false );
				$product->update_meta_data( self::EVENT, (string) $event_id );
				$product->update_meta_data( self::TYPE, $id );
			}
			/* translators: 1: an event's name. 2: a ticket type, such as Adult. */
			$product->set_name( sprintf( __( '%1$s: %2$s', 'ashbi-events' ), $event['name'], $type['name'] ) );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( 'hidden' );
			$product->set_virtual( true );
			$product->set_regular_price( $type['price'] );
			$product->set_sale_price( '' );
			$product->set_date_on_sale_from( null );
			$product->set_date_on_sale_to( null );
			if ( ! $product->save() ) {
				return self::failed();
			}
		}

		foreach ( array_diff_key( $have, $types ) as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product && 'private' !== $product->get_status() ) {
				$product->set_status( 'private' );
				if ( ! $product->save() ) {
					return self::failed();
				}
			}
		}
		return null;
	}

	/**
	 * The product for a ticket type, or 0.
	 *
	 * @param int    $event_id Event.
	 * @param string $type     Ticket type's id.
	 */
	public static function of( int $event_id, string $type ): int {
		return self::all( $event_id )[ $type ] ?? 0;
	}

	/**
	 * Which event and ticket type a product is for, or null when it isn't one of ours.
	 *
	 * @param int $product_id Product.
	 * @return array{event:int,type:string}|null
	 */
	public static function which( int $product_id ): ?array {
		$product = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return null;
		}
		$event = (int) $product->get_meta( self::EVENT );
		$type  = (string) $product->get_meta( self::TYPE );
		return $event && '' !== $type ? array(
			'event' => $event,
			'type'  => $type,
		) : null;
	}

	/**
	 * Our products can't be added to the basket from outside, such as with ?add-to-cart=: a ticket needs its date.
	 *
	 * @param mixed $passed     Whether it can go in so far.
	 * @param mixed $product_id Product.
	 * @return mixed
	 */
	public static function refuse( $passed, $product_id ) {
		if ( $passed && is_numeric( $product_id ) && self::which( (int) $product_id ) ) {
			wc_add_notice( self::choose(), 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * The same, for the block cart's Store API.
	 *
	 * @param mixed $product Product.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When it's one of ours.
	 */
	public static function refuse_api( $product ): void {
		if ( $product instanceof \WC_Product && self::which( $product->get_id() ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'ashbev_choose_date', self::choose(), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the Store API sends it as JSON; the block cart escapes it.
		}
	}

	/**
	 * What to do instead.
	 */
	private static function choose(): string {
		return __( 'Choose a date on the event\'s page to buy tickets.', 'ashbi-events' );
	}

	/**
	 * Saving a product went wrong.
	 */
	private static function failed(): \WP_Error {
		return new \WP_Error( 'products', __( 'Your tickets couldn\'t be set up in WooCommerce. Save again to try once more.', 'ashbi-events' ) );
	}

	/**
	 * An event's products, by ticket type, published or not. Looked up once a visit.
	 *
	 * @param int $event_id Event.
	 * @return array<string,int>
	 */
	private static function all( int $event_id ): array {
		if ( ! $event_id || ! post_type_exists( 'product' ) ) {
			return array();
		}
		if ( isset( self::$found[ $event_id ] ) ) {
			return self::$found[ $event_id ];
		}
		$ids = get_posts(
			array(
				'post_type'   => 'product',
				'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'numberposts' => -1,
				'fields'      => 'ids',
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'meta_key'    => self::EVENT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one event's few products.
				'meta_value'  => (string) $event_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$type = (string) get_post_meta( (int) $id, self::TYPE, true );
			if ( '' !== $type ) {
				$out[ $type ] ??= (int) $id;
			}
		}
		self::$found[ $event_id ] = $out;
		return $out;
	}
}
