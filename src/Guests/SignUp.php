<?php
/**
 * The form people sign up with.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Mutex;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the form, and takes what it sends. Pages may be cached for days, so it has no nonce and doesn't need one: all it
 * can do is sign up the person who's filling it in.
 */
final class SignUp {

	public const KEY = 'ashbev_rsvp';

	/**
	 * The form's ID on the page.
	 */
	public const ID = 'ashbev-rsvp';

	/**
	 * The most sign-ups from one connection in ten minutes. A whole hall may share one.
	 */
	private const LIMIT = 100;

	/**
	 * How long LIMIT covers, in seconds.
	 */
	private const WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Nobody types a name and email this fast, in milliseconds.
	 */
	private const TOO_FAST = 3000;

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'take' ), 0 );
		add_action( 'init', array( self::class, 'add_script' ) );
	}

	/**
	 * Tell WordPress about our script.
	 */
	public static function add_script(): void {
		wp_register_script( 'ashbev-sign-up', ASHBEV_URL . 'assets/js/sign-up.js', array(), ASHBEV_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * The part of an event's page about signing up.
	 *
	 * @param object $row Date.
	 */
	public static function section( object $row ): string {
		if ( 'on' !== $row->status || ! Places::takes( $row->event_id ) ) {
			return '';
		}
		if ( ! Places::is_open( $row ) ) {
			return Places::started( $row ) ? '<section id="' . self::ID . '"><p>' . esc_html__( 'Sign-ups for this date are closed.', 'ashbi-events' ) . '</p></section>' : '';
		}
		wp_enqueue_script( 'ashbev-sign-up' );
		return self::form( $row );
	}

	/**
	 * The form.
	 *
	 * @param object         $row   Date.
	 * @param array          $typed What they typed before, if it needs fixing.
	 * @param \WP_Error|null $wrong What needs fixing.
	 */
	public static function form( object $row, array $typed = array(), ?\WP_Error $wrong = null ): string {
		$event = Fields::get( $row->event_id );
		$left  = Places::left( $row );
		$full  = 0 === $left;
		$most  = min( Booking::MOST, Places::capacity( $row ) ?? Booking::MOST );
		$text  = static fn( string $key ): string => isset( $typed[ $key ] ) && is_scalar( $typed[ $key ] ) ? (string) $typed[ $key ] : '';
		$say   = static fn( string $key ): string => $wrong ? $wrong->get_error_message( $key ) : '';
		$box   = static function ( string $key, string $label, string $more ) use ( $say ): string {
			$id  = "ashbev-signup-$key";
			$bad = $say( $key );
			return sprintf(
				'<p class="ashbev-signup__box"><label for="%1$s">%2$s</label>%3$s%4$s</p>',
				$id,
				esc_html( $label ),
				str_replace( '@', "id=\"$id\" name=\"ashbev[$key]\"" . ( $bad ? " aria-invalid=\"true\" aria-describedby=\"$id-wrong\"" : '' ), $more ),
				$bad ? "<span class=\"ashbev-signup__wrong\" id=\"$id-wrong\">" . esc_html( $bad ) . '</span>' : ''
			);
		};

		$html = '<section id="' . self::ID . '" class="ashbev-signup"><h2>' . ( $full ? esc_html__( 'Join the waiting list', 'ashbi-events' ) : esc_html__( 'Sign up', 'ashbi-events' ) ) . '</h2>';
		$note = $wrong ? implode( ' ', array_map( array( $wrong, 'get_error_message' ), array_diff( $wrong->get_error_codes(), array( 'name', 'email', 'seats' ) ) ) ) : '';
		if ( $wrong ) {
			$html .= '<p class="ashbev-event__notice" role="alert">' . esc_html( '' === $note ? __( 'Not sent yet. Fix what\'s marked below.', 'ashbi-events' ) : $note ) . '</p>';
		}
		if ( $full && '' === $note ) {
			$html .= '<p>' . esc_html__( 'This date is full. Join the waiting list?', 'ashbi-events' ) . '</p>';
		} elseif ( $left ) {
			$html .= '<p class="ashbev-signup__left">' . esc_html( self::spots( $left ) ) . '</p>';
		}

		$html .= sprintf( '<form method="post" action="%s" data-ashbev-signup>', esc_url( home_url( '/?' . self::KEY . '=1' ) ) );
		$html .= sprintf( '<input type="hidden" name="ashbev[date]" value="%d"><input type="hidden" name="ashbev[saw]" value="%s"><input type="hidden" name="ashbev[took]" value="">', $row->id, $full ? 'full' : 'open' );
		$html .= '<div class="ashbev-sr-only" aria-hidden="true"><label>' . esc_html__( 'Leave this empty', 'ashbi-events' ) . ' <input type="text" name="ashbev[website]" tabindex="-1" autocomplete="off"></label></div>';
		$html .= $box( 'name', __( 'Your name', 'ashbi-events' ), sprintf( '<input type="text" @ value="%s" autocomplete="name" maxlength="100" required>', self::attr( $text( 'name' ) ) ) );
		$html .= $box( 'email', __( 'Your email', 'ashbi-events' ), sprintf( '<input type="email" @ value="%s" autocomplete="email" maxlength="191" required>', self::attr( $text( 'email' ) ) ) );
		$picks = '';
		for ( $n = 1; $n <= $most; $n++ ) {
			$picks .= sprintf( '<option value="%1$d"%2$s>%1$d</option>', $n, selected( (int) $text( 'seats' ), $n, false ) );
		}
		$html .= $box( 'seats', __( 'How many people, with you?', 'ashbi-events' ), "<select @>$picks</select>" );
		if ( '' !== $event['question'] ) {
			$html .= $box( 'answer', $event['question'], sprintf( '<input type="text" @ value="%s" maxlength="1000">', self::attr( $text( 'answer' ) ) ) );
		}
		$privacy = get_privacy_policy_url();
		$html   .= '<p class="ashbev-signup__small">' . esc_html__( 'We\'ll only use this for the event.', 'ashbi-events' ) . ( $privacy ? sprintf( ' <a href="%s">%s</a>', esc_url( $privacy ), esc_html__( 'Privacy policy', 'ashbi-events' ) ) : '' ) . '</p><p class="ashbev-signup__press">';
		if ( ! $full ) {
			$html .= '<button class="ashbev-button">' . esc_html( '' !== $event['join_label'] ? $event['join_label'] : __( 'Sign up', 'ashbi-events' ) ) . '</button> ';
		}
		if ( $full || ( $wrong && in_array( 'full', $wrong->get_error_codes(), true ) ) ) {
			$html .= '<button class="ashbev-button' . ( $full ? '' : ' is-quiet' ) . '" name="ashbev[wait]" value="1">' . esc_html__( 'Join the waiting list', 'ashbi-events' ) . '</button>';
		}
		return $html . '</p></form></section>';
	}

	/**
	 * Escape a value, and keep it out of the way of form()'s own marks.
	 *
	 * @param string $value Value.
	 */
	private static function attr( string $value ): string {
		return str_replace( '@', '&#64;', esc_attr( $value ) );
	}

	/**
	 * How many places are left, in words.
	 *
	 * @param int|null $left Places, or null for no limit.
	 */
	public static function spots( ?int $left ): string {
		if ( null === $left ) {
			return '';
		}
		/* translators: %d: how many places. */
		return $left ? sprintf( _n( '%d spot left', '%d spots left', $left, 'ashbi-events' ), $left ) : __( 'Full', 'ashbi-events' );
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
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		Page::send( self::answer( wp_unslash( $_POST ), $ip ) );
		// phpcs:enable
	}

	/**
	 * What to say back.
	 *
	 * @param array  $post What was sent, unslashed.
	 * @param string $ip   Where from.
	 * @return array redirect; or title, html and status.
	 */
	public static function answer( array $post, string $ip ): array {
		$typed = isset( $post['ashbev'] ) && is_array( $post['ashbev'] ) ? $post['ashbev'] : array();
		$text  = static fn( string $key ): string => is_scalar( $typed[ $key ] ?? null ) ? (string) $typed[ $key ] : '';
		$row   = Dates::get( absint( $text( 'date' ) ) );
		if ( ! $row || ! Places::is_open( $row ) ) {
			return self::sorry( new \WP_Error( 'closed', __( 'Sign-ups for this date are closed.', 'ashbi-events' ) ), $row );
		}
		if ( '' !== $text( 'website' ) || ( '' !== $text( 'took' ) && (int) $text( 'took' ) < self::TOO_FAST ) ) {
			return self::again( $row, $typed, new \WP_Error( 'spam', __( 'That didn\'t go through. Please try again.', 'ashbi-events' ) ) );
		}
		// Take a place in this connection's count first, so sign-ups at the same moment can't all see room.
		$from = 'ashbev_from_' . substr( wp_hash( $ip ), 0, 20 );
		$took = self::count( $from, 1 );
		if ( false === $took ) {
			return self::again( $row, $typed, new \WP_Error( 'spam', __( 'Lots of sign-ups came from your connection. Wait 10 minutes, then try again.', 'ashbi-events' ) ), 429 );
		}

		$guest = Booking::request( $row->id, $typed, '1' === $text( 'wait' ) );
		if ( ! is_wp_error( $guest ) ) {
			return array( 'redirect' => BookingPage::url( $guest ) );
		}
		if ( true === $took ) {
			self::count( $from, -1 ); // Only sign-ups count, so a busy hall isn't held up by typos.
		}
		switch ( $guest->get_error_code() ) {
			case 'again':
				// Only its owner's inbox gets the link, and not over and over.
				$first = Store::get( (int) $guest->get_error_data() );
				if ( $first && ! get_transient( 'ashbev_again_' . $first->id ) ) {
					set_transient( 'ashbev_again_' . $first->id, 1, 10 * MINUTE_IN_SECONDS );
					do_action( 'ashbev_booking', $first, 'waiting' === $first->status ? 'waiting' : 'booked' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- explained in Booking.
				}
				return self::sorry( $guest, $row );
			case 'closed':
				return self::sorry( $guest, $row );
			case 'full':
				if ( 0 === (int) $guest->get_error_data() && 'open' === $text( 'saw' ) ) {
					$guest = new \WP_Error( 'full', __( 'Someone just took the last spot. Join the waiting list?', 'ashbi-events' ), 0 );
				}
		}
		return self::again( $row, $typed, $guest );
	}

	/**
	 * Add one sign-up to a connection's count, or take one back. Only one request changes a count at a time. The ten
	 * minutes run from the first sign-up, and don't restart with each one.
	 *
	 * @param string $from Transient name, from a hash of the address.
	 * @param int    $by   1 to add, -1 to take back.
	 * @return bool|null True when changed; false when adding would go past LIMIT; null when the count is busy for
	 *                   longer than a moment, so it's left alone and the sign-up goes ahead rather than be refused.
	 */
	private static function count( string $from, int $by ): ?bool {
		$key = 'count-' . substr( $from, 12 );
		if ( ! Mutex::acquire( $key, 10, 1000 ) ) {
			return null;
		}
		try {
			if ( ! wp_using_ext_object_cache() ) {
				// Read what's in the database now, not what this visit saw before: another may have changed it since.
				wp_cache_delete( '_transient_' . $from, 'options' );
				wp_cache_delete( '_transient_timeout_' . $from, 'options' );
			}
			$made = self::made( $from );
			if ( $by > 0 && $made['count'] >= self::LIMIT ) {
				return false;
			}
			$count = max( 0, $made['count'] + $by );
			if ( 0 === $count ) {
				delete_transient( $from ); // Nothing counted, so the next sign-up starts the ten minutes.
				return true;
			}
			set_transient(
				$from,
				array(
					'start' => $made['start'],
					'count' => $count,
				),
				max( 1, $made['start'] + self::WINDOW - Sync::now() )
			);
			return true;
		} finally {
			Mutex::release( $key );
		}
	}

	/**
	 * How many sign-ups came from one connection in the current ten minutes, and when those ten minutes began.
	 *
	 * @param string $from Transient name, from a hash of the address.
	 * @return array{start:int,count:int}
	 */
	private static function made( string $from ): array {
		$now  = Sync::now();
		$seen = get_transient( $from );
		if ( ! is_array( $seen ) || ! isset( $seen['start'], $seen['count'] ) || (int) $seen['start'] + self::WINDOW <= $now || (int) $seen['start'] > $now ) {
			return array(
				'start' => $now,
				'count' => 0,
			);
		}
		return array(
			'start' => (int) $seen['start'],
			'count' => (int) $seen['count'],
		);
	}

	/**
	 * The form again, with what's wrong.
	 *
	 * @param object    $row    Date.
	 * @param array     $typed  What they typed.
	 * @param \WP_Error $wrong  What's wrong.
	 * @param int       $status HTTP status.
	 */
	private static function again( object $row, array $typed, \WP_Error $wrong, int $status = 200 ): array {
		return array(
			'title'  => __( 'Sign up', 'ashbi-events' ),
			'html'   => self::top( $row ) . self::form( $row, $typed, $wrong ),
			'status' => $status,
		);
	}

	/**
	 * There's nothing more to do here.
	 *
	 * @param \WP_Error   $why Why.
	 * @param object|null $row Date, if there is one.
	 */
	private static function sorry( \WP_Error $why, ?object $row ): array {
		$open = $row && 'publish' === get_post_status( $row->event_id );
		return array(
			'title'  => __( 'Sign up', 'ashbi-events' ),
			'html'   => ( $open ? self::top( $row ) : '' ) . '<p class="ashbev-event__notice" role="alert">' . esc_html( $why->get_error_message() ) . '</p>',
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
}
