<?php
/**
 * "Email guests about this?"
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Mail\Queue;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\Store as Tickets;

defined( 'ABSPATH' ) || exit;

/**
 * When an edit changes a date people signed up for, the person who made it is asked whether to email them. Nothing is
 * sent until they press Send. The question is theirs alone and lasts a day; more edits before they answer join it, so
 * they're asked once about all of them. What each guest is sent is worked out when Send is pressed: a date that's
 * cancelled then gets "off", any other "changed".
 *
 * Orders waiting for payment aren't emailed. A cancelled date also lists every order with seats on it, paid or not, to
 * refund or cancel in WooCommerce. Nothing here refunds or changes an order.
 */
final class Ask {

	/**
	 * Kept with each user, for this site only (as a user option).
	 */
	public const META = 'ashbev_ask';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_post_ashbev_ask', array( self::class, 'handle' ) );
	}

	/**
	 * Do some work to an event, and ask about the dates with guests it changed.
	 *
	 * @param int      $event_id Event.
	 * @param callable $work     The work.
	 * @return mixed What the work returns.
	 */
	public static function watch( int $event_id, callable $work ): mixed {
		$before = $event_id ? self::look( $event_id ) : array(); // A new event has nobody signed up.
		$out    = $work();
		$user   = get_current_user_id();
		if ( ! $before || ! $user ) {
			return $out;
		}
		$after   = self::look( $event_id, array_keys( $before ) );
		$changed = array();
		foreach ( $before as $id => $was ) {
			if ( isset( $after[ $id ] ) && $after[ $id ] !== $was ) {
				$changed[] = $id;
			}
		}
		if ( $changed ) {
			$asking = self::question( $user );
			update_user_meta(
				$user,
				self::meta_key(),
				array(
					'key'   => wp_generate_password( 20, false ),
					'until' => Sync::now() + DAY_IN_SECONDS,
					'dates' => array_values( array_unique( array_merge( $asking ? $asking['dates'] : array(), $changed ) ) ),
				)
			);
		}
		return $out;
	}

	/**
	 * What guests are told about each of an event's dates that hasn't ended and has guests.
	 *
	 * @param int        $event_id Event.
	 * @param int[]|null $only     These dates, whatever they have now.
	 * @return array<int,array> By date.
	 */
	private static function look( int $event_id, ?array $only = null ): array {
		$event = Fields::get( $event_id );
		$now   = gmdate( 'Y-m-d H:i:s', Sync::now() );
		$rows  = array();
		foreach ( Dates::rows( $event_id ) as $row ) {
			if ( null === $only ? $row->end_utc >= $now : in_array( $row->id, $only, true ) ) {
				$rows[ $row->id ] = $row;
			}
		}
		if ( null === $only ) {
			$rows = array_intersect_key( $rows, array_filter( Guests::seats( array_keys( $rows ) ), static fn( array $n ): bool => $n['bookings'] > 0 ) );
		}
		$out = array();
		foreach ( $rows as $id => $row ) {
			$out[ $id ] = array(
				$row->start_local,
				$row->end_local,
				$row->all_day,
				$row->status,
				Details::place( $row, $event ),
				$event['online'] ? $event['online_url'] : '',
			);
		}
		return $out;
	}

	/**
	 * The user meta key: this site's, so on a network each site asks about its own dates.
	 */
	public static function meta_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::META;
	}

	/**
	 * This person's question, if they have one that's still open.
	 *
	 * @param int $user User.
	 * @return array{key:string,until:int,dates:int[]}|null
	 */
	private static function question( int $user ): ?array {
		$asking = $user ? get_user_meta( $user, self::meta_key(), true ) : null;
		if ( ! is_array( $asking ) ) {
			return null;
		}
		if ( (int) ( $asking['until'] ?? 0 ) < Sync::now() || empty( $asking['dates'] ) || ! is_string( $asking['key'] ?? null ) ) {
			delete_user_meta( $user, self::meta_key() );
			return null;
		}
		$asking['dates'] = array_map( 'intval', (array) $asking['dates'] );
		return $asking;
	}

	/**
	 * The dates in question that are still there, with who'd be emailed about each, and for a cancelled date its
	 * orders. Bookings waiting for payment aren't emailed: they haven't paid, and may never.
	 *
	 * @param array $asking From question().
	 * @return array<int,array{row:object,guests:int[],orders:array<int,string>}> By date.
	 */
	private static function dates( array $asking ): array {
		$out = array();
		foreach ( $asking['dates'] as $id ) {
			$row    = Dates::get( $id );
			$guests = array();
			foreach ( $row ? Guests::for_date( $id ) : array() as $guest ) {
				if ( 'held' !== $guest->status ) {
					$guests[] = (int) $guest->id;
				}
			}
			$orders = $row && 'cancelled' === $row->status ? self::orders( $id ) : array();
			if ( $guests || $orders ) {
				$out[ $id ] = array(
					'row'    => $row,
					'guests' => $guests,
					'orders' => $orders,
				);
			}
		}
		return $out;
	}

	/**
	 * Every order with seats on a date, to refund or cancel in WooCommerce when it's cancelled: paid ones, and ones
	 * waiting for payment, even if their hold ran out, since they can still be paid. Read from our own bookings, so it
	 * works with WooCommerce off.
	 *
	 * @param int $date_id Date.
	 * @return array<int,string> paid, door (cash on delivery, to be paid at the door) or unpaid, by order, oldest order
	 *                           first.
	 */
	public static function orders( int $date_id ): array {
		$out = array();
		foreach ( Guests::for_date( $date_id ) as $guest ) {
			if ( $guest->order_id && in_array( $guest->status, array( 'booked', 'held' ), true ) ) {
				$out[ $guest->order_id ] = 'booked' === $guest->status ? ( self::at_door( $guest ) ? 'door' : 'paid' ) : 'unpaid';
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Whether a booking's valid tickets are all still to be paid at the door: nothing was paid for them yet.
	 *
	 * @param object $guest Booking.
	 */
	public static function at_door( object $guest ): bool {
		$valid = array_filter( Tickets::for_guest( (int) $guest->id ), static fn( object $ticket ): bool => 'valid' === $ticket->status );
		return $valid && ! array_filter( $valid, static fn( object $ticket ): bool => 'door' !== $ticket->pay );
	}

	/**
	 * The question, for the top of a screen, or '' when there isn't one.
	 */
	public static function panel(): string {
		$asking = current_user_can( Access::CAP ) ? self::question( get_current_user_id() ) : null;
		$dates  = $asking ? self::dates( $asking ) : array();
		if ( ! $dates ) {
			return '';
		}
		$count = array_sum( array_map( static fn( array $d ): int => count( $d['guests'] ), $dates ) );
		$list  = '';
		foreach ( $dates as $date ) {
			$row   = $date['row'];
			$list .= sprintf(
				'<li><strong>%s</strong> · %s · %s%s</li>',
				esc_html( Fields::get( $row->event_id )['name'] ),
				esc_html( Details::when( $row ) ),
				'cancelled' === $row->status ? esc_html__( 'Cancelled', 'ashbi-events' ) : esc_html__( 'Changed', 'ashbi-events' ),
				$date['orders'] ? self::to_refund( $date['orders'] ) : ''
			);
		}
		$button = static fn( bool $send ): string => sprintf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="ashbev_ask"><input type="hidden" name="key" value="%2$s">%3$s%4$s<button class="button%5$s">%6$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $asking['key'] ),
			$send ? '<input type="hidden" name="send" value="1">' : '',
			str_replace( ' id="_wpnonce"', '', wp_nonce_field( 'ashbev_ask', '_wpnonce', true, false ) ),
			$send ? ' button-primary' : '',
			$send ? esc_html__( 'Send', 'ashbi-events' ) : esc_html__( 'Don\'t send', 'ashbi-events' )
		);
		if ( ! $count ) {
			// Only orders nobody has paid for: nobody to tell, but the orders still need sorting out.
			return sprintf(
				'<section class="ashbev-panel ashbev-ask" aria-labelledby="ashbev-ask-title"><h2 id="ashbev-ask-title">%s</h2><p>%s</p><ul>%s</ul><div class="ashbev-panel__do">%s</div></section>',
				esc_html__( 'Orders to sort out', 'ashbi-events' ),
				esc_html__( 'You cancelled a date that has orders nobody has paid for yet, so there\'s nobody to tell. Cancel them in WooCommerce, so they can\'t be paid.', 'ashbi-events' ),
				$list,
				str_replace( esc_html__( 'Don\'t send', 'ashbi-events' ), esc_html__( 'OK', 'ashbi-events' ), $button( false ) )
			);
		}
		return sprintf(
			'<section class="ashbev-panel ashbev-ask" aria-labelledby="ashbev-ask-title"><h2 id="ashbev-ask-title">%s</h2><p>%s</p><ul>%s</ul><div class="ashbev-panel__do">%s%s</div></section>',
			/* translators: %d: how many guests. */
			esc_html( sprintf( _n( 'Email %d guest about this?', 'Email %d guests about this?', $count, 'ashbi-events' ), $count ) ),
			esc_html__( 'You changed a date people signed up for. We can email them the latest details, including people on the waiting list. Nothing is sent unless you press Send.', 'ashbi-events' ),
			$list,
			$button( true ),
			$button( false )
		);
	}

	/**
	 * "Orders to refund or cancel in WooCommerce: #11, #12 (pay at the door), #13 (not paid)". Each links to the order
	 * for someone who can edit orders.
	 *
	 * @param array<int,string> $orders From orders().
	 */
	private static function to_refund( array $orders ): string {
		$each = array();
		foreach ( $orders as $order_id => $paid ) {
			$text   = esc_html( Shop::number( $order_id ) );
			$said   = array(
				'paid'   => '',
				'door'   => ' ' . esc_html__( '(pay at the door)', 'ashbi-events' ),
				'unpaid' => ' ' . esc_html__( '(not paid)', 'ashbi-events' ),
			);
			$each[] = Shop::link( $order_id, $text ) . ( $said[ $paid ] ?? $said['unpaid'] );
		}
		return '<br>' . esc_html__( 'Orders to refund or cancel in WooCommerce:', 'ashbi-events' ) . ' ' . implode( ', ', $each );
	}

	/**
	 * Answer the question.
	 *
	 * @param string $key  Which question, from the form.
	 * @param bool   $send Send, or don't.
	 * @return int How many emails were queued.
	 */
	public static function answer( string $key, bool $send ): int {
		$user   = get_current_user_id();
		$asking = current_user_can( Access::CAP ) ? self::question( $user ) : null;
		if ( ! $asking || ! hash_equals( $asking['key'], $key ) ) {
			return 0;
		}
		// Only the visit that takes the question away sends it, so pressing Send twice sends once.
		if ( ! delete_user_meta( $user, self::meta_key(), get_user_meta( $user, self::meta_key(), true ) ) || ! $send ) {
			return 0;
		}
		$by_kind = array(
			'changed' => array(),
			'off'     => array(),
		);
		foreach ( self::dates( $asking ) as $date ) {
			$kind             = 'cancelled' === $date['row']->status ? 'off' : 'changed';
			$by_kind[ $kind ] = array_merge( $by_kind[ $kind ], $date['guests'] );
		}
		$queued = 0;
		foreach ( $by_kind as $kind => $guests ) {
			$queued += $guests ? Queue::add( $guests, $kind ) : 0;
		}
		return $queued;
	}

	/**
	 * Send or Don't send was pressed.
	 */
	public static function handle(): void {
		check_admin_referer( 'ashbev_ask' );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_die( esc_html__( 'You can\'t change events. Ask whoever runs this site.', 'ashbi-events' ) );
		}
		$key  = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$send = ! empty( $_POST['send'] );
		$did  = self::answer( $key, $send );
		$said = $send ? ( $did ? 'emailed' : 'answered' ) : 'quiet';
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( array( 'ashbev_said', 'ashbev_seen' ), $back ) : Menu::url( Menu::TOP );
		wp_safe_redirect( add_query_arg( 'ashbev_said', $said, $back ) );
		exit;
	}
}
