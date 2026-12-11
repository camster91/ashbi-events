<?php
/**
 * What an event is, to WordPress.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Event;

use Ashbi\Events\Admin\Menu;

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
		add_filter( 'pre_trash_post', array( self::class, 'keep' ), 10, 2 );
		add_filter( 'pre_delete_post', array( self::class, 'keep' ), 10, 2 );
		add_action( 'init', array( self::class, 'add_types' ), 15 ); // After The Events Calendar's, so slug() can see them.
		add_filter( 'get_edit_post_link', array( self::class, 'edit_link' ), 10, 2 );
		add_filter( 'wp_untrash_post_status', array( self::class, 'untrash_as' ), 10, 3 );
		foreach ( array( 'load-post.php', 'load-post-new.php', 'load-edit.php' ) as $screen ) {
			add_action( $screen, array( self::class, 'to_our_screens' ) );
		}
	}

	/**
	 * The first word of an event's address. The Events Calendar uses "event" too, so it gets it while it's here.
	 */
	public static function slug(): string {
		return post_type_exists( 'tribe_events' ) ? 'ashbi-event' : 'event';
	}

	/**
	 * "Edit" opens our form.
	 *
	 * @param string|null $link WordPress's link, or null when this person can't edit it.
	 * @param int         $id   Post.
	 */
	public static function edit_link( $link, $id ) {
		return $link && self::POST === get_post_type( $id ) ? Menu::url( 'ashbev-event', array( 'event' => (int) $id ) ) : $link;
	}

	/**
	 * An event people are coming to can't be binned or deleted until its dates are cancelled.
	 *
	 * @param mixed    $done Has something else dealt with it? Null if not.
	 * @param \WP_Post $post Post.
	 * @return mixed
	 */
	public static function keep( $done, $post ) {
		return null === $done && self::POST === $post->post_type && \Ashbi\Events\Guests\Store::upcoming( $post->ID ) ? false : $done;
	}

	/**
	 * Out of the bin, an event is as it was before.
	 *
	 * @param string $status   Status.
	 * @param int    $id       Post.
	 * @param string $previous Status before the bin.
	 */
	public static function untrash_as( $status, $id, $previous ) {
		return self::POST === get_post_type( $id ) ? $previous : $status;
	}

	/**
	 * WordPress's own screens for events lead to ours.
	 */
	public static function to_our_screens(): void {
		global $pagenow;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads which screen this is.
		$id   = isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$type = $id ? get_post_type( $id ) : ( isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ? sanitize_key( $_GET['post_type'] ) : '' );
		$does = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';
		// phpcs:enable
		if ( self::POST !== $type || ( 'post.php' === $pagenow && 'edit' !== $does ) ) {
			return;
		}
		wp_safe_redirect( 'edit.php' === $pagenow ? Menu::url( 'ashbev-events' ) : Menu::url( 'ashbev-event', $id ? array( 'event' => $id ) : array() ) );
		exit;
	}

	/**
	 * Tell WordPress about events and their categories.
	 */
	public static function add_types(): void {
		register_post_type(
			self::POST,
			array(
				'labels'          => array(
					'name'          => __( 'Events', 'ashbi-events' ),
					'singular_name' => __( 'Event', 'ashbi-events' ),
				),
				'public'          => true,
				'show_in_menu'    => false,
				'capability_type' => array( 'ashbev_event', 'ashbev_events' ),
				'map_meta_cap'    => true,
				'rewrite'         => array(
					'slug'       => self::slug(),
					'with_front' => false,
				),
				'supports'        => array( 'title', 'editor', 'excerpt', 'thumbnail', 'author' ),
			)
		);
		register_taxonomy(
			self::CATEGORY,
			self::POST,
			array(
				'labels'            => array(
					'name'          => __( 'Event categories', 'ashbi-events' ),
					'singular_name' => __( 'Event category', 'ashbi-events' ),
				),
				'hierarchical'      => true,
				'public'            => true,
				'show_in_menu'      => false,
				'show_in_nav_menus' => false,
				'publicly_queryable' => false,
				'capabilities'      => array(
					'manage_terms' => Access::CAP,
					'edit_terms'   => Access::CAP,
					'delete_terms' => Access::CAP,
					'assign_terms' => Access::CAP,
				),
			)
		);
	}
}
