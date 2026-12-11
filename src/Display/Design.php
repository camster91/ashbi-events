<?php
/**
 * An owner's own designs.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Places;

defined( 'ABSPATH' ) || exit;

/**
 * Draws any design once for each date, and any one detail on its own.
 */
final class Design {

	/**
	 * Details that are web addresses.
	 */
	private const LINKS = array( 'photo', 'link', 'join' );

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_shortcode( 'ashbi_events_design', array( self::class, 'shortcode' ) );
		add_shortcode( 'ashbi_event', array( self::class, 'one' ) );
		add_filter( 'the_content', array( self::class, 'keep' ), 0 );
	}

	/**
	 * Put a date's details into a pattern. Then limit it to what WordPress allows in a post, so nothing in a detail
	 * can become a script.
	 *
	 * @param string $html    Pattern, with {name} and so on.
	 * @param array  $details Details.
	 */
	public static function fill( string $html, array $details ): string {
		$swap = array();
		foreach ( $details as $key => $value ) {
			$swap[ '{' . $key . '}' ] = in_array( $key, self::LINKS, true ) ? esc_url( $value ) : self::text( $value );
		}
		$html = wp_kses_post( strtr( $html, $swap ) );
		// No photo, no broken image; no link, no dead link.
		$html = (string) preg_replace( '/<img\b[^>]*\ssrc=(?:""|\'\')[^>]*>/i', '', $html );
		return (string) preg_replace( '/<a\b[^>]*\shref=(?:""|\'\')[^>]*>.*?<\/a>/is', '', $html );
	}

	/**
	 * Escape a detail for a page. Square brackets too, or WordPress could take them for a shortcode.
	 *
	 * @param string $value Detail.
	 */
	public static function text( string $value ): string {
		return str_replace( array( '[', ']' ), array( '&#091;', '&#093;' ), esc_html( $value ) );
	}

	/**
	 * Draw something once for each date. Inside another design, nothing: it would never end.
	 *
	 * @param array    $atts category, limit and past.
	 * @param callable $draw Takes a date; gives HTML.
	 */
	public static function each( array $atts, callable $draw ): string {
		if ( Details::current() ) {
			return '';
		}
		$text = static fn( string $key ): string => is_scalar( $atts[ $key ] ?? null ) ? (string) $atts[ $key ] : '';
		$past = in_array( strtolower( $text( 'past' ) ), array( 'show', 'yes', 'true', '1' ), true );
		$rows = Store::find(
			array(
				'category' => $text( 'category' ),
				'past'     => $past,
				'limit'    => max( 1, min( 100, (int) ( '' === $text( 'limit' ) ? 12 : $text( 'limit' ) ) ) ),
			)
		);
		if ( ! $rows ) {
			return '<p class="ashbev-list__none">' . ( $past ? esc_html__( 'No past events yet.', 'ashbi-events' ) : esc_html__( 'No upcoming events yet.', 'ashbi-events' ) ) . '</p>';
		}

		// Other plugins' blocks look at the current post, so that's the event while it's drawn.
		$before = $GLOBALS['post'] ?? null;
		$html   = '';
		Places::prime( $rows );
		foreach ( $rows as $row ) {
			Details::push( $row );
			$GLOBALS['post'] = get_post( $row->event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back below.
			setup_postdata( $GLOBALS['post'] );
			try {
				$html .= $draw( $row );
			} finally {
				Details::pop();
				$GLOBALS['post'] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				if ( $before ) {
					setup_postdata( $before );
				}
			}
		}
		return $html;
	}

	/**
	 * WordPress adds paragraphs and line breaks to what people write. A design must keep its HTML as it is, so it's
	 * tucked away before that happens.
	 *
	 * @param string $html Content.
	 */
	public static function keep( $html ) {
		if ( ! is_string( $html ) || ! str_contains( $html, '[ashbi_events_design' ) ) {
			return $html;
		}
		return preg_replace_callback(
			'/' . get_shortcode_regex( array( 'ashbi_events_design' ) ) . '/s',
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- so WordPress's formatting leaves it alone.
			static fn( array $m ): string => '[' === $m[1] || '' === $m[5] ? $m[0] : '[ashbi_events_design' . $m[3] . ' raw="' . base64_encode( $m[5] ) . '"][/ashbi_events_design]',
			$html
		) ?? $html;
	}

	/**
	 * Draw [ashbi_events_design].
	 *
	 * @param array|string $atts    Attributes.
	 * @param string|null  $content Pattern.
	 */
	public static function shortcode( $atts, $content = '' ): string {
		$atts = is_array( $atts ) ? $atts : array();
		if ( isset( $atts['raw'] ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- what keep() tucked away.
			$pattern = (string) base64_decode( (string) $atts['raw'], true );
		} else {
			// Drawn by something that formats it first. Take out what WordPress adds.
			$pattern = (string) preg_replace( array( '#<br\s*/?>\s*\n#i', '#^\s*</p>|<p>\s*$|<p>\s*</p>#i' ), array( "\n", '' ), (string) $content );
		}
		if ( '' === trim( $pattern ) ) {
			return '';
		}
		return self::each( $atts, static fn( object $row ): string => do_shortcode( self::fill( $pattern, Details::for_date( $row ) ) ) );
	}

	/**
	 * Draw [ashbi_event]: one detail of one event.
	 *
	 * @param array|string $atts id, show, as, level and label.
	 */
	public static function one( $atts ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$row  = isset( $atts['id'] ) ? Details::about( absint( $atts['id'] ) ) : Details::here();
		return $row ? self::detail( $row, $atts ) : '';
	}

	/**
	 * Draw one detail.
	 *
	 * @param object $row     Date.
	 * @param array  $atts    show; as: text, heading, image or button; level; linked; label.
	 * @param string $wrapper The block's attributes, already escaped. '' for a shortcode, which adds no box of its own to text.
	 */
	public static function detail( object $row, array $atts, string $wrapper = '' ): string {
		$text = static fn( string $key ): string => is_scalar( $atts[ $key ] ?? null ) ? (string) $atts[ $key ] : '';
		$show = $text( 'show' );
		$as   = $text( 'as' );
		if ( '' === $show ) {
			$show = 'name';
		}
		$details = Details::for_date( $row );
		$value   = $details[ $show ] ?? '';
		if ( '' === $value ) {
			return '';
		}
		$box = '' === $wrapper ? ' class="ashbev-detail"' : ' ' . $wrapper;

		if ( 'photo' === $show ) {
			$photo = wp_get_attachment_image( (int) get_post_thumbnail_id( $row->event_id ), 'large' );
			return '' === $photo ? '' : sprintf( '<figure%s>%s</figure>', $box, $photo );
		}

		if ( 'button' === $as ) {
			$link  = in_array( $show, self::LINKS, true ) ? $value : $details['link'];
			$label = $text( 'label' );
			if ( '' === $label ) {
				$label = 'join' === $show ? Details::join_label( $row, Fields::get( $row->event_id ) ) : ( 'link' === $show ? __( 'Details', 'ashbi-events' ) : $value );
			}
			if ( '' === $label ) {
				$label = __( 'Join', 'ashbi-events' );
			}
			return sprintf( '<div%s><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="%s">%s<span class="ashbev-sr-only"> %s</span></a></div></div>', $box, esc_url( $link ), self::text( $label ), 'name' === $show ? '' : self::text( $details['name'] ) );
		}

		$html = in_array( $show, self::LINKS, true ) ? esc_url( $value ) : self::text( $value );
		if ( ! empty( $atts['linked'] ) && ! in_array( $show, self::LINKS, true ) ) {
			$html = sprintf( '<a href="%s">%s</a>', esc_url( $details['link'] ), $html );
		}
		if ( 'heading' === $as ) {
			$level = max( 2, min( 4, (int) ( $atts['level'] ?? 3 ) ) );
			return sprintf( '<h%1$d%2$s>%3$s</h%1$d>', $level, $box, $html );
		}
		return '' === $wrapper ? $html : sprintf( '<p%s>%s</p>', $box, $html );
	}
}
