<?php
/**
 * Guests' privacy.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Mail\Queue;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\Store as Tickets;
use Ashbi\Events\Tickets\Types;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's export and erase tools (Tools, Export Personal Data and Erase Personal Data), deleting guests a while
 * after their date ends, and suggested words for the site's privacy policy.
 */
final class Privacy {

	/**
	 * The daily job that deletes old guests.
	 */
	public const HOOK = 'ashbev_tidy';

	/**
	 * Option: how many months after a date ends its guests are deleted, or 'keep'.
	 */
	public const OPTION = 'ashbev_keep';

	/**
	 * The choices, and the one to begin with.
	 */
	public const CHOICES = array( '1', '3', '6', '12', '24', 'keep' );
	public const START   = '12';

	/**
	 * Bookings in each page of an export or erase.
	 */
	public const PAGE = 100;

	/**
	 * What the tools are called in WordPress's lists.
	 */
	private const ID = 'ashbi-events';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy' ) );
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * Add our export.
	 *
	 * @param array $exporters Exporters.
	 */
	public static function exporters( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Event bookings', 'ashbi-events' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add our eraser.
	 *
	 * @param array $erasers Erasers.
	 */
	public static function erasers( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Event bookings', 'ashbi-events' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of someone's bookings, for WordPress's export.
	 *
	 * @param string $email Email.
	 * @param int    $page  From 1.
	 * @return array{data:array,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$rows = Store::for_email( (string) $email, self::PAGE, ( max( 1, (int) $page ) - 1 ) * self::PAGE );
		$data = array();
		foreach ( $rows as $guest ) {
			$data[] = array(
				'group_id'          => 'ashbev-bookings',
				'group_label'       => __( 'Event bookings', 'ashbi-events' ),
				'group_description' => __( 'Events you signed up for.', 'ashbi-events' ),
				'item_id'           => 'ashbev-booking-' . $guest->id,
				'data'              => self::item( $guest ),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * Erase one page of someone's bookings, with their tickets and emails. Their places go to whoever's next, under the
	 * event's lock, so no place goes twice. A booking we couldn't get to now is kept, and the owner is told to try again.
	 * Orders are WooCommerce's: they stay, and the owner is told so.
	 *
	 * @param string $email Email.
	 * @param int    $page  From 1. Erased bookings are gone, so each page starts at the front.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		$rows    = Store::for_email( (string) $email, self::PAGE );
		$gone    = array();
		$kept    = false;
		$message = array();
		$orders  = false;
		foreach ( $rows as $guest ) {
			if ( Booking::erase( $guest->id ) ) {
				$gone[] = $guest->id;
				$orders = $orders || $guest->order_id > 0;
			} else {
				$kept = true;
			}
		}
		Queue::forget( $gone );
		if ( $kept ) {
			$message[] = __( 'Some event bookings were busy and were kept. Wait a minute, then erase this person\'s data again.', 'ashbi-events' );
		}
		if ( $orders ) {
			$message[] = __( 'Their ticket bookings and tickets were erased. Their orders are kept by WooCommerce, which removes details from orders only if its own privacy settings say to.', 'ashbi-events' );
		}
		return array(
			'items_removed'  => (bool) $gone,
			'items_retained' => $kept,
			'messages'       => $message,
			// Stop if any were kept: they'd only come round again.
			'done'           => $kept || count( $rows ) < self::PAGE,
		);
	}

	/**
	 * How long guests are kept: months after their date ends, or 'keep'.
	 */
	public static function months(): string {
		$months = (string) get_option( self::OPTION, self::START );
		return in_array( $months, self::CHOICES, true ) ? $months : self::START;
	}

	/**
	 * Delete guests whose date ended long enough ago, with their emails, a batch at a time. If there are more than
	 * one run should do, the next run comes in a minute.
	 *
	 * @param int $size    Bookings in each batch.
	 * @param int $batches Batches in this run.
	 * @return int How many bookings went.
	 */
	public static function tidy( int $size = 500, int $batches = 20 ): int {
		$months = self::months();
		if ( 'keep' === $months ) {
			return 0;
		}
		$before = gmdate( 'Y-m-d H:i:s', (int) strtotime( '-' . $months . ' months', Sync::now() ) );
		$gone   = 0;
		for ( $i = 0; $i < $batches; $i++ ) {
			$ids = Store::old( $before, $size );
			Queue::forget( $ids ); // Emails first: if this run dies here, the booking is still there for next time.
			$gone += Store::remove( $ids );
			if ( count( $ids ) < $size ) {
				return $gone;
			}
		}
		if ( Store::old( $before, 1 ) ) {
			// Marked, so it isn't mistaken for the daily one.
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK, array( 'more' ) );
		}
		return $gone;
	}

	/**
	 * The daily job. Also clears calendar files a send that died left behind.
	 */
	public static function cron(): void {
		Queue::leftovers();
		self::tidy();
	}

	/**
	 * Offer words for the site's privacy policy (Settings, Privacy).
	 */
	public static function policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'Ashbi Events', 'ashbi-events' ), self::policy_text() );
		}
	}

	/**
	 * The words.
	 */
	public static function policy_text(): string {
		$months = self::months();
		$kept   = 'keep' === $months
			? __( 'Guest details are kept until the site owner deletes them.', 'ashbi-events' )
			/* translators: %d: how many months. */
			: sprintf( _n( 'Guest details are deleted %d month after the event\'s date ends.', 'Guest details are deleted %d months after the event\'s date ends.', (int) $months, 'ashbi-events' ), (int) $months );
		$parts  = array(
			'<h2>' . esc_html__( 'Signing up for events', 'ashbi-events' ) . '</h2>',
			__( 'When you sign up for an event, we keep your name, your email, how many people are coming, your answer to any question we ask, and whether you checked in. We use them to hold your place or keep your spot on the waiting list, to send your booking emails and a reminder the day before, and to check you in at the door.', 'ashbi-events' ),
			__( 'To stop spam, the sign-up form keeps a scrambled (hashed) key made from your connection\'s IP address for 10 minutes. It only counts how many sign-ups came from that connection, then it\'s deleted. Your IP address itself isn\'t stored.', 'ashbi-events' ),
			$kept,
			...self::shop_text(),
			__( 'You can ask for a copy of your bookings, or ask us to erase them.', 'ashbi-events' ),
			__( 'Your details aren\'t sent to any other site.', 'ashbi-events' ),
		);
		$html   = array_shift( $parts );
		foreach ( $parts as $part ) {
			$html .= '<p>' . esc_html( $part ) . '</p>';
		}
		return $html;
	}

	/**
	 * The words about buying tickets, when tickets can be bought here.
	 *
	 * @return string[]
	 */
	private static function shop_text(): array {
		if ( ! Shop::ready() ) {
			return array();
		}
		return array(
			__( 'When you buy tickets, WooCommerce keeps your order, with your billing details and what you paid, as this shop\'s own privacy terms say. Erasing your bookings doesn\'t remove your orders. With your booking, we keep which tickets you bought, each ticket\'s code, and whether it was used at the door, and delete them with your booking.', 'ashbi-events' ),
		);
	}

	/**
	 * One booking, as name and value pairs.
	 *
	 * @param object $guest Booking, with start_local.
	 */
	private static function item( object $guest ): array {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$states = array(
			'booked'    => __( 'Has a place', 'ashbi-events' ),
			'waiting'   => __( 'On the waiting list', 'ashbi-events' ),
			'cancelled' => __( 'Cancelled', 'ashbi-events' ),
			'held'      => __( 'Waiting for payment', 'ashbi-events' ),
		);
		$tickets = $guest->order_id > 0 || 'order' === $guest->source ? Tickets::for_guest( $guest->id ) : array();
		$pairs  = array(
			__( 'Event', 'ashbi-events' )      => get_the_title( $guest->event_id ),
			__( 'Date', 'ashbi-events' )       => empty( $guest->start_local ) ? '' : mysql2date( $format, $guest->start_local ),
			__( 'Name', 'ashbi-events' )       => $guest->name,
			__( 'Email', 'ashbi-events' )      => $guest->email,
			__( 'People', 'ashbi-events' )     => (string) $guest->seats,
			__( 'Order', 'ashbi-events' )      => $guest->order_id > 0 ? Shop::number( $guest->order_id ) : '',
			__( 'Tickets', 'ashbi-events' )    => $tickets ? Types::tally( $tickets, $guest->event_id ) : '',
			__( 'Status', 'ashbi-events' )     => $states[ $guest->status ] ?? $guest->status,
			__( 'Answer', 'ashbi-events' )     => $guest->answer,
			__( 'Signed up', 'ashbi-events' )  => get_date_from_gmt( $guest->created_utc, $format ),
			__( 'Checked in', 'ashbi-events' ) => $guest->checked_utc ? get_date_from_gmt( $guest->checked_utc, $format ) : '',
		);
		$out    = array();
		foreach ( $pairs as $name => $value ) {
			if ( '' !== (string) $value ) {
				$out[] = array(
					'name'  => $name,
					'value' => (string) $value,
				);
			}
		}
		return $out;
	}
}
