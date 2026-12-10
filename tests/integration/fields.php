<?php
/**
 * What an owner types in, checked and saved.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Event\Fields;

fresh();
at( '2027-01-01 00:00' );
$good = array( 'name' => 'Open mic', 'start' => '2027-02-01 19:00', 'end' => '2027-02-01 22:00' );

function says( string $message, array $raw ): void {
	$got = Fields::check( $raw );
	ok( is_wp_error( $got ), "refuses: $message" );
	if ( is_wp_error( $got ) ) {
		has( $message, implode( ' | ', $got->get_error_messages() ) );
	}
}
says( 'Give your event a name.', array( 'name' => '  ' ) + $good );
says( 'The end is before the start.', array( 'end' => '2027-02-01 18:00' ) + $good );
says( 'Pick the day your event starts.', array( 'start' => '' ) + $good );
says( 'Pick the day your event starts.', array( 'start' => '2027-02-30 19:00' ) + $good );
says( 'Pick the time your event starts.', array( 'start' => '2027-02-01' ) + $good );
says( 'Check the day and time your event ends.', array( 'end' => '2027-02-01 99:00' ) + $good );
says( 'Pick at least one day', array( 'rule' => array( 'freq' => 'weekly' ) ) + $good );
says( 'don\'t give any dates', array( 'rule' => array( 'freq' => 'daily', 'until' => '2027-01-01' ) ) + $good );
says( 'link', array( 'join' => 'link', 'join_url' => 'javascript:alert(1)' ) + $good );
says( 'Add the link', array( 'join' => 'link', 'join_url' => '' ) + $good );
says( 'link', array( 'online' => '1', 'online_url' => 'data:text/html,x' ) + $good );
// Everything wrong is said at once.
same( 2, count( Fields::check( array( 'name' => '', 'start' => '' ) )->get_error_codes() ), 'all problems at once' );

same( '2027-02-01 20:00', Fields::check( array( 'end' => '' ) + $good )['end'], 'no end is one hour' );
same( '2027-02-02 00:30', Fields::check( array( 'start' => '2027-02-01 23:30', 'end' => '' ) + $good )['end'], 'one hour, past midnight' );
$day = Fields::check( array( 'all_day' => '1', 'start' => '2027-02-01', 'end' => '' ) + $good );
same( array( '2027-02-01 00:00', '2027-02-01 00:00', true ), array( $day['start'], $day['end'], $day['all_day'] ), 'all day needs no times' );
same( '2027-02-01 00:00', Fields::check( array( 'all_day' => '1' ) + $good )['start'], 'all day drops times' );
ok( ! isset( Fields::check( array( 'sneaky' => 1 ) + $good )['sneaky'] ), 'unknown keys dropped' );
same( 'https://example.com/book', Fields::check( array( 'join' => 'link', 'join_url' => 'example.com/book' ) + $good )['join_url'], 'a bare address gets https' );
same( 'none', Fields::check( array( 'join' => 'tickets' ) + $good )['join'], 'unknown join' );
same( 'Open mic night', Fields::check( array( 'name' => " Open\nmic  night " ) + $good )['name'], 'name tidied' );
// A link that isn't in use doesn't stop a save.
ok( ! is_wp_error( Fields::check( array( 'join' => 'none', 'join_url' => 'javascript:1' ) + $good ) ), 'unused link' );

// Saved and read back, awkward text and all.
$raw = array(
	'name'        => 'Tom\'s "big" \\ 🎉 {link}',
	'description' => "<p>Hello <strong>you</strong></p><script>alert(1)</script>\n\\o/",
	'place'       => 'O\'Brien\'s \\ Bar',
	'address'     => '1 "Main" St',
	'rule'        => array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 1 ), 'count' => 3 ),
	'category'    => array( wp_insert_term( 'C' . wp_rand(), 'ashbev_category' )['term_id'], 999999 ),
	'join'        => 'link',
	'join_url'    => 'https://x.test/?a=1&b=2',
	'join_label'  => 'Get in',
) + $good;
wp_set_current_user( 0 );
$id  = Fields::save( 0, $raw );
ok( is_int( $id ), 'a new event gives its number' );
$got = Fields::get( $id );
same( 'draft', get_post_status( $id ), 'new events are drafts' );
same( $raw['name'], $got['name'], 'name' );
same( $raw['place'], $got['place'], 'place' );
same( $raw['address'], $got['address'], 'address' );
has( '\\o/', $got['description'], 'description' );
lacks( '<script', $got['description'], 'no scripts' );
same( array( $raw['category'][0] ), $got['category'], 'real categories only' );
same( $raw['join_url'], $got['join_url'], 'link' );
same( $raw['rule'], $got['rule'], 'rule' );
same( 3, count( rows( $id ) ), 'dates made' );
// A part that isn't sent isn't touched.
same( $id, Fields::save( $id, array( 'name' => 'New name' ) + $good ) , 'saved again' );
same( 'New name', Fields::get( $id )['name'], 'name changed' );
same( $raw['place'], Fields::get( $id )['place'], 'place left alone' );
same( 3, count( rows( $id ) ), 'repeat left alone' );
same( 'publish', get_post_status( Fields::save( $id, $good, 'publish' ) ), 'published' );
same( 'publish', get_post_status( Fields::save( $id, $good ) ), 'stays published' );
ok( is_wp_error( Fields::save( $id, array( 'name' => '' ) + $good ) ), 'bad save refused' );
same( 'Open mic', Fields::get( $id )['name'], 'and changed nothing' );
fresh();
done();
