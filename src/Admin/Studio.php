<?php
/**
 * Pick how events look, and see it.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Display\Listing;
use Ashbi\Events\Display\Style;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * The Design screen: choices on one side, a preview with your own events on the other.
 */
final class Studio {

	public const PAGE = 'ashbev-design';

	/**
	 * What can be picked from a short list, and what it is otherwise.
	 */
	private const WORDS = array(
		'layout' => array( 'list', 'cards', 'month' ),
		'theme'  => array( 'light', 'dark', 'auto' ),
	);

	private const SWITCHES = array( 'filters', 'search', 'past', 'subscribe' );

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'scripts' ) );
		add_action( 'wp_ajax_ashbev_preview', array( self::class, 'preview' ) );
	}

	/**
	 * Scripts for this screen.
	 *
	 * @param string $hook Screen.
	 */
	public static function scripts( $hook ): void {
		if ( ! str_ends_with( (string) $hook, '_page_' . self::PAGE ) ) {
			return;
		}
		Style::load();
		wp_enqueue_script( 'ashbev-studio', ASHBEV_URL . 'assets/ashbi-ui/studio.js', array(), ASHBEV_VERSION, true );
		wp_enqueue_script( 'ashbev-design', ASHBEV_URL . 'assets/js/design.js', array( 'ashbev-studio' ), ASHBEV_VERSION, true );
		wp_add_inline_script( 'ashbev-design', 'window.ashbevDesign = ' . wp_json_encode( self::config(), JSON_HEX_TAG ) . ';', 'before' );
	}

	/**
	 * Keep only what we know, as a list's shortcode would say it.
	 *
	 * @param mixed $raw Choices.
	 * @return array<string,string>
	 */
	public static function clean( mixed $raw ): array {
		$raw  = array_filter( is_array( $raw ) ? $raw : array(), 'is_scalar' );
		$atts = array();
		foreach ( self::WORDS as $key => $words ) {
			if ( isset( $raw[ $key ] ) ) {
				$atts[ $key ] = in_array( $raw[ $key ], $words, true ) ? $raw[ $key ] : $words[0];
			}
		}
		foreach ( array( 'look', 'corners', 'shadow', 'font' ) as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$atts[ $key ] = sanitize_key( (string) $raw[ $key ] );
			}
		}
		if ( isset( $raw['category'] ) ) {
			$atts['category'] = sanitize_title( (string) $raw['category'] ); // Keeps addresses that aren't in Latin letters.
		}
		if ( isset( $raw['accent'] ) ) {
			$atts['accent'] = (string) sanitize_hex_color( (string) $raw['accent'] );
		}
		foreach ( array( 'columns' => 6, 'limit' => 100 ) as $key => $most ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			if ( isset( $raw[ $key ] ) && (int) $raw[ $key ] > 0 ) {
				$atts[ $key ] = (string) min( $most, (int) $raw[ $key ] );
			}
		}
		if ( isset( $raw['heading'] ) ) {
			$atts['heading'] = sanitize_text_field( (string) $raw['heading'] );
		}
		foreach ( self::SWITCHES as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$atts[ $key ] = $raw[ $key ] && 'hide' !== $raw[ $key ] ? 'show' : 'hide';
			}
		}
		return array_filter( $atts, 'strlen' );
	}

	/**
	 * Draw the preview.
	 */
	public static function preview(): void {
		check_ajax_referer( 'ashbev_preview', 'nonce' );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean() keeps only what it knows.
		$raw = isset( $_POST['atts'] ) && is_array( $_POST['atts'] ) ? wp_unslash( $_POST['atts'] ) : array();
		wp_send_json_success( array( 'html' => Listing::render( self::clean( $raw ) ) ) );
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		echo '<div class="wrap ashbev-studio"><div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>' . esc_html__( 'Design', 'ashbi-events' ) . '</h1></div></div>';
		echo Menu::notice(), QuickStart::panel(), QuickStart::match_form(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		echo '<div id="ashbev-studio"><noscript><p>' . esc_html__( 'Turn on JavaScript to see a preview. Or type this on any page:', 'ashbi-events' ) . ' <code>[ashbi_events]</code></p></noscript></div></div>';
	}

	/**
	 * The choices and words for the kit's Studio.
	 */
	public static function config(): array {
		$categories = array( array( '', __( 'All', 'ashbi-events' ) ) );
		$terms      = get_terms(
			array(
				'taxonomy'   => Type::CATEGORY,
				'hide_empty' => false,
				'number'     => 200,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$categories[] = array( $term->slug, wp_specialchars_decode( $term->name, ENT_QUOTES ) );
		}

		$match  = ashbev_kit_site_match();
		$values = array_intersect_key( $match, array_flip( $match['found'] ) );
		if ( $values ) {
			$values['font'] = $match['font'];
		}

		$field = static fn( string $key, string $type, string $label, mixed $value, array $more = array() ): array => array(
			'key'     => $key,
			'type'    => $type,
			'label'   => $label,
			'default' => $value,
		) + $more;
		return array(
			'shortcode' => 'ashbi_events',
			'fields'    => array(
				$field(
					'layout',
					'seg',
					__( 'Layout', 'ashbi-events' ),
					'list',
					array(
						'options' => array(
							array( 'list', __( 'List', 'ashbi-events' ) ),
							array( 'cards', __( 'Cards', 'ashbi-events' ) ),
							array( 'month', __( 'Month', 'ashbi-events' ) ),
						),
					)
				),
				$field( 'look', 'preset', __( 'Look', 'ashbi-events' ), 'minimal', array( 'options' => ashbev_kit_options( 'looks' ) ) ),
				$field( 'corners', 'seg', __( 'Corners', 'ashbi-events' ), '', array( 'options' => ashbev_kit_options( 'corners' ) ) ),
				$field( 'shadow', 'seg', __( 'Shadow', 'ashbi-events' ), '', array( 'options' => ashbev_kit_options( 'shadows' ) ) ),
				$field( 'font', 'seg', __( 'Font', 'ashbi-events' ), '', array( 'options' => ashbev_kit_options( 'fonts' ) ) ),
				$field( 'accent', 'swatch', __( 'Accent', 'ashbi-events' ), '#2457ff', array( 'customLabel' => __( 'Pick your own colour', 'ashbi-events' ) ) ),
				$field(
					'theme',
					'seg',
					__( 'Colours', 'ashbi-events' ),
					'light',
					array(
						'options' => array(
							array( 'light', __( 'Match page', 'ashbi-events' ) ),
							array( 'dark', __( 'Dark', 'ashbi-events' ) ),
							array( 'auto', __( 'Auto', 'ashbi-events' ) ),
						),
					)
				),
				$field( 'columns', 'seg', __( 'Columns, for cards', 'ashbi-events' ), '3', array( 'options' => array( array( '2', '2' ), array( '3', '3' ), array( '4', '4' ) ) ) ),
				$field( 'category', 'select', __( 'Category', 'ashbi-events' ), '', array( 'options' => $categories ) ),
				$field( 'limit', 'number', __( 'How many at a time', 'ashbi-events' ), '12', array( 'min' => 1, 'max' => 100 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				$field( 'heading', 'text', __( 'Heading (optional)', 'ashbi-events' ), '' ),
				$field( 'filters', 'toggle', __( 'Category buttons', 'ashbi-events' ), false ),
				$field( 'search', 'toggle', __( 'Search box', 'ashbi-events' ), false ),
				$field( 'past', 'toggle', __( 'Link to past events', 'ashbi-events' ), false ),
				$field( 'subscribe', 'toggle', __( 'Subscribe link', 'ashbi-events' ), false ),
			),
			'match'     => array(
				'label'  => __( 'Match my site', 'ashbi-events' ),
				'values' => (object) $values,
				'notice' => ashbev_kit_site_match_notice( $match, array( 'accent', 'corners', 'theme' ), 'copy' ),
			),
			'preview'   => array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => 'ashbev_preview',
				'nonce'  => wp_create_nonce( 'ashbev_preview' ),
			),
			'i18n'      => array(
				'copy'         => __( 'Copy shortcode', 'ashbi-events' ),
				'copied'       => __( 'Copied', 'ashbi-events' ),
				'selectToCopy' => __( 'Press Ctrl+C or Cmd+C to copy.', 'ashbi-events' ),
				'updated'      => __( 'Preview updated.', 'ashbi-events' ),
				'failed'       => __( 'The preview didn\'t load. Reload this page, then try again.', 'ashbi-events' ),
				'note'         => __( 'Preview with your events', 'ashbi-events' ),
				'device'       => __( 'Preview size', 'ashbi-events' ),
				'desktop'      => __( 'Desktop', 'ashbi-events' ),
				'tablet'       => __( 'Tablet', 'ashbi-events' ),
				'phone'        => __( 'Phone', 'ashbi-events' ),
				'background'   => __( 'Page background', 'ashbi-events' ),
				'light'        => __( 'Light page', 'ashbi-events' ),
				'dark'         => __( 'Dark page', 'ashbi-events' ),
				'place'        => __( 'Put it somewhere else', 'ashbi-events' ),
				'placeHelp'    => __( 'Paste this anywhere that takes shortcodes. In the WordPress editor, you can add the Events block instead.', 'ashbi-events' ),
			),
		);
	}
}
