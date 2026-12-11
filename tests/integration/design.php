<?php
/**
 * An owner's own designs.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Display\Design;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\Listing;

$fill = array( Design::class, 'fill' );
same( '<h3>Tom &amp; Jo</h3>', $fill( '<h3>{name}</h3>', array( 'name' => 'Tom & Jo' ) ) );
same( '<p>{link}</p>', $fill( '<p>{name}</p>', array( 'name' => '{link}', 'link' => 'https://x.test' ) ), 'one pass' );
lacks( 'javascript:', $fill( '<a href="{name}">x</a>', array( 'name' => 'javascript:alert(1)' ) ) );
lacks( 'onclick', $fill( '<p title={name}>x</p>', array( 'name' => 'a onclick=alert(1)' ) ) );
lacks( '<script', $fill( '<script>1</script>{name}', array( 'name' => 'x' ) ) );
same( '<p>{nope}</p>', $fill( '<p>{nope}</p>', array( 'name' => 'x' ) ) );
same( '<p>x</p>', $fill( '<p>x<img src="{photo}" alt=""></p>', array( 'photo' => '' ) ), 'no photo, no image' );
same( '<p>x</p>', $fill( '<p>x<a class="b" href="{join}">Join <b>us</b></a></p>', array( 'join' => '' ) ), 'no link, no link' );
lacks( '[gallery]', $fill( '{name}', array( 'name' => '[gallery]' ) ), 'a name can\'t run a shortcode' );
has( 'https://x.test/?a=1&#38;b=2', str_replace( '&#038;', '&#38;', $fill( '<a href="{link}">x</a>', array( 'link' => 'https://x.test/?a=1&b=2' ) ) ) ); // WordPress 6.6 writes it with a 0.

fresh();
at( '2027-01-10 12:00' );
$make = static fn( string $name, string $day ): int => event( array( 'start' => "$day 10:00", 'end' => "$day 11:00" ), array( 'post_title' => $name ) );
$a    = $make( 'Alpha', '2027-01-20' );
$b    = $make( 'Bravo [gallery]', '2027-01-21' );
$c    = $make( 'Charlie', '2027-01-22' );
$show = static function ( string $content ): string {
	Listing::restart();
	$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'P', 'post_content' => wp_slash( $content ) ) );
	$GLOBALS['post'] = get_post( $id );
	setup_postdata( $GLOBALS['post'] );
	$html = apply_filters( 'the_content', $GLOBALS['post']->post_content );
	same( $id, get_the_ID(), 'back to the page' );
	wp_delete_post( $id, true );
	return $html;
};

// The shortcode, in both editors, gets no stray <p> or <br>.
$pattern = "[ashbi_events_design limit=\"2\"]\n<article>\n<h3>{name}</h3>\n\n<p>{when}</p>\n</article>\n[/ashbi_events_design]";
foreach ( array( $pattern, "<!-- wp:shortcode -->\n$pattern\n<!-- /wp:shortcode -->", "<!-- wp:html -->\n$pattern\n<!-- /wp:html -->" ) as $i => $content ) {
	$html = $show( $content );
	same( 2, substr_count( $html, '<article>' ), "two of them ($i)" );
	lacks( '<br', $html, "no breaks ($i)" );
	same( 2, substr_count( $html, '<p>' ) - substr_count( $html, '<p></p>' ), "only its own paragraphs ($i)" );
	lacks( '<p></p>', $html );
	has( '<h3>Alpha</h3>', $html );
	has( '<p>Wed, Jan 20, 10:00 am – 11:00 am</p>', $html );
}
$html = $show( "[ashbi_events limit=1]\n\n$pattern" );
has( 'ashbev-list__items', $html );
has( '<article>', $html );
lacks( '{name}', $html );
has( 'No upcoming events yet.', $show( '[ashbi_events_design category="none"]<p>{name}</p>[/ashbi_events_design]' ) );
has( '<i>Wed', $show( '[ashbi_events_design limit="1"]<i>[ashbi_event show="when"]</i>[/ashbi_events_design]' ), 'a detail in a design' );

// The block.
$inner = '<!-- wp:ashbev/detail {"show":"name","as":"heading","level":3} /--><!-- wp:ashbev/detail {"show":"photo","as":"image"} /--><!-- wp:ashbev/detail {"show":"link","as":"button"} /-->'
	. '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"ashbev/detail","args":{"show":"when"}}}}} --><p>Sample</p><!-- /wp:paragraph -->'
	. '<!-- wp:post-title {"level":4} /-->'
	. '<!-- wp:shortcode -->[ashbi_event show="date"]<!-- /wp:shortcode -->';
$block = "<!-- wp:ashbev/design {\"limit\":3} -->$inner<!-- /wp:ashbev/design -->";
$html  = $show( $block );
foreach ( array( 'Alpha', 'Bravo', 'Charlie' ) as $name ) {
	ok( preg_match( "#<h3[^>]*>$name#", $html ) === 1, "heading $name" );
	ok( preg_match( "#<h4[^>]*>$name#", $html ) === 1, "core title $name" );
}
foreach ( array( '20', '21', '22' ) as $day ) {
	has( "Jan $day, 10:00 am", $html, 'binding' );
	has( "January $day, 2027", $html, 'shortcode inside' );
}
lacks( 'Sample', $html );
lacks( '<img', $html, 'no photo, no image' );
lacks( '<h3>Bravo [gallery]', $html );
same( 3, substr_count( $html, 'wp-block-button__link' ), 'buttons' );
has( esc_url( get_permalink( $a ) ), $html );
same( null, Details::current(), 'nothing left over' );
same( '', trim( wp_strip_all_tags( $show( "<!-- wp:ashbev/design {\"limit\":1} --><!-- wp:ashbev/design -->$inner<!-- /wp:ashbev/design --><!-- /wp:ashbev/design -->" ) ) ), 'no design block in a design block' );

// Single details.
has( 'Alpha', do_shortcode( "[ashbi_event id=\"$a\" show=\"name\"]" ) );
same( '', do_shortcode( '[ashbi_event show="name"]' ), 'no event at hand' );
same( '', do_shortcode( '[ashbi_event id="999999" show="name"]' ) );
same( '', do_shortcode( "[ashbi_event id=\"$a\" show=\"nope\"]" ) );
same( '', do_shortcode( "[ashbi_event id=\"$a\" show=\"photo\"]" ) );
wp_update_post( array( 'ID' => $c, 'post_status' => 'private' ) );
same( '', do_shortcode( "[ashbi_event id=\"$c\" show=\"name\"]" ), 'private' );
wp_update_post( array( 'ID' => $c, 'post_status' => 'publish', 'post_password' => 'x' ) );
same( '', do_shortcode( "[ashbi_event id=\"$c\" show=\"place\"]" ), 'locked' );

// A list never runs a shortcode from a name, wherever it's put.
lacks( '[gallery]', $show( '<!-- wp:ashbev/events /-->' ) );

// Patterns are there and real.
foreach ( array( 'row', 'card', 'poster' ) as $name ) {
	$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( "ashbev/$name" );
	ok( is_array( $pattern ), "pattern $name" );
	$html = $show( $pattern['content'] ?? '' );
	has( 'Alpha', $html, "$name draws" );
}

// "Spots left" is in the block picker and in every design (Task 4 Step 3).
wp_register_script( 'ashbev-blocks', false );
Ashbi\Events\Display\Blocks::editor_data();
has( '["spots","Spots left"]', implode( '', (array) wp_scripts()->get_data( 'ashbev-blocks', 'before' ) ), 'in the picker' );
fresh();
at( null );
rsvp( 3 );
foreach ( array( 'row', 'card', 'poster' ) as $name ) {
	$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( "ashbev/$name" );
	has( '"show":"spots"', $pattern['content'], "$name offers spots left" );
	has( '3 spots left', $show( $pattern['content'] ), "$name shows them" );
}
fresh();
done();
