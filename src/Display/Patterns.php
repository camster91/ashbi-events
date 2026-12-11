<?php
/**
 * Designs to start from.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

defined( 'ABSPATH' ) || exit;

/**
 * Three ready-made designs for the "Events, your design" block.
 */
final class Patterns {

	/**
	 * Offer them in the editor.
	 */
	public static function add(): void {
		register_block_pattern_category( 'ashbev', array( 'label' => __( 'Events', 'ashbi-events' ) ) );
		foreach ( self::all() as $design ) {
			register_block_pattern(
				'ashbev/' . $design['name'],
				array(
					'title'      => $design['title'],
					'categories' => array( 'ashbev' ),
					'content'    => $design['content'],
				)
			);
		}
	}

	/**
	 * Every design. They set no colours, so they take the theme's.
	 *
	 * @return array<int,array{name:string,title:string,columns:int,inner:string,content:string}>
	 */
	public static function all(): array {
		$detail  = static fn( string $show, array $more = array() ): string => '<!-- wp:ashbev/detail ' . wp_json_encode( array( 'show' => $show ) + $more ) . ' /-->';
		// Headings a screen reader can follow: the page's title is level 1, so these are 2, at a smaller size.
		$name    = static fn( string $size = '1.5rem', string $height = '1.2' ): string => $detail(
			'name',
			array(
				'as'     => 'heading',
				'level'  => 2,
				'linked' => true,
				'style'  => array(
					'typography' => array(
						'fontSize'   => $size,
						'lineHeight' => $height,
					),
				),
			)
		);
		$button  = $detail( 'link', array( 'as' => 'button' ) );
		$designs = array(
			array(
				'name'    => 'row',
				'title'   => __( 'Simple row', 'ashbi-events' ),
				'columns' => 1,
				'inner'   => '<!-- wp:group {"style":{"border":{"bottom":{"width":"1px"}},"spacing":{"padding":{"bottom":"24px"},"blockGap":"24px"}},"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between"}} --><div class="wp-block-group" style="border-bottom-width:1px;padding-bottom:24px"><!-- wp:group {"style":{"spacing":{"blockGap":"4px"}},"layout":{"type":"flex","orientation":"vertical"}} --><div class="wp-block-group">' . $name() . $detail( 'when' ) . $detail( 'place' ) . $detail( 'spots' ) . '</div><!-- /wp:group -->' . $button . '</div><!-- /wp:group -->',
			),
			array(
				'name'    => 'card',
				'title'   => __( 'Photo card', 'ashbi-events' ),
				'columns' => 3,
				'inner'   => '<!-- wp:group {"style":{"spacing":{"blockGap":"10px"}},"layout":{"type":"default"}} --><div class="wp-block-group">' . $detail( 'photo' ) . $name() . $detail( 'when' ) . $detail( 'summary' ) . $detail( 'spots' ) . $button . '</div><!-- /wp:group -->',
			),
			array(
				'name'    => 'poster',
				'title'   => __( 'Big poster', 'ashbi-events' ),
				'columns' => 1,
				'inner'   => '<!-- wp:group {"style":{"spacing":{"padding":{"top":"48px","bottom":"48px"},"blockGap":"16px"}},"layout":{"type":"default"}} --><div class="wp-block-group" style="padding-top:48px;padding-bottom:48px">' . $detail( 'when' ) . $name( 'clamp(2.5rem, 7vw, 5rem)', '1' ) . $detail( 'place' ) . $detail( 'photo' ) . $detail( 'spots' ) . $button . '</div><!-- /wp:group -->', // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			),
		);
		foreach ( $designs as &$design ) {
			$design['content'] = sprintf( '<!-- wp:ashbev/design {"columns":%d,"limit":6} -->%s<!-- /wp:ashbev/design -->', $design['columns'], $design['inner'] );
		}
		return $designs;
	}
}
