<?php
/**
 * An event's own page.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Guests\SignUp;
use Ashbi\Events\Tickets\Cart;
use Ashbi\Events\Tickets\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * The theme draws the page; we add when and where above the description, and more dates below it.
 */
final class EventPage {

	/**
	 * How many dates to list, or to tell search engines about.
	 */
	private const MOST = 10;

	/**
	 * Has the theme shown the event's photo already?
	 *
	 * @var bool
	 */
	private static bool $photo = false;

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'content' ), 20 ); // After WordPress's own formatting.
		add_filter( 'post_thumbnail_html', array( self::class, 'saw_photo' ), 10, 2 );
		add_filter( 'single_template_hierarchy', array( self::class, 'template' ) );
		add_action( 'wp_head', array( self::class, 'data' ) );
	}

	/**
	 * Use the theme's page layout, unless it has one for events. Its blog post layout would show the day the event was
	 * added as if it were the event's date.
	 *
	 * @param string[] $files Template files, first choice first.
	 */
	public static function template( $files ) {
		if ( is_singular( Type::POST ) && is_array( $files ) ) {
			$at = array_search( 'single.php', $files, true );
			array_splice( $files, false === $at ? count( $files ) : $at, 0, 'page.php' );
		}
		return $files;
	}

	/**
	 * Forget what's been drawn.
	 */
	public static function restart(): void {
		self::$photo = false;
	}

	/**
	 * Notice the theme showing the photo.
	 *
	 * @param string $html    Photo.
	 * @param int    $post_id Whose.
	 */
	public static function saw_photo( $html, $post_id ) {
		if ( '' !== $html && is_singular( Type::POST ) && (int) $post_id === get_queried_object_id() ) {
			self::$photo = true;
		}
		return $html;
	}

	/**
	 * Add to the description.
	 *
	 * @param string $html Description.
	 */
	public static function content( $html ) {
		if ( ! is_singular( Type::POST ) || ! in_the_loop() || get_the_ID() !== get_queried_object_id() || Details::current() || doing_filter( 'get_the_excerpt' ) || post_password_required() ) {
			return $html;
		}
		$row = Details::here();
		if ( ! $row ) {
			return $html;
		}
		Style::load();
		$sign = SignUp::section( $row );
		$buy  = Shop::ready() ? Cart::section( $row ) : self::no_shop( $row );
		return self::above( $row ) . $html
			. ( '' === $sign ? '' : self::box( 'ashbev-event--signup', $sign ) )
			. ( '' === $buy ? '' : self::box( 'ashbev-event--tickets', $buy ) )
			. self::below( $row );
	}

	/**
	 * For a ticket event's date while WooCommerce is off: tickets can't be bought, so say so where the form would be.
	 * Nothing for a date that's cancelled or over, which the top of the page already says.
	 *
	 * @param object $row Date.
	 */
	private static function no_shop( object $row ): string {
		if ( 'on' !== $row->status || self::over( $row ) || ! Places::sells( $row->event_id ) ) {
			return '';
		}
		return '<section id="' . esc_attr( Cart::ID ) . '" class="ashbev-tickets"><h2>' . esc_html__( 'Tickets', 'ashbi-events' ) . '</h2><p>' . esc_html__( 'Tickets aren\'t available right now.', 'ashbi-events' ) . '</p></section>';
	}

	/**
	 * The box around our parts.
	 *
	 * @param string $class A class.
	 * @param string $html  What's inside.
	 */
	private static function box( string $class, string $html ): string {
		return sprintf( '<div %s>%s</div>', Style::wrapper( Style::event_page(), 'ashbev-event ' . $class ), $html );
	}

	/**
	 * Has a date finished?
	 *
	 * @param object $row Date.
	 */
	private static function over( object $row ): bool {
		return strtotime( $row->end_utc . ' UTC' ) < Sync::now();
	}

	/**
	 * Photo, when, where and what to press.
	 *
	 * @param object $row Date.
	 */
	private static function above( object $row ): string {
		$event = Fields::get( $row->event_id );
		$off   = 'cancelled' === $row->status;
		$over  = self::over( $row );
		$html  = '';

		if ( $event['photo'] && ! self::$photo ) {
			$html .= '<div class="ashbev-event__photo">' . wp_get_attachment_image( $event['photo'], 'large' ) . '</div>';
		}
		if ( $off || $over ) {
			$html .= '<p class="ashbev-event__notice"><strong>' . ( $off ? esc_html__( 'This date is cancelled.', 'ashbi-events' ) : esc_html__( 'This event is over.', 'ashbi-events' ) ) . '</strong></p>';
		}

		$facts = self::fact(
			__( 'When', 'ashbi-events' ),
			sprintf( '<time datetime="%s">%s</time>', esc_attr( Listing::stamp( $row ) ), esc_html( Details::when( $row ) ) )
		);
		$place = self::place( $row, $event );
		if ( '' !== $place ) {
			$facts .= self::fact( __( 'Where', 'ashbi-events' ), $place );
		}
		$html .= '<dl class="ashbev-event__facts">' . $facts . '</dl>';

		if ( ! $off && ! $over ) {
			$press = '';
			if ( 'link' === $event['join'] && '' !== $event['join_url'] ) {
				$press .= Listing::join( $event['join_url'], Details::join_label( $row, $event ) );
			} elseif ( Places::is_open( $row ) ) {
				$press .= Listing::join( '#' . SignUp::ID, Details::join_label( $row, $event ) );
			} elseif ( Places::on_sale( $row ) ) {
				$press .= Listing::join( '#' . Cart::ID, Details::join_label( $row, $event ) );
			}
			$html .= '<div class="ashbev-event__press">' . $press . self::calendar( $row ) . '</div>';
		}
		return self::box( 'ashbev-event--top', $html );
	}

	/**
	 * One fact, with its name.
	 *
	 * @param string $name Name.
	 * @param string $html Fact, already escaped.
	 */
	private static function fact( string $name, string $html ): string {
		return '<div><dt>' . esc_html( $name ) . '</dt><dd>' . $html . '</dd></div>';
	}

	/**
	 * Where it is.
	 *
	 * @param object $row   Date.
	 * @param array  $event Event's fields.
	 * @param bool   $in    For someone who has a place.
	 */
	public static function place( object $row, array $event, bool $in = false ): string {
		if ( $event['online'] ) {
			$url  = $in ? $event['online_url'] : Details::online_link( $event );
			$live = 'cancelled' !== $row->status && ! self::over( $row );
			return esc_html__( 'Online', 'ashbi-events' ) . ( $live && '' !== $url ? sprintf( ' · <a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Open the link', 'ashbi-events' ) ) : '' );
		}
		$address = Details::address( $row, $event );
		$html    = esc_html( Details::place( $row, $event ) );
		if ( '' !== $address ) {
			$html .= sprintf(
				' · <a href="%s" target="_blank" rel="noopener noreferrer">%s<span class="ashbev-sr-only"> %s</span></a>',
				esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( Details::place( $row, $event ) ) ),
				esc_html__( 'Directions', 'ashbi-events' ),
				esc_html__( '(opens in a new tab)', 'ashbi-events' )
			);
		}
		return $html;
	}

	/**
	 * Add to calendar.
	 *
	 * @param object $row Date.
	 */
	public static function calendar( object $row ): string {
		$link = static fn( string $url, string $text, string $more = '' ): string => sprintf( '<li><a href="%s"%s>%s</a></li>', esc_url( $url, array( 'http', 'https', 'webcal' ) ), $more, esc_html( $text ) );
		return '<details class="ashbev-event__add"><summary class="ashbev-button is-quiet">' . esc_html__( 'Add to calendar', 'ashbi-events' ) . '</summary><ul>'
			. $link( Feed::date_url( $row->id ), __( 'Apple, Outlook and others', 'ashbi-events' ), ' rel="nofollow"' )
			. $link( Feed::google_url( $row ), __( 'Google Calendar', 'ashbi-events' ), ' target="_blank" rel="nofollow noopener noreferrer"' )
			. $link( Feed::subscribe_url(), __( 'Subscribe to all events', 'ashbi-events' ), ' rel="nofollow"' )
			. '</ul></details>';
	}

	/**
	 * More dates.
	 *
	 * @param object $row The date being shown.
	 */
	private static function below( object $row ): string {
		$html = '';
		foreach ( self::upcoming( $row->event_id, self::MOST + 1 ) as $more ) {
			if ( $more->id === $row->id ) {
				continue;
			}
			$off   = 'cancelled' === $more->status;
			$items = substr_count( $html, '<li' );
			if ( $items >= self::MOST ) {
				break;
			}
			$html .= sprintf( '<li%s><a href="%s">%s</a>%s</li>', $off ? ' class="is-off"' : '', esc_url( Details::link( $more ) ), esc_html( Details::when( $more ) ), $off ? ' <strong class="ashbev-off">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong>' : '' );
		}
		return '' === $html ? '' : self::box( 'ashbev-event--more', '<h2>' . esc_html__( 'More dates', 'ashbi-events' ) . '</h2><ul>' . $html . '</ul>' );
	}

	/**
	 * An event's upcoming dates.
	 *
	 * @param int $event_id Event.
	 * @param int $most     How many.
	 * @return object[]
	 */
	private static function upcoming( int $event_id, int $most ): array {
		return Store::find(
			array(
				'event_id' => $event_id,
				'limit'    => $most,
			)
		);
	}

	/**
	 * Tell search engines about the event's dates.
	 */
	public static function data(): void {
		if ( ! is_singular( Type::POST ) || ! Feed::is_public( get_queried_object_id() ) ) {
			return;
		}
		$rows = self::upcoming( get_queried_object_id(), self::MOST );
		Places::prime( $rows );
		$list = array_map( array( self::class, 'schema' ), $rows );
		if ( $list ) {
			wp_print_inline_script_tag(
				(string) wp_json_encode(
					array(
						'@context' => 'https://schema.org',
						'@graph'   => $list,
					),
					JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
				),
				array( 'type' => 'application/ld+json' )
			);
		}
	}

	/**
	 * One date, for search engines.
	 *
	 * @param object $row Date.
	 */
	private static function schema( object $row ): array {
		$d     = Details::for_date( $row );
		$event = Fields::get( $row->event_id );
		$time  = static fn( string $utc, string $local ): string => $row->all_day
			? substr( $local, 0, 10 )
			: ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'c' );
		$out   = array(
			'@type'               => 'Event',
			'name'                => $d['name'],
			'startDate'           => $time( $row->start_utc, $row->start_local ),
			'endDate'             => $time( $row->end_utc, $row->end_local ),
			'eventStatus'         => 'https://schema.org/' . ( 'cancelled' === $row->status ? 'EventCancelled' : 'EventScheduled' ),
			'eventAttendanceMode' => 'https://schema.org/' . ( $event['online'] ? 'Online' : 'Offline' ) . 'EventAttendanceMode',
			'url'                 => $d['link'],
			'description'         => $d['summary'],
			'image'               => $d['photo'],
			'organizer'           => array(
				'@type' => 'Organization',
				'name'  => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
				'url'   => home_url( '/' ),
			),
		);
		if ( $event['online'] ) {
			$online          = Details::online_link( $event );
			$out['location'] = array(
				'@type' => 'VirtualLocation',
				'url'   => '' === $online ? $d['link'] : $online,
			);
		} elseif ( '' !== $d['place'] ) {
			$address         = Details::address( $row, $event );
			$out['location'] = array(
				'@type'   => 'Place',
				'name'    => $row->overrides['place'] ?? ( '' === $event['place'] ? $d['place'] : $event['place'] ),
				'address' => '' === $address ? $d['place'] : $address,
			);
		}
		if ( 'tickets' === $event['join'] && $event['tickets'] && Shop::ready() ) {
			$out['offers'] = self::offer( $row, $event['tickets'], '' === $d['join'] ? $d['link'] : $d['join'] );
		}
		return array_filter( $out, static fn( $value ): bool => '' !== $value );
	}

	/**
	 * What tickets for a date cost, for search engines: the lowest price, and whether any are left.
	 *
	 * @param object $row   Date.
	 * @param array  $types Ticket types, as Types::get() gives.
	 * @param string $url   Where to buy them.
	 */
	private static function offer( object $row, array $types, string $url ): array {
		$prices = array_column( $types, 'price' );
		usort( $prices, static fn( string $a, string $b ): int => (float) $a <=> (float) $b );
		$left = Places::on_sale( $row ) && 0 !== Places::tickets_left( $row );
		return array(
			'@type'         => 'Offer',
			'price'         => $prices[0],
			'priceCurrency' => get_woocommerce_currency(),
			'availability'  => 'https://schema.org/' . ( $left ? 'InStock' : 'SoldOut' ),
			'url'           => $url,
		);
	}
}
