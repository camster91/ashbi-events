<?php
/**
 * The design screen and the one-click Events page.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\QuickStart;
use Ashbi\Events\Admin\Studio;

$clear = static function (): void {
	foreach ( get_posts( array( 'post_type' => 'page', 'title' => 'Events', 'post_status' => array( 'any', 'trash' ), 'numberposts' => -1 ) ) as $page ) {
		wp_delete_post( $page->ID, true );
	}
	delete_option( 'ashbev_page' );
	delete_option( 'ashbev_style' );
};
fresh();
$clear();
$pages = static fn(): int => count( get_posts( array( 'post_type' => 'page', 'title' => 'Events', 'post_status' => 'any', 'numberposts' => -1 ) ) );

// The design is cleaned.
same( array(), Studio::clean( 'not a design' ) );
$clean = Studio::clean( array( 'look' => 'glow', 'layout' => '<b>', 'accent' => 'red', 'limit' => '9999', 'filters' => true, 'search' => '0', 'heading' => "It's \"on\" [x]", 'evil' => 'x', 'category' => array( 'x' ) ) );
same( array( 'layout' => 'list', 'look' => 'glow', 'limit' => '100', 'heading' => "It's \"on\" [x]", 'filters' => 'show', 'search' => 'hide' ), $clean );

// The page: a draft with every choice.
$choices = array( 'layout' => 'cards', 'look' => 'brutal', 'corners' => 'round', 'shadow' => 'soft', 'font' => 'serif', 'theme' => 'dark', 'accent' => '#c0392b', 'columns' => '2', 'limit' => '6', 'heading' => 'What\'s "on" \\ here', 'filters' => true, 'search' => true, 'subscribe' => true );
$known   = ashbev_kit_options( 'shadows' );
$choices['shadow'] = end( $known )[0];
$known   = ashbev_kit_options( 'fonts' );
$choices['font'] = end( $known )[0];
$id = QuickStart::make( (string) wp_json_encode( $choices ) );
same( array( 'page', 'draft', 'Events' ), array( get_post_type( $id ), get_post_status( $id ), get_the_title( $id ) ) );
$block = parse_blocks( get_post( $id )->post_content )[0];
same( 'ashbev/events', $block['blockName'] );
$want = array( 'layout' => 'cards', 'look' => 'brutal', 'corners' => 'round', 'shadow' => $choices['shadow'], 'font' => $choices['font'], 'theme' => 'dark', 'accent' => '#c0392b', 'columns' => 2, 'limit' => 6, 'heading' => 'What\'s "on" \\ here', 'filters' => true, 'search' => true, 'subscribe' => true );
ksort( $want );
$got = $block['attrs'];
ksort( $got );
same( $want, $got );
$style = get_option( 'ashbev_style' );
same( array( 'brutal', '#c0392b', 'dark' ), array( $style['look'], $style['accent'], $style['theme'] ), 'event pages match' );

// Again makes no second page.
same( $id, QuickStart::make( '' ) );
same( 1, $pages() );
same( 'brutal', get_option( 'ashbev_style' )['look'], 'nothing picked, nothing changed' );

// In the bin, it doesn't count.
wp_trash_post( $id );
$new = QuickStart::make( '' );
ok( $new !== $id, 'a new page' );
same( '<!-- wp:ashbev/events /-->', get_post( $new )->post_content, 'plain when nothing was picked' );

// Two at once make one.
$clear();
$job = 'wp_set_current_user( 1 ); echo Ashbi\\Events\\Admin\\QuickStart::make( "" );';
$a = elsewhere( $job );
$b = elsewhere( $job );
same( trim( $a() ), trim( $b() ), 'the same page' );
same( 1, $pages(), 'one page' );
wp_cache_flush();

// Publishing.
$id = (int) get_option( 'ashbev_page' );
has( 'Publish', QuickStart::panel() );
same( true, QuickStart::publish() );
same( array( 'publish', 'events' ), array( get_post_status( $id ), substr( get_post( $id )->post_name, 0, 6 ) ) );
has( 'See your page', QuickStart::panel() );
lacks( '>Publish<', QuickStart::panel() );

// An Events manager can't make pages.
$clear();
$who = wp_insert_user( array( 'user_login' => 'evman' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'ashbev_manager' ) );
wp_set_current_user( $who );
ok( is_wp_error( QuickStart::make( '' ) ), 'refused' );
same( '', QuickStart::panel() );
wp_set_current_user( 1 );
QuickStart::make( '' );
wp_set_current_user( $who );
same( false, QuickStart::publish() );
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $who );
$clear();

// With the classic editor, a shortcode.
add_filter( 'use_block_editor_for_post_type', '__return_false' );
$id = QuickStart::make( '{"look":"glow","heading":"A \"b\" [c]","filters":true}' );
same( '[ashbi_events look="glow" heading="A b c" filters="show"]', get_post( $id )->post_content );
remove_filter( 'use_block_editor_for_post_type', '__return_false' );
$clear();

// The design screen.
$config = Studio::config();
$keys   = array_column( $config['fields'], 'key' );
foreach ( array( 'layout', 'look', 'corners', 'shadow', 'font', 'theme', 'accent', 'columns', 'limit', 'category', 'heading', 'filters', 'search', 'past', 'subscribe' ) as $key ) {
	ok( in_array( $key, $keys, true ), "can pick $key" );
}
same( 'ashbi_events', $config['shortcode'] );
ok( isset( $config['match']['values'] ), 'match my site' );
done();
