<?php
/**
 * Hooks everything up.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin entry.
 */
final class Plugin {

	/**
	 * Start the plugin. Runs as the main file loads.
	 */
	public static function boot(): void {
		Event\Type::register();
		Event\Access::register();
		Dates\Sync::register();
		Guests\Booking::register();
		Guests\SignUp::register();
		Guests\BookingPage::register();
		Tickets\TicketPage::register(); // Without WooCommerce too, so sold tickets still check in.
		Guests\Privacy::register();
		Mail\Queue::register();
		Mail\Reminders::register();
		Display\Style::register();
		Display\Listing::register();
		Display\Design::register();
		Display\Blocks::register();
		Display\EventPage::register();
		Calendar\Feed::register();
		Abilities::register();
		Tickets\Shop::register();
		Install::register();
		if ( is_admin() ) {
			Admin\Menu::register();
			Admin\EventList::register();
			Admin\EventForm::register();
			Admin\Ask::register();
			Admin\Settings::register();
			Admin\Studio::register();
			Admin\QuickStart::register();
		}
	}
}
