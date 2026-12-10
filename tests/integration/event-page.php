<?php
/**
 * An event's own page, and its calendar files.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Display\EventPage;

/** Visit an event's page. Gives what the theme's content area shows. */
function visit( int $id, array $address = array() ): string {
	$_GET = $address;
	$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $id, 'post_type' => 'ashbev_event', 'post_status' => 'any' ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	EventPage::restart();
	the_post();
	return (string) apply_filters( 'the_content', get_the_content() );
}
/** The search-engine data on the page just visited. */
function data(): array {
	ob_start();
	EventPage::data();
	$html = ob_get_clean();
	if ( '' === $html ) {
		return array();
	}
	same( 1, substr_count( strtolower( $html ), '</script' ), 'one script' );
	preg_match( '#<script[^>]*>(.*?)</script>#s', $html, $m );
	$data = json_decode( $m[1], true );
	ok( is_array( $data ), 'valid JSON' );
	return isset( $data['@graph'] ) ? $data['@graph'] : array();
}

fresh( 'America/Toronto' );
at( '2027-01-10 12:00' );
$id = event(
	array( 'start' => '2027-01-19 19:00', 'end' => '2027-01-19 21:00', 'place' => 'The <b>Mill</b>', 'address' => '1 High St, Town', 'join' => 'link', 'join_url' => 'https://join.test/', 'join_label' => 'Get <i>tickets</i>', 'rule' => array( 'freq' => 'weekly', 'days' => array( 2 ), 'interval' => 1, 'ends' => 'after', 'count' => 15 ) ),
	array( 'post_title' => 'Quiz', 'post_content' => 'About the quiz.' )
);
$rows = rows( $id );
same( 15, count( $rows ) );
$html = visit( $id );
same( 1, substr_count( $html, 'About the quiz.' ) );
has( 'Tue, Jan 19, 7:00 pm – 9:00 pm', $html );
has( 'The &lt;b&gt;Mill&lt;/b&gt;', $html );
has( '1 High St, Town', $html );
has( 'Directions', $html );
has( 'https://www.google.com/maps/search/?api=1&#038;query=', $html );
lacks( '<iframe', $html );
has( 'https://join.test/', $html );
has( 'Get &lt;i&gt;tickets', $html );
same( 1, substr_count( $html, 'Add to calendar' ) );
has( esc_url( Feed::date_url( $rows[0]->id ) ), $html );
has( 'ashbev_date=' . $rows[1]->id, $html, 'more dates' );
same( 10, substr_count( $html, 'ashbev_date=' ), 'ten more at most' );
ok( strpos( $html, 'Jan 19' ) < strpos( $html, 'About the quiz.' ) && strpos( $html, 'About the quiz.' ) < strpos( $html, 'ashbev_date=' ), 'around the description' );

// Another date of it.
has( 'Tue, Feb 2, 7:00 pm', explode( 'About the quiz', visit( $id, array( 'ashbev_date' => (string) $rows[2]->id ) ) )[0] );
$other = event( array( 'start' => '2027-03-03 10:00', 'end' => '2027-03-03 11:00' ), array( 'post_title' => 'Other' ) );
foreach ( array( (string) rows( $other )[0]->id, '0', 'x', '999999' ) as $bad ) {
	has( 'Jan 19', explode( 'About the quiz', visit( $id, array( 'ashbev_date' => $bad ) ) )[0], "date $bad" );
}
Store::set_status( $rows[0]->id, 'cancelled' );
$html = explode( 'About the quiz', visit( $id, array( 'ashbev_date' => (string) $rows[0]->id ) ) )[0];
has( 'This date is cancelled.', $html );
lacks( 'https://join.test/', $html );
lacks( 'Add to calendar', $html );

// Where it isn't the event's own content, nothing is added.
visit( $id );
$GLOBALS['post'] = get_post( $other );
lacks( 'Add to calendar', apply_filters( 'the_content', 'x' ) );

// For search engines.
visit( $id );
$data = data();
same( 10, count( $data ) );
same( 'Event', $data[0]['@type'] );
same( '2027-01-19T19:00:00-05:00', $data[0]['startDate'] );
same( 'https://schema.org/EventCancelled', $data[0]['eventStatus'] );
same( 'https://schema.org/EventScheduled', $data[1]['eventStatus'] );
same( 'The <b>Mill</b>', $data[0]['location']['name'] );
wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( '</script><script>alert(1)</script>' ) ) );
visit( $id );
same( '</script><script>alert(1)</script>', data()[0]['name'] );
visit( event( array( 'start' => '2027-04-01 00:00', 'end' => '2027-04-02 00:00', 'all_day' => '1', 'online' => '1', 'online_url' => 'https://meet.test/' ), array( 'post_title' => 'Online' ) ) );
same( array( '2027-04-01', '2027-04-02', 'VirtualLocation' ), array( data()[0]['startDate'], data()[0]['endDate'], data()[0]['location']['@type'] ) );
$gone = event( array( 'start' => '2026-04-01 10:00', 'end' => '2026-04-01 11:00' ), array( 'post_title' => 'Gone', 'post_content' => 'Was good.' ) );
$html = visit( $gone );
has( 'This event is over.', $html );
lacks( 'Add to calendar', $html );
same( array(), data() );

// Locked until the password is given.
$locked = event( array( 'start' => '2027-04-01 10:00', 'end' => '2027-04-01 11:00', 'place' => 'Secret place' ), array( 'post_title' => 'L', 'post_password' => 'x' ) );
lacks( 'Secret place', visit( $locked ) );
same( array(), data() );

// Calendar files.
$ics = Feed::answer( (string) $rows[1]->id );
has( 'DTSTART:20270127T000000Z', $ics );
has( 'UID:ashbev-' . $rows[1]->id . '@', $ics );
Store::edit_date( $rows[1]->id, array( 'start' => '2027-01-28 19:00', 'end' => '2027-01-28 20:00' ) );
$ics = Feed::answer( (string) $rows[1]->id );
has( 'DTSTART:20270129T000000Z', $ics, 'moved' );
has( 'UID:ashbev-' . $rows[1]->id . '@', $ics, 'same UID' );
$draft = event( array( 'start' => '2027-04-01 10:00', 'end' => '2027-04-01 11:00' ), array( 'post_title' => 'Draft', 'post_status' => 'draft' ) );
foreach ( array( (string) rows( $draft )[0]->id, (string) rows( $locked )[0]->id, '0', '999999', 'x' ) as $bad ) {
	same( null, Feed::answer( $bad ), "no file for $bad" );
}
event( array( 'start' => '2026-12-20 10:00', 'end' => '2026-12-20 11:00' ), array( 'post_title' => 'Recent' ) );
$feed = Feed::answer( 'feed' );
has( 'SUMMARY:Recent', $feed );
lacks( 'SUMMARY:Gone', $feed, 'too long ago' );
lacks( 'SUMMARY:Draft', $feed );
lacks( 'SUMMARY:L', $feed );
has( 'STATUS:CANCELLED', $feed );
fresh();
done();
