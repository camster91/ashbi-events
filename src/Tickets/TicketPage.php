<?php
/**
 * Each ticket's private page.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\EventPage;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\Page;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Qr;

defined( 'ABSPATH' ) || exit;

/**
 * One page, and one code, for each seat sold. Whoever has the link sees the ticket; staff who are signed in check that
 * one seat in. Needs only our own tables, so sold tickets still check in with WooCommerce off. Opening it never changes
 * anything, because email programs open links to check them.
 */
final class TicketPage {

	public const KEY = 'ashbev_ticket';

	/**
	 * Hook in. Always, with or without WooCommerce.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'visit' ), 0 );
	}

	/**
	 * A ticket's address.
	 *
	 * @param object $ticket Ticket.
	 */
	public static function url( object $ticket ): string {
		return home_url( '/?' . self::KEY . '=' . $ticket->token );
	}

	/**
	 * Someone opened one.
	 */
	public static function visit(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- the link is the key; checking in needs a nonce, below.
		if ( ! isset( $_GET[ self::KEY ] ) ) {
			return;
		}
		$token  = is_string( $_GET[ self::KEY ] ) ? sanitize_key( $_GET[ self::KEY ] ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( $_SERVER['REQUEST_METHOD'] ) : '';
		Page::send( self::answer( $token, strtoupper( $method ), wp_unslash( $_GET ), wp_unslash( $_POST ) ) );
		// phpcs:enable
	}

	/**
	 * What to show, or do.
	 *
	 * @param string $token  From the link.
	 * @param string $method GET or POST.
	 * @param array  $get    The rest of the address.
	 * @param array  $post   What was sent.
	 * @return array redirect; or title, html and status.
	 */
	public static function answer( string $token, string $method, array $get, array $post ): array {
		$ticket = Store::by_token( $token );
		$guest  = $ticket ? Guests::get( $ticket->guest_id ) : null;
		$row    = $guest ? Dates::get( $ticket->date_id ) : null;
		if ( ! $row ) {
			return array(
				'title'  => __( 'Not found', 'ashbi-events' ),
				'html'   => '<h1>' . esc_html__( 'We couldn\'t find that ticket.', 'ashbi-events' ) . '</h1><p>' . esc_html__( 'Check the link in your email. The ticket may also have been deleted.', 'ashbi-events' ) . '</p>',
				'status' => 404,
			);
		}

		if ( 'POST' === $method ) {
			$do   = is_string( $post['do'] ?? null ) ? $post['do'] : '';
			$more = '';
			if ( in_array( $do, array( 'in', 'out' ), true ) && 'on' === $row->status && BookingPage::may( self::action( $ticket ), $post ) ) {
				$more = Store::check_in( $ticket->id, 'in' === $do ) && 'in' === $do ? '&ashbev_in=1' : '';
			}
			return array( 'redirect' => self::url( $ticket ) . $more );
		}
		return array(
			'title'  => Fields::get( $row->event_id )['name'],
			'html'   => self::html( $ticket, $guest, $row, isset( $get['ashbev_in'] ) ),
			'status' => 200,
		);
	}

	/**
	 * Each valid ticket of a booking: its code, which is its own page's address, and what it is. For the booking's
	 * page and the order page.
	 *
	 * @param object $guest Booking.
	 */
	public static function codes( object $guest ): string {
		$tickets = Store::for_guest( $guest->id );
		$labels  = self::labels( $tickets, $guest->event_id );
		$html    = '';
		foreach ( $tickets as $ticket ) {
			if ( 'valid' !== $ticket->status ) {
				continue;
			}
			$html .= sprintf(
				'<li class="ashbev-booking__code">%s<p><a href="%s">%s</a></p>%s</li>',
				Qr::svg( self::url( $ticket ) ),
				esc_url( self::url( $ticket ) ),
				esc_html( $labels[ $ticket->id ] ),
				'door' === $ticket->pay ? '<p class="ashbev-ticket__pay"><strong>' . esc_html__( 'Pay at the door', 'ashbi-events' ) . '</strong></p>' : ''
			);
		}
		return '' === $html ? '' : '<p>' . esc_html__( 'Show each code at the door, one for each person.', 'ashbi-events' ) . '</p><ul class="ashbev-booking__codes">' . $html . '</ul>';
	}

	/**
	 * What each of a booking's tickets is, by ticket: "Adult, 1 of 3". Numbered in the order they were made, so a
	 * ticket's number never changes. A type removed since is just "Ticket".
	 *
	 * @param object[] $tickets A booking's tickets, oldest first.
	 * @param int      $event_id Event.
	 * @return array<int,string>
	 */
	public static function labels( array $tickets, int $event_id ): array {
		$types = Types::get( $event_id );
		$out   = array();
		foreach ( array_values( $tickets ) as $i => $ticket ) {
			$name = (string) ( $types[ (string) $ticket->type ]['name'] ?? '' );
			/* translators: 1: a ticket type, such as Adult. 2: which ticket. 3: how many there are. */
			$out[ $ticket->id ] = sprintf( __( '%1$s, %2$d of %3$d', 'ashbi-events' ), '' === $name ? __( 'Ticket', 'ashbi-events' ) : $name, $i + 1, count( $tickets ) );
		}
		return $out;
	}

	/**
	 * The nonce's action for checking a ticket in. Not a booking's, so one can't stand for the other.
	 *
	 * @param object $ticket Ticket.
	 */
	private static function action( object $ticket ): string {
		return 'ashbev_ticket_in_' . $ticket->id;
	}

	/**
	 * The page.
	 *
	 * @param object $ticket Ticket.
	 * @param object $guest  Its booking.
	 * @param object $row    Date.
	 * @param bool   $just   It's just been checked in.
	 */
	private static function html( object $ticket, object $guest, object $row, bool $just ): string {
		$event = Fields::get( $row->event_id );
		$on    = 'on' === $row->status;
		$valid = 'valid' === $ticket->status;
		$label = self::labels( Store::for_guest( $guest->id ), $guest->event_id )[ $ticket->id ] ?? '';
		$name  = esc_html( $event['name'] );
		$door  = $valid && 'door' === $ticket->pay;

		$html  = current_user_can( Access::CAP ) ? self::staff( $ticket, $guest, $row, $label, $just ) : '';
		$html .= '<h1>' . ( Feed::is_public( $row->event_id ) ? sprintf( '<a href="%s">%s</a>', esc_url( Details::link( $row ) ), $name ) : $name ) . '</h1>';

		if ( 'cancelled' === $ticket->status ) {
			$say = __( 'This ticket is cancelled.', 'ashbi-events' );
		} elseif ( ! $on ) {
			$say = __( 'This date is cancelled.', 'ashbi-events' );
		} elseif ( ! $valid ) {
			$say = __( 'Waiting for payment. Your ticket appears here once it\'s paid.', 'ashbi-events' );
		} else {
			$say = $door ? __( 'Pay at the door', 'ashbi-events' ) : __( 'You\'re in', 'ashbi-events' );
		}
		$html .= '<p class="ashbev-event__notice"><strong>' . esc_html( $say ) . '</strong></p>';

		$fact  = static fn( string $text, string $value ): string => '<div><dt>' . esc_html( $text ) . '</dt><dd>' . $value . '</dd></div>';
		$html .= '<dl class="ashbev-event__facts">' . $fact( __( 'When', 'ashbi-events' ), esc_html( Details::when( $row ) ) );
		$place = EventPage::place( $row, $event, $valid && $on );
		if ( '' !== $place ) {
			$html .= $fact( __( 'Where', 'ashbi-events' ), $place );
		}
		$html .= $fact( __( 'Ticket', 'ashbi-events' ), esc_html( $label ) );
		$html .= $fact( __( 'Name', 'ashbi-events' ), esc_html( $guest->name ) ) . '</dl>';

		if ( $valid && $on ) {
			$html .= '<div class="ashbev-booking__code">' . Qr::svg( self::url( $ticket ) ) . '<p>' . esc_html__( 'Show this at the door.', 'ashbi-events' ) . '</p></div>';
		}
		return $html;
	}

	/**
	 * Checking in, for staff: this seat alone.
	 *
	 * @param object $ticket Ticket.
	 * @param object $guest  Its booking.
	 * @param object $row    Date.
	 * @param string $label  What it is: "Adult, 1 of 3".
	 * @param bool   $just   It's just been checked in.
	 */
	private static function staff( object $ticket, object $guest, object $row, string $label, bool $just ): string {
		if ( 'cancelled' === $ticket->status ) {
			return BookingPage::refused( __( 'Not valid: this ticket was cancelled.', 'ashbi-events' ) );
		}
		if ( 'on' !== $row->status ) {
			return BookingPage::refused( __( 'Not valid: this date is cancelled.', 'ashbi-events' ) );
		}
		if ( 'valid' !== $ticket->status ) {
			return BookingPage::refused( __( 'Not paid yet: no ticket to check in.', 'ashbi-events' ) );
		}
		return BookingPage::panel( self::url( $ticket ), self::action( $ticket ), $row, $ticket->checked_utc, $label . ' · ' . $guest->name, $just, 'door' === $ticket->pay ? __( 'Pay at the door', 'ashbi-events' ) : '' );
	}
}
