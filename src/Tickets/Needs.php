<?php
/**
 * What the owner needs to sort out about orders.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Admin\GuestList;
use Ashbi\Events\Admin\Menu;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Mutex;

defined( 'ABSPATH' ) || exit;

/**
 * Orders the plugin can't settle by itself, shown at the top of the Events list and the guest list until they're dealt
 * with: "late", an order paid after its seats were let go, with no room left (or its date cancelled), or paid for more
 * tickets than it held, with no room for the rest; and "refund", a refund that didn't say which tickets. The admin address is emailed once for each order and kind. Kept in one option,
 * changed under a short lock so two requests at once don't lose an entry. Reading them needs no WooCommerce.
 */
final class Needs {

	public const OPTION = 'ashbev_needs';

	/**
	 * The kinds there are.
	 */
	public const KINDS = array( 'late', 'refund' );

	/**
	 * Add an entry, or bring its details up to date if it's there already. The first time an order has an entry of a
	 * kind, the admin address is emailed about it.
	 *
	 * @param int    $order_id Order.
	 * @param string $kind     late or refund.
	 * @param array  $data     What happened. late: number (the order's number), dates (date id => full, short or
	 *                         off: short got what it held, not the extra tickets) and some (other dates got tickets). refund: number, total (the amounts refunded
	 *                         without saying which tickets) and amount (that total as WooCommerce shows it, as text).
	 * @return bool Whether this is the first time: when it is, the admin address was emailed.
	 */
	public static function add( int $order_id, string $kind, array $data ): bool {
		if ( $order_id < 1 || ! in_array( $kind, self::KINDS, true ) ) {
			return false;
		}
		$need  = array(
			'order' => $order_id,
			'kind'  => $kind,
			'data'  => $data,
			'at'    => Guests::utc(),
		);
		$first = self::edit(
			static function ( array $saved ) use ( $need ): array {
				$first = ! isset( $saved['told'][ self::key( $need['order'], $need['kind'] ) ] );
				foreach ( $saved['open'] as $i => $open ) {
					if ( $open['order'] === $need['order'] && $open['kind'] === $need['kind'] ) {
						$saved['open'][ $i ]['data'] = $need['data'];
						return array( $saved, $first );
					}
				}
				$saved['open'][] = $need;
				$saved['told'][ self::key( $need['order'], $need['kind'] ) ] = true;
				return array( $saved, $first );
			}
		);
		if ( $first ) {
			self::email( $need );
		}
		return $first;
	}

	/**
	 * Everything that's waiting, oldest first.
	 *
	 * @return array<int,array{order:int,kind:string,data:array,at:string}>
	 */
	public static function all(): array {
		return self::read()['open'];
	}

	/**
	 * One order's entry of a kind, or null.
	 *
	 * @param int    $order_id Order.
	 * @param string $kind     late or refund.
	 */
	public static function get( int $order_id, string $kind ): ?array {
		foreach ( self::all() as $need ) {
			if ( $need['order'] === $order_id && $need['kind'] === $kind ) {
				return $need;
			}
		}
		return null;
	}

	/**
	 * It's dealt with.
	 *
	 * @param int    $order_id Order.
	 * @param string $kind     late or refund.
	 */
	public static function done( int $order_id, string $kind ): void {
		self::edit(
			static function ( array $saved ) use ( $order_id, $kind ): array {
				$saved['open'] = array_values( array_filter( $saved['open'], static fn( array $need ): bool => ! ( $need['order'] === $order_id && $need['kind'] === $kind ) ) );
				return array( $saved, null );
			}
		);
	}

	/**
	 * The order is deleted for good: forget it altogether.
	 *
	 * @param int $order_id Order.
	 */
	public static function forget( int $order_id ): void {
		self::edit(
			static function ( array $saved ) use ( $order_id ): array {
				$saved['open'] = array_values( array_filter( $saved['open'], static fn( array $need ): bool => $need['order'] !== $order_id ) );
				foreach ( self::KINDS as $kind ) {
					unset( $saved['told'][ self::key( $order_id, $kind ) ] );
				}
				return array( $saved, null );
			}
		);
	}

	/**
	 * What to tell the owner about an entry, or '' for a kind this doesn't know.
	 *
	 * @param array $need An entry.
	 */
	public static function text( array $need ): string {
		if ( 'refund' === $need['kind'] ) {
			/* translators: %s: an order number. */
			return sprintf( self::refunded(), sprintf( __( 'Order #%s', 'ashbi-events' ), self::number( $need ) ), (string) ( $need['data']['amount'] ?? '' ) );
		}
		if ( 'late' !== $need['kind'] ) {
			return '';
		}
		$full  = array();
		$short = array();
		$off   = array();
		foreach ( (array) ( $need['data']['dates'] ?? array() ) as $date => $what ) {
			$row  = Dates::get( (int) $date );
			$when = $row ? Details::when( $row ) : __( 'a date that was deleted', 'ashbi-events' );
			if ( 'full' === $what ) {
				$full[] = $when;
			} elseif ( 'short' === $what ) {
				$short[] = $when;
			} else {
				$off[] = $when;
			}
		}
		$says = array();
		if ( $full ) {
			/* translators: %s: one or more dates, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
			$says[] = sprintf( _n( 'Paid after its seats were released, and %s is full.', 'Paid after its seats were released, and %s are full.', count( $full ), 'ashbi-events' ), wp_sprintf( '%l', $full ) );
		}
		if ( $off ) {
			$says[] = $full
				/* translators: %s: one or more dates, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
				? sprintf( _n( '%s was cancelled.', '%s were cancelled.', count( $off ), 'ashbi-events' ), wp_sprintf( '%l', $off ) )
				/* translators: %s: one or more dates, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
				: sprintf( _n( 'Paid for %s, which was cancelled.', 'Paid for %s, which were cancelled.', count( $off ), 'ashbi-events' ), wp_sprintf( '%l', $off ) );
		}
		$count = count( $full ) + count( $off );
		if ( $count ) {
			$says[] = empty( $need['data']['some'] )
				? __( 'No tickets were issued.', 'ashbi-events' )
				: _n( 'No tickets were issued for that date.', 'No tickets were issued for those dates.', $count, 'ashbi-events' );
		}
		if ( $short ) {
			/* translators: %s: one or more dates, such as "Fri, Mar 5, 7:00 pm – 9:00 pm". */
			$says[] = sprintf( _n( 'More tickets were added to it after it was placed, and %s is full, so the extra tickets weren\'t issued.', 'More tickets were added to it after it was placed, and %s are full, so the extra tickets weren\'t issued.', count( $short ), 'ashbi-events' ), wp_sprintf( '%l', $short ) );
		}
		if ( $full ) {
			$says[] = __( 'Refund the order, or issue tickets anyway from Events → Guests.', 'ashbi-events' );
		} elseif ( $short ) {
			$says[] = $off ? __( 'Refund the order, or issue the extra tickets anyway from Events → Guests.', 'ashbi-events' ) : __( 'Refund them, or issue them anyway from Events → Guests.', 'ashbi-events' );
		} else {
			$says[] = __( 'Refund the order.', 'ashbi-events' );
		}
		return implode( ' ', $says );
	}

	/**
	 * The entries, for the top of the Events list and the guest list, or '' when there are none. Not while WooCommerce
	 * is off: every entry is about an order, so there'd be nothing to do. They're kept for when it's back.
	 */
	public static function panel(): string {
		if ( ! Shop::ready() || ! current_user_can( Access::CAP ) ) {
			return '';
		}
		$items = '';
		foreach ( self::all() as $need ) {
			$text = self::text( $need );
			if ( '' === $text ) {
				continue;
			}
			$says   = 'refund' === $need['kind']
				? sprintf( esc_html( self::refunded() ), self::order_link( $need ), esc_html( (string) ( $need['data']['amount'] ?? '' ) ) )
				: sprintf( '<strong>%s</strong> %s', self::order_link( $need ), esc_html( $text ) );
			$items .= sprintf( '<li><p>%s</p>%s%s</li>', $says, self::anyway( $need ), self::choosing( $need ) );
		}
		if ( '' === $items ) {
			return '';
		}
		return sprintf(
			'<section class="ashbev-panel ashbev-needs" aria-labelledby="ashbev-needs-title"><h2 id="ashbev-needs-title">%s</h2><ul>%s</ul></section>',
			esc_html__( 'Needs you', 'ashbi-events' ),
			$items
		);
	}

	/**
	 * "Issue tickets anyway" was pressed: issue an order's tickets over capacity.
	 */
	public static function handle(): void {
		$order_id = isset( $_POST['order'] ) && is_scalar( $_POST['order'] ) ? absint( $_POST['order'] ) : 0;
		check_admin_referer( 'ashbev_issue_' . $order_id );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_die( esc_html__( 'You can\'t change events. Ask whoever runs this site.', 'ashbi-events' ), 403 );
		}
		$said = Shop::ready() ? Orders::anyway( $order_id ) : 'failed';
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( array( 'ashbev_said', 'ashbev_seen' ), $back ) : Menu::url( GuestList::PAGE );
		wp_safe_redirect( add_query_arg( 'ashbev_said', $said, $back ) );
		exit;
	}

	/**
	 * "Order #123", linked to the order for people who can edit orders.
	 *
	 * @param array $need An entry.
	 */
	private static function order_link( array $need ): string {
		/* translators: %s: an order number. */
		$label = esc_html( sprintf( __( 'Order #%s', 'ashbi-events' ), self::number( $need ) ) );
		$order = Shop::ready() && current_user_can( 'edit_shop_orders' ) ? wc_get_order( $need['order'] ) : null;
		return $order instanceof \WC_Order ? sprintf( '<a href="%s">%s</a>', esc_url( $order->get_edit_order_url() ), $label ) : $label;
	}

	/**
	 * The "Issue tickets anyway" button, for a late order whose dates were full, not cancelled.
	 *
	 * @param array $need An entry.
	 */
	private static function anyway( array $need ): string {
		if ( 'late' !== $need['kind'] || ! Shop::ready() || ! array_intersect( array( 'full', 'short' ), (array) ( $need['data']['dates'] ?? array() ) ) ) {
			return '';
		}
		return sprintf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="ashbev_issue"><input type="hidden" name="order" value="%2$d">%3$s<p class="ashbev-panel__do"><button class="button">%4$s</button> <span>%5$s</span></p></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			$need['order'],
			str_replace( ' id="_wpnonce"', '', wp_nonce_field( 'ashbev_issue_' . $need['order'], '_wpnonce', true, false ) ),
			esc_html__( 'Issue tickets anyway', 'ashbi-events' ),
			esc_html__( 'The date will have more people than its capacity.', 'ashbi-events' )
		);
	}

	/**
	 * A box for each of a refunded order's valid tickets, to choose which the refund was for, or keep them all.
	 *
	 * @param array $need An entry.
	 */
	private static function choosing( array $need ): string {
		if ( 'refund' !== $need['kind'] || ! Shop::ready() ) {
			return '';
		}
		$boxes  = '';
		$labels = array();
		foreach ( Store::for_order( $need['order'] ) as $ticket ) {
			if ( 'valid' !== $ticket->status ) {
				continue;
			}
			if ( ! isset( $labels[ $ticket->guest_id ] ) ) {
				$guest                       = Guests::get( $ticket->guest_id );
				$labels[ $ticket->guest_id ] = $guest ? TicketPage::labels( Store::for_guest( $guest->id ), $guest->event_id ) : array();
			}
			$row    = Dates::get( $ticket->date_id );
			$what   = array(
				$labels[ $ticket->guest_id ][ $ticket->id ] ?? __( 'Ticket', 'ashbi-events' ),
				$row ? Details::when( $row ) : '',
				null !== $ticket->checked_utc ? __( 'Checked in', 'ashbi-events' ) : '',
			);
			$boxes .= sprintf( '<li><label><input type="checkbox" name="tickets[]" value="%d"> %s</label></li>', $ticket->id, esc_html( implode( ' · ', array_filter( $what ) ) ) );
		}
		return sprintf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="ashbev_choose"><input type="hidden" name="order" value="%2$d">%3$s%4$s<p class="ashbev-panel__do">%5$s<button class="button" name="do" value="keep">%6$s</button></p></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			$need['order'],
			str_replace( ' id="_wpnonce"', '', wp_nonce_field( 'ashbev_choose_' . $need['order'], '_wpnonce', true, false ) ),
			'' === $boxes ? '' : sprintf( '<fieldset><legend class="screen-reader-text">%s</legend><ul class="ashbev-needs__tickets">%s</ul></fieldset>', esc_html__( 'Tickets to cancel', 'ashbi-events' ), $boxes ),
			'' === $boxes ? '' : sprintf( '<button class="button" name="do" value="cancel">%s</button> ', esc_html__( 'Cancel the ticked tickets', 'ashbi-events' ) ),
			esc_html__( 'Keep them all', 'ashbi-events' )
		);
	}

	/**
	 * What to say about a refund that didn't say which tickets: %1$s is the order, %2$s the amount.
	 */
	private static function refunded(): string {
		/* translators: 1: an order, such as "Order #123". 2: an amount, such as $10.00. */
		return __( '%1$s was refunded %2$s but didn\'t say which tickets. Choose which to cancel.', 'ashbi-events' );
	}

	/**
	 * An entry's order number.
	 *
	 * @param array $need An entry.
	 */
	private static function number( array $need ): string {
		return (string) ( $need['data']['number'] ?? $need['order'] );
	}

	/**
	 * Email the admin address about a new entry.
	 *
	 * @param array $need An entry.
	 */
	private static function email( array $need ): void {
		$text = self::text( $need );
		if ( '' === $text ) {
			return;
		}
		$number = self::number( $need );
		$site   = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		if ( 'refund' === $need['kind'] ) {
			/* translators: 1: the site's name. 2: an order number. */
			$subject = sprintf( __( '[%1$s] Order #%2$s was refunded: choose which tickets to cancel', 'ashbi-events' ), $site, $number );
			/* translators: 1: what happened and what to do. 2: a web address. */
			$message = sprintf( __( "%1\$s\n\nSee it in Events → Guests: %2\$s", 'ashbi-events' ), $text, Menu::url( GuestList::PAGE ) );
		} else {
			$subject = array_diff( (array) ( $need['data']['dates'] ?? array() ), array( 'short' ) )
				/* translators: 1: the site's name. 2: an order number. */
				? sprintf( __( '[%1$s] Order #%2$s was paid, but no tickets were issued', 'ashbi-events' ), $site, $number )
				/* translators: 1: the site's name. 2: an order number. */
				: sprintf( __( '[%1$s] Order #%2$s was paid, but some tickets weren\'t issued', 'ashbi-events' ), $site, $number );
			/* translators: 1: an order number. 2: what happened and what to do. 3: a web address. */
			$message = sprintf( __( "Order #%1\$s: %2\$s\n\nSee it in Events → Guests: %3\$s", 'ashbi-events' ), $number, $text, Menu::url( GuestList::PAGE ) );
		}
		wp_mail( (string) get_option( 'admin_email' ), $subject, $message );
	}

	/**
	 * Change what's saved, one request at a time.
	 *
	 * @param callable $change Gets what's saved, returns it changed and something to give back.
	 * @return mixed What it gave back.
	 */
	private static function edit( callable $change ): mixed {
		// If the lock can't be had in a few seconds, go ahead: a rare lost entry is better than none.
		$locked = Mutex::acquire( 'needs', 10, 5000 );
		try {
			[ $saved, $out ] = $change( self::read( true ) );
			update_option( self::OPTION, $saved, false );
			return $out;
		} finally {
			if ( $locked ) {
				Mutex::release( 'needs' );
			}
		}
	}

	/**
	 * What's saved, tidied.
	 *
	 * @param bool $fresh Read it from the database, not from what this visit remembers.
	 * @return array{open:array,told:array<string,bool>}
	 */
	private static function read( bool $fresh = false ): array {
		if ( $fresh ) {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$open  = array();
		foreach ( (array) ( $saved['open'] ?? array() ) as $need ) {
			if ( is_array( $need ) && in_array( $need['kind'] ?? '', self::KINDS, true ) && (int) ( $need['order'] ?? 0 ) > 0 ) {
				$open[] = array(
					'order' => (int) $need['order'],
					'kind'  => (string) $need['kind'],
					'data'  => is_array( $need['data'] ?? null ) ? $need['data'] : array(),
					'at'    => (string) ( $need['at'] ?? '' ),
				);
			}
		}
		return array(
			'open' => $open,
			'told' => array_map( 'boolval', (array) ( $saved['told'] ?? array() ) ),
		);
	}

	/**
	 * The key for an order and kind.
	 *
	 * @param int    $order_id Order.
	 * @param string $kind     Kind.
	 */
	private static function key( int $order_id, string $kind ): string {
		return $kind . ':' . $order_id;
	}
}
