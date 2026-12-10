<?php
/**
 * Ashbi UI kit: the shared list of looks, corners, shadows and fonts (1.2.0).
 *
 * Built for one plugin by kit/build.js: "ashbev" is the plugin's prefix and
 * "ashbi-events" its text domain, so the labels translate with the plugin and
 * two Ashbi plugins on one site never share these functions.
 *
 * Every setting, block, widget, shortcode and Studio reads this list. To add
 * a look, add it here and in front.css, then rebuild every plugin's kit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'ashbev_kit_looks' ) ) {
	/**
	 * Every look, in display order.
	 *
	 * @return array<string, array{label: string, hint: string}>
	 */
	function ashbev_kit_looks() {
		return array(
			'minimal'   => array( 'label' => __( 'Minimal', 'ashbi-events' ), 'hint' => __( 'Hairlines, no shadow', 'ashbi-events' ) ),
			'editorial' => array( 'label' => __( 'Editorial', 'ashbi-events' ), 'hint' => __( 'Big type, rules', 'ashbi-events' ) ),
			'bold'      => array( 'label' => __( 'Bold', 'ashbi-events' ), 'hint' => __( 'Accent cards', 'ashbi-events' ) ),
			'glass'     => array( 'label' => __( 'Glass', 'ashbi-events' ), 'hint' => __( 'Soft, layered', 'ashbi-events' ) ),
			'glow'      => array( 'label' => __( 'Glow', 'ashbi-events' ), 'hint' => __( 'Deep surfaces, soft light', 'ashbi-events' ) ),
			'brutal'    => array( 'label' => __( 'Brutal', 'ashbi-events' ), 'hint' => __( 'Thick lines, hard shadow', 'ashbi-events' ) ),
			'aura'      => array( 'label' => __( 'Aura', 'ashbi-events' ), 'hint' => __( 'Soft colour, round corners', 'ashbi-events' ) ),
		);
	}
}

if ( ! function_exists( 'ashbev_kit_corners' ) ) {
	/**
	 * Corner options. The empty value keeps the look's own corners.
	 *
	 * @return array<string, string>
	 */
	function ashbev_kit_corners() {
		return array(
			''      => __( 'Look default', 'ashbi-events' ),
			'sharp' => __( 'Sharp', 'ashbi-events' ),
			'soft'  => __( 'Soft', 'ashbi-events' ),
			'round' => __( 'Round', 'ashbi-events' ),
		);
	}
}

if ( ! function_exists( 'ashbev_kit_shadows' ) ) {
	/**
	 * Shadow options. The empty value keeps the look's own shadow.
	 *
	 * @return array<string, string>
	 */
	function ashbev_kit_shadows() {
		return array(
			''     => __( 'Look default', 'ashbi-events' ),
			'none' => __( 'None', 'ashbi-events' ),
			'soft' => __( 'Soft', 'ashbi-events' ),
			'hard' => __( 'Hard', 'ashbi-events' ),
		);
	}
}

if ( ! function_exists( 'ashbev_kit_fonts' ) ) {
	/**
	 * Font options. The empty value keeps the theme's font.
	 *
	 * @return array<string, string>
	 */
	function ashbev_kit_fonts() {
		return array(
			''        => __( 'Match theme', 'ashbi-events' ),
			'serif'   => __( 'Serif', 'ashbi-events' ),
			'grotesk' => __( 'Grotesk', 'ashbi-events' ),
			'mono'    => __( 'Mono', 'ashbi-events' ),
		);
	}
}

if ( ! function_exists( 'ashbev_kit_font_stack' ) ) {
	/**
	 * The system fonts behind a font option (the same lists as front.css), or ''.
	 *
	 * @param mixed $font Font option.
	 * @return string
	 */
	function ashbev_kit_font_stack( $font ) {
		$stacks = array(
			'serif'   => 'ui-serif, Charter, "Bitstream Charter", "Sitka Text", Cambria, Georgia, serif',
			'grotesk' => '"Helvetica Neue", Helvetica, Arial, "Nimbus Sans", "Liberation Sans", sans-serif',
			'mono'    => 'ui-monospace, "SF Mono", "Cascadia Code", Menlo, Consolas, "Liberation Mono", monospace',
		);
		return is_string( $font ) ? ( $stacks[ $font ] ?? '' ) : '';
	}
}

if ( ! function_exists( 'ashbev_kit_sanitize_look' ) ) {
	/**
	 * A known look, or the fallback.
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $fallback Returned for anything unknown (may be '').
	 * @return string
	 */
	function ashbev_kit_sanitize_look( $value, $fallback = 'minimal' ) {
		return is_string( $value ) && '' !== $value && array_key_exists( $value, ashbev_kit_looks() ) ? $value : $fallback;
	}
}

if ( ! function_exists( 'ashbev_kit_sanitize_corners' ) ) {
	/**
	 * A known corner option, or '' (look default).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	function ashbev_kit_sanitize_corners( $value ) {
		return is_string( $value ) && array_key_exists( $value, ashbev_kit_corners() ) ? $value : '';
	}
}

if ( ! function_exists( 'ashbev_kit_sanitize_shadow' ) ) {
	/**
	 * A known shadow option, or '' (look default).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	function ashbev_kit_sanitize_shadow( $value ) {
		return is_string( $value ) && array_key_exists( $value, ashbev_kit_shadows() ) ? $value : '';
	}
}

if ( ! function_exists( 'ashbev_kit_sanitize_font' ) ) {
	/**
	 * A known font option, or '' (match theme).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	function ashbev_kit_sanitize_font( $value ) {
		return is_string( $value ) && array_key_exists( $value, ashbev_kit_fonts() ) ? $value : '';
	}
}

if ( ! function_exists( 'ashbev_kit_resolve' ) ) {
	/**
	 * The shadow or font one placement shows. Its own choice wins; 'look' (shadow)
	 * and 'theme' (font) mean none at all; anything else inherits the parent's.
	 *
	 * @param string $kind      'shadows' or 'fonts'.
	 * @param mixed  $placement The block's, widget's or shortcode's value.
	 * @param mixed  $parent    The preset's or saved value behind it.
	 * @return string
	 */
	function ashbev_kit_resolve( $kind, $placement, $parent = '' ) {
		$fonts = 'fonts' === $kind;
		if ( ( $fonts ? 'theme' : 'look' ) === $placement ) {
			return '';
		}
		$own = $fonts ? ashbev_kit_sanitize_font( $placement ) : ashbev_kit_sanitize_shadow( $placement );
		if ( '' !== $own ) {
			return $own;
		}
		return $fonts ? ashbev_kit_sanitize_font( $parent ) : ashbev_kit_sanitize_shadow( $parent );
	}
}

if ( ! function_exists( 'ashbev_kit_options' ) ) {
	/**
	 * The list as [ value, label, hint ] rows, for Studio, blocks and widgets.
	 *
	 * @param string $kind 'looks', 'corners', 'shadows' or 'fonts'.
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	function ashbev_kit_options( $kind ) {
		$rows = array();
		$plain = array( 'corners' => 'ashbev_kit_corners', 'shadows' => 'ashbev_kit_shadows', 'fonts' => 'ashbev_kit_fonts' );
		if ( isset( $plain[ $kind ] ) ) {
			foreach ( call_user_func( $plain[ $kind ] ) as $value => $label ) {
				$rows[] = array( (string) $value, $label, '' );
			}
			return $rows;
		}
		foreach ( ashbev_kit_looks() as $value => $look ) {
			$rows[] = array( $value, $look['label'], $look['hint'] );
		}
		return $rows;
	}
}

if ( ! function_exists( 'ashbev_kit_placement_options' ) ) {
	/**
	 * Rows for a block, widget or shortcode that has a preset or saved setting
	 * behind it: inherit that, use none at all, or choose one.
	 *
	 * @param string $kind          'shadows' or 'fonts'.
	 * @param string $inherit_label Translated label for the empty value.
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	function ashbev_kit_placement_options( $kind, $inherit_label ) {
		$rows    = ashbev_kit_options( $kind );
		$rows[0] = array( '', $inherit_label, '' );
		$none    = 'fonts' === $kind ? array( 'theme', __( 'Theme font', 'ashbi-events' ), '' ) : array( 'look', __( "Look's own shadow", 'ashbi-events' ), '' );
		array_splice( $rows, 1, 0, array( $none ) );
		return $rows;
	}
}

if ( ! function_exists( 'ashbev_kit_site_match_from' ) ) {
	/**
	 * "Match my site": what the theme's own data says about its accent, corners
	 * and light or dark background. Only what is really there is returned.
	 *
	 * @param mixed $settings Theme settings, as from wp_get_global_settings().
	 * @param mixed $styles   Theme styles, as from wp_get_global_styles().
	 * @return array{accent?: string, corners?: string, theme?: string, font: string, found: string[]}
	 */
	function ashbev_kit_site_match_from( $settings, $styles ) {
		$get = static function ( $data, $path ) {
			foreach ( explode( '.', $path ) as $key ) {
				if ( ! is_array( $data ) || ! isset( $data[ $key ] ) ) {
					return null;
				}
				$data = $data[ $key ];
			}
			return $data;
		};

		// The theme's and the person's own colours. WordPress's built-in ones ("default") say nothing about the site.
		$palette = array();
		foreach ( array( 'theme', 'custom' ) as $origin ) {
			foreach ( (array) $get( $settings, 'color.palette.' . $origin ) as $row ) {
				if ( is_array( $row ) && is_string( $row['slug'] ?? null ) && is_string( $row['color'] ?? null ) ) {
					$palette[ $row['slug'] ] = $row['color'];
				}
			}
		}

		// A plain hex colour as #rrggbb, following one palette reference; anything else is ''.
		$hex = static function ( $value ) use ( $palette ) {
			if ( is_string( $value ) && preg_match( '/^var(?::preset\|color\||\(--wp--preset--color--)([a-z0-9_-]+)\)?$/i', trim( $value ), $ref ) ) {
				$value = $palette[ $ref[1] ] ?? '';
			}
			if ( ! is_string( $value ) || ! preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim( $value ) ) ) {
				return '';
			}
			$value = strtolower( trim( $value ) );
			return 4 === strlen( $value ) ? '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3] : $value;
		};

		$match = array( 'font' => '', 'found' => array() );

		// Accent: the buttons, then the links, then a palette colour with a telling name.
		$button  = $hex( $get( $styles, 'elements.button.color.background' ) );
		$sources = array( '#32373c' === $button ? '' : $button ); // #32373c is WordPress's own button, not the theme's.
		$sources[] = $hex( $get( $styles, 'elements.link.color.text' ) );
		foreach ( array( 'primary', 'accent', 'secondary' ) as $slug ) {
			$sources[] = $hex( $palette[ $slug ] ?? '' );
		}
		foreach ( $palette as $slug => $color ) {
			if ( 0 === strpos( (string) $slug, 'vivid-' ) ) {
				$sources[] = $hex( $color );
			}
		}
		$sources = array_values( array_filter( $sources ) );
		if ( $sources ) {
			$match['accent']  = $sources[0];
			$match['found'][] = 'accent';
		}

		// Corners: the buttons' radius.
		$radius = $get( $styles, 'elements.button.border.radius' );
		if ( is_array( $radius ) ) {
			$radius = $radius['topLeft'] ?? null;
		}
		if ( ( is_string( $radius ) || is_int( $radius ) || is_float( $radius ) ) && preg_match( '/^(\d*\.?\d+)([a-z%]*)$/i', trim( (string) $radius ), $size ) ) {
			$number  = (float) $size[1];
			$unit    = strtolower( $size[2] );
			$corners = '';
			if ( 0.0 === $number ) {
				$corners = 'sharp';
			} elseif ( '%' === $unit ) {
				$corners = 'round';
			} elseif ( 'px' === $unit || '' === $unit ) {
				$corners = $number <= 10 ? 'soft' : ( $number >= 14 ? 'round' : '' );
			}
			if ( '' !== $corners ) {
				$match['corners'] = $corners;
				$match['found'][] = 'corners';
			}
		}

		// Light or dark: the page background's luminance.
		$background = $hex( $get( $styles, 'color.background' ) );
		if ( '' !== $background ) {
			$luminance = 0.0;
			foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
				$channel    = hexdec( substr( $background, 1 + $i * 2, 2 ) ) / 255;
				$luminance += $weight * ( $channel <= 0.04045 ? $channel / 12.92 : ( ( $channel + 0.055 ) / 1.055 ) ** 2.4 );
			}
			$match['theme']   = $luminance < 0.2 ? 'dark' : 'light';
			$match['found'][] = 'theme';
		}

		return $match;
	}
}

if ( ! function_exists( 'ashbev_kit_site_match' ) ) {
	/**
	 * "Match my site" for the active theme. Reads WordPress's own theme data; no
	 * remote calls, and nothing is saved.
	 *
	 * @return array{accent?: string, corners?: string, theme?: string, font: string, found: string[]}
	 */
	function ashbev_kit_site_match() {
		return ashbev_kit_site_match_from( wp_get_global_settings(), wp_get_global_styles() );
	}
}

if ( ! function_exists( 'ashbev_kit_site_match_notice' ) ) {
	/**
	 * What "Match my site" tells the person after a click.
	 *
	 * @param array    $match  From ashbev_kit_site_match().
	 * @param string[] $fields Which of accent, corners and theme this screen has.
	 * @param string   $next   'save', or 'copy' where the result is a shortcode.
	 * @return string
	 */
	function ashbev_kit_site_match_notice( $match, $fields, $next = 'save' ) {
		$names = array_intersect_key(
			array(
				'accent'  => __( 'accent', 'ashbi-events' ),
				'corners' => __( 'corners', 'ashbi-events' ),
				'theme'   => __( 'light or dark', 'ashbi-events' ),
			),
			array_flip( array_intersect( $match['found'], $fields ) )
		);
		if ( ! $names ) {
			return __( "Your theme doesn't share its colours with WordPress, so nothing was filled in.", 'ashbi-events' );
		}
		$text = 'copy' === $next
			/* translators: %l: list of settings, such as "accent and corners". */
			? __( 'Filled in %l from your theme. Copy the shortcode to use them.', 'ashbi-events' )
			/* translators: %l: list of settings, such as "accent and corners". */
			: __( 'Filled in %l from your theme. Save to keep them.', 'ashbi-events' );
		return wp_sprintf( $text, array_values( $names ) );
	}
}
