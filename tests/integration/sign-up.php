<?php
/**
 * Signing up, as a visitor.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\EventPage;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\SignUp;
use Ashbi\Events\Guests\Store;

function visit( int $id, array $address = array() ): string {
	$_GET = $address;
	$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $id, 'post_type' => 'ashbev_event', 'post_status' => 'any' ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	EventPage::restart();
	the_post();
	return (string) apply_filters( 'the_content', get_the_content() );
}
$ip   = 0;
$send = static function ( object $row, array $typed = array(), string $from = '' ) use ( &$ip ): array {
	return SignUp::answer( array( 'ashbev' => $typed + array( 'date' => (string) $row->id, 'name' => 'Sam', 'email' => 'sam@x.test', 'seats' => '1', 'saw' => 'open' ) ), '' === $from ? '10.0.0.' . ++$ip : $from );
};
$list = static fn( string $atts = '' ) => do_shortcode( "[ashbi_events $atts]" );

fresh();
wp_set_current_user( 0 );
$row  = rsvp( 4, array( 'question' => 'Any "allergies"?' ) );
$html = visit( $row->event_id );
has( 'id="ashbev-rsvp"', $html );
has( 'href="#ashbev-rsvp"', $html, 'a button to it' );
has( '4 spots left', $html );
has( 'Any &quot;allergies&quot;?', $html );
same( 4, substr_count( $html, '<option' ), 'as many as it holds' );
has( 'action="' . esc_url( home_url( '/?ashbev_rsvp=1' ) ) . '"', $html );
lacks( 'nonce', $html, 'works on a cached page' );
lacks( 'privacy', $html );
$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Privacy' ) );
update_option( 'wp_page_for_privacy_policy', $page );
has( esc_url( get_privacy_policy_url() ), visit( $row->event_id ) );
update_option( 'wp_page_for_privacy_policy', 0 );
wp_delete_post( $page, true );
same( 10, substr_count( visit( rsvp( 0 )->event_id ), '<option' ), 'no limit: up to ten' );

// Good.
$got   = $send( $row, array( 'answer' => 'Nuts' ) );
$guest = Store::for_date( $row->id )[0];
same( BookingPage::url( $guest ), $got['redirect'] );
same( 'Nuts', $guest->answer );
has( $guest->token, $got['redirect'] );

// Wrong: what they typed is still there, and each message goes with its box.
$html = $send( $row, array( 'name' => '', 'email' => 'x"><b>', 'answer' => 'A <b>' ) )['html'];
has( 'value="x&quot;&gt;&lt;b&gt;"', $html );
has( 'A &lt;b&gt;', $html );
has( 'Type your name.', $html );
preg_match( '/<input[^>]*name="ashbev\[name\]"[^>]*>/', $html, $box );
has( 'aria-invalid="true"', $box[0] );
preg_match( '/aria-describedby="([^"]+)"/', $box[0], $by );
ok( 1 === preg_match( '/id="' . $by[1] . '"[^>]*>Type your name\./', $html ), 'tied to its box' );
same( 1, count( Store::for_date( $row->id ) ) );

// A line break in an email never reaches an email header or the page.
$mailed = array();
$told   = null;
$listen = static function ( $guest ) use ( &$told ) {
	$told = $guest;
};
add_action( 'ashbev_booking', $listen );
$block = static function ( $short, $mail ) use ( &$mailed ) {
	$mailed[] = $mail;
	return true;
};
add_filter( 'pre_wp_mail', $block, 10, 2 );
foreach ( array( "z@x.test\r\nBcc: evil@x.test", "z@x.test\nBcc: evil@x.test", "z\r\n@x.test", "z@x.test\r\n\r\nHi" ) as $bad ) {
	$html = $send( $row, array( 'email' => $bad ) )['html'] ?? '';
	has( 'That email doesn&#039;t look right.', $html, 'refused: ' . wp_json_encode( $bad ) );
	lacks( 'evil@x.test', $html );
}
same( 1, count( Store::for_date( $row->id ) ), 'nothing saved' );
same( array(), $mailed, 'nothing sent' );
$got = $send( $row, array( 'name' => "Zed\r\nBcc: evil@x.test", 'email' => "Z@x.test\r\n" ) );
$zed = Store::find( $row->id, 'z@x.test' );
ok( $zed && ! preg_match( '/[\r\n]/', $zed->name . $zed->email ), 'tidied, not trusted' );
ok( $told && ! preg_match( '/[\r\n]/', $told->name . $told->email ), 'what the emails will use is one line' );
Booking::cancel( $zed->id );
remove_action( 'ashbev_booking', $listen );
remove_filter( 'pre_wp_mail', $block, 10 );

// Again.
$html = $send( $row, array( 'email' => 'SAM@x.test' ) )['html'];
has( 'already signed up', $html );
lacks( $guest->token, $html, 'their link is not for anyone to see' );

// Too many; then full.
$html = $send( $row, array( 'email' => 'b@x.test', 'seats' => '4' ) )['html'];
has( 'Only 3 spots left', $html );
has( 'name="ashbev[wait]" value="1"', $html );
$send( $row, array( 'email' => 'c@x.test', 'seats' => '3' ) );
has( 'Someone just took the last spot. Join the waiting list?', $send( $row, array( 'email' => 'd@x.test' ) )['html'] );
has( 'This date is full. Join the waiting list?', $send( $row, array( 'email' => 'd@x.test', 'saw' => 'full' ) )['html'] );
$html = visit( $row->event_id );
has( 'This date is full. Join the waiting list?', $html );
$got = $send( $row, array( 'email' => 'd@x.test', 'saw' => 'full', 'wait' => '1' ) );
same( 'waiting', Store::find( $row->id, 'd@x.test' )->status );
ok( isset( $got['redirect'] ), 'waiting has a page too' );
// No room by the time it opened up: they're booked, not left waiting.
Booking::cancel( $guest->id );
same( 'booked', Store::find( $row->id, 'd@x.test' )->status );

// Spam.
$row = rsvp( 0 );
has( 'That didn&#039;t go through. Please try again.', $send( $row, array( 'website' => 'http://x' ) )['html'] );
has( 'That didn&#039;t go through', $send( $row, array( 'took' => '900' ) )['html'] );
same( 0, count( Store::for_date( $row->id ) ) );
ok( isset( $send( $row, array( 'took' => '4000' ) )['redirect'] ), 'a person' );
// A hall full of people on one wifi network (Review Focus 1).
$in = 0;
for ( $i = 0; $i < 100; $i++ ) {
	$in += isset( $send( $row, array( 'email' => "h$i@x.test" ), '9.9.9.9' )['redirect'] ) ? 1 : 0;
}
same( 100, $in );
has( 'Lots of sign-ups came from your connection. Wait 10 minutes, then try again.', $send( $row, array( 'email' => 'h101@x.test' ), '9.9.9.9' )['html'] );
global $wpdb;
same( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%9.9.9.9%' OR option_value LIKE '%9.9.9.9%'" ), 'the address isn\'t kept' );
// Only sign-ups count: typos, "full" and "already signed up" don't use up the hall's allowance.
for ( $i = 0; $i < 100; $i++ ) {
	$send( $row, array( 'email' => 'not an email' ), '8.8.8.8' );
}
ok( isset( $send( $row, array( 'email' => 'good@x.test' ), '8.8.8.8' )['redirect'] ), 'tries that failed don\'t count' );
for ( $i = 0; $i < 100; $i++ ) {
	$send( $row, array( 'email' => 'good@x.test' ), '8.8.8.8' );
}
ok( isset( $send( $row, array( 'email' => 'good2@x.test' ), '8.8.8.8' )['redirect'] ), 'already signed up doesn\'t count' );
// The 10 minutes start at the first sign-up, and don't restart with each one.
$start = Ashbi\Events\Dates\Sync::now();
at( gmdate( 'Y-m-d H:i:s', $start ) );
for ( $i = 0; $i < 60; $i++ ) {
	$send( $row, array( 'email' => "w$i@x.test" ), '7.7.7.7' );
}
at( gmdate( 'Y-m-d H:i:s', $start + 9 * MINUTE_IN_SECONDS ) );
for ( $i = 60; $i < 100; $i++ ) {
	$send( $row, array( 'email' => "w$i@x.test" ), '7.7.7.7' );
}
has( 'Lots of sign-ups', $send( $row, array( 'email' => 'w100@x.test' ), '7.7.7.7' )['html'] ?? '', 'the 101st in 10 minutes waits' );
at( gmdate( 'Y-m-d H:i:s', $start + 11 * MINUTE_IN_SECONDS ) );
ok( isset( $send( $row, array( 'email' => 'w100@x.test' ), '7.7.7.7' )['redirect'] ), 'at minute 11 the first ten minutes are over' );
at( null );
// Sign-ups from one connection at the same moment can't go past the limit: 95 so far, 10 at once, 5 get in.
$from = 'ashbev_from_' . substr( wp_hash( '6.6.6.6' ), 0, 20 );
set_transient( $from, array( 'start' => time(), 'count' => 95 ), 10 * MINUTE_IN_SECONDS );
$big  = rsvp( 0 );
$when = microtime( true ) + 4; // Everyone loads WordPress first, then all go together.
$go   = array();
for ( $i = 0; $i < 10; $i++ ) {
	$go[] = elsewhere( "while ( microtime( true ) < $when ) { usleep( 1000 ); } \$got = Ashbi\\Events\\Guests\\SignUp::answer( array( 'ashbev' => array( 'date' => '{$big->id}', 'name' => 'S', 'email' => 'race{$i}@x.test', 'seats' => '1' ) ), '6.6.6.6' ); echo isset( \$got['redirect'] ) ? 'in' : 'out';" );
}
$got = array_count_values( array_map( static fn( $wait ) => trim( $wait() ), $go ) );
ksort( $got );
same( array( 'in' => 5, 'out' => 5 ), $got, 'exactly up to the limit' );
same( 5, count( Store::for_date( $big->id ) ) );
wp_cache_delete( '_transient_' . $from, 'options' );
same( 100, get_transient( $from )['count'] ?? 0, 'counted once each' );

// Rubbish.
foreach ( array( array(), array( 'ashbev' => 'x' ), array( 'ashbev' => array( 'date' => array() ) ), array( 'ashbev' => array( 'date' => '99999999' ) ) ) as $rubbish ) {
	has( 'closed', SignUp::answer( $rubbish, '1.1.1.1' )['html'] );
}

// Closed.
$row = rsvp( 2 );
Dates::set_status( $row->id, 'cancelled' );
lacks( '<form', visit( $row->event_id ) );
Dates::set_status( $row->id, 'on' );
at( gmdate( 'Y-m-d H:i', strtotime( $row->start_utc . ' UTC' ) + 60 ) );
$html = visit( $row->event_id );
lacks( '<form', $html );
has( 'Sign-ups for this date are closed.', $html );
at( null );

// Spots left, and the button, wherever events show.
$row = rsvp( 1 );
same( '1 spot left', Details::for_date( $row )['spots'] );
$html = $list();
has( '1 spot left', $html );
has( '#ashbev-rsvp', $html );
has( 'Sign up', $html );
book( $row, 'a@x.test' );
same( 'Full', Details::for_date( $row )['spots'] );
has( 'Join the waiting list', $list() );
same( '', Details::for_date( rsvp( 0 ) )['spots'] );
$row = rsvp( 1, array( 'join_label' => 'Save me a seat' ) );
has( 'Save me a seat', $list() );
has( 'Save me a seat', visit( $row->event_id ) );

// The online link is only for people who've signed up.
fresh();
wp_set_current_user( 0 );
$row = rsvp( 4, array( 'online' => '1', 'online_url' => 'https://secret.test/x' ) );
ob_start();
$html = visit( $row->event_id );
EventPage::data();
$html .= ob_get_clean() . $list() . $list( 'layout="month"' ) . do_shortcode( '[ashbi_events_design]{name}{place}{join}{link}{summary}[/ashbi_events_design]' ) . Feed::answer( 'feed' ) . Feed::answer( (string) $row->id ) . Feed::google_url( $row );
wp_set_current_user( 1 );
$html .= wp_json_encode( Ashbi\Events\Abilities::list_events() );
ok( strlen( $html ) > 2000, 'looked' );
lacks( 'secret.test', $html );
update_post_meta( $row->event_id, '_ashbev_join', 'none' );
has( 'secret.test', visit( $row->event_id ), 'public when nobody signs up' );

// Long lists don't ask about each date.
fresh();
wp_set_current_user( 0 );
$ask = static function () use ( $list ): int {
	wp_cache_flush();
	Ashbi\Events\Guests\Places::forget();
	$before = get_num_queries();
	$list( 'limit="100"' );
	return get_num_queries() - $before;
};
$ids = array();
for ( $i = 0; $i < 50; $i++ ) {
	$ids[] = rsvp( 5, array( 'join' => 'none' ) )->event_id;
}
$plain = $ask();
foreach ( $ids as $id ) {
	update_post_meta( $id, '_ashbev_join', 'rsvp' );
}
ok( $ask() <= $plain + 2, 'no more than two extra questions' );

// A series made a one-off, keeping a date with guests: each date's button leads to its own form.
fresh();
wp_set_current_user( 1 );
at( '2035-01-01 08:00' );
$weekly = array( 'name' => 'Class', 'start' => '2035-01-02 19:00', 'end' => '2035-01-02 21:00', 'rule' => array( 'freq' => 'weekly', 'days' => array( 2 ), 'count' => 2 ), 'join' => 'rsvp' );
$id     = Ashbi\Events\Event\Fields::save( 0, $weekly, 'publish' );
book( rows( $id )[0], 'a@x.test' );
$kept = rows( $id )[0]->id;
$one  = array( 'start' => '2035-01-20 19:00', 'end' => '2035-01-20 21:00', 'rule' => array( 'freq' => 'none' ) ) + $weekly;
same( $id, Ashbi\Events\Event\Fields::save( $id, $one, '', array( $kept => 'keep' ) ) );
same( array( '2035-01-02 19:00', '2035-01-20 19:00' ), col( $id, 'start_local' ) );
wp_set_current_user( 0 );
$joins = array();
foreach ( rows( $id ) as $row ) {
	$join = Details::for_date( $row )['join'];
	has( '#ashbev-rsvp', $join );
	parse_str( (string) wp_parse_url( $join, PHP_URL_QUERY ), $query );
	has( 'name="ashbev[date]" value="' . $row->id . '"', visit( $id, $query ), 'the form for ' . $row->start_local );
	$joins[] = $join;
}
same( 2, count( array_unique( $joins ) ), 'two links' );
at( null );
fresh();
done();
