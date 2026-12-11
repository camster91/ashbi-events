<?php
/**
 * Choosing tickets, and the cart.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Page;
use Ashbi\Events\Guests\Places;

defined( 'ABSPATH' ) || exit;

/**
 * Shows how many of each ticket people can pick for a date, and puts them in WooCommerce's own cart, one line for each
 * type with the date's ID on it. Pages may be cached for days, so the form has no nonce and doesn't need one: all it can
 * do is fill the cart of the person who sends it. A cart holds no seats: they're checked again here before checkout, and
 * held when the order is placed.
 */
final class Cart {

	public const KEY = 'ashbev_buy';

	/**
	 * The form's ID on the page.
	 */
	public const ID = 'ashbev-tickets';

	/**
	 * Cart line data: the date's ID.
	 */
	public const DATE = 'ashbev_date';

	/**
	 * Hook in. Only when WooCommerce is ready (see Shop).
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'take' ), 0 );
		add_action( 'init', array( self::class, 'add_script' ) );
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check' ) );
		add_filter( 'woocommerce_get_item_data', array( self::class, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'order_line' ), 10, 3 );
	}

	/**
	 * Tell WordPress about our script.
	 */
	public static function add_script(): void {
		wp_register_script( 'ashbev-tickets', ASHBEV_URL . 'assets/js/tickets.js', array(), ASHBEV_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * The part of an event's page about buying tickets.
	 *
	 * @param object $row Date.
	 */
	public static function section( object $row ): string {
		if ( 'on' !== $row->status || ! Places::sells( $row->event_id ) || ! Shop::ready() ) {
			return '';
		}
		if ( Places::on_sale( $row ) ) {
			wp_enqueue_script( 'ashbev-tickets' );
		}
		return self::form( $row );
	}

	/**
	 * The form: a number box for each ticket type on sale.
	 *
	 * @param object         $row   Date.
	 * @param array          $typed What they sent before, if it needs fixing.
	 * @param \WP_Error|null $wrong What needs fixing.
	 */
	public static function form( object $row, array $typed = array(), ?\WP_Error $wrong = null ): string {
		$html = '<section id="' . self::ID . '" class="ashbev-tickets"><h2>' . esc_html__( 'Tickets', 'ashbi-events' ) . '</h2>';
		if ( $wrong ) {
			$html .= '<p class="ashbev-event__notice" role="alert">' . esc_html( $wrong->get_error_message() ) . '</p>';
		}
		if ( ! Places::on_sale( $row ) ) {
			return $html . '<p>' . esc_html( self::closed() ) . '</p></section>';
		}
		$offer = self::offered( $row );
		$left  = Places::tickets_left( $row );
		if ( ! $offer || 0 === $left ) {
			return $html . '<p class="ashbev-tickets__left">' . esc_html__( 'Sold out', 'ashbi-events' ) . '</p></section>';
		}
		if ( null !== $left ) {
			/* translators: %d: how many places. */
			$html .= '<p class="ashbev-tickets__left">' . esc_html( sprintf( _n( '%d spot left', '%d spots left', $left, 'ashbi-events' ), $left ) ) . '</p>';
		}

		$asked = isset( $typed['qty'] ) && is_array( $typed['qty'] ) ? $typed['qty'] : array();
		$html .= sprintf(
			'<form method="post" action="%s" data-ashbev-tickets data-money="%s"><input type="hidden" name="ashbev[date]" value="%d">',
			esc_url( home_url( '/?' . self::KEY . '=1' ) ),
			esc_attr( (string) wp_json_encode( self::money_format() ) ),
			$row->id
		);
		$html .= '<fieldset class="ashbev-tickets__types"><legend class="ashbev-sr-only">' . esc_html__( 'How many of each ticket?', 'ashbi-events' ) . '</legend>';
		foreach ( $offer as $id => $one ) {
			$box   = 'ashbev-ticket-' . $id;
			$price = (float) wc_get_price_to_display( $one['product'] );
			$html .= sprintf(
				'<p class="ashbev-tickets__type"><label for="%1$s"><span class="ashbev-tickets__name">%2$s</span> <span class="ashbev-tickets__price">%3$s</span></label><input type="number" id="%1$s" name="ashbev[qty][%4$s]" value="%5$d" min="0" max="%6$d" step="1" inputmode="numeric" data-price="%7$s"></p>',
				esc_attr( $box ),
				esc_html( $one['type']['name'] ),
				esc_html( $price > 0 ? self::money( $price ) : __( 'Free', 'ashbi-events' ) ),
				esc_attr( $id ),
				min( $one['most'], self::count( $asked[ $id ] ?? 0 ) ),
				$one['most'],
				esc_attr( (string) $price )
			);
		}
		$html .= '</fieldset>';
		$html .= '<p class="ashbev-tickets__total" data-ashbev-total hidden>' . esc_html__( 'Total:', 'ashbi-events' ) . ' <output>' . esc_html( self::money( 0.0 ) ) . '</output></p>';
		$label = (string) get_post_meta( $row->event_id, Fields::META . 'join_label', true );
		$html .= '<p class="ashbev-tickets__press"><button class="ashbev-button">' . esc_html( '' !== $label ? $label : __( 'Buy tickets', 'ashbi-events' ) ) . '</button></p>';
		/* translators: %d: the most tickets one order can have for a date, such as 10. */
		$html .= '<p class="ashbev-tickets__small">' . esc_html( sprintf( __( 'You can buy up to %d tickets for each date. You\'ll pay on the next pages.', 'ashbi-events' ), Booking::MOST ) ) . '</p>';
		return $html . '</form></section>';
	}

	/**
	 * The ticket types people can pick now, by id: each one's type, product, and the most one order can have.
	 *
	 * @param object $row  Date.
	 * @param bool   $sure Count again, whatever we know.
	 * @return array<string,array{type:array,product:\WC_Product,most:int}>
	 */
	private static function offered( object $row, bool $sure = false ): array {
		$sold = Places::sold( $row, $sure );
		$left = Places::left( $row, $sure );
		$out  = array();
		foreach ( Types::get( $row->event_id ) as $id => $type ) {
			$id   = (string) $id;
			$room = $type['limit'] ? $type['limit'] - ( $sold[ $id ] ?? 0 ) : Booking::MOST;
			$most = min( Booking::MOST, $room, $left ?? Booking::MOST );
			if ( $room < 1 ) {
				continue; // At its limit.
			}
			$product = wc_get_product( Products::of( $row->event_id, $id ) );
			if ( $product instanceof \WC_Product && 'publish' === $product->get_status() && $product->is_purchasable() ) {
				$out[ $id ] = array(
					'type'    => $type,
					'product' => $product,
					'most'    => max( 0, $most ),
				);
			}
		}
		return $out;
	}

	/**
	 * The form was sent.
	 */
	public static function take(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- see the top of this class.
		if ( ! isset( $_GET[ self::KEY ] ) ) {
			return;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- answer() only takes whole numbers from it.
		Page::send( self::answer( isset( $post['ashbev'] ) && is_array( $post['ashbev'] ) ? $post['ashbev'] : array() ) );
		// phpcs:enable
	}

	/**
	 * Put what was picked in the cart, or say what's wrong.
	 *
	 * @param array $post What was sent, unslashed: date, and qty (ticket type id => how many).
	 * @return array redirect; or title, html and status.
	 */
	public static function answer( array $post ): array {
		$date = isset( $post['date'] ) && is_scalar( $post['date'] ) ? absint( $post['date'] ) : 0;
		$row  = $date ? Dates::get( $date ) : null;
		if ( ! $row || ! Places::on_sale( $row ) ) {
			return self::sorry( $row );
		}
		self::load();

		$sent = isset( $post['qty'] ) && is_array( $post['qty'] ) ? $post['qty'] : array();
		$want = array();
		foreach ( array_keys( Types::get( $row->event_id ) ) as $id ) {
			$count = self::count( $sent[ (string) $id ] ?? 0 );
			if ( $count > 0 ) {
				$want[ (string) $id ] = $count;
			}
		}
		$typed = array( 'qty' => $want );
		if ( ! $want ) {
			return self::again( $row, $typed, new \WP_Error( 'qty', __( 'Pick how many tickets you want.', 'ashbi-events' ) ) );
		}

		// Count what's in the cart for this date already, as checkout will.
		$all = $want;
		foreach ( self::lines( $row->id ) as $line ) {
			$all[ $line['type'] ] = ( $all[ $line['type'] ] ?? 0 ) + $line['qty'];
		}
		$wrong = self::problem( $row, $all );
		if ( $wrong ) {
			return self::again( $row, $typed, $wrong );
		}
		$offer = self::offered( $row, true );
		if ( array_diff_key( $want, $offer ) ) {
			return self::again( $row, $typed, new \WP_Error( 'type', __( 'Some of those tickets aren\'t on sale any more. Pick again.', 'ashbi-events' ) ) );
		}

		// All of them go in, or none do.
		$before = array_map( static fn( array $line ): int => (int) $line['quantity'], WC()->cart->get_cart() );
		foreach ( $want as $id => $count ) {
			try {
				$key = WC()->cart->add_to_cart( $offer[ $id ]['product']->get_id(), $count, 0, array(), array( self::DATE => $row->id ) );
			} catch ( \Exception $e ) {
				$key = false;
			}
			if ( ! $key ) {
				foreach ( WC()->cart->get_cart() as $line_key => $line ) {
					if ( ( $before[ $line_key ] ?? 0 ) !== (int) $line['quantity'] ) {
						WC()->cart->set_quantity( $line_key, $before[ $line_key ] ?? 0 );
					}
				}
				return self::again( $row, $typed, new \WP_Error( 'cart', __( 'Those tickets didn\'t go in your cart. Please try again.', 'ashbi-events' ) ) );
			}
		}
		return array( 'redirect' => wc_get_cart_url() );
	}

	/**
	 * What's wrong with buying these tickets for a date in one order, counting again. Null when nothing is.
	 *
	 * @param object             $row  Date.
	 * @param array<string,int> $want Ticket type id => how many.
	 */
	private static function problem( object $row, array $want ): ?\WP_Error {
		$total = array_sum( $want );
		if ( $total > Booking::MOST ) {
			/* translators: %d: the most tickets, such as 10. */
			return new \WP_Error( 'most', sprintf( __( 'You can buy up to %d tickets for each date.', 'ashbi-events' ), Booking::MOST ) );
		}
		$when  = Details::when( $row );
		$types = Types::get( $row->event_id );
		$sold  = Places::sold( $row, true );
		foreach ( $want as $id => $count ) {
			$type = $types[ $id ] ?? null;
			if ( ! $type || ! $type['limit'] ) {
				continue;
			}
			$room = max( 0, $type['limit'] - ( $sold[ $id ] ?? 0 ) );
			if ( $count > $room ) {
				return new \WP_Error(
					'type',
					$room
						/* translators: 1: how many. 2: a ticket type, such as Child. 3: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
						? sprintf( _n( 'Only %1$d %2$s ticket is left for %3$s. Change how many, then try again.', 'Only %1$d %2$s tickets are left for %3$s. Change how many, then try again.', $room, 'ashbi-events' ), $room, $type['name'], $when )
						/* translators: 1: a ticket type, such as Child. 2: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
						: sprintf( __( 'There are no %1$s tickets left for %2$s. Pick another ticket.', 'ashbi-events' ), $type['name'], $when )
				);
			}
		}
		$left = Places::left( $row, true );
		if ( null !== $left && $total > $left ) {
			return new \WP_Error(
				'full',
				$left
					/* translators: 1: how many places. 2: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
					? sprintf( _n( 'Only %1$d spot left for %2$s. Change how many, then try again.', 'Only %1$d spots left for %2$s. Change how many, then try again.', $left, 'ashbi-events' ), $left, $when )
					: __( 'Someone just took the last spot.', 'ashbi-events' ),
				$left
			);
		}
		return null;
	}

	/**
	 * Before checkout, and on the cart page: take out tickets for dates that can't be bought any more, and say what's too
	 * many. WooCommerce's old and new carts and checkouts all run this.
	 */
	public static function check(): void {
		$cart = WC()->cart;
		if ( ! $cart ) {
			return;
		}
		$want   = array();
		$rows   = array();
		$closed = false;
		foreach ( $cart->get_cart() as $key => $line ) {
			$which = Products::which( (int) ( $line['product_id'] ?? 0 ) );
			if ( ! $which ) {
				continue;
			}
			$row = isset( $line[ self::DATE ] ) && is_numeric( $line[ self::DATE ] ) ? Dates::get( (int) $line[ self::DATE ] ) : null;
			if ( ! $row || $row->event_id !== $which['event'] || ! Places::on_sale( $row ) || ! isset( Types::get( $row->event_id )[ $which['type'] ] ) ) {
				$cart->remove_cart_item( $key );
				$closed = true;
				continue;
			}
			$rows[ $row->id ]                    = $row;
			$want[ $row->id ][ $which['type'] ] = ( $want[ $row->id ][ $which['type'] ] ?? 0 ) + (int) $line['quantity'];
		}
		if ( $closed ) {
			self::say( self::closed() . ' ' . __( 'Those tickets were taken out of your cart.', 'ashbi-events' ) );
		}
		foreach ( $want as $date_id => $types ) {
			$wrong = self::problem( $rows[ $date_id ], $types );
			if ( $wrong ) {
				$message = $wrong->get_error_message();
				if ( 'full' === $wrong->get_error_code() && 0 === $wrong->get_error_data() ) {
					/* translators: %s: a date, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
					$message .= ' ' . sprintf( __( 'Take the tickets for %s out of your cart to go on.', 'ashbi-events' ), Details::when( $rows[ $date_id ] ) );
				}
				self::say( $message );
			}
		}
	}

	/**
	 * A cart line's date, under its name.
	 *
	 * @param mixed $data Name and value pairs.
	 * @param mixed $line Cart line.
	 * @return mixed
	 */
	public static function item_data( $data, $line ) {
		$row = is_array( $line ) ? self::date_of( $line ) : null;
		if ( $row && is_array( $data ) ) {
			$data[] = array(
				'key'   => __( 'Date', 'ashbi-events' ),
				'value' => Details::starts( $row ),
			);
		}
		return $data;
	}

	/**
	 * An order line keeps its date and ticket type, and shows the date.
	 *
	 * @param mixed $item   Order line.
	 * @param mixed $key    Cart line's key.
	 * @param mixed $values Cart line.
	 */
	public static function order_line( $item, $key, $values ): void {
		$row = is_array( $values ) ? self::date_of( $values ) : null;
		if ( ! $row || ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		$which = Products::which( (int) ( $values['product_id'] ?? 0 ) );
		$item->add_meta_data( '_ashbev_date', (string) $row->id, true );
		$item->add_meta_data( '_ashbev_type', (string) ( $which['type'] ?? '' ), true );
		$item->add_meta_data( __( 'Date', 'ashbi-events' ), Details::starts( $row ), true );
	}

	/**
	 * A cart line's date, when it's one of our tickets.
	 *
	 * @param array $line Cart line.
	 */
	private static function date_of( array $line ): ?object {
		$which = Products::which( (int) ( $line['product_id'] ?? 0 ) );
		$row   = $which && isset( $line[ self::DATE ] ) && is_numeric( $line[ self::DATE ] ) ? Dates::get( (int) $line[ self::DATE ] ) : null;
		return $row && $row->event_id === $which['event'] ? $row : null;
	}

	/**
	 * The cart's lines for a date: each one's type and how many.
	 *
	 * @param int $date_id Date.
	 * @return array<int,array{type:string,qty:int}>
	 */
	private static function lines( int $date_id ): array {
		$out = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$which = (int) ( $line[ self::DATE ] ?? 0 ) === $date_id ? Products::which( (int) ( $line['product_id'] ?? 0 ) ) : null;
			if ( $which ) {
				$out[] = array(
					'type' => $which['type'],
					'qty'  => (int) $line['quantity'],
				);
			}
		}
		return $out;
	}

	/**
	 * Make sure there's a cart to fill.
	 */
	private static function load(): void {
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
	}

	/**
	 * Say something in the cart, once.
	 *
	 * @param string $message What.
	 */
	private static function say( string $message ): void {
		if ( ! wc_has_notice( $message, 'error' ) ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * A whole number of tickets from what was sent, or 0.
	 *
	 * @param mixed $sent What was sent.
	 */
	private static function count( mixed $sent ): int {
		if ( is_int( $sent ) ) {
			return max( 0, $sent );
		}
		return is_string( $sent ) && preg_match( '/^\s*\d{1,4}\s*$/', $sent ) ? (int) $sent : 0;
	}

	/**
	 * Ticket sales are over for this date.
	 */
	private static function closed(): string {
		return __( 'Ticket sales for this date have closed.', 'ashbi-events' );
	}

	/**
	 * The form again, with what's wrong.
	 *
	 * @param object    $row   Date.
	 * @param array     $typed What they sent.
	 * @param \WP_Error $wrong What's wrong.
	 */
	private static function again( object $row, array $typed, \WP_Error $wrong ): array {
		return array(
			'title'  => __( 'Tickets', 'ashbi-events' ),
			'html'   => self::top( $row ) . self::form( $row, $typed, $wrong ),
			'status' => 200,
		);
	}

	/**
	 * Tickets can't be bought for this date.
	 *
	 * @param object|null $row Date, if there is one.
	 */
	private static function sorry( ?object $row ): array {
		$open = $row && 'publish' === get_post_status( $row->event_id );
		return array(
			'title'  => __( 'Tickets', 'ashbi-events' ),
			'html'   => ( $open ? self::top( $row ) : '' ) . '<p class="ashbev-event__notice" role="alert">' . esc_html( self::closed() ) . '</p>',
			'status' => 200,
		);
	}

	/**
	 * Which event this is.
	 *
	 * @param object $row Date.
	 */
	private static function top( object $row ): string {
		$d = Details::for_date( $row );
		return sprintf( '<h1><a href="%s">%s</a></h1><p>%s</p>', esc_url( $d['link'] ), esc_html( $d['name'] ), esc_html( $d['when'] ) );
	}

	/**
	 * A price as plain text, as the shop shows it, such as "$10.00".
	 *
	 * @param float $price Price.
	 */
	private static function money( float $price ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * How the shop writes prices, for the running total.
	 *
	 * @return array{format:string,symbol:string,decimals:int,decimal:string,thousand:string}
	 */
	private static function money_format(): array {
		return array(
			'format'   => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' ),
			'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'decimals' => wc_get_price_decimals(),
			'decimal'  => wc_get_price_decimal_separator(),
			'thousand' => wc_get_price_thousand_separator(),
		);
	}
}
