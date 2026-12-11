<?php
/**
 * Looks, colours and the rest of the design choices.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Design choices, shared by every way of showing events.
 */
final class Style {

	/**
	 * Every choice, and what it is until someone changes it.
	 */
	public const DEFAULTS = array(
		'look'    => 'minimal',
		'corners' => '',
		'shadow'  => '',
		'font'    => '',
		'theme'   => 'light',
		'accent'  => '',
		'columns' => '3',
		'class'   => '',
	);

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add_styles' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'early' ) );
	}

	/**
	 * Tell WordPress about our styles.
	 */
	public static function add_styles(): void {
		wp_register_style( 'ashbev-ui', ASHBEV_URL . 'assets/ashbi-ui/front.css', array(), ASHBEV_VERSION );
		wp_register_style( 'ashbev-style', ASHBEV_URL . 'assets/css/style.css', array( 'ashbev-ui' ), ASHBEV_VERSION );
	}

	/**
	 * On a page that has events, load the styles at the top so nothing jumps.
	 */
	public static function early(): void {
		$post = is_singular() ? get_post() : null;
		if ( $post && ( str_contains( $post->post_content, '[ashbi_event' ) || 'ashbev_event' === $post->post_type ) ) {
			self::load();
		}
	}

	/**
	 * Load the styles.
	 */
	public static function load(): void {
		wp_enqueue_style( 'ashbev-style' );
	}

	/**
	 * The attributes of the box around our output, cleaned and escaped.
	 *
	 * @param array  $atts  Choices, as typed.
	 * @param string $class More classes.
	 */
	public static function wrapper( array $atts, string $class = '' ): string {
		$text   = static fn( string $key ): string => is_scalar( $atts[ $key ] ?? null ) ? trim( (string) $atts[ $key ] ) : self::DEFAULTS[ $key ];
		$theme  = in_array( $text( 'theme' ), array( 'light', 'dark', 'auto' ), true ) ? $text( 'theme' ) : 'light';
		$accent = sanitize_hex_color( $text( 'accent' ) );
		$accent = $accent ? $accent : '#2457ff';
		$class  = trim( 'ashbev-ui ' . $class . ' ' . implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $text( 'class' ) ) ) ) ) );
		$parts  = array(
			'class'             => $class,
			'data-ashbev-look'  => ashbev_kit_sanitize_look( $text( 'look' ), 'minimal' ),
			'data-ashbev-theme' => $theme,
			'style'             => sprintf( '--ashbev-accent:%s;--ashbev-accent-ink:%s;--ashbev-cols:%d', $accent, self::ink( $accent ), max( 1, min( 6, (int) $text( 'columns' ) ) ) ),
		);
		$extra  = array(
			'corners' => ashbev_kit_sanitize_corners( $text( 'corners' ) ),
			'shadow'  => ashbev_kit_resolve( 'shadows', $text( 'shadow' ) ),
			'font'    => ashbev_kit_resolve( 'fonts', $text( 'font' ) ),
		);
		foreach ( array_filter( $extra ) as $key => $value ) {
			$parts[ "data-ashbev-$key" ] = $value;
		}
		$html = '';
		foreach ( $parts as $key => $value ) {
			$html .= sprintf( ' %s="%s"', $key, esc_attr( $value ) );
		}
		return trim( $html );
	}

	/**
	 * The design of event pages.
	 */
	public static function event_page(): array {
		/**
		 * The design of event pages: look, corners, shadow, font, theme and accent.
		 *
		 * @param array $style Design.
		 */
		return (array) apply_filters( 'ashbev_event_page_style', (array) get_option( 'ashbev_style', array() ) );
	}

	/**
	 * Black or white, whichever reads better on a colour. One of them always passes 4.5:1.
	 *
	 * @param string $hex Colour: #rgb or #rrggbb.
	 */
	private static function ink( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$light = 0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$c      = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
			$light += $weight * ( $c <= 0.04045 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4 );
		}
		return 1.05 / ( $light + 0.05 ) >= ( $light + 0.05 ) / 0.05 ? '#ffffff' : '#000000';
	}
}
