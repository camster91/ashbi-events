<?php
/**
 * Tickets on WooCommerce's order page and in its emails.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\Style;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

/**
 * The order-received page and My account's order show each ticket's code. The customer's order emails link to the
 * booking's page instead of holding the codes, because email programs block some images. Only when WooCommerce is
 * ready (see Shop).
 */
final class Receipt {

	/**
	 * Which hook showed an order's tickets on this request, by order: they show once a page.
	 *
	 * @var array<int,string>
	 */
	private static array $shown = array();

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'after_table' ) );
		// After WooCommerce's own order details, which show them already, unless a theme or the block order page left
		// them out.
		add_action( 'woocommerce_thankyou', array( self::class, 'thank_you' ), 20 );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'in_email' ), 10, 3 );
	}

	/**
	 * Below the order's table, on the order-received page and My account's order.
	 *
	 * @param mixed $order Order.
	 */
	public static function after_table( $order ): void {
		self::show( $order, 'table' );
	}

	/**
	 * On the order-received page.
	 *
	 * @param mixed $order_id Order.
	 */
	public static function thank_you( $order_id ): void {
		self::show( is_numeric( $order_id ) ? wc_get_order( absint( $order_id ) ) : $order_id, 'thanks' );
	}

	/**
	 * In WooCommerce's emails.
	 *
	 * @param mixed $order    Order.
	 * @param mixed $to_admin Sent to the shop's owner.
	 * @param mixed $plain    Plain text.
	 */
	public static function in_email( $order, $to_admin = false, $plain = false ): void {
		if ( $order instanceof \WC_Order ) {
			self::email( $order, (bool) $to_admin, (bool) $plain );
		}
	}

	/**
	 * An order's tickets, to show on a page: each booking's codes, or that they come once it's paid. '' for an order
	 * without tickets.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function order( \WC_Order $order ): string {
		$html = '';
		foreach ( Guests::for_orders( array( $order->get_id() ) ) as $guest ) {
			$row = Dates::get( $guest->date_id );
			if ( ! $row || 'cancelled' === $guest->status ) {
				continue;
			}
			$html .= '<h3>' . esc_html( Fields::get( $row->event_id )['name'] ) . '</h3><p>' . esc_html( Details::when( $row ) ) . '</p>';
			if ( 'on' !== $row->status ) {
				$html .= '<p><strong>' . esc_html__( 'This date is cancelled.', 'ashbi-events' ) . '</strong></p>';
			} elseif ( 'booked' === $guest->status ) {
				$html .= TicketPage::codes( $guest ) . '<p><a href="' . esc_url( BookingPage::url( $guest ) ) . '">' . esc_html__( 'See your tickets', 'ashbi-events' ) . '</a></p>';
			} else {
				$html .= '<p>' . esc_html__( 'Waiting for payment. Your tickets appear here once it\'s paid.', 'ashbi-events' ) . '</p>';
			}
		}
		if ( '' === $html ) {
			return '';
		}
		Style::load();
		return '<section class="ashbev-receipt"><h2>' . esc_html__( 'Your tickets', 'ashbi-events' ) . '</h2>' . $html . '</section>';
	}

	/**
	 * In a customer's order email, once the tickets are issued: "See your tickets" and each booking's page. No codes or
	 * other pictures. Nothing for the shop's owner, or while it waits for payment.
	 *
	 * @param \WC_Order $order    Order.
	 * @param bool      $to_admin Sent to the shop's owner.
	 * @param bool      $plain    Plain text.
	 */
	public static function email( \WC_Order $order, bool $to_admin, bool $plain ): void {
		if ( $to_admin ) {
			return;
		}
		$lines = array();
		foreach ( Guests::for_orders( array( $order->get_id() ) ) as $guest ) {
			$row = Dates::get( $guest->date_id );
			if ( ! $row || 'booked' !== $guest->status || 'on' !== $row->status ) {
				continue;
			}
			$lines[] = array( Fields::get( $row->event_id )['name'] . ', ' . Details::when( $row ), BookingPage::url( $guest ) );
		}
		if ( ! $lines ) {
			return;
		}
		$see = __( 'See your tickets', 'ashbi-events' );
		if ( $plain ) {
			$text = "\n" . __( 'Your tickets', 'ashbi-events' ) . "\n\n";
			foreach ( $lines as [ $what, $url ] ) {
				$text .= $what . "\n" . $see . ': ' . $url . "\n\n";
			}
			// Plain text: no tags or HTML entities, so "St. Mary's" reads as it is, and the address as it is.
			echo wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text, not HTML.
			return;
		}
		$html = '<h2>' . esc_html__( 'Your tickets', 'ashbi-events' ) . '</h2>';
		foreach ( $lines as [ $what, $url ] ) {
			$html .= '<p>' . esc_html( $what ) . '<br><a href="' . esc_url( $url ) . '">' . esc_html( $see ) . '</a></p>';
		}
		echo '<div class="ashbev-receipt-email" style="margin-bottom:40px">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
	}

	/**
	 * Show an order's tickets on a page, once: whichever hook comes first shows them.
	 *
	 * @param mixed  $order Order.
	 * @param string $hook  Which hook asks.
	 */
	private static function show( $order, string $hook ): void {
		if ( ! $order instanceof \WC_Order || ( self::$shown[ $order->get_id() ] ?? $hook ) !== $hook ) {
			return;
		}
		$html = self::order( $order );
		if ( '' !== $html ) {
			self::$shown[ $order->get_id() ] = $hook;
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		}
	}
}
