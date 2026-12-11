<?php
/**
 * "Email guests about this?": nothing about an edit is emailed until the owner presses Send.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Abilities;
use Ashbi\Events\Admin\Ask;
use Ashbi\Events\Admin\EventForm;
use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Booking;

global $wpdb;
fresh();
delete_user_option( 1, Ask::META );
add_filter( 'pre_wp_mail', '__return_true' ); // Booked emails go at once; none leave the machine.

// What's queued about edits, as "kind:guest" in order.
$queued = static fn(): array => array_map( static fn( $r ) => "{$r->kind}:{$r->guest_id}", $wpdb->get_results( "SELECT guest_id, kind FROM {$wpdb->prefix}ashbev_mail WHERE kind IN ('changed','off') ORDER BY id" ) );
$clear  = static fn() => $wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_mail WHERE kind IN ('changed','off')" );
$key    = static fn(): string => preg_match( '/name="key" value="([^"]+)"/', Ask::panel(), $m ) ? $m[1] : '';
$asks   = static fn( int $n ): string => sprintf( 'Email %d guests about this?', $n );

// A date for 13 people, with one more waiting: 14 guests.
at( '2035-01-08 12:00' );
$row = rsvp( 13, array( 'place' => 'Town Hall', 'address' => '1 Main St' ) ); // 10 January, 7 pm.
$id  = $row->event_id;
wp_update_post( array( 'ID' => $id, 'post_title' => 'Quiz night' ) );
$ids = array();
for ( $i = 1; $i <= 13; $i++ ) {
	$ids[] = book( $row, "g$i@x.test" )->id;
}
$wait = Booking::request( $row->id, array( 'name' => 'Wanda', 'email' => 'w@x.test', 'seats' => 1 ), true );
same( 'waiting', $wait->status );
$ids[] = $wait->id;
sort( $ids );
$every = static fn( string $kind ): array => array_map( static fn( int $g ) => "$kind:$g", $ids );
$edit  = static fn( array $change ) => Ask::watch( $id, static fn() => Fields::save( $id, $change + Fields::get( $id ) ) );

same( '', Ask::panel(), 'nothing to ask yet' );

// The description or photo: no question.
same( $id, $edit( array( 'description' => 'Bring a pen.' ) ) );
$photo = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'p', 'post_status' => 'inherit' ), 'p.jpg', $id );
update_post_meta( $photo, '_wp_attached_file', 'p.jpg' );
same( $id, $edit( array( 'photo' => (string) $photo ) ) );
same( $photo, (int) get_post_thumbnail_id( $id ), 'the photo changed' );
same( '', Ask::panel(), 'description and photo don\'t ask' );

// The time asks, counting the person waiting too. Nothing goes until Send.
$edit( array( 'start' => '2035-01-10 19:30', 'end' => '2035-01-10 21:30' ) );
$html = Ask::panel();
has( $asks( 14 ), $html );
has( '>Send<', $html );
has( '>Don&#039;t send<', $html );
has( 'Quiz night', $html, 'says which event' );
has( 'name="action" value="ashbev_ask"', $html );
has( 'method="post"', $html );
has( 'name="_wpnonce"', $html );
has( 'aria-labelledby="ashbev-ask-title"', $html );
same( array(), $queued(), 'nothing queued before Send' );

// Don't send queues nothing, and the question goes.
same( 0, Ask::answer( $key(), false ) );
same( array(), $queued(), 'Don\'t send' );
same( '', Ask::panel(), 'answered' );

// Each detail asks: day, place, address, online link.
$changes = array(
	'day'     => array( 'start' => '2035-01-11 19:30', 'end' => '2035-01-11 21:30' ),
	'place'   => array( 'place' => 'Library' ),
	'address' => array( 'address' => '2 High St' ),
	'online'  => array( 'online' => true, 'online_url' => 'https://meet.test/a' ),
	'link'    => array( 'online' => true, 'online_url' => 'https://meet.test/b' ),
);
foreach ( $changes as $what => $change ) {
	same( $id, $edit( $change ), "$what saved" );
	has( $asks( 14 ), Ask::panel(), "$what asks" );
	Ask::answer( $key(), false );
}
same( $id, $edit( array( 'online' => false, 'online_url' => '' ) ) );

// Send queues "changed" for everyone, once, even pressed twice.
$sent = $key();
ok( '' !== $sent, 'asked again' );
same( 14, Ask::answer( $sent, true ) );
same( $every( 'changed' ), $queued() );
same( 0, Ask::answer( $sent, true ), 'pressing Send again' );
same( $every( 'changed' ), $queued(), 'queued once' );
$clear();

// Cancelling sends "off"; restoring sends "changed".
same( $row->id, EventList::act( 'cancel', $row->id ) );
has( $asks( 14 ), Ask::panel(), 'cancelling asks' );
same( array(), $queued() );
Ask::answer( $key(), true );
same( $every( 'off' ), $queued(), 'cancelled' );
$clear();
EventList::act( 'restore', $row->id );
has( $asks( 14 ), Ask::panel(), 'restoring asks' );
Ask::answer( $key(), true );
same( $every( 'changed' ), $queued(), 'restored' );
$clear();

// Cancelled then put back before Send: "changed".
EventList::act( 'cancel', $row->id );
EventList::act( 'restore', $row->id );
Ask::answer( $key(), true );
same( $every( 'changed' ), $queued(), 'back on before Send' );
$clear();

// Two edits before answering ask once, about both.
$other = rsvp( 5, array( 'place' => 'Barn' ) );
wp_update_post( array( 'ID' => $other->event_id, 'post_title' => 'Barn dance' ) );
$them = array( book( $other, 'b1@x.test' )->id, book( $other, 'b2@x.test' )->id );
$edit( array( 'place' => 'Garden' ) );
EventList::act( 'cancel', $other->id );
$html = Ask::panel();
has( $asks( 16 ), $html, 'both' );
has( 'Quiz night', $html );
has( 'Barn dance', $html );
same( 1, substr_count( $html, 'value="ashbev_ask"' ) / 2, 'one question' );
Ask::answer( $key(), true );
same( array_merge( $every( 'changed' ), array( "off:{$them[0]}", "off:{$them[1]}" ) ), $queued(), 'each gets its own' );
$clear();
EventList::act( 'restore', $other->id );
Ask::answer( $key(), false );

// An old form can't answer a newer question.
$edit( array( 'place' => 'Town Hall' ) );
$old = $key();
$edit( array( 'address' => '3 Low St' ) );
same( 0, Ask::answer( $old, true ), 'stale' );
has( $asks( 14 ), Ask::panel(), 'still asking' );

// The question is for that person only.
require_once ABSPATH . 'wp-admin/includes/user.php';
$admin = wp_insert_user( array( 'user_login' => 'admin' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
$sub   = wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$mine  = $key();
wp_set_current_user( $admin );
same( '', Ask::panel(), 'someone else isn\'t asked' );
same( 0, Ask::answer( $mine, true ) );
wp_set_current_user( $sub );
same( '', Ask::panel() );
same( 0, Ask::answer( $mine, true ), 'not without the permission' );
wp_set_current_user( 1 );
same( array(), $queued() );
has( $asks( 14 ), Ask::panel() );

// It lasts a day.
at( '2035-01-09 11:59' );
has( $asks( 14 ), Ask::panel(), 'within a day' );
at( '2035-01-09 12:01' );
same( '', Ask::panel(), 'a day later' );
same( 0, Ask::answer( $mine, true ) );
same( array(), $queued() );
at( '2035-01-08 12:00' );
same( '', Ask::panel(), 'gone for good' );

// The assistant's cancel says how many, and emails nobody.
same(
	array(
		'date'      => $row->id,
		'cancelled' => true,
		'guests'    => 14,
		'emailed'   => false,
	),
	Abilities::cancel( array( 'date' => $row->id ) )
);
same( array(), $queued(), 'the assistant emails nobody' );
has( $asks( 14 ), Ask::panel(), 'the owner is asked' );
Ask::answer( $key(), false );
EventList::act( 'restore', $row->id );
Ask::answer( $key(), false );

// The buttons, as pressed: nonce and redirect.
add_filter(
	'wp_redirect',
	static function ( $to ) {
		throw new RuntimeException( (string) $to );
	},
	0 // Before WP-CLI's own.
);
$press = static function ( array $post ): string {
	$_POST    = $post;
	$_REQUEST = $post;
	try {
		Ask::handle();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
$edit( array( 'place' => 'Hall' ) );
$to = $press( array( 'action' => 'ashbev_ask', 'key' => $key(), 'send' => '1', '_wpnonce' => wp_create_nonce( 'ashbev_ask' ) ) );
has( 'ashbev_said=emailed', $to );
same( $every( 'changed' ), $queued(), 'Send, pressed' );
$clear();

// The one-date form asks too.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET  = array( 'page' => EventForm::PAGE, 'event' => (string) $id, 'date' => (string) $row->id, 'scope' => 'one' );
$form  = array( '_wpnonce' => wp_create_nonce( 'ashbev_event_' . $id ), 'ashbev' => array( 'start_date' => '2035-01-11', 'start_time' => '20:00', 'end_time' => '22:00', 'place' => 'Hall', 'address' => '3 Low St', 'capacity' => '13' ) );
$_POST = $form;
$_REQUEST = $form;
try {
	EventForm::load();
	ok( false, 'saved and went back' );
} catch ( RuntimeException $e ) {
	has( 'ashbev_said=date', $e->getMessage() );
}
same( '2035-01-11 20:00', rows( $id )[0]->start_local );
has( $asks( 14 ), Ask::panel(), 'the date form asks' );
$to = $press( array( 'action' => 'ashbev_ask', 'key' => $key(), '_wpnonce' => wp_create_nonce( 'ashbev_ask' ) ) );
has( 'ashbev_said=quiet', $to );
same( array(), $queued() );
$_POST = $_REQUEST = $_GET = array();

wp_set_current_user( 1 );
wp_delete_user( $admin );
wp_delete_user( $sub );
wp_delete_attachment( $photo, true );
delete_user_option( 1, Ask::META );
wp_clear_scheduled_hook( 'ashbev_mail' );
at( null );
fresh();
done();
