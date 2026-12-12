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
	 * cancelled, no tickets are issued and the owner is told: on the order, in "Needs you", and by one email. If it asks
	 * for more tickets than it held (the owner added some) and there's no room for them, it gets what it held, and the
	 * owner is told the same way. Once its tickets are issued later, as when a seat frees, "Needs you" lets it go.
	 *
	 * Tickets refunded before it was paid aren't issued, and the seats they held go; if every one was, nothing is
	 * issued and its held seats all go. An order with a refund never opens "Needs you" again: the refund dealt with it.
	 * Tickets it had once and lost to a refund or a cancelled order are never issued again (see Seats::issue).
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
		$door     = 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' );
		$refunded = (float) $order->get_total_refunded() > 0 || (bool) $order->get_refunds();
		$cut      = 0;
		if ( $refunded ) {
			[ $lines, $cut ] = self::unrefunded( $order, $lines );
			if ( ! $lines ) {
				self::none_left( $order->get_id() );
				if ( ! $door ) {
					Seats::settled( $order->get_id() );
				}
				return;
			}
		}
		try {
			$done = Seats::issue( $order->get_id(), $lines, self::who( $order ), $door ? 'door' : '' );
		} catch ( \RuntimeException $e ) {
			self::note( $order->get_id(), __( 'Its tickets couldn\'t be issued, because lots of people were buying tickets at once. Change its status to Processing again to try again.', 'ashbi-events' ) );
			return;
		}
		if ( ! $door ) {
			Seats::settled( $order->get_id() );
		}
		if ( $cut && in_array( 'issued', $done, true ) ) {
			/* translators: %d: how many tickets. */
			self::note_once( $order->get_id(), sprintf( _n( '%d ticket wasn\'t issued, because it was refunded before the order was paid.', '%d tickets weren\'t issued, because they were refunded before the order was paid.', $cut, 'ashbi-events' ), $cut ) );
		}
		$bad  = array_filter( $done, static fn( string $what ): bool => in_array( $what, array( 'full', 'short', 'off' ), true ) );
		$none = array_filter( $bad, static fn( string $what ): bool => 'short' !== $what );
		if ( ! $bad ) {
			self::issued( $order->get_id() );
			return;
		}
		if ( $refunded ) {
			if ( ! $none ) {
				$why = __( 'Not all its tickets were issued, because its date is full.', 'ashbi-events' );
			} elseif ( count( $none ) < count( $done ) ) {
				$why = __( 'No tickets were issued for some of its dates, because they\'re full or were cancelled.', 'ashbi-events' );
			} else {
				$why = __( 'No tickets were issued, because its date is full or was cancelled.', 'ashbi-events' );
			}
			self::note_once( $order->get_id(), $why . ' ' . __( 'It has a refund, so it isn\'t listed in "Needs you".', 'ashbi-events' ) );
			return;
		}
		$data = array(
			'number' => (string) $order->get_order_number(),
			'dates'  => $bad,
			'some'   => count( $none ) < count( $done ),
		);
		if ( Needs::add( $order->get_id(), 'late', $data ) ) {
			self::note( $order->get_id(), Needs::text( array( 'kind' => 'late', 'data' => $data ) ) );
		}
	}

	/**
	 * An order's tickets were issued, or it has them already: it's no longer late, unless one of its dates is still
	 * short of tickets the owner has to decide about.
	 *
	 * @param int $order_id Order.
	 */
	private static function issued( int $order_id ): void {
		$need = Needs::get( $order_id, 'late' );
		if ( ! $need ) {
			return;
		}
		$short = array_filter( (array) ( $need['data']['dates'] ?? array() ), static fn( $what ): bool => 'short' === $what );
		if ( ! $short ) {
			Needs::done( $order_id, 'late' );
		} elseif ( count( $short ) < count( (array) $need['data']['dates'] ) ) {
			Needs::add( $order_id, 'late', array( 'dates' => $short, 'some' => true ) + $need['data'] );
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
	 * Failed, cancelled, trashed or deleted: let its held seats go. Issued tickets are left alone here: a trashed or
	 * deleted order keeps them, and a cancelled one has them cancelled by Refunds::all() on the same hook.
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
	 * An order's ticket lines, less what was refunded of each. A fully refunded order has none left.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $lines Its lines, from lines().
	 * @return array{0:array,1:int} The lines with tickets left, and how many tickets were refunded.
	 */
	private static function unrefunded( \WC_Order $order, array $lines ): array {
		$total = (float) $order->get_total();
		$full  = $total > 0 && (float) $order->get_total_refunded() >= $total;
		$out   = array();
		$cut   = 0;
		foreach ( $lines as $line ) {
			if ( '' === $line['type'] ) {
				continue; // Not a ticket: Seats skips it anyway.
			}
			$gone = $full ? $line['qty'] : min( $line['qty'], abs( (int) $order->get_qty_refunded_for_item( $line['item'] ) ) );
			$cut += $gone;
			if ( $line['qty'] > $gone ) {
				$line['qty'] -= $gone;
				$out[]        = $line;
			}
		}
		return array( $out, $cut );
	}

	/**
	 * Every ticket in a paid order was refunded before it was paid: none are issued, and the seats it holds go.
	 *
	 * @param int $order_id Order.
	 */
	private static function none_left( int $order_id ): void {
		try {
			$freed = Seats::release( $order_id );
		} catch ( \RuntimeException $e ) {
			self::note( $order_id, __( 'Its ticket seats couldn\'t be let go, because lots of people were buying tickets at once. Change its status to Processing again to try again.', 'ashbi-events' ) );
			return;
		}
		if ( $freed ) {
			self::note_once( $order_id, __( 'No tickets were issued, because every ticket in it was refunded before the order was paid. The seats it held are free again.', 'ashbi-events' ) );
		}
	}

	/**
	 * Note something on an order, unless it says so already.
	 *
	 * @param int    $order_id Order.
	 * @param string $text     What.
	 */
	private static function note_once( int $order_id, string $text ): void {
		foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			if ( $text === $note->content ) {
				return;
			}
		}
		self::note( $order_id, $text );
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
	public static function note( int $order_id, string $text ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && 'trash' !== $order->get_status() ) {
			$order->add_order_note( $text );
		}
	}
}
