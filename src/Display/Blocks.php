<?php
/**
 * The blocks.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the blocks. They draw with the same code as the shortcodes.
 */
final class Blocks {

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add' ), 16 ); // After the post type.
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_data' ) );
	}

	/**
	 * Tell WordPress about them.
	 */
	public static function add(): void {
		wp_register_script( 'ashbev-blocks', ASHBEV_URL . 'assets/js/blocks.js', array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render' ), ASHBEV_VERSION, true );
		wp_set_script_translations( 'ashbev-blocks', 'ashbi-events' );
		register_block_type( ASHBEV_PATH . 'blocks/events', array( 'render_callback' => array( self::class, 'events' ) ) );
	}

	/**
	 * What the editor needs to know.
	 */
	public static function editor_data(): void {
		$categories = array();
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
		$data = array(
			'looks'      => ashbev_kit_options( 'looks' ),
			'corners'    => ashbev_kit_options( 'corners' ),
			'shadows'    => ashbev_kit_options( 'shadows' ),
			'fonts'      => ashbev_kit_options( 'fonts' ),
			'categories' => $categories,
		);
		wp_add_inline_script( 'ashbev-blocks', 'window.ashbevEditor = ' . wp_json_encode( $data, JSON_HEX_TAG ) . ';', 'before' );
	}

	/**
	 * Draw the Events block.
	 *
	 * @param array $attributes Attributes.
	 */
	public static function events( $attributes ): string {
		$atts = array_filter( is_array( $attributes ) ? $attributes : array(), 'is_scalar' );
		foreach ( array( 'filters', 'search', 'past' ) as $key ) {
			$atts[ $key ] = empty( $atts[ $key ] ) ? 'hide' : 'show';
		}
		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), Listing::render( $atts ) );
	}
}
