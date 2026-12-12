<?php
/**
 * The Events menu.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * Puts our screens in the menu.
 */
final class Menu {

	public const TOP = 'ashbev-events';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add' ) );
		add_filter( 'parent_file', array( self::class, 'parent' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'styles' ) );
	}

	/**
	 * The address of one of our screens.
	 *
	 * @param string $page Screen.
	 * @param array  $args More for the address.
	 */
	public static function url( string $page, array $args = array() ): string {
		return add_query_arg( array( 'page' => $page ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Add the menu.
	 */
	public static function add(): void {
		$events = __( 'Events', 'ashbi-events' );
		add_menu_page( $events, $events, Access::CAP, self::TOP, array( EventList::class, 'screen' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( self::TOP, $events, __( 'All events', 'ashbi-events' ), Access::CAP, self::TOP, array( EventList::class, 'screen' ) );
		$form = add_submenu_page( self::TOP, __( 'Event', 'ashbi-events' ), __( 'Add event', 'ashbi-events' ), Access::CAP, EventForm::PAGE, array( EventForm::class, 'screen' ) );
		add_action( "load-$form", array( EventForm::class, 'load' ) );
		$guests = add_submenu_page( self::TOP, __( 'Guests', 'ashbi-events' ), __( 'Guests', 'ashbi-events' ), Access::CAP, GuestList::PAGE, array( GuestList::class, 'screen' ) );
		add_action( "load-$guests", array( GuestList::class, 'load' ) );
		add_submenu_page( self::TOP, __( 'Design', 'ashbi-events' ), __( 'Design', 'ashbi-events' ), Access::CAP, Studio::PAGE, array( Studio::class, 'screen' ) );
		add_submenu_page( self::TOP, __( 'Event categories', 'ashbi-events' ), __( 'Categories', 'ashbi-events' ), Access::CAP, 'edit-tags.php?taxonomy=' . Type::CATEGORY . '&post_type=' . Type::POST );
		$import = add_submenu_page( self::TOP, __( 'Import events', 'ashbi-events' ), __( 'Import', 'ashbi-events' ), Access::CAP, ImportPage::PAGE, array( ImportPage::class, 'screen' ) );
		add_action( "load-$import", array( ImportPage::class, 'load' ) );
		add_submenu_page( self::TOP, __( 'Events settings', 'ashbi-events' ), __( 'Settings', 'ashbi-events' ), 'manage_options', Settings::PAGE, array( Settings::class, 'screen' ) );
	}

	/**
	 * Keep our menu open on the categories screen.
	 *
	 * @param string $file Menu.
	 */
	public static function parent( $file ) {
		$screen = get_current_screen();
		return $screen && Type::CATEGORY === $screen->taxonomy ? self::TOP : $file;
	}

	/**
	 * Is this one of our screens?
	 *
	 * @param string $hook Screen.
	 */
	public static function ours( string $hook ): bool {
		return str_contains( $hook, '_page_ashbev-' );
	}

	/**
	 * Our styles, on our screens.
	 *
	 * @param string $hook Screen.
	 */
	public static function styles( $hook ): void {
		if ( ! self::ours( (string) $hook ) ) {
			return;
		}
		wp_enqueue_style( 'ashbev-ui-admin', ASHBEV_URL . 'assets/ashbi-ui/admin.css', array(), ASHBEV_VERSION );
		wp_enqueue_style( 'ashbev-admin', ASHBEV_URL . 'assets/css/admin.css', array( 'ashbev-ui-admin' ), ASHBEV_VERSION );
	}

	/**
	 * What just happened, said at the top of a screen. Messages are kept here so nobody can put their own in a link.
	 */
	public static function notice(): string {
		$said     = isset( $_GET['ashbev_said'] ) && is_string( $_GET['ashbev_said'] ) ? sanitize_key( $_GET['ashbev_said'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message.
		$messages = array(
			'published'    => __( 'Your event is live.', 'ashbi-events' ),
			'draft'        => __( 'Saved as a draft. Only people who look after events can see it.', 'ashbi-events' ),
			'date'         => __( 'That date is saved. The other dates are as they were.', 'ashbi-events' ),
			'copied'       => __( 'Here\'s your copy. Change what\'s different, then publish.', 'ashbi-events' ),
			'cancel'       => __( 'That date is cancelled. It stays on your site, marked "Cancelled".', 'ashbi-events' ),
			'restore'      => __( 'That date is back on.', 'ashbi-events' ),
			'trash'        => __( 'Moved to the bin. You can put it back from the Bin tab.', 'ashbi-events' ),
			'untrash'      => __( 'Put back.', 'ashbi-events' ),
			'delete'       => __( 'Deleted for good.', 'ashbi-events' ),
			'publish'      => __( 'Published.', 'ashbi-events' ),
			'page'         => __( 'Your Events page is ready to look at.', 'ashbi-events' ),
			'page_live'    => __( 'Your Events page is live.', 'ashbi-events' ),
			'match'        => __( 'Event pages have your design now.', 'ashbi-events' ),
			'guests'       => __( 'People have signed up for that event. Cancel its upcoming dates first.', 'ashbi-events' ),
			'none'         => __( 'Pick at least one event first.', 'ashbi-events' ),
			'shop'         => __( 'Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again.', 'ashbi-events' ),
			'emailed'      => __( 'Emails are on their way to your guests. They go out a few at a time.', 'ashbi-events' ),
			'quiet'        => __( 'OK. Nobody was emailed.', 'ashbi-events' ),
			'answered'     => __( 'Nothing more was sent. That question was already answered.', 'ashbi-events' ),
			'failed'       => __( 'That didn\'t work. Reload this page, then try again.', 'ashbi-events' ),
			'added'        => __( 'Added. We\'ve emailed them their booking.', 'ashbi-events' ),
			'added_quiet'  => __( 'Added. We didn\'t email them.', 'ashbi-events' ),
			'added_unsent' => __( 'Added, but their email didn\'t send. Press Resend next to their name to try again.', 'ashbi-events' ),
			'removed'      => __( 'Removed. Nobody was emailed.', 'ashbi-events' ),
			'removed_next' => __( 'Removed. Their place went to the next person waiting, and we\'ve emailed them.', 'ashbi-events' ),
			'in'           => __( 'Checked in.', 'ashbi-events' ),
			'out'          => __( 'Check-in undone.', 'ashbi-events' ),
			'resent'       => __( 'Email sent.', 'ashbi-events' ),
			'resent_all'   => __( 'We\'re sending those emails again. They go out a few at a time. If any still don\'t send, they\'ll show here.', 'ashbi-events' ),
			'not_sent'     => __( 'The email still didn\'t send. Check your site\'s email settings, or contact them another way.', 'ashbi-events' ),
			'issued'       => __( 'Tickets issued. That date now has more people than its capacity.', 'ashbi-events' ),
			'unpaid'       => __( 'That order isn\'t paid now, so no tickets were issued. Check it in WooCommerce.', 'ashbi-events' ),
			'chosen'       => __( 'Those tickets are cancelled, and their seats are free again.', 'ashbi-events' ),
			'kept'         => __( 'OK. No tickets were cancelled.', 'ashbi-events' ),
			'pick'         => __( 'Tick the tickets to cancel first, or press "Keep them all".', 'ashbi-events' ),
			'busy'         => __( 'Lots of people are buying tickets right now. Try again in a moment.', 'ashbi-events' ),
			'not_needed'   => __( 'That email is out of date now, so it wasn\'t sent. For example, their booking or the date has changed since. Nothing else is needed.', 'ashbi-events' ),
		);
		if ( ! isset( $messages[ $said ] ) ) {
			return '';
		}
		$link = '';
		$id   = isset( $_GET['ashbev_seen'] ) && is_scalar( $_GET['ashbev_seen'] ) ? absint( $_GET['ashbev_seen'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only makes a link.
		if ( 'published' === $said && Type::POST === get_post_type( $id ) ) {
			$link = sprintf( ' <a href="%s">%s</a>', esc_url( (string) get_permalink( $id ) ), esc_html__( 'See it', 'ashbi-events' ) );
		}
		$kind = in_array( $said, array( 'none', 'failed', 'guests', 'shop', 'not_sent', 'added_unsent', 'unpaid', 'pick', 'busy' ), true ) ? 'warning' : 'success';
		if ( 'page_live' === $said && QuickStart::page() ) {
			$link = sprintf( ' <a href="%s">%s</a>', esc_url( (string) get_permalink( QuickStart::page() ) ), esc_html__( 'See it', 'ashbi-events' ) );
		}
		return sprintf( '<div class="notice inline notice-%s" role="status"><p>%s%s</p></div>', $kind, esc_html( $messages[ $said ] ), $link );
	}
}
