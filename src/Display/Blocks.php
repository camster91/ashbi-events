<?php
/**
 * The blocks.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Event\Type;
use Ashbi\Events\Tickets\Shop;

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
		wp_register_script( 'ashbev-blocks', ASHBEV_URL . 'assets/js/blocks.js', array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n', 'wp-server-side-render' ), ASHBEV_VERSION, true );
		wp_set_script_translations( 'ashbev-blocks', 'ashbi-events' );
		register_block_type( ASHBEV_PATH . 'blocks/events', array( 'render_callback' => array( self::class, 'events' ) ) );
		register_block_type( ASHBEV_PATH . 'blocks/detail', array( 'render_callback' => array( self::class, 'detail' ) ) );
		register_block_type(
			ASHBEV_PATH . 'blocks/design',
			array(
				'render_callback'   => array( self::class, 'design' ),
				'skip_inner_blocks' => true, // They're drawn once for each date, not before.
			)
		);
		register_block_bindings_source(
			'ashbev/detail',
			array(
				'label'              => __( 'Event detail', 'ashbi-events' ),
				'get_value_callback' => array( self::class, 'binding' ),
			)
		);
		Patterns::add();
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
		$details = array();
		foreach ( Details::labels() as $key => $label ) {
			if ( 'price' !== $key || Shop::ready() ) { // Prices are for tickets, which need WooCommerce.
				$details[] = array( $key, $label );
			}
		}
		$data = array(
			'details'    => $details,
			'designs'    => Patterns::all(),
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
		foreach ( array( 'filters', 'search', 'past', 'subscribe' ) as $key ) {
			$atts[ $key ] = empty( $atts[ $key ] ) ? 'hide' : 'show';
		}
		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), Listing::render( $atts ) );
	}

	/**
	 * Draw the "Events, your design" block: what's inside it, once for each date.
	 *
	 * @param array     $attributes Attributes.
	 * @param string    $content    Nothing yet: the blocks inside haven't been drawn.
	 * @param \WP_Block $block      The block.
	 */
	public static function design( $attributes, $content, $block ): string {
		$inside = $block->parsed_block;
		// Drawn as a block with no name, so only what's inside it comes out.
		$inside['blockName'] = 'core/null';

		$html = Design::each(
			$attributes,
			static function ( object $row ) use ( $inside ): string {
				$context = array(
					'postId'        => $row->event_id,
					'postType'      => Type::POST,
					'ashbev/dateId' => $row->id,
				);
				$give    = static fn( $own ) => $context + $own;
				add_filter( 'render_block_context', $give, 1 );
				try {
					$html = ( new \WP_Block( $inside, $context ) )->render( array( 'dynamic' => false ) );
				} finally {
					remove_filter( 'render_block_context', $give, 1 );
				}
				// Shortcodes inside need to run while this date is at hand.
				return '<div class="ashbev-design__item">' . do_shortcode( shortcode_unautop( $html ) ) . '</div>';
			}
		);
		if ( '' === $html ) {
			return '';
		}
		Style::load();
		$columns = max( 1, min( 6, (int) ( $attributes['columns'] ?? 1 ) ) );
		return sprintf( '<div %s><div class="ashbev-design__items">%s</div></div>', get_block_wrapper_attributes( array( 'class' => 'ashbev-design', 'style' => "--ashbev-cols:$columns" ) ), $html ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Draw the Event detail block.
	 *
	 * @param array $attributes Attributes.
	 */
	public static function detail( $attributes ): string {
		$row = Details::here();
		return $row ? Design::detail( $row, is_array( $attributes ) ? $attributes : array(), get_block_wrapper_attributes() ) : '';
	}

	/**
	 * Fill in a block that's bound to a detail.
	 *
	 * @param array     $args      'show': which detail.
	 * @param \WP_Block $block     The block.
	 * @param string    $attribute Which of its attributes.
	 * @return string|null Null leaves what the block already says.
	 */
	public static function binding( $args, $block, $attribute ): ?string {
		$show = is_array( $args ) ? (string) ( $args['show'] ?? '' ) : '';
		$row  = Details::here();
		if ( ! $row || ! isset( Details::labels()[ $show ] ) ) {
			return null;
		}
		$value = Details::for_date( $row )[ $show ];
		// WordPress escapes attributes itself; text it takes as HTML.
		return in_array( $attribute, array( 'content', 'text' ), true ) ? Design::text( $value ) : $value;
	}
}
