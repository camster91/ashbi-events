<?php
/**
 * Who can do what, and what the list's buttons do.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Type;

fresh();
at( '2027-01-01 00:00' );
$person = static fn( string $role ) => wp_insert_user( array( 'user_login' => $role . wp_rand(), 'user_pass' => 'x', 'role' => $role ) );
$theirs = event( array( 'start' => '2027-02-01 10:00', 'end' => '2027-02-01 11:00', 'online_url' => 'https://secret.test/room' ), array( 'post_author' => 1 ) );
$page   = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'P' ) );

wp_set_current_user( $person( 'ashbev_manager' ) );
ok( current_user_can( 'edit_post', $theirs ), 'manager edits anyone\'s event' );
ok( current_user_can( 'delete_post', $theirs ), 'manager bins anyone\'s event' );
ok( current_user_can( 'publish_ashbev_events' ), 'manager publishes' );
ok( current_user_can( 'upload_files' ), 'manager adds photos' );
ok( current_user_can( get_taxonomy( 'ashbev_category' )->cap->manage_terms ), 'manager adds categories' );
foreach ( array( 'edit_pages', 'edit_posts', 'manage_options', 'edit_theme_options' ) as $cap ) {
	ok( ! current_user_can( $cap ), "manager can't $cap" );
}
ok( ! current_user_can( 'edit_post', $page ), 'manager can\'t edit a page' );
ok( false === apply_filters( 'woocommerce_prevent_admin_access', true ), 'WooCommerce lets a manager in' );
ok( false === apply_filters( 'woocommerce_disable_admin_bar', true ), 'and shows the toolbar' );
has( 'page=ashbev-event&event=' . $theirs, get_edit_post_link( $theirs, 'raw' ), 'Edit opens our form' );

wp_set_current_user( $person( 'editor' ) );
ok( current_user_can( 'edit_post', $theirs ), 'editor can' );
foreach ( array( 'subscriber', 'author' ) as $role ) {
	wp_set_current_user( $person( $role ) );
	ok( ! current_user_can( 'edit_post', $theirs ) && ! current_user_can( Access::CAP ), "$role can't" );
	ok( true === apply_filters( 'woocommerce_prevent_admin_access', true ), "WooCommerce decides about a $role" );
	ok( is_wp_error( EventList::act( 'duplicate', $theirs ) ), "$role can't duplicate" );
	ok( is_wp_error( EventList::act( 'cancel', rows( $theirs )[0]->id ) ), "$role can't cancel" );
}
wp_set_current_user( 1 );
ok( current_user_can( 'edit_post', $theirs ), 'administrator can' );
lacks( 'secret.test', wp_json_encode( rest_do_request( '/wp/v2/ashbev_event' )->get_data() ) . wp_json_encode( rest_do_request( "/wp/v2/ashbev_event/$theirs" )->get_data() ), 'online link is not in REST' );

// The address (Review Focus 5).
same( 'event', Type::slug(), 'usual address' );
register_post_type( 'tribe_events', array( 'public' => true ) );
same( 'ashbi-event', Type::slug(), 'address next to The Events Calendar' );
unregister_post_type( 'tribe_events' );

// Duplicate: a draft with everything.
wp_set_object_terms( $theirs, array( wp_insert_term( 'D' . wp_rand(), 'ashbev_category' )['term_id'] ), 'ashbev_category' );
update_post_meta( $theirs, '_ashbev_place', wp_slash( 'Tom\'s \\ "Bar"' ) );
update_post_meta( $theirs, '_ashbev_import_key', 'ics:1' );
$copy = EventList::act( 'duplicate', $theirs );
same( 'draft', get_post_status( $copy ), 'copy is a draft' );
same( 'Event (copy)', get_post_field( 'post_title', $copy ), 'copy says so' );
same( 'Tom\'s \\ "Bar"', get_post_meta( $copy, '_ashbev_place', true ), 'copy has the place' );
same( '', get_post_meta( $copy, '_ashbev_import_key', true ), 'copy is not an import' );
same( 1, count( rows( $copy ) ), 'copy has its date' );
same( 1, count( wp_get_object_terms( $copy, 'ashbev_category' ) ), 'copy has its category' );

// Cancel and put back.
$date = rows( $theirs )[0]->id;
EventList::act( 'cancel', $date );
same( 'cancelled', Store::get( $date )->status, 'cancelled, and still there' );
EventList::act( 'restore', $date );
same( 'on', Store::get( $date )->status, 'back on' );

// Bin and back, still published.
EventList::act( 'trash', $theirs );
same( 'trash', get_post_status( $theirs ), 'binned' );
EventList::act( 'untrash', $theirs );
same( 'publish', get_post_status( $theirs ), 'back as it was' );
EventList::act( 'publish', $copy );
same( 'publish', get_post_status( $copy ), 'published from the list' );
ok( is_wp_error( EventList::act( 'explode', $copy ) ), 'unknown action' );
ok( is_wp_error( EventList::act( 'trash', $page ) ), 'only events' );
// Deleting for good only works from the bin.
ok( is_wp_error( EventList::act( 'delete', $copy ) ), 'delete needs the bin first' );
EventList::act( 'trash', $copy );
EventList::act( 'delete', $copy );
same( null, get_post( $copy ), 'deleted' );

// The list.
$draft = event( array( 'start' => '2027-03-01 10:00', 'end' => '2027-03-01 11:00' ), array( 'post_status' => 'draft', 'post_title' => '<b>"Dee"</b>' ) );
$html  = EventList::html( array() );
has( 'Event', $html );
lacks( 'Dee', $html, 'drafts have their own tab' );
$html = EventList::html( array( 'tab' => 'drafts' ) );
has( '&lt;b&gt;&quot;Dee&quot;', $html, 'names are escaped' );
has( 'No past events', EventList::html( array( 'tab' => 'past' ) ) );
$html = EventList::html( array( 's' => '<script>' ) );
lacks( '<script>', $html );
fresh();
has( 'Add your first event', EventList::html( array() ) );
done();
