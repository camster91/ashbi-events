<?php
/**
 * Lists, cards and the month calendar.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Display\Listing;

/** A list, drawn with this in the address. It's the first on its page unless told. */
function draw( array $atts = array(), array $address = array(), bool $first = true ): string {
	$first && Listing::restart();
	$_GET                   = $address;
	$_SERVER['REQUEST_URI'] = '/events/?' . http_build_query( $address );
	$html                   = Listing::render( $atts );
	$_GET                   = array();
	return $html;
}
/** Event names in a list, in order. */
function names( string $html ): array {
	preg_match_all( '/data-ashbev-name[^>]*>(.*?)</', $html, $m );
	return $m[1];
}
$hour = static fn( string $day, string $from = '10:00', string $to = '11:00' ) => array( 'start' => "$day $from", 'end' => "$day $to" );

fresh();
at( '2027-01-10 12:00' );
update_option( 'start_of_week', 0 );
has( 'No upcoming events yet.', draw() );

$b = event( $hour( '2027-02-02' ), array( 'post_title' => 'Bravo' ) );
$a = event( $hour( '2027-01-20' ), array( 'post_title' => 'Alpha' ) );
event( $hour( '2027-01-05' ), array( 'post_title' => 'Old' ) );
event( $hour( '2027-01-21' ), array( 'post_title' => 'Draft', 'post_status' => 'draft' ) );
event( $hour( '2027-01-21' ), array( 'post_title' => 'Private', 'post_status' => 'private' ) );
event( $hour( '2027-01-21' ), array( 'post_title' => 'Locked', 'post_password' => 'x' ) );
same( array( 'Alpha', 'Bravo' ), names( draw() ), 'soonest first, published only' );
same( array( 'Alpha', 'Bravo' ), names( draw( array( 'layout' => 'cards' ) ) ), 'cards' );
same( array( 'Alpha' ), names( draw( array( 'limit' => '1' ) ) ), 'limit' );
has( 'ashbev_page=2', draw( array( 'limit' => 1 ) ), 'a link to the next page' );
same( array( 'Bravo' ), names( draw( array( 'limit' => 1 ), array( 'ashbev_page' => '2' ) ) ), 'the next page' );
same( array(), names( draw( array( 'limit' => 1 ), array( 'ashbev_page' => '99' ) ) ), 'a page too far' );
same( array( 'Alpha' ), names( draw( array( 'limit' => 1 ), array( 'ashbev_page' => array( 'x' ) ) ) ), 'nonsense page' );

// Past events are only there when switched on.
same( array( 'Old' ), names( draw( array( 'past' => 'show' ), array( 'ashbev_past' => '1' ) ) ), 'past' );
same( array( 'Alpha', 'Bravo' ), names( draw( array(), array( 'ashbev_past' => '1' ) ) ), 'past is off' );
has( 'ashbev_past=1', draw( array( 'past' => 'show' ) ), 'link to past' );

// Categories and search.
$music = wp_insert_term( 'Music & more', 'ashbev_category', array( 'slug' => 'music' ) )['term_id'];
$art   = wp_insert_term( 'Art', 'ashbev_category', array( 'slug' => 'art' ) )['term_id'];
wp_set_object_terms( $a, $music, 'ashbev_category' );
wp_set_object_terms( $b, $art, 'ashbev_category' );
$html = draw( array( 'filters' => 'show' ) );
has( 'Music &amp; more', $html );
has( 'ashbev_cat=music', $html );
lacks( 'ashbev_cat', draw(), 'buttons are off' );
same( array( 'Alpha' ), names( draw( array( 'filters' => 'show' ), array( 'ashbev_cat' => 'music' ) ) ), 'category from the address' );
same( array( 'Alpha', 'Bravo' ), names( draw( array(), array( 'ashbev_cat' => 'music' ) ) ), 'not when buttons are off' );
same( array( 'Bravo' ), names( draw( array( 'category' => 'art' ) ) ), 'category attribute' );
same( array( 'Bravo' ), names( draw( array( 'category' => 'art', 'filters' => 'show' ), array( 'ashbev_cat' => 'music' ) ) ), 'the address can\'t widen it' );
same( array( 'Alpha' ), names( draw( array( 'search' => 'show' ), array( 'ashbev_q' => 'alph' ) ) ), 'search' );
$html = draw( array( 'search' => 'show' ), array( 'ashbev_q' => '"><script>x', 'page_id' => '7', 'bad' => array( 'x' ) ) );
lacks( '<script>x', $html );
has( 'name="page_id" value="7"', $html, 'search keeps the page' );
has( 'No events match', $html );

// Two lists on a page keep to themselves.
$one = draw( array( 'limit' => 1 ), array( 'ashbev_page-2' => '2' ) );
$two = draw( array( 'limit' => 1 ), array( 'ashbev_page-2' => '2' ), false );
same( array( array( 'Alpha' ), array( 'Bravo' ) ), array( names( $one ), names( $two ) ), 'two lists' );
has( 'id="ashbev-list-2"', $two );

// Cancelled dates show, and say so; there's no join button.
update_post_meta( $a, '_ashbev_join', 'link' );
update_post_meta( $a, '_ashbev_join_url', 'https://join.test/' );
has( 'https://join.test/', draw(), 'join button' );
Store::set_status( rows( $a )[0]->id, 'cancelled' );
$html = draw();
has( 'Cancelled', $html );
lacks( 'https://join.test/', $html, 'no joining a cancelled date' );

// Awkward text.
wp_update_post( array( 'ID' => $b, 'post_title' => wp_slash( '<b>"Tom\'s" {link}</b>' ), 'post_content' => '<script>bad()</script>' ) );
update_post_meta( $b, '_ashbev_place', '"><img src=x>' );
$html = draw() . draw( array( 'layout' => 'cards' ) ) . draw( array( 'layout' => 'month' ), array( 'ashbev_month' => '2027-02' ) );
lacks( '<b>"Tom', $html );
lacks( '<img src=x', $html );
lacks( '<script', $html );
has( '{link}', $html );
$html = draw( array( 'look' => '"><i>', 'accent' => 'red;}', 'class' => 'a"b', 'heading' => '<i>Hi</i>', 'layout' => 'x', 'columns' => '99' ) );
lacks( '<i>', $html );
lacks( 'red;}', $html );

// The month calendar.
fresh();
at( '2027-01-10 12:00' );
event( $hour( '2027-01-08', '22:00', '23:00' ), array( 'post_title' => 'Gone' ) );
event( array( 'start' => '2027-01-31 22:00', 'end' => '2027-02-01 02:00' ), array( 'post_title' => 'Late' ) );
event( array( 'start' => '2027-01-14 00:00', 'end' => '2027-01-16 00:00', 'all_day' => '1' ), array( 'post_title' => 'Fest' ) );
$html = draw( array( 'layout' => 'month' ) );
has( 'January 2027', $html );
same( array( 'Gone', 'Fest', 'Fest', 'Fest', 'Late' ), names( $html ), 'past and upcoming, on each day' );
same( array(), names( draw( array( 'layout' => 'month' ), array( 'ashbev_month' => '2027-02' ) ) ), 'past midnight stays on its start day' );
/** Blank days before the 1st. */
$lead = static fn( string $html ): int => preg_match_all( '/ashbev-month__gap/', explode( 'data-ashbev-day="1"', $html )[0] );
same( 5, $lead( $html ), 'a Friday, when weeks start on Sunday' );
update_option( 'start_of_week', 1 );
same( 4, $lead( draw( array( 'layout' => 'month' ) ) ), 'and on Monday' );
has( 'ashbev_month=2027-02', $html );
has( 'rel="nofollow"', $html );
has( 'January 2029', $last = draw( array( 'layout' => 'month' ), array( 'ashbev_month' => '2029-01' ) ) );
lacks( '2029-02', $last, 'stops two years ahead' );
lacks( '2025-12', draw( array( 'layout' => 'month' ), array( 'ashbev_month' => '2026-01' ) ), 'stops a year back' );
foreach ( array( '2031-01', '2025-12', '2027-13', 'x', '2027-1' ) as $bad ) {
	has( 'January 2027', draw( array( 'layout' => 'month' ), array( 'ashbev_month' => $bad ) ), "month $bad" );
}

has( 'webcal://', draw( array( 'subscribe' => 'show' ) ) );
lacks( 'webcal:', draw() );

// The block and the shortcode are the same thing.
Listing::restart();
$short = do_shortcode( '[ashbi_events layout="cards" look="bold" limit="3"]' );
Listing::restart();
$block = do_blocks( '<!-- wp:ashbev/events {"layout":"cards","look":"bold","limit":3} /-->' );
has( $short, $block, 'block matches shortcode' );
has( 'data-ashbev-look="bold"', $short );
fresh();
done();
