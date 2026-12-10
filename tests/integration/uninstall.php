<?php
/**
 * Deleting the plugin.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\Settings;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Install;

global $wpdb;
fresh();
define( 'WP_UNINSTALL_PLUGIN', 'ashbi-events/ashbi-events.php' );
$delete = static function (): void {
	include dirname( __DIR__, 2 ) . '/uninstall.php';
	wp_cache_flush();
};
$table = static fn(): bool => (bool) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', Store::table() ) );

$id   = event( array( 'start' => '2035-01-20 10:00', 'end' => '2035-01-20 11:00' ) );
$bin  = event( array( 'start' => '2035-01-20 10:00', 'end' => '2035-01-20 11:00' ) );
wp_trash_post( $bin );
$term = wp_insert_term( 'Music', 'ashbev_category' )['term_id'];
wp_set_object_terms( $id, $term, 'ashbev_category' );
$page = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Mine', 'post_status' => 'publish' ) );
update_option( 'ashbev_style', array( 'look' => 'glow' ) );
update_option( 'ashbev_import_1', array( 'x' ), false );
update_option( 'other_option', 'ashbev' );
wp_schedule_event( time() + 100, 'daily', Sync::HOOK );

// Only the daily job goes, unless the box is ticked.
delete_option( 'ashbev_delete_data' );
$delete();
same( false, wp_next_scheduled( Sync::HOOK ) );
ok( (bool) get_post( $id ) && $table() && get_role( 'ashbev_manager' ) && get_option( 'ashbev_style' ), 'everything else stays' );

// The box.
has( 'ashbev_delete_data', Settings::html() );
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
same( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '%ashbev%'" ) );
same( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'ashbev%' OR option_name LIKE '\\_ashbev%'" ) );
same( false, $table() );
same( null, get_role( 'ashbev_manager' ) );
same( false, get_role( 'administrator' )->has_cap( 'edit_ashbev_events' ) );
ok( (bool) get_post( $page ) && 'ashbev' === get_option( 'other_option' ), 'nothing that isn\'t ours' );

// And it can come back.
wp_delete_post( $page, true );
delete_option( 'other_option' );
Install::maybe_upgrade();
ok( $table() && get_role( 'ashbev_manager' ), 'set up again' );
done();
