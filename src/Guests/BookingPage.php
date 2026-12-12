<?php
/**
 * Each booking's private page.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\EventPage;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Qr;
use Ashbi\Events\Tickets\Store as Tickets;
use Ashbi\Events\Tickets\TicketPage;

defined( 'ABSPATH' ) || exit;

/**
 * Whoever has the link can see the booking and cancel it. Staff who are signed in can check it in. Opening it never
 * changes anything, because email programs open links to check them.
 */
final class BookingPage {

	public const KEY = 'ashbev_booking';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'visit' ), 0 );
	}

	/**
	 * A booking's address.
	 *
	 * @param object $guest Booking.
	 */
	public static function url( object $guest ): string {
		return home_url( '/?' . self::KEY . '=' . $guest->token );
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
		$guest = Store::by_token( $token );
		$row   = $guest ? Dates::get( $guest->date_id ) : null;
		if ( ! $row ) {
			return array(
				'title'  => __( 'Not found', 'ashbi-events' ),
				'html'   => '<h1>' . esc_html__( 'We couldn\'t find that booking.', 'ashbi-events' ) . '</h1><p>' . esc_html__( 'Check the link in your email. The booking may also have been deleted.', 'ashbi-events' ) . '</p>',
				'status' => 404,
			);
		}

		if ( 'POST' === $method ) {
			$do      = is_string( $post['do'] ?? null ) ? $post['do'] : '';
			$more    = '';
			$tickets = self::ticketed( $guest );
			if ( $tickets ) {
				// Ticket holders can't cancel themselves, and each seat checks in from its own ticket's code.
				$do = '';
			}
			if ( 'cancel' === $do && ! Places::started( $row ) ) {
				Booking::cancel( $guest->id );
			} elseif ( in_array( $do, array( 'in', 'out' ), true ) && self::may( 'ashbev_in_' . $guest->id, $post ) ) {
				$more = Booking::check_in( $guest->id, 'in' === $do ) && 'in' === $do ? '&ashbev_in=1' : '';
			}
			return array( 'redirect' => self::url( $guest ) . $more );
		}
		return array(
			'title'  => Fields::get( $guest->event_id )['name'],
			'html'   => self::html( $guest, $row, isset( $get['ashbev_in'] ) ),
			'status' => 200,
		);
	}

	/**
	 * May this person check in, and did they mean to? Shared with each ticket's page.
	 *
	 * @param string $action The nonce's action.
	 * @param array  $post   What was sent.
	 */
	public static function may( string $action, array $post ): bool {
		return current_user_can( Access::CAP ) && is_string( $post['_wpnonce'] ?? null ) && wp_verify_nonce( $post['_wpnonce'], $action );
	}

	/**
	 * Is this a booking made by buying tickets? It has a code for each seat instead of one for the group.
	 *
	 * @param object $guest Booking.
	 */
	private static function ticketed( object $guest ): bool {
		return 'order' === $guest->source || array() !== Tickets::for_guest( $guest->id );
	}

	/**
	 * The page.
	 *
	 * @param object $guest Booking.
	 * @param object $row   Date.
	 * @param bool   $just  They've just been checked in.
	 */
	private static function html( object $guest, object $row, bool $just ): string {
		$event   = Fields::get( $row->event_id );
		$on      = 'on' === $row->status;
		$seated  = 'booked' === $guest->status;
		$public  = Feed::is_public( $row->event_id );
		$name    = esc_html( $event['name'] );
		$tickets = self::ticketed( $guest );

		if ( ! current_user_can( Access::CAP ) ) {
			$html = '';
		} elseif ( $tickets ) {
			$html = '<div class="ashbev-booking__staff" role="status"><p>' . esc_html__( 'Check in each ticket from its own code.', 'ashbi-events' ) . '</p></div>';
		} else {
			$html = self::staff( $guest, $row, $just );
		}
		$html .= '<h1>' . ( $public ? sprintf( '<a href="%s">%s</a>', esc_url( Details::link( $row ) ), $name ) : $name ) . '</h1>';

		if ( 'cancelled' === $guest->status ) {
			$say = __( 'This booking is cancelled.', 'ashbi-events' );
		} elseif ( ! $on ) {
			$say = __( 'This date is cancelled.', 'ashbi-events' );
		} elseif ( $seated ) {
			$say = __( 'You\'re in', 'ashbi-events' );
		} elseif ( 'held' === $guest->status ) {
			$say = __( 'Waiting for payment. Your tickets appear here once it\'s paid.', 'ashbi-events' );
		} else {
			$say = __( 'You\'re on the waiting list', 'ashbi-events' );
		}
		$html .= '<p class="ashbev-event__notice"><strong>' . esc_html( $say ) . '</strong>' . ( $on && 'waiting' === $guest->status ? ' ' . esc_html__( 'We\'ll email you if a place opens up.', 'ashbi-events' ) : '' ) . '</p>';

		$fact  = static fn( string $label, string $value ): string => '<div><dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd></div>';
		$html .= '<dl class="ashbev-event__facts">' . $fact( __( 'When', 'ashbi-events' ), esc_html( Details::when( $row ) ) );
		$place = EventPage::place( $row, $event, $seated && $on );
		if ( '' !== $place ) {
			$html .= $fact( __( 'Where', 'ashbi-events' ), $place );
		}
		/* translators: %d: how many people. */
		$html .= $fact( __( 'Booked for', 'ashbi-events' ), esc_html( $guest->name ) . ' · ' . esc_html( sprintf( _n( '%d person', '%d people', $guest->seats, 'ashbi-events' ), $guest->seats ) ) ) . '</dl>';

		if ( $seated && $on ) {
			$html .= $tickets
				? TicketPage::codes( $guest )
				: '<div class="ashbev-booking__code">' . Qr::svg( self::url( $guest ) ) . '<p>' . esc_html__( 'Show this at the door.', 'ashbi-events' ) . '</p></div>';
			$html .= $public ? '<div class="ashbev-event__press">' . EventPage::calendar( $row ) . '</div>' : '';
		}
		if ( 'cancelled' === $guest->status || ! $on ) {
			return $html;
		}
		if ( $tickets ) {
			$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
			/* translators: %s: the site's name. */
			return $html . '<p class="ashbev-booking__contact">' . esc_html( sprintf( __( 'To cancel, contact %s.', 'ashbi-events' ), '' === $site ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : $site ) ) . '</p>';
		}
		if ( ! Places::started( $row ) ) {
			$html .= sprintf(
				'<details class="ashbev-booking__cancel"><summary>%s</summary><form method="post" action="%s"><button class="ashbev-button is-quiet" name="do" value="cancel">%s</button></form></details>',
				esc_html__( 'Cancel my booking', 'ashbi-events' ),
				esc_url( self::url( $guest ) ),
				esc_html__( 'Yes, cancel it', 'ashbi-events' )
			);
		}
		return $html;
	}

	/**
	 * Checking in, for staff.
	 *
	 * @param object $guest Booking.
	 * @param object $row   Date.
	 * @param bool   $just  They've just been checked in.
	 */
	private static function staff( object $guest, object $row, bool $just ): string {
		if ( 'booked' !== $guest->status || 'on' !== $row->status ) {
			return self::refused( __( 'Not booked: no place to check in.', 'ashbi-events' ) );
		}
		/* translators: 1: a name. 2: how many people. */
		$who = sprintf( _n( '%1$s, %2$d person', '%1$s, %2$d people', $guest->seats, 'ashbi-events' ), $guest->name, $guest->seats );
		return self::panel( self::url( $guest ), 'ashbev_in_' . $guest->id, $row, $guest->checked_utc, $who, $just );
	}

	/**
	 * Staff can't check this in: why. Shared with each ticket's page.
	 *
	 * @param string $why Plain text.
	 */
	public static function refused( string $why ): string {
		return '<div class="ashbev-booking__staff is-bad" role="status"><strong>' . esc_html( $why ) . '</strong></div>';
	}

	/**
	 * What staff see to check in a booking or a ticket: whose it is, a warning on the wrong day, then Check in, or when
	 * it already was and Undo. Shared with each ticket's page.
	 *
	 * @param string      $url     The page, to send the buttons to.
	 * @param string      $action  The nonce's action.
	 * @param object      $row     Date.
	 * @param string|null $checked When it was checked in (UTC), or null.
	 * @param string      $who     Plain text: whose it is.
	 * @param bool        $just    It's just been checked in.
	 * @param string      $warn    Plain text staff must see first, such as "Pay at the door"; '' for none.
	 */
	public static function panel( string $url, string $action, object $row, ?string $checked, string $who, bool $just, string $warn = '' ): string {
		$button = static fn( string $do, string $text ): string => sprintf(
			'<form method="post" action="%s"><input type="hidden" name="_wpnonce" value="%s"><button class="ashbev-button" name="do" value="%s">%s</button></form>',
			esc_url( $url ),
			esc_attr( wp_create_nonce( $action ) ),
			esc_attr( $do ),
			esc_html( $text )
		);
		$today  = (string) wp_date( 'Y-m-d', Sync::now() );
		$yester = (string) wp_date( 'Y-m-d', Sync::now() - 12 * HOUR_IN_SECONDS );
		$wrong  = substr( $row->start_local, 0, 10 ) > $today || substr( $row->end_local, 0, 10 ) < $yester;
		/* translators: %s: day and time. */
		$html  = $wrong ? '<p><strong>' . esc_html( sprintf( __( 'This is for %s, not today.', 'ashbi-events' ), Details::when( $row ) ) ) . '</strong></p>' : '';
		$html .= '' !== $warn ? '<p><strong>' . esc_html( $warn ) . '</strong></p>' : '';
		if ( null === $checked ) {
			$html .= '<p>' . esc_html( $who ) . '</p>' . $button( 'in', __( 'Check in', 'ashbi-events' ) );
		} else {
			$time = wp_date( (string) get_option( 'time_format' ), strtotime( $checked . ' UTC' ) );
			/* translators: %s: a time. */
			$html .= '<p><strong>' . esc_html( $just ? __( 'Checked in.', 'ashbi-events' ) : sprintf( __( 'Already checked in at %s', 'ashbi-events' ), $time ) ) . '</strong></p>' . $button( 'out', __( 'Undo', 'ashbi-events' ) );
		}
		return '<div class="ashbev-booking__staff' . ( $wrong || '' !== $warn || ( $checked && ! $just ) ? ' is-bad' : '' ) . '" role="status">' . $html . '</div>';
	}
}
