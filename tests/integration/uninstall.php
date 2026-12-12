<?php
/**
 * Deleting the plugin.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\Ask;
use Ashbi\Events\Admin\Settings;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Guests\Privacy;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Install;
use Ashbi\Events\Mail\Queue;
use Ashbi\Events\Mail\Reminders;
use Ashbi\Events\Tickets;

global $wpdb;
fresh();
$classic = get_option( 'ashbev_test_classic_checkout' ); // The tests' own classic checkout page, put back at the end.
define( 'WP_UNINSTALL_PLUGIN', 'ashbi-events/ashbi-events.php' );
$delete = static function (): void {
	include dirname( __DIR__, 2 ) . '/uninstall.php';
	wp_cache_flush();
};
$table = static fn( string $name = '' ): bool => (bool) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', '' === $name ? Store::table() : $name ) );
$jobs  = array( Sync::HOOK, Queue::HOOK, Reminders::HOOK, Privacy::HOOK );
$plan  = static function () use ( $jobs ): void {
	foreach ( $jobs as $job ) {
		wp_schedule_event( time() + 100, 'daily', $job );
		wp_schedule_single_event( time() + 200, $job, array( 'more' ) );
	}
};
$none  = static fn(): array => array_values( array_filter( $jobs, static fn( string $job ): bool => wp_next_scheduled( $job ) || wp_next_scheduled( $job, array( 'more' ) ) ) );

// Switching off stops every scheduled job.
$plan();
Install::deactivate();
same( array(), $none(), 'no jobs left' );

// A site deleted from a network takes its tables, and its question to each person, with it.
$dropped = apply_filters( 'wpmu_drop_tables', array(), get_current_blog_id() );
foreach ( array( Store::table(), Guests::table(), Queue::table(), Tickets\Store::table() ) as $name ) {
	ok( in_array( $name, $dropped, true ), "$name goes with the site" );
}
update_user_meta( 1, Ask::meta_key(), array( 'x' ) );
update_user_meta( 1, 'other_meta', 'ashbev' );
do_action( 'wp_uninitialize_site', (object) array( 'blog_id' => (string) get_current_blog_id() ) ); // A WP_Site, on a network.
same( '', get_user_meta( 1, Ask::meta_key(), true ), 'questions go' );
same( 'ashbev', get_user_meta( 1, 'other_meta', true ), 'nothing else' );
delete_user_meta( 1, 'other_meta' );

$id   = event( array( 'start' => '2035-01-20 10:00', 'end' => '2035-01-20 11:00' ) );
$bin  = event( array( 'start' => '2035-01-20 10:00', 'end' => '2035-01-20 11:00' ) );
wp_trash_post( $bin );
$term = wp_insert_term( 'Music', 'ashbev_category' )['term_id'];
wp_set_object_terms( $id, $term, 'ashbev_category' );
$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Mine', 'post_status' => 'publish' ) );
update_option( 'ashbev_style', array( 'look' => 'glow' ) );
update_option( 'ashbev_import_1', array( 'x' ), false );
update_option( 'other_option', 'ashbev' );
$plan();
$guest = book( rsvp( 5 ), 'g@x.test' );
Queue::add( array( $guest->id ), 'reminder' );
update_option( 'ashbev_emails', array( 'reply_to' => 'me@x.test' ) );
update_option( 'ashbev_remind', 'no' );
update_option( Privacy::OPTION, '6' );
set_transient( 'ashbev_from_test', 1, 600 );
// Tickets: straight in the tables, and with WooCommerce a paid order, whose products and order are WooCommerce's.
$sold    = Tickets\Store::add( $guest->id, 0, 0, $guest->date_id, 'a1b2c3d4', 1, 'valid' );
$product = 0;
$order   = 0;
if ( Tickets\Shop::ready() ) {
	$real    = tickets( 5 );
	$product = Tickets\Products::of( $real->event_id, type_id( $real, 'Adult' ) );
	$paid    = buy( $real, array( 'Adult' => 2 ) );
	$paid->payment_complete( 'uninstall-1' );
	$order  = $paid->get_id();
	$status = wc_get_order( $order )->get_status();
	same( 2, count( Tickets\Store::for_order( $order ) ) );
	// Another ticket event, with an unsold type taken away: its product is already private.
	$gala = array( 'name' => 'Gala', 'start' => '2035-01-20 19:00', 'join' => 'tickets', 'capacity' => '10' );
	$two  = array( array( 'name' => 'Adult', 'price' => '10', 'limit' => '' ), array( 'name' => 'Child', 'price' => '5', 'limit' => '' ) );
	$more = Ashbi\Events\Event\Fields::save( 0, $gala + array( 'tickets' => $two ), 'publish' );
	$kept = array_keys( Tickets\Types::get( $more ) );
	$left = Tickets\Products::of( $more, $kept[0] );
	$gone = Tickets\Products::of( $more, $kept[1] );
	Ashbi\Events\Event\Fields::save( $more, $gala + array( 'tickets' => array( $two[0] ) ) );
	same( array( 'publish', 'publish', 'private' ), array( get_post_status( $product ), get_post_status( $left ), get_post_status( $gone ) ) );
}

/** The ticket products, and the order, as deleting the plugin leaves them: products kept but private, the order as it was. */
$after = static function () use ( &$product, &$left, &$gone, &$order, &$status ): void {
	if ( ! $order ) {
		return;
	}
	foreach ( array( $product, $left, $gone ) as $each ) {
		$kept = wc_get_product( $each );
		ok( $kept instanceof WC_Product, 'ticket products are kept' );
		same( 'private', $kept ? $kept->get_status() : '', 'but private, so no one buys a ticket without its date' );
	}
	same( 'Gala: Adult', wc_get_product( $product )->get_name() );
	$was = wc_get_order( $order );
	ok( $was instanceof WC_Order, 'orders are never deleted' );
	same( $status, $was ? $was->get_status() : '', 'as they were' );
	same( 2, $was ? array_sum( array_map( static fn( $item ) => $item->get_quantity(), $was->get_items() ) ) : 0, 'with their lines' );
	same( array(), wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order, 'return' => 'ids' ) ), 'nothing refunded' );
};

// Only the jobs go, unless the box is ticked.
delete_option( 'ashbev_delete_data' );
$delete();
same( array(), $none(), 'jobs go' );
ok( (bool) get_post( $id ) && $table() && get_role( 'ashbev_manager' ) && get_option( 'ashbev_style' ), 'everything else stays' );
ok( $table( Guests::table() ) && $table( Queue::table() ), 'guest and email tables stay' );
ok( null !== Guests::get( $guest->id ), 'guests stay' );
ok( $table( Tickets\Store::table() ) && null !== Tickets\Store::get( $sold[0] ), 'tickets stay' );
same( array( 'me@x.test', 'no', '6' ), array( get_option( 'ashbev_emails' )['reply_to'], get_option( 'ashbev_remind' ), get_option( Privacy::OPTION ) ), 'settings stay' );
$after();

// Installed again with everything kept: ticket events sell again without saving each one. A type taken away stays off sale.
same( false, get_option( 'ashbev_version' ), 'each site sets itself up again if the plugin comes back' );
Install::activate();
Install::maybe_upgrade();
if ( $order ) {
	foreach ( array( $product, $left ) as $each ) {
		same( array( 'publish', 'hidden' ), array( wc_get_product( $each )->get_status(), wc_get_product( $each )->get_catalog_visibility() ), 'on sale again, hidden from the shop' );
	}
	same( 'private', wc_get_product( $gone )->get_status(), 'a type taken away stays private' );
	same( $status, wc_get_order( $order )->get_status(), 'the order as it was' );
}

// The box.
has( 'ashbev_delete_data', Settings::html() );
if ( Tickets\Shop::ready() ) {
	has( 'WooCommerce keeps its orders. Ticket products are kept but made private', Settings::html(), 'says WooCommerce\'s orders are kept, and ticket products kept but private' );
} else {
	lacks( 'WooCommerce', Settings::html(), 'no shop, nothing said about one' );
}
lacks( 'checked', Settings::html() );
update_option( 'ashbev_delete_data', 'yes' );
has( 'checked', Settings::html() );
same( '', Settings::clean( array( 'x' ) ) );
same( 'yes', Settings::clean( '1' ) );

$delete();
same( null, get_post( $id ) );
same( null, get_post( $bin ) );
same( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'ashbev_category'" ) );
same( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE object_id = %d", $id ) ) );
same( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key LIKE '%ashbev%' AND p.post_type != 'product'" ) ); // Ticket products stay.
same( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'ashbev%' OR option_name LIKE '\\_ashbev%'" ) );
same( false, $table() );
same( false, $table( Guests::table() ), 'guests table gone' );
same( false, $table( Queue::table() ), 'email table gone' );
same( false, $table( Tickets\Store::table() ), 'tickets table gone' );
$after();
same( false, get_transient( 'ashbev_from_test' ), 'short-lived notes too' );
same( null, get_role( 'ashbev_manager' ) );
same( false, get_role( 'administrator' )->has_cap( 'edit_ashbev_events' ) );
ok( (bool) get_post( $page ) && 'ashbev' === get_option( 'other_option' ), 'nothing that isn\'t ours' );

// And it can come back.
wp_delete_post( $page, true );
delete_option( 'other_option' );
Install::maybe_upgrade();
ok( $table() && $table( Guests::table() ) && $table( Queue::table() ) && $table( Tickets\Store::table() ) && get_role( 'ashbev_manager' ), 'set up again' );
if ( false !== $classic ) {
	update_option( 'ashbev_test_classic_checkout', $classic );
}
if ( $order ) {
	same( array( 'private', 'private' ), array( get_post_status( $product ), get_post_status( $left ) ), 'their events are gone: ticket products stay private' );
	wc_get_order( $order )->delete( true );
}
same( array( Sync::HOOK, Reminders::HOOK, Privacy::HOOK ), $none(), 'jobs back' );
done();
