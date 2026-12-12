<?php
/**
 * WooCommerce refunds, for tickets.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Admin\GuestList;
use Ashbi\Events\Admin\Menu;
use Ashbi\Events\Event\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Only the owner refunds, in WooCommerce; this follows. A refund of so many tickets cancels that many: unused ones
 * first, newest first. A refund of an amount only asks the owner which to cancel ("Needs you"). A fully refunded
 * order, or one cancelled after its tickets were issued, cancels them all, checked in or not. Never refunds, calls a
 * gateway or changes an order's status.
 */
final class Refunds {

	/**
	 * Hook in. Only when WooCommerce is ready (see Shop).
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_refunded', array( self::class, 'refunded' ), 10, 2 );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'all' ) );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'all' ) );
		add_action( 'admin_post_ashbev_choose', array( self::class, 'handle' ) );
	}

	/**
	 * A refund was made. WooCommerce marks a fully refunded order "Refunded" before this, which has cancelled its
	 * tickets already.
	 *
	 * @param mixed $order_id  Order.
	 * @param mixed $refund_id Refund.
	 */
	public static function refunded( $order_id, $refund_id = 0 ): void {
		$order_id = absint( $order_id );
		self::dealt( $order_id, 'late' ); // The owner has dealt with a late payment.
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( absint( $refund_id ) );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund || $refund->get_parent_id() !== $order_id ) {
			return;
		}
		// Only ticket lines say which tickets: a fee or shipping line always has a quantity of 1.
		$tickets = array_column( Orders::lines( $order ), 'item' );
		$counts  = array();
		$named   = false;
		foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $line ) {
			$item = (int) $line->get_meta( '_refunded_item_id' );
			if ( ! in_array( $item, $tickets, true ) ) {
				continue;
			}
			$named = true;
			$count = abs( (int) $line->get_quantity() );
			if ( $count ) {
				$counts[ $item ] = ( $counts[ $item ] ?? 0 ) + $count;
			}
		}
		try {
			if ( $counts ) {
				self::cancelled( $order_id, Seats::cancel_items( $order_id, $counts ) );
				return;
			}
			if ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) && ! $named ) {
				return; // It was only about something else in the order.
			}
		} catch ( \RuntimeException $e ) {
			Orders::note( $order_id, __( 'Its tickets couldn\'t be cancelled, because lots of people were buying tickets at once.', 'ashbi-events' ) );
		}
		if ( (float) $refund->get_amount() > 0 ) {
			self::ask( $order, (float) $refund->get_amount() ); // An amount only: which tickets is the owner's to say.
		}
	}

	/**
	 * Fully refunded, or cancelled: cancel all its tickets and free their seats. A cancelled order that was never paid
	 * has only held seats, and they go too.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function all( $order_id ): void {
		$order_id = absint( $order_id );
		$order    = wc_get_order( $order_id );
		self::dealt( $order_id, 'refund' );
		if ( $order instanceof \WC_Order && $order->has_status( 'refunded' ) ) {
			self::dealt( $order_id, 'late' );
		}
		try {
			self::cancelled( $order_id, Seats::cancel_order( $order_id ) );
		} catch ( \RuntimeException $e ) {
			Orders::note( $order_id, __( 'Its tickets couldn\'t be cancelled, because lots of people were buying tickets at once. Change its status again to try again.', 'ashbi-events' ) );
		}
	}

	/**
	 * The owner chose which of an order's tickets a refund was for: cancel them, free their seats, and stop asking.
	 * Only its valid tickets can be chosen. If none of those chosen could be (a stale form), it keeps asking, unless the
	 * order has no valid tickets left to choose.
	 *
	 * @param int   $order_id   Order.
	 * @param int[] $ticket_ids Tickets.
	 * @return int How many were cancelled.
	 * @throws \RuntimeException When too many people are buying at once.
	 */
	public static function choose( int $order_id, array $ticket_ids ): int {
		$ids = array();
		foreach ( Store::for_order( $order_id ) as $ticket ) {
			if ( 'valid' === $ticket->status && in_array( $ticket->id, array_map( 'intval', $ticket_ids ), true ) ) {
				$ids[] = $ticket->id;
			}
		}
		$count = $ids ? Seats::cancel( $ids ) : 0;
		// A stale form cancels nothing: keep asking, unless there's nothing left to choose.
		if ( $count || ! in_array( 'valid', array_column( Store::for_order( $order_id ), 'status' ), true ) ) {
			self::dealt( $order_id, 'refund' );
		}
		if ( $count ) {
			$user = wp_get_current_user();
			/* translators: 1: how many tickets. 2: who chose them. */
			Orders::note( $order_id, sprintf( _n( '%1$d ticket cancelled by %2$s for a refund. Its seat is free again.', '%1$d tickets cancelled by %2$s for a refund. Their seats are free again.', $count, 'ashbi-events' ), $count, $user->exists() ? $user->display_name : __( 'someone', 'ashbi-events' ) ) );
		}
		return $count;
	}

	/**
	 * "Cancel the ticked tickets" or "Keep them all" was pressed, in "Needs you".
	 */
	public static function handle(): void {
		$order_id = isset( $_POST['order'] ) && is_scalar( $_POST['order'] ) ? absint( $_POST['order'] ) : 0;
		check_admin_referer( 'ashbev_choose_' . $order_id );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_die( esc_html__( 'You can\'t change events. Ask whoever runs this site.', 'ashbi-events' ), 403 );
		}
		$does    = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$tickets = isset( $_POST['tickets'] ) && is_array( $_POST['tickets'] ) ? array_map( 'absint', wp_unslash( $_POST['tickets'] ) ) : array();
		if ( ! Needs::get( $order_id, 'refund' ) ) {
			$said = 'failed';
		} elseif ( 'keep' === $does ) {
			Needs::done( $order_id, 'refund' );
			$said = 'kept';
		} elseif ( 'cancel' !== $does ) {
			$said = 'failed';
		} elseif ( ! $tickets ) {
			$said = 'pick';
		} else {
			try {
				$said = self::choose( $order_id, $tickets ) ? 'chosen' : 'failed';
			} catch ( \RuntimeException $e ) {
				$said = 'busy';
			}
		}
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( array( 'ashbev_said', 'ashbev_seen' ), $back ) : Menu::url( GuestList::PAGE );
		wp_safe_redirect( add_query_arg( 'ashbev_said', $said, $back ) );
		exit;
	}

	/**
	 * A refund that didn't say which tickets: ask the owner, if the order still has tickets, valid or waiting for
	 * payment. An order refunded before it's paid gets all its tickets when it's paid, and the owner chooses then.
	 * Amounts not chosen for yet add up.
	 *
	 * @param \WC_Order $order  Order.
	 * @param float     $amount How much this refund was.
	 */
	private static function ask( \WC_Order $order, float $amount ): void {
		$order_id = $order->get_id();
		if ( $order->has_status( array( 'refunded', 'cancelled' ) ) || ! array_intersect( array( 'valid', 'held' ), array_column( Store::for_order( $order_id ), 'status' ) ) ) {
			return;
		}
		$was   = Needs::get( $order_id, 'refund' );
		$total = round( (float) ( $was['data']['total'] ?? 0 ) + $amount, 4 );
		$data  = array(
			'number' => (string) $order->get_order_number(),
			'total'  => $total,
			'amount' => self::money( $total, $order->get_currency() ),
		);
		if ( Needs::add( $order_id, 'refund', $data ) ) {
			Orders::note( $order_id, Needs::text( array( 'kind' => 'refund', 'data' => $data ) ) );
		}
	}

	/**
	 * An order's entry in "Needs you" is dealt with, if it has one. Most orders have none, so most don't wait for the
	 * entries' lock.
	 *
	 * @param int    $order_id Order.
	 * @param string $kind     late or refund.
	 */
	private static function dealt( int $order_id, string $kind ): void {
		if ( Needs::get( $order_id, $kind ) ) {
			Needs::done( $order_id, $kind );
		}
	}

	/**
	 * Say on the order that tickets were cancelled for a refund.
	 *
	 * @param int $order_id Order.
	 * @param int $count    How many.
	 */
	private static function cancelled( int $order_id, int $count ): void {
		if ( $count ) {
			/* translators: %d: how many tickets. */
			Orders::note( $order_id, sprintf( _n( '%d ticket cancelled. Its seat is free again.', '%d tickets cancelled. Their seats are free again.', $count, 'ashbi-events' ), $count ) );
		}
	}

	/**
	 * An amount as WooCommerce shows prices, in plain text for an email or order note: "$10.00".
	 *
	 * @param float  $amount   How much.
	 * @param string $currency The order's currency.
	 */
	private static function money( float $amount, string $currency ): string {
		return trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
