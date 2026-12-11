<?php
/**
 * Lists of events.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * Draws a list, cards or a month. Everything a visitor can press is a plain link or form, so it works without JavaScript.
 */
final class Listing {

	private const DEFAULTS = array(
		'layout'    => 'list',
		'limit'     => '12',
		'category'  => '',
		'filters'   => 'hide',
		'search'    => 'hide',
		'past'      => 'hide',
		'subscribe' => 'hide',
		'heading'   => '',
	);

	/**
	 * What a list can keep in the address.
	 */
	private const KEYS = array( 'month', 'cat', 'q', 'page', 'past' );

	/**
	 * Lists drawn on this page so far.
	 *
	 * @var int
	 */
	private static int $drawn = 0;

	/**
	 * This list's ending for the keys in the address: '' for the first, then '-2' and so on.
	 *
	 * @var string
	 */
	private string $ending;

	/**
	 * This list's choices.
	 *
	 * @var array<string,string>
	 */
	private array $atts;

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_shortcode( 'ashbi_events', static fn( $atts ) => self::render( is_array( $atts ) ? $atts : array() ) );
		add_filter( 'the_content', array( self::class, 'content' ), 0 );
	}

	/**
	 * Some plugins draw the content twice. Count from one each time, so a list keeps its place.
	 *
	 * @param string $html Content.
	 */
	public static function content( $html ) {
		if ( get_the_ID() === get_queried_object_id() ) {
			self::restart();
		}
		return $html;
	}

	/**
	 * Count lists from one again.
	 */
	public static function restart(): void {
		self::$drawn = 0;
	}

	/**
	 * Draw a list.
	 *
	 * @param array $atts Shortcode attributes.
	 */
	public static function render( array $atts ): string {
		++self::$drawn;
		// A shortcode typed into an event's name must not run when the page's own shortcodes do.
		return str_replace( array( '[', ']' ), array( '&#091;', '&#093;' ), ( new self( $atts, self::$drawn ) )->html() );
	}

	/**
	 * Set up a list.
	 *
	 * @param array $atts   Shortcode attributes.
	 * @param int   $number Which list on the page.
	 */
	private function __construct( array $atts, int $number ) {
		$this->atts = array_map(
			static fn( $value ): string => is_scalar( $value ) ? trim( (string) $value ) : '',
			shortcode_atts( self::DEFAULTS + Style::DEFAULTS, $atts, 'ashbi_events' )
		);
		if ( ! in_array( $this->atts['layout'], array( 'list', 'cards', 'month' ), true ) ) {
			$this->atts['layout'] = 'list';
		}
		$this->ending = $number > 1 ? '-' . $number : '';
	}

	/**
	 * Is a switch on?
	 *
	 * @param string $key Switch.
	 */
	private function on( string $key ): bool {
		return in_array( strtolower( $this->atts[ $key ] ), array( 'show', 'yes', 'true', '1' ), true );
	}

	/**
	 * What the address says for this list.
	 *
	 * @param string $key One of KEYS.
	 */
	private function asked( string $key ): string {
		$name = 'ashbev_' . $key . $this->ending;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public list; it only chooses what to show.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? mb_substr( sanitize_text_field( wp_unslash( $_GET[ $name ] ) ), 0, 100 ) : '';
	}

	/**
	 * This page's address with some of this list's keys changed.
	 *
	 * @param array $set Key to value; '' takes it out.
	 */
	private function url( array $set ): string {
		$args = array();
		foreach ( $set as $key => $value ) {
			$args[ 'ashbev_' . $key . $this->ending ] = '' === $value ? false : rawurlencode( $value );
		}
		return add_query_arg( $args ) . '#' . $this->id();
	}

	/**
	 * This list's id on the page.
	 */
	private function id(): string {
		return 'ashbev-list' . $this->ending;
	}

	/**
	 * The categories this list may show, as slugs. Empty means all.
	 *
	 * @return string[]
	 */
	private function allowed(): array {
		return array_values( array_filter( array_map( 'sanitize_title', explode( ',', $this->atts['category'] ) ) ) );
	}

	/**
	 * The category a visitor picked, or ''.
	 */
	private function picked(): string {
		$slug = $this->on( 'filters' ) ? sanitize_title( $this->asked( 'cat' ) ) : '';
		return $slug && ( ! $this->allowed() || in_array( $slug, $this->allowed(), true ) ) ? $slug : '';
	}

	/**
	 * Draw it.
	 */
	private function html(): string {
		Style::load();
		$past = $this->on( 'past' ) && 'month' !== $this->atts['layout'] && '' !== $this->asked( 'past' );
		$find = array(
			'category' => $this->picked() ? $this->picked() : implode( ',', $this->allowed() ),
			'search'   => $this->on( 'search' ) ? $this->asked( 'q' ) : '',
		);
		$head = sanitize_text_field( $this->atts['heading'] );
		$level = '' === $head ? 2 : 3;

		if ( 'month' === $this->atts['layout'] ) {
			$body = Month::html( $this->asked( 'month' ), $find, $level, fn( string $month ): string => $this->url( array( 'month' => $month ) ) );
		} else {
			$body = $this->items( $find, $past, $level );
		}

		return sprintf(
			'<section id="%s" aria-label="%s" %s>%s%s%s%s</section>',
			esc_attr( $this->id() ),
			'' === $head ? esc_attr__( 'Events', 'ashbi-events' ) : esc_attr( $head ),
			Style::wrapper( $this->atts, 'ashbev-list ashbev-list--' . $this->atts['layout'] ),
			'' === $head ? '' : '<h2 class="ashbev-list__heading">' . esc_html( $head ) . '</h2>',
			$this->bar( $past ),
			$body,
			$this->on( 'subscribe' ) ? sprintf( '<p class="ashbev-list__subscribe"><a href="%s" rel="nofollow">%s</a></p>', esc_url( Feed::subscribe_url(), array( 'webcal' ) ), esc_html__( 'Subscribe in your calendar', 'ashbi-events' ) ) : ''
		);
	}

	/**
	 * Category buttons, search and the past switch.
	 *
	 * @param bool $past Showing past events.
	 */
	private function bar( bool $past ): string {
		$html = '';
		if ( $this->on( 'filters' ) ) {
			$html .= $this->categories();
		}
		if ( $this->on( 'search' ) ) {
			$html .= $this->search();
		}
		if ( $this->on( 'past' ) && 'month' !== $this->atts['layout'] ) {
			$html .= sprintf(
				'<p class="ashbev-list__past"><a href="%s"%s>%s</a></p>',
				esc_url( $this->url( array( 'past' => $past ? '' : '1', 'page' => '' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$past ? '' : ' rel="nofollow"',
				$past ? esc_html__( 'Upcoming events', 'ashbi-events' ) : esc_html__( 'Past events', 'ashbi-events' )
			);
		}
		return '' === $html ? '' : '<div class="ashbev-list__bar">' . $html . '</div>';
	}

	/**
	 * Category buttons.
	 */
	private function categories(): string {
		$terms = get_terms(
			array(
				'taxonomy' => Type::CATEGORY,
				'slug'     => $this->allowed(),
			)
		);
		if ( ! is_array( $terms ) || count( $terms ) < 2 ) {
			return '';
		}
		$picked = $this->picked();
		$pill   = fn( string $slug, string $name ): string => sprintf(
			'<li><a class="ashbev-pill%s" href="%s" rel="nofollow"%s>%s</a></li>',
			$slug === $picked ? ' is-active' : '',
			esc_url( $this->url( array( 'cat' => $slug, 'page' => '' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$slug === $picked ? ' aria-current="true"' : '',
			esc_html( wp_specialchars_decode( $name, ENT_QUOTES ) )
		);
		$html = $pill( '', __( 'All', 'ashbi-events' ) );
		foreach ( $terms as $term ) {
			$html .= $pill( $term->slug, $term->name );
		}
		return '<nav aria-label="' . esc_attr__( 'Event categories', 'ashbi-events' ) . '"><ul class="ashbev-pills">' . $html . '</ul></nav>';
	}

	/**
	 * The search box. A form drops what's in the address, so what's there goes along as hidden fields.
	 */
	private function search(): string {
		$mine   = 'ashbev_q' . $this->ending;
		$hidden = '';
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public list; these go back in the address they came from.
			if ( is_string( $value ) && $mine !== $key && 'ashbev_page' . $this->ending !== $key ) {
				$hidden .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( (string) $key ), esc_attr( sanitize_text_field( wp_unslash( $value ) ) ) );
			}
		}
		return sprintf(
			'<form class="ashbev-list__search" role="search" method="get" action="%1$s">%2$s<label class="ashbev-sr-only" for="%3$s-q">%4$s</label><input type="search" id="%3$s-q" name="%5$s" value="%6$s" placeholder="%4$s"><button class="ashbev-button">%7$s</button></form>',
			esc_url( strtok( add_query_arg( array() ), '?' ) . '#' . $this->id() ),
			$hidden,
			esc_attr( $this->id() ),
			esc_attr__( 'Find an event', 'ashbi-events' ),
			esc_attr( $mine ),
			esc_attr( $this->asked( 'q' ) ),
			esc_html__( 'Find', 'ashbi-events' )
		);
	}

	/**
	 * The list or cards.
	 *
	 * @param array $find  What to find.
	 * @param bool  $past  Past events.
	 * @param int   $level Heading level for names.
	 */
	private function items( array $find, bool $past, int $level ): string {
		$limit = max( 1, min( 100, (int) $this->atts['limit'] ) );
		$page  = max( 1, min( 10000, (int) $this->asked( 'page' ) ) );
		$find += array( 'past' => $past );
		$rows  = Store::find(
			$find + array(
				'limit'  => $limit + 1, // One more says there's another page.
				'offset' => ( $page - 1 ) * $limit,
			)
		);
		$more  = count( $rows ) > $limit;
		$html  = '';
		Places::prime( $rows );
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$html .= $this->item( $row, $level );
		}

		if ( '' === $html ) {
			if ( $this->picked() || '' !== $find['search'] ) {
				$html = sprintf( '%s <a href="%s">%s</a>', esc_html__( 'No events match.', 'ashbi-events' ), esc_url( $this->url( array_fill_keys( self::KEYS, '' ) ) ), esc_html__( 'Show all', 'ashbi-events' ) );
			} else {
				$html = $past ? esc_html__( 'No past events yet.', 'ashbi-events' ) : esc_html__( 'No upcoming events yet.', 'ashbi-events' );
			}
			$html = '<p class="ashbev-list__none">' . $html . '</p>';
		} else {
			$html = sprintf( '<ul class="ashbev-list__items %s" role="list">%s</ul>', 'cards' === $this->atts['layout'] ? 'ashbev-layout-grid' : 'ashbev-layout-list', $html );
		}

		$links = '';
		if ( $page > 1 ) {
			$links .= sprintf( '<a class="ashbev-pill" href="%s" rel="nofollow">%s</a>', esc_url( $this->url( array( 'page' => $page > 2 ? (string) ( $page - 1 ) : '' ) ) ), esc_html__( 'Previous', 'ashbi-events' ) );
		}
		if ( $more ) {
			$links .= sprintf( '<a class="ashbev-pill" href="%s" rel="nofollow">%s</a>', esc_url( $this->url( array( 'page' => (string) ( $page + 1 ) ) ) ), esc_html__( 'More events', 'ashbi-events' ) );
		}
		return $html . ( $links ? '<nav class="ashbev-list__pages" aria-label="' . esc_attr__( 'More events', 'ashbi-events' ) . '">' . $links . '</nav>' : '' );
	}

	/**
	 * One date.
	 *
	 * @param object $row   Date.
	 * @param int    $level Heading level.
	 */
	private function item( object $row, int $level ): string {
		$d     = Details::for_date( $row );
		$off   = 'cancelled' === $row->status;
		$cards = 'cards' === $this->atts['layout'];
		$event = Fields::get( $row->event_id );
		$photo = $event['photo'] ? wp_get_attachment_image( $event['photo'], 'medium_large', false, array( 'alt' => '', 'sizes' => $cards ? '(max-width: 640px) 100vw, 400px' : '160px' ) ) : ''; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// The little calendar page. The full date is in the text, so a screen reader skips this one.
		$html = '';
		if ( $photo || ! $cards ) {
			$html .= sprintf( '<div class="ashbev-item__media%s">%s%s</div>', $photo ? '' : ' is-plain', $photo, self::leaf( $row ) );
		}
		$html .= '<div class="ashbev-item__text">';
		$html .= sprintf( '<h%1$d class="ashbev-item__name"><a href="%2$s" data-ashbev-name>%3$s</a></h%1$d>', $level, esc_url( $d['link'] ), esc_html( $d['name'] ) );
		$html .= '<p class="ashbev-item__when">' . ( $off ? '<strong class="ashbev-off">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong> ' : '' ) . sprintf( '<time datetime="%s">%s</time></p>', esc_attr( self::stamp( $row ) ), esc_html( $d['when'] ) );
		if ( '' !== $d['place'] ) {
			$html .= '<p class="ashbev-item__place">' . esc_html( $d['place'] ) . '</p>';
		}
		if ( '' !== $d['price'] ) {
			$html .= '<p class="ashbev-item__price">' . esc_html( $d['price'] ) . '</p>';
		}
		if ( '' !== $d['summary'] ) {
			$html .= '<p class="ashbev-item__summary">' . esc_html( $d['summary'] ) . '</p>';
		}
		if ( '' !== $d['spots'] ) {
			$html .= '<p class="ashbev-item__spots">' . esc_html( $d['spots'] ) . '</p>';
		}
		$html .= '</div>';
		if ( '' !== $d['join'] && ! $off && strtotime( $row->end_utc . ' UTC' ) >= \Ashbi\Events\Dates\Sync::now() ) {
			$html .= '<div class="ashbev-item__join">' . self::join( $d['join'], Details::join_label( $row, $event ), $d['name'] ) . '</div>';
		}
		return sprintf( '<li class="ashbev-card ashbev-item%s">%s</li>', $off ? ' is-off' : '', $html );
	}

	/**
	 * The join button.
	 *
	 * @param string $url   Where it goes.
	 * @param string $label What it says.
	 * @param string $name  Event's name, for screen readers. '' on the event's own page.
	 */
	public static function join( string $url, string $label, string $name = '' ): string {
		return sprintf(
			'<a class="ashbev-button" href="%s">%s%s</a>',
			esc_url( $url, array( 'http', 'https', 'mailto', 'tel' ) ),
			esc_html( $label ),
			'' === $name ? '' : '<span class="ashbev-sr-only"> ' . esc_html( $name ) . '</span>'
		);
	}

	/**
	 * A start time computers can read.
	 *
	 * @param object $row Date.
	 */
	public static function stamp( object $row ): string {
		return $row->all_day ? substr( $row->start_local, 0, 10 ) : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row->start_utc . ' UTC' ) );
	}

	/**
	 * A little calendar page: month and day.
	 *
	 * @param object $row Date.
	 */
	private static function leaf( object $row ): string {
		$time = \Ashbi\Events\Dates\Sync::clock( $row->start_local )->getTimestamp();
		$zone = new \DateTimeZone( 'UTC' );
		return sprintf( '<span class="ashbev-leaf" aria-hidden="true"><span>%s</span><b>%s</b></span>', esc_html( (string) wp_date( 'M', $time, $zone ) ), esc_html( (string) wp_date( 'j', $time, $zone ) ) );
	}
}
