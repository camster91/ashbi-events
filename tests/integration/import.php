<?php
/**
 * Bringing events in.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\ImportPage;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Import\Importer;
use Ashbi\Events\Import\TecReader;

fresh( 'Europe/London' );
at( '2027-01-01 12:00' );
$count = static fn(): int => count( get_posts( array( 'post_type' => Type::POST, 'post_status' => array( 'any', 'trash' ), 'numberposts' => -1 ) ) );
$fixture = static fn( string $name ): string => file_get_contents( dirname( __DIR__ ) . "/fixtures/$name" );

// Reading saves nothing.
$read = Importer::read( $fixture( 'google.ics' ) );
same( 4, count( $read['items'] ) );
same( 0, $count(), 'nothing saved yet' );
same( false, Importer::is_here( $read['items'][0]['key'] ) );

// Everything arrives as a draft.
same( array( 'added' => 4, 'skipped' => 0, 'failed' => 0, 'next' => null ), Importer::run( $read['items'], 0 ) );
$posts = get_posts( array( 'post_type' => Type::POST, 'post_status' => 'draft', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
same( array( 'Talk, with tea', 'Choir', 'Choir (late)', 'Festival' ), wp_list_pluck( $posts, 'post_title' ) );
same( '2027-01-20 19:00', Fields::get( $posts[0]->ID )['start'] );
same( 24, count( rows( $posts[1]->ID ) ), 'Tuesdays and Thursdays to 1 April, less two' );

// Twice adds nothing, even from the bin.
wp_trash_post( $posts[0]->ID );
same( array( 'added' => 0, 'skipped' => 4, 'failed' => 0, 'next' => null ), Importer::run( $read['items'], 0 ) );
same( 4, $count() );
wp_delete_post( $posts[0]->ID, true );
same( 1, Importer::run( $read['items'], 0 )['added'], 'deleted for good, it can come back' );

// Twenty-five at a time.
$many = array();
for ( $i = 1; $i <= 60; $i++ ) {
	$many[] = sprintf( "Show %d,2027-03-%02d,Music", $i, $i % 28 + 1 );
}
$read = Importer::read( "Name,Start,Category\n" . implode( "\n", $many ) );
same( 60, count( $read['items'] ) );
same( array( 'added' => 25, 'skipped' => 0, 'failed' => 0, 'next' => 25 ), Importer::run( $read['items'], 0 ) );
same( 50, Importer::run( $read['items'], 25 )['next'] );
same( array( 'added' => 10, 'skipped' => 0, 'failed' => 0, 'next' => null ), Importer::run( $read['items'], 50 ) );
same( 1, count( get_terms( array( 'taxonomy' => Type::CATEGORY, 'hide_empty' => false ) ) ), 'one category' );

// One bad event doesn't stop the rest.
$run = Importer::run( array( array( 'key' => 'x:1', 'name' => 'Bad', 'start' => 'nope' ), array( 'key' => 'x:2', 'name' => 'Good', 'start' => '2027-05-01 10:00' ) ), 0 );
same( array( 1, 1 ), array( $run['added'], $run['failed'] ) );

// Files that are too much, or not what we read.
$refused = static fn( string $file ): string => is_wp_error( $e = Importer::read( $file ) ) ? $e->get_error_message() : '';
has( '2 MB', $refused( str_repeat( 'x', 2 * MB_IN_BYTES + 1 ) ) );
has( '500', $refused( "Name,Start\n" . str_repeat( "X,2027-03-01\n", 501 ) ) );
has( 'CSV', $refused( "PK\x03\x04 a workbook" ) );
has( 'empty', $refused( '' ) );
has( 'column called "name"', $refused( "a,b\n1,2" ) );

// Old files with accents in older letters, and emoji, make it to the preview.
foreach ( array( "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:l\nSUMMARY:Caf\xe9 night\nDTSTART:20270601T100000\nEND:VEVENT\nEND:VCALENDAR" => "Caf\u{e9} night", "Name,Start\nParty \u{1F389},2027-06-01" => "Party \u{1F389}" ) as $file => $name ) {
	$read = Importer::read( $file );
	same( true, Importer::keep( $read ) );
	same( $name, Importer::kept()['items'][0]['name'] );
	same( 1, Importer::run( Importer::kept()['items'], 0 )['added'] );
}
Importer::forget();
// When it can't be remembered, we hear about it.
$stop = static function () { $GLOBALS['wpdb']->suppress_errors(); return 'SELECT broken'; };
add_filter( 'query', $stop );
$kept = Importer::keep( $read );
remove_filter( 'query', $stop );
$GLOBALS['wpdb']->suppress_errors( false );
wp_cache_flush();
same( false, $kept );

// Old events can be left out.
$read = Importer::read( "Name,Start\nOld,2026-01-01\nNew,2027-06-01" );
same( array( 'New' ), array_column( Importer::coming( $read['items'] ), 'name' ) );
same( array( 'Yearly', 'New' ), array_column( Importer::coming( array( array( 'name' => 'Yearly', 'start' => '2020-01-01', 'end' => '', 'rule' => array( 'freq' => 'yearly' ) ), array( 'name' => 'Ended', 'start' => '2020-01-01', 'end' => '', 'rule' => array( 'freq' => 'daily', 'until' => '2021-01-01' ) ), array( 'name' => 'New', 'start' => '2027-06-01', 'end' => '', 'rule' => array( 'freq' => 'none' ) ) ) ), 'name' ) );

// The Events Calendar, switched off.
fresh( 'Europe/London' );
at( '2027-01-01 12:00' );
same( 0, TecReader::count() );
$venue = wp_insert_post( array( 'post_type' => 'tribe_venue', 'post_status' => 'publish', 'post_title' => 'Town Hall' ) );
foreach ( array( '_VenueAddress' => '1 High St', '_VenueCity' => 'Leeds', '_VenueZip' => 'LS1' ) as $k => $v ) {
	update_post_meta( $venue, $k, $v );
}
$photo = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'p' ), 'p.png' );
$old   = wp_insert_post( array( 'post_type' => 'tribe_events', 'post_status' => 'publish', 'post_title' => wp_slash( 'Fair "big" & small' ), 'post_content' => 'All about it.', 'post_excerpt' => '' ) );
foreach ( array( '_EventStartDate' => '2027-05-01 10:00:00', '_EventEndDate' => '2027-05-01 16:30:00', '_EventVenueID' => $venue, '_EventURL' => 'https://fair.test/', '_thumbnail_id' => $photo, '_EventTimezone' => 'Europe/London' ) as $k => $v ) {
	update_post_meta( $old, $k, $v );
}
global $wpdb;
$wpdb->insert( $wpdb->terms, array( 'name' => 'Family', 'slug' => 'family' ) );
$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => $wpdb->insert_id, 'taxonomy' => 'tribe_events_cat', 'description' => '' ) );
$wpdb->insert( $wpdb->term_relationships, array( 'object_id' => $old, 'term_taxonomy_id' => $wpdb->insert_id ) );
$day = wp_insert_post( array( 'post_type' => 'tribe_events', 'post_status' => 'draft', 'post_title' => 'Two days' ) );
foreach ( array( '_EventStartDate' => '2027-06-01 00:00:00', '_EventEndDate' => '2027-06-02 23:59:59', '_EventAllDay' => 'yes', '_EventRecurrence' => array( 'rules' => array( array( 'type' => 'Custom' ) ) ) ) as $k => $v ) {
	update_post_meta( $day, $k, $v );
}
$far = wp_insert_post( array( 'post_type' => 'tribe_events', 'post_status' => 'publish', 'post_title' => 'Abroad' ) );
foreach ( array( '_EventStartDate' => '2027-07-01 10:00:00', '_EventEndDate' => '2027-07-01 11:00:00', '_EventTimezone' => 'America/New_York' ) as $k => $v ) {
	update_post_meta( $far, $k, $v );
}
same( false, post_type_exists( 'tribe_events' ) );
same( 3, TecReader::count() );
$read = TecReader::read();
same( 3, Importer::run( $read['items'], 0 )['added'] );
same( 1, count( $read['warnings'] ), 'one repeats' );
$by = array();
foreach ( get_posts( array( 'post_type' => Type::POST, 'post_status' => 'draft', 'numberposts' => -1 ) ) as $post ) {
	$by[ $post->post_title ] = Fields::get( $post->ID );
}
$fair = $by['Fair "big" &amp; small'] ?? $by['Fair "big" & small'] ?? array();
same( array( '2027-05-01 10:00', '2027-05-01 16:30', 'Town Hall', '1 High St, Leeds, LS1', 'https://fair.test/', $photo, 'All about it.' ), array( $fair['start'], $fair['end'], $fair['place'], $fair['address'], $fair['join_url'], $fair['photo'], $fair['description'] ) );
same( 'Family', get_term( $fair['category'][0] )->name );
same( array( '2027-06-01 00:00', '2027-06-02 00:00', true ), array( $by['Two days']['start'], $by['Two days']['end'], $by['Two days']['all_day'] ) );
same( '2027-07-01 15:00', $by['Abroad']['start'] );
same( 3, Importer::run( TecReader::read()['items'], 0 )['skipped'] );

// The screen.
$html = ImportPage::html();
has( 'The Events Calendar', $html );
has( 'type="file"', $html );
Importer::keep( array( 'items' => $read['items'], 'warnings' => array( '<b>w</b>' ) ) );
$html = ImportPage::html();
has( '&lt;b&gt;w', $html );
has( 'Already here', $html );
wp_set_current_user( 0 );
same( null, Importer::kept(), 'mine alone' );
wp_set_current_user( 1 );
Importer::forget();
same( null, Importer::kept() );
foreach ( array( $old, $day, $far, $venue, $photo ) as $id ) {
	wp_delete_post( $id, true );
}
$wpdb->query( "DELETE t, x FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} x USING (term_id) WHERE x.taxonomy = 'tribe_events_cat'" );
fresh();
done();
