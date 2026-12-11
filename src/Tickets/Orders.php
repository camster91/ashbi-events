<?php
/**
 * WooCommerce orders, for seats.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The thin layer between WooCommerce's orders and Seats. A basket holds nothing: seats are held when an order is
 * placed, for WooCommerce's "Hold stock (minutes)", and kept while an order waits for a bank transfer or cheque. Never
 * changes an order's status, refunds or calls a gateway. Orders are only read through WooCommerce's own classes.
 */
final class Orders {

	/**
	 * Order line meta: the date's ID, and the ticket type's id.
	 */
	public const DATE = '_ashbev_date';
	public const TYPE = '_ashbev_type';

	/**
	 * Hook in. Only when WooCommerce is ready (see Shop).
	 */
	public static function register(): void {
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'checkout' ) );
		add_action( 'woocommerce_before_pay_action', array( self::class, 'pay' ) );
		add_action( 'woocommerce_order_status_on-hold', array( self::class, 'keep' ) );
		// Before WooCommerce's own emails, which go at 10.
		add_action( 'woocommerce_order_status_processing', array( self::class, 'paid' ), 5 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'paid' ), 5 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'refunded' ) );
		add_action( 'woocommerce_before_delete_order', array( Needs::class, 'forget' ) );
		add_action( 'admin_post_ashbev_issue', array( Needs::class, 'handle' ) );
		add_action( 'woocommerce_order_status_failed', array( self::class, 'release' ) );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'release' ) );
		add_action( 'woocommerce_trash_order', array( self::class, 'release' ) );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'release' ) );
		// Orders kept as posts can be trashed or deleted as posts, without WooCommerce's own hooks.
		add_action( 'wp_trash_post', array( self::class, 'post_gone' ) );
		add_action( 'before_delete_post', array( self::class, 'post_gone' ) );
	}

	/**
	 * How long an order waiting for payment holds its seats: WooCommerce's "Hold stock (minutes)", or 60 if that's
	 * blank or 0.
	 */
	public static function hold_minutes(): int {
		$minutes = (int) get_option( 'woocommerce_hold_stock_minutes', '' );
		return $minutes > 0 ? $minutes : 60;
	}

	/**
	 * An order's ticket lines, for Seats. A line whose product isn't that date's ticket has no type, so it can't hold.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int,array{item:int,date:int,type:string,qty:int}>
	 */
	public static function lines( \WC_Order $order ): array {
		$out = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$date = $item instanceof \WC_Order_Item_Product ? $item->get_meta( self::DATE ) : '';
			if ( ! is_numeric( $date ) || (int) $date < 1 ) {
				continue;
			}
			$type  = (string) $item->get_meta( self::TYPE );
			$which = Products::which( (int) $item->get_product_id() );
			$row   = Dates::get( (int) $date );
			if ( ! $which || $which['type'] !== $type || ( $row && $row->event_id !== $which['event'] ) ) {
				$type = '';
			}
			$out[] = array(
				'item' => (int) $item_id,
				'date' => (int) $date,
				'type' => $type,
				'qty'  => (int) $item->get_quantity(),
			);
		}
		return $out;
	}

	/**
	 * An order was placed, or is about to be paid: hold its seats, or stop it before it's paid. Draft orders, and
	 * orders that aren't waiting for payment, hold nothing.
	 *
	 * @param mixed $order Order.
	 * @param bool  $draft The block checkout is placing its draft order now.
	 * @throws RouteException When there isn't room, or the tickets can't be bought; the checkouts show its message.
	 */
	public static function placed( $order, bool $draft = false ): void {
		if ( ! $order instanceof \WC_Order || ! $order->has_status( $draft ? array( 'checkout-draft', 'pending', 'failed' ) : array( 'pending', 'failed' ) ) ) {
			return;
		}
		$done = Seats::hold( $order->get_id(), self::lines( $order ), self::who( $order ), gmdate( 'Y-m-d H:i:s', Sync::now() + self::hold_minutes() * MINUTE_IN_SECONDS ) );
		if ( is_wp_error( $done ) ) {
			// Plain text: both checkouts escape it where they show it.
			throw new RouteException( 'ashbev_' . $done->get_error_code(), $done->get_error_message(), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * The block checkout placed an order. It's still the draft order the checkout page made, and becomes "pending" only
	 * after this, as it's paid; so this is when it's placed. It also runs when "Pay for this order" is paid this way.
	 *
	 * @param mixed $order Order.
	 * @throws RouteException As placed(). The block checkout shows its message.
	 */
	public static function checkout( $order ): void {
		self::placed( $order, true );
	}

	/**
	 * The classic checkout placed an order. When the cart changed since it last placed one for this visit, it made a
	 * new order: the one it was waiting on lets its seats go first, so the buyer's own seats don't stand in their way.
	 *
	 * @param mixed $order_id Order.
	 * @param mixed $posted   What was sent.
	 * @param mixed $order    Order.
	 * @throws RouteException As placed(). WooCommerce shows its message.
	 */
	public static function classic( $order_id, $posted = array(), $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$was = WC()->session ? absint( WC()->session->get( 'order_awaiting_payment' ) ) : 0;
		if ( $was && $was !== $order->get_id() ) {
			$old = wc_get_order( $was );
			if ( $old instanceof \WC_Order && $old->has_status( array( 'pending', 'failed' ) ) ) {
				self::release( $was );
			}
		}
		self::placed( $order );
	}

	/**
	 * Someone is about to pay from "Pay for this order". A hold that ran out is held again if there's room. If not,
	 * WooCommerce shows why and doesn't take the payment.
	 *
	 * @param mixed $order Order.
	 */
	public static function pay( $order ): void {
		try {
			self::placed( $order );
		} catch ( \Exception $e ) {
			if ( ! WC()->session && function_exists( 'wc_load_cart' ) ) {
				wc_load_cart();
			}
			wc_add_notice( $e->getMessage(), 'error' );
		}
	}

	/**
	 * Waiting for a bank transfer or cheque: keep its seats until the owner decides.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function keep( $order_id ): void {
		try {
			Seats::keep( absint( $order_id ) );
		} catch ( \RuntimeException $e ) {
			self::note( absint( $order_id ), __( 'Its ticket seats couldn\'t be kept while it waits, because lots of people were buying tickets at once. They\'re checked for room again when it\'s paid.', 'ashbi-events' ) );
		}
	}

	/**
	 * Paid (processing or completed): issue its tickets, once. Cash on delivery isn't paid until it's completed, so its
	 * tickets say "Pay at the door" until then. If its seats were let go and there's no room now, or its date was
	 * cancelled, no tickets are issued and the owner is told: on the order, in "Needs you", and by one email.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function paid( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order || ! $order->is_paid() ) {
			return;
		}
		$lines = self::lines( $order );
		if ( ! $lines && ! \Ashbi\Events\Guests\Store::for_orders( array( $order->get_id() ) ) ) {
			return; // No tickets in it.
		}
		$door = 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' );
		try {
			$done = Seats::issue( $order->get_id(), $lines, self::who( $order ), $door ? 'door' : '' );
		} catch ( \RuntimeException $e ) {
			self::note( $order->get_id(), __( 'Its tickets couldn\'t be issued, because lots of people were buying tickets at once. Change its status to Processing again to try again.', 'ashbi-events' ) );
			return;
		}
		if ( ! $door ) {
			Seats::settled( $order->get_id() );
		}
		$bad = array_filter( $done, static fn( string $what ): bool => in_array( $what, array( 'full', 'off' ), true ) );
		if ( ! $bad ) {
			return;
		}
		$data = array(
			'number' => (string) $order->get_order_number(),
			'dates'  => $bad,
			'some'   => count( $bad ) < count( $done ),
		);
		if ( Needs::add( $order->get_id(), 'late', $data ) ) {
			self::note( $order->get_id(), Needs::text( array( 'kind' => 'late', 'data' => $data ) ) );
		}
	}

	/**
	 * "Issue tickets anyway", for an order paid late: its tickets, over capacity. Not for a cancelled date.
	 *
	 * @param int $order_id Order.
	 * @return string What to tell the owner: issued, unpaid or failed.
	 */
	public static function anyway( int $order_id ): string {
		$need  = Needs::get( $order_id, 'late' );
		$order = wc_get_order( $order_id );
		if ( ! $need || ! $order instanceof \WC_Order ) {
			return 'failed';
		}
		if ( ! $order->is_paid() ) {
			return 'unpaid';
		}
		$door = 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' );
		try {
			$done = Seats::issue( $order_id, self::lines( $order ), self::who( $order ), $door ? 'door' : '', true );
		} catch ( \RuntimeException $e ) {
			return 'failed';
		}
		$off = array_filter( $done, static fn( string $what ): bool => 'off' === $what );
		if ( $off ) {
			Needs::add( $order_id, 'late', array( 'dates' => $off ) + $need['data'] );
		} else {
			Needs::done( $order_id, 'late' );
		}
		if ( ! in_array( 'issued', $done, true ) ) {
			return 'failed';
		}
		$user = wp_get_current_user();
		/* translators: %s: who pressed the button. */
		self::note( $order_id, sprintf( __( 'Tickets issued anyway by %s, over the date\'s capacity.', 'ashbi-events' ), $user->exists() ? $user->display_name : __( 'someone', 'ashbi-events' ) ) );
		return 'issued';
	}

	/**
	 * Refunded, in part or in full: the owner has dealt with a late payment.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function refunded( $order_id ): void {
		Needs::done( absint( $order_id ), 'late' );
	}

	/**
	 * Failed, cancelled, trashed or deleted: let its held seats go. Tickets it paid for stay.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function release( $order_id ): void {
		try {
			Seats::release( absint( $order_id ) );
		} catch ( \RuntimeException $e ) {
			self::note( absint( $order_id ), __( 'Its ticket seats couldn\'t be let go, because lots of people were buying tickets at once. They\'ll be free once its hold runs out, or change its status again.', 'ashbi-events' ) );
		}
	}

	/**
	 * A post is being trashed or deleted: if it's an order kept as a post, let its held seats go. When orders are kept in
	 * WooCommerce's own tables, a post is only a copy kept in step, so it going says nothing about the order.
	 *
	 * @param mixed $post_id Post.
	 */
	public static function post_gone( $post_id ): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() && 'shop_order' === get_post_type( absint( $post_id ) ) ) {
			self::release( $post_id );
		}
	}

	/**
	 * Who an order is for: the billing name and email.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{name:string,email:string}
	 */
	private static function who( \WC_Order $order ): array {
		return array(
			'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'email' => $order->get_billing_email(),
		);
	}

	/**
	 * Note something on an order, if it's still there.
	 *
	 * @param int    $order_id Order.
	 * @param string $text     What.
	 */
	private static function note( int $order_id, string $text ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && 'trash' !== $order->get_status() ) {
			$order->add_order_note( $text );
		}
	}
}
