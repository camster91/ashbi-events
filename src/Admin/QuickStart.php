<?php
/**
 * One click to an Events page.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Mutex;

defined( 'ABSPATH' ) || exit;

/**
 * Makes a page with your events on it, as a draft, then publishes it when you say so.
 */
final class QuickStart {

	/**
	 * The page we made.
	 */
	private const OPTION = 'ashbev_page';

	/**
	 * The design of event pages.
	 */
	private const STYLE = 'ashbev_style';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_post_ashbev_page', array( self::class, 'handle' ) );
	}

	/**
	 * The page we made, unless it's gone or in the bin.
	 *
	 * @return int Page, or 0.
	 */
	public static function page(): int {
		$page = get_post( (int) get_option( self::OPTION ) );
		return $page && 'page' === $page->post_type && ! in_array( $page->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ? $page->ID : 0;
	}

	/**
	 * Make the page, or find the one we made.
	 *
	 * @param string $design What's picked on the Design screen, as JSON, or ''.
	 */
	public static function make( string $design ): int|\WP_Error {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return new \WP_Error( 'no', __( 'You can\'t make pages. Ask whoever runs this site.', 'ashbi-events' ) );
		}
		// A double click asks twice at once.
		if ( ! Mutex::acquire( 'make-page', 60, 10000 ) ) {
			return new \WP_Error( 'busy', __( 'That didn\'t work. Reload this page, then try again.', 'ashbi-events' ) );
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$page = self::page();
			if ( $page ) {
				return $page;
			}
			$atts = Studio::clean( json_decode( $design, true ) );
			$page = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => wp_slash( __( 'Events', 'ashbi-events' ) ),
					'post_content' => wp_slash( self::content( $atts ) ),
				),
				true
			);
			if ( ! is_wp_error( $page ) ) {
				update_option( self::OPTION, $page, false );
				self::match( $atts );
			}
			return $page;
		} finally {
			Mutex::release( 'make-page' );
		}
	}

	/**
	 * Make event pages look the same.
	 *
	 * @param array $atts What's picked.
	 */
	private static function match( array $atts ): void {
		$style = array_intersect_key( $atts, array_flip( array( 'look', 'corners', 'shadow', 'font', 'theme', 'accent' ) ) );
		if ( $style ) {
			update_option( self::STYLE, $style );
		}
	}

	/**
	 * What goes on the page: our block, or a shortcode when pages use the old editor.
	 *
	 * @param array $atts What's picked.
	 */
	private static function content( array $atts ): string {
		// Say only what's different.
		$plain = array( 'accent' => '#2457ff' );
		foreach ( Studio::config()['fields'] as $field ) {
			$plain[ $field['key'] ] = false === $field['default'] ? 'hide' : $field['default'];
		}
		$atts = array_diff_assoc( $atts, $plain );

		if ( ! use_block_editor_for_post_type( 'page' ) ) {
			$code = '[ashbi_events';
			foreach ( $atts as $key => $value ) {
				$code .= sprintf( ' %s="%s"', $key, esc_attr( str_replace( array( '[', ']', '"' ), '', $value ) ) );
			}
			return $code . ']';
		}
		foreach ( $atts as $key => $value ) {
			if ( in_array( $key, array( 'columns', 'limit' ), true ) ) {
				$atts[ $key ] = (int) $value;
			} elseif ( false === $plain[ $key ] || 'hide' === $plain[ $key ] ) {
				$atts[ $key ] = 'show' === $value;
			}
		}
		return $atts ? '<!-- wp:ashbev/events ' . serialize_block_attributes( $atts ) . ' /-->' : '<!-- wp:ashbev/events /-->';
	}

	/**
	 * Publish the page we made, and only that one.
	 */
	public static function publish(): bool {
		$page = self::page();
		if ( ! $page || ! current_user_can( 'publish_pages' ) || ! current_user_can( 'edit_post', $page ) || ! in_array( get_post_status( $page ), array( 'draft', 'pending' ), true ) ) {
			return false;
		}
		// This gives it an address too, which wp_publish_post() doesn't.
		wp_update_post(
			array(
				'ID'          => $page,
				'post_status' => 'publish',
			)
		);
		return 'publish' === get_post_status( $page );
	}

	/**
	 * Do what a button asked.
	 */
	public static function handle(): void {
		check_admin_referer( 'ashbev_page' );
		$does   = isset( $_POST['does'] ) && is_string( $_POST['does'] ) ? sanitize_key( $_POST['does'] ) : '';
		$design = isset( $_POST['design'] ) && is_string( $_POST['design'] ) ? wp_unslash( $_POST['design'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON; Studio::clean() keeps only what it knows.
		$back   = isset( $_POST['back'] ) && Studio::PAGE === $_POST['back'] ? Studio::PAGE : Menu::TOP;
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'You can\'t make pages. Ask whoever runs this site.', 'ashbi-events' ), '', array( 'response' => 403 ) );
		}
		$said = 'failed';
		if ( 'make' === $does ) {
			$said = is_wp_error( self::make( $design ) ) ? 'failed' : 'page';
		} elseif ( 'publish' === $does ) {
			$said = self::publish() ? 'page_live' : 'failed';
		} elseif ( 'match' === $does ) {
			self::match( Studio::clean( json_decode( $design, true ) ) );
			$said = 'match';
		}
		wp_safe_redirect( Menu::url( $back, array( 'ashbev_said' => $said ) ) );
		exit;
	}

	/**
	 * A button that does one thing.
	 *
	 * @param string $does  What.
	 * @param string $label Words on it.
	 * @param string $class More classes.
	 */
	private static function button( string $does, string $label, string $class = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen this is.
		$back = isset( $_GET['page'] ) && Studio::PAGE === $_GET['page'] ? Studio::PAGE : Menu::TOP;
		return sprintf(
			'<form method="post" action="%s"><input type="hidden" name="action" value="ashbev_page"><input type="hidden" name="does" value="%s"><input type="hidden" name="back" value="%s"><input type="hidden" name="design" value="" data-ashbev-design>%s<button class="button %s">%s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $does ),
			esc_attr( $back ),
			wp_nonce_field( 'ashbev_page', '_wpnonce', true, false ),
			esc_attr( $class ),
			esc_html( $label )
		);
	}

	/**
	 * Is there still something to do before the page is live?
	 */
	public static function waiting(): bool {
		$page = self::page();
		return ! $page || in_array( get_post_status( $page ), array( 'draft', 'pending' ), true );
	}

	/**
	 * The panel about the page.
	 */
	public static function panel(): string {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return '';
		}
		$page = self::page();
		$link = static fn( string $url, string $label, string $class = '' ): string => sprintf( '<a class="button %s" href="%s">%s</a>', esc_attr( $class ), esc_url( $url ), esc_html( $label ) );
		if ( ! $page ) {
			$says = __( 'Put your events on your site. We\'ll make a page for you to look at first.', 'ashbi-events' );
			$does = self::button( 'make', __( 'Create Events page', 'ashbi-events' ), 'button-primary' );
		} else {
			$edit = current_user_can( 'edit_post', $page ) ? $link( (string) get_edit_post_link( $page, 'raw' ), __( 'Edit', 'ashbi-events' ) ) : '';
			if ( self::waiting() ) {
				$says = __( 'Your Events page is a draft. Have a look, then publish it.', 'ashbi-events' );
				$does = ( current_user_can( 'publish_pages' ) && $edit ? self::button( 'publish', __( 'Publish', 'ashbi-events' ), 'button-primary' ) : '' ) . $link( (string) get_preview_post_link( $page ), __( 'Preview', 'ashbi-events' ) ) . $edit;
			} else {
				$says = 'publish' === get_post_status( $page ) ? __( 'Your Events page is live.', 'ashbi-events' ) : __( 'You have an Events page.', 'ashbi-events' );
				$does = $link( (string) get_permalink( $page ), __( 'See your page', 'ashbi-events' ), 'button-primary' ) . $edit;
			}
		}
		return sprintf( '<div class="ashbev-panel ashbev-panel--row"><p>%s</p><div class="ashbev-panel__do">%s</div></div>', esc_html( $says ), $does );
	}

	/**
	 * A button that makes event pages look like what's picked.
	 */
	public static function match_form(): string {
		return current_user_can( 'edit_pages' ) && self::page() ? '<div class="ashbev-panel ashbev-panel--row"><p>' . esc_html__( 'Each event has a page of its own. Give those pages the design below.', 'ashbi-events' ) . '</p><div class="ashbev-panel__do">' . self::button( 'match', __( 'Use this design', 'ashbi-events' ) ) . '</div></div>' : '';
	}
}
