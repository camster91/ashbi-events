<?php
/**
 * What an event is, to WordPress.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Event;

defined( 'ABSPATH' ) || exit;

/**
 * The event post type and its categories.
 */
final class Type {

	public const POST     = 'ashbev_event';
	public const CATEGORY = 'ashbev_category';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add_types' ) );
	}

	/**
	 * Tell WordPress about events and their categories.
	 */
	public static function add_types(): void {
		register_post_type(
			self::POST,
			array(
				'labels'       => array(
					'name'          => __( 'Events', 'ashbi-events' ),
					'singular_name' => __( 'Event', 'ashbi-events' ),
				),
				'public'       => true,
				'show_in_menu' => false,
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author' ),
			)
		);
		register_taxonomy(
			self::CATEGORY,
			self::POST,
			array(
				'labels'       => array(
					'name'          => __( 'Event categories', 'ashbi-events' ),
					'singular_name' => __( 'Event category', 'ashbi-events' ),
				),
				'hierarchical' => true,
				'public'       => true,
			)
		);
	}
}
