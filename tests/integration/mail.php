<?php
/**
 * Emails: booked, waiting, a place, reminders, changes and cancellations.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\Settings;
use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\SignUp;
use Ashbi\Events\Guests\Store;
use Ashbi\Events\Mail\Message;
use Ashbi\Events\Mail\Queue;
use Ashbi\Events\Mail\Reminders;

global $wpdb;
fresh();
delete_option( 'ashbev_emails' );
delete_option( 'ashbev_remind' );
wp_clear_scheduled_hook( 'ashbev_mail' );

// Catch every email. $fail decides which tries break, counting from 1.
$sent  = array();
$tries = 0;
$fail  = static fn( int $try ): bool => false;
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) use ( &$sent, &$tries, &$fail ) {
		if ( $fail( ++$tries ) ) {
			return false;
		}
		$files = array();
		foreach ( (array) $atts['attachments'] as $path ) {
			$files[ basename( $path ) ] = (string) file_get_contents( $path );
		}
		$sent[] = $atts + array( 'files' => $files );
		return true;
	},
	10,
	2
);
$state = static fn( int $guest_id ): array => $wpdb->get_col( $wpdb->prepare( "SELECT state FROM {$wpdb->prefix}ashbev_mail WHERE guest_id = %d ORDER BY id", $guest_id ) );
$uid   = static fn( string $ics ): string => preg_match( '/^UID:(.+)$/m', $ics, $m ) ? trim( $m[1] ) : '';
$guest = static fn( object $row, string $email, string $name = 'Sam' ): object => Store::add(
	array(
		'date_id'   => $row->id,
		'event_id'  => $row->event_id,
		'name'      => $name,
		'email'     => $email,
		'status'    => 'booked',
		'place_utc' => Store::utc(),
	)
);

// Booking sends one email, in the same visit.
$row = rsvp( 2, array( 'place' => 'Town Hall', 'address' => '1 Main St' ) );
wp_update_post( array( 'ID' => $row->event_id, 'post_title' => 'Quiz night' ) );
$first = book( $row, 'a@x.test', 2 );
same( 1, count( $sent ), 'one email, at once' );
$mail = $sent[0];
same( 'a@x.test', $mail['to'] );
has( 'Quiz night', $mail['subject'] );
has( 'Quiz night', $mail['message'] );
has( esc_html( Details::when( $row ) ), $mail['message'], 'when' );
has( 'Town Hall, 1 Main St', $mail['message'], 'where' );
has( '2 people', $mail['message'] );
has( esc_url( BookingPage::url( $first ) ), $mail['message'], 'their private link' );
has( 'text/html', implode( "\n", (array) $mail['headers'] ) );
same( array( 'event.ics' ), array_keys( $mail['files'] ) );
has( 'STATUS:CONFIRMED', $mail['files']['event.ics'] );
same( Feed::item( $row )['uid'], $uid( $mail['files']['event.ics'] ), 'the same event as the feed' );
same( array( 'sent' ), $state( $first->id ) );
$path = (array) $mail['attachments'];
ok( ! file_exists( (string) reset( $path ) ), 'the file is tidied away' );

// Waiting has no file.
$wait = Booking::request( $row->id, array( 'name' => 'Wes', 'email' => 'w@x.test', 'seats' => 1 ), true );
same( 'waiting', $wait->status );
same( 2, count( $sent ) );
has( 'waiting list', $sent[1]['subject'] );
same( array(), $sent[1]['files'], 'no file while waiting' );

// Signing up twice sends the first link again.
SignUp::answer( array( 'ashbev' => array( 'date' => (string) $row->id, 'name' => 'Sam', 'email' => 'A@x.test', 'seats' => '1' ) ), '10.9.9.9' );
same( 3, count( $sent ), 'sent again' );
same( 'a@x.test', $sent[2]['to'] );
has( esc_url( BookingPage::url( $first ) ), $sent[2]['message'] );

// A place opens up.
Booking::cancel( $first->id );
same( 4, count( $sent ), 'cancelling sends nothing; the place does' );
same( 'w@x.test', $sent[3]['to'] );
has( 'place', $sent[3]['subject'] );
same( array( 'event.ics' ), array_keys( $sent[3]['files'] ) );

// The date is off: bulk, so it waits for the queue.
$sent = array();
Dates::set_status( $row->id, 'cancelled' );
Queue::add( array( $wait->id ), 'off' );
same( array(), $sent, 'waits its turn' );
ok( (bool) wp_next_scheduled( 'ashbev_mail' ), 'the queue will run' );
same( 1, Queue::run() );
has( 'STATUS:CANCELLED', $sent[0]['files']['event.ics'] );
same( $uid( (string) Feed::answer( (string) $row->id ) ), $uid( $sent[0]['files']['event.ics'] ), 'the same UID as the feed' );
has( 'cancelled', strtolower( $sent[0]['subject'] ) );
same( null, Message::make( Store::get( $wait->id ), 'changed' ), 'not "changed" when it\'s off' );
same( null, Message::make( Store::get( $first->id ), 'booked' ), 'nothing for a cancelled booking' );

// 45 queued: 20 at a time.
fresh();
wp_clear_scheduled_hook( 'ashbev_mail' );
$sent = array();
$row  = rsvp( 0 );
$ids  = array();
for ( $i = 1; $i <= 45; $i++ ) {
	$ids[] = $guest( $row, "g$i@x.test" )->id;
}
Queue::add( $ids, 'changed' );
same( array(), $sent, 'bulk waits for the queue' );
ok( (bool) wp_next_scheduled( 'ashbev_mail' ), 'scheduled' );
wp_clear_scheduled_hook( 'ashbev_mail' );
same( 20, Queue::run() );
ok( wp_next_scheduled( 'ashbev_mail' ) >= time() + 50, 'again in a minute' );
same( 20, Queue::run() );
same( 5, Queue::run() );
wp_clear_scheduled_hook( 'ashbev_mail' );
same( 0, Queue::run() );
same( false, wp_next_scheduled( 'ashbev_mail' ), 'stops when there are none' );
same( 45, count( $sent ) );
same( 45, count( array_unique( array_column( $sent, 'to' ) ) ) );
has( 'Change', $sent[0]['subject'] );

// The site's email breaks on the 10th.
$sent  = array();
$tries = 0;
$fail  = static fn( int $try ): bool => 10 === $try;
Queue::add( $ids, 'changed' );
Queue::run();
Queue::run();
Queue::run();
same( 44, count( $sent ), '44 sent' );
same( 44, count( array_unique( array_column( $sent, 'to' ) ) ), 'nobody twice' );
$missed = Queue::failed( $ids );
same( 1, count( $missed ), 'the owner sees who missed out' );
same( $ids[9], array_keys( $missed )[0] );
same( 0, Queue::run(), 'not tried again by itself' );
$fail = static fn( int $try ): bool => false;
ok( Queue::again( reset( $missed ) ), 'send again' );
same( 45, count( $sent ) );
same( "g10@x.test", $sent[44]['to'] );
same( array(), Queue::failed( $ids ) );
ok( ! Queue::again( reset( $missed ) ), 'once is enough' );

// A run that dies mid-send.
$sent = array();
Queue::add( array( $ids[0] ), 'changed' );
elsewhere( 'add_filter( "pre_wp_mail", static function () { exit; } ); Ashbi\Events\Mail\Queue::run();' )();
same( 'sending', array_slice( $state( $ids[0] ), -1 )[0], 'stuck' );
same( 0, Queue::run() );
at( gmdate( 'Y-m-d H:i:s', time() + 11 * MINUTE_IN_SECONDS ) );
same( 0, Queue::run() );
at( null );
same( 'failed', array_slice( $state( $ids[0] ), -1 )[0], 'failed after 10 minutes' );
same( array(), $sent, 'not sent again by itself' );
ok( isset( Queue::failed( $ids )[ $ids[0] ] ), 'shows as missed' );

// A bulk run that dies mid-batch: WordPress already took its job off the schedule.
$sent = array();
Queue::add( $ids, 'changed' );
wp_clear_scheduled_hook( 'ashbev_mail' );
elsewhere( '$n = 0; add_filter( "pre_wp_mail", static function () use ( &$n ) { if ( 3 === ++$n ) { exit; } return true; } ); Ashbi\Events\Mail\Queue::run();' )();
wp_cache_flush();
ok( (bool) wp_next_scheduled( 'ashbev_mail' ), 'the rest are still on the schedule' );
while ( Queue::run() ) {
	continue;
}
same( 42, count( $sent ), 'the rest go out' );
same( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE state = 'sending'" ), 'one stuck' );
same( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE state = 'queued'" ), 'none left waiting' );
wp_clear_scheduled_hook( 'ashbev_mail' );
Reminders::run(); // The hourly job notices.
ok( (bool) wp_next_scheduled( 'ashbev_mail' ), 'something stuck: the queue runs again' );
at( gmdate( 'Y-m-d H:i:s', time() + 11 * MINUTE_IN_SECONDS ) );
Queue::run();
at( null );
same( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE state = 'sending'" ), 'not stuck for ever' );
same( array( $ids[2] ), array_keys( Queue::failed( $ids ) ), 'the stuck one shows as missed; the earlier one doesn\'t, as a later email to them went' );
wp_clear_scheduled_hook( 'ashbev_mail' );
Reminders::run();
same( false, wp_next_scheduled( 'ashbev_mail' ), 'nothing to do, nothing scheduled' );
// A single email whose visit died before it was sent.
Queue::add( array( $ids[1] ), 'changed' );
wp_clear_scheduled_hook( 'ashbev_mail' );
Reminders::run();
ok( (bool) wp_next_scheduled( 'ashbev_mail' ), 'a queued one is picked up' );
Queue::run();
wp_clear_scheduled_hook( 'ashbev_mail' );

// Two runs at once.
Queue::add( $ids, 'changed' );
$code = 'wp_cache_flush(); $to = array(); add_filter( "pre_wp_mail", static function ( $s, $a ) use ( &$to ) { $to[] = $a["to"]; usleep( 20000 ); return true; }, 10, 2 ); Ashbi\Events\Mail\Queue::run( 45 ); echo "\n" . wp_json_encode( $to );';
$runs = array( elsewhere( $code ), elsewhere( $code ) );
$all  = array();
foreach ( $runs as $run ) {
	$out = trim( $run() );
	$all = array_merge( $all, (array) json_decode( substr( $out, (int) strrpos( "\n" . $out, "\n" ) ), true ) );
}
same( 45, count( $all ), 'everyone' );
same( 45, count( array_unique( $all ) ), 'nobody twice, from two processes' );

// Reminders.
fresh();
$sent = array();
at( '2030-01-08 12:00' );
$id  = event( array( 'start' => '2030-01-11 11:00', 'end' => '2030-01-11 12:00', 'join' => 'rsvp', 'capacity' => 2 ) );
$row = rows( $id )[0];
$a   = book( $row, 'a@x.test' );
$c   = book( $row, 'c@x.test' );
$b   = Booking::request( $row->id, array( 'name' => 'B', 'email' => 'b@x.test', 'seats' => 2 ), true );
Booking::cancel( $c->id );
same( 'waiting', Store::get( $b->id )->status );
at( '2030-01-09 13:00' );
$d = book( $row, 'd@x.test' );
same( 'booked', $d->status );
$off = event( array( 'start' => '2030-01-11 11:00', 'end' => '2030-01-11 12:00', 'join' => 'rsvp', 'capacity' => 5 ) );
at( '2030-01-08 12:00' );
$e = book( rows( $off )[0], 'e@x.test' );
wp_update_post( array( 'ID' => $off, 'post_status' => 'draft' ) );
$sent     = array();
$reminded = static function () use ( &$sent ): array {
	$sent = array();
	Reminders::run();
	while ( Queue::run() ) {
		continue;
	}
	$to = array_column( $sent, 'to' );
	sort( $to );
	return $to;
};
at( '2030-01-10 10:00' );
same( array(), $reminded(), 'not at 25 hours' );
at( '2030-01-10 12:00' );
$got = $reminded();
same( array( 'a@x.test' ), $got, 'at 23 hours; not waiting, cancelled, just booked or a draft' );
has( 'Tomorrow', $sent ? $sent[0]['subject'] : '' );
same( array(), $reminded(), 'once' );
same( 1, count( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}ashbev_mail WHERE guest_id = %d AND kind = 'reminder'", $a->id ) ) ) );
Dates::edit_date( $row->id, array( 'start' => '2030-01-12 11:00', 'end' => '2030-01-12 12:00' ) );
at( '2030-01-11 12:00' );
same( array( 'a@x.test', 'd@x.test' ), $reminded(), 'again when the date moves to another day' );
Dates::edit_date( $row->id, array( 'start' => '2030-01-13 11:00', 'end' => '2030-01-13 12:00' ) );
at( '2030-01-12 12:00' );
update_option( 'ashbev_remind', 'no' );
same( array(), $reminded(), 'the setting is off' );
update_option( 'ashbev_remind', 'yes' );
// Queued, then cancelled before it went.
$sent = array();
Reminders::run();
Booking::cancel( $d->id );
while ( Queue::run() ) {
	continue;
}
same( array( 'a@x.test' ), array_column( $sent, 'to' ), 'not to someone who cancelled since' );
same( null, Message::make( Store::get( $d->id ), 'reminder' ) );
same( null, Message::make( Store::get( $b->id ), 'reminder' ), 'none while waiting' );
same( null, Message::make( $e, 'reminder' ), 'none for a draft' );
same( 'yes', get_option( 'ashbev_remind', 'yes' ) );
// If the reminder can't be queued, it isn't lost.
Dates::edit_date( $row->id, array( 'start' => '2030-01-14 11:00', 'end' => '2030-01-14 12:00' ) );
at( '2030-01-13 12:00' );
$break = static fn( $query ) => str_starts_with( $query, "INSERT INTO {$wpdb->prefix}ashbev_mail" ) ? 'INSERT INTO no_such_table_ashbev VALUES (1)' : $query;
add_filter( 'query', $break );
$quiet = $wpdb->suppress_errors( true );
Reminders::run();
$wpdb->suppress_errors( $quiet );
remove_filter( 'query', $break );
ok( '2030-01-14' !== substr( Store::get( $a->id )->reminded_for, 0, 10 ), 'not marked as reminded' );
same( array( 'a@x.test' ), $reminded(), 'sent next time' );
ok( (bool) has_action( 'ashbev_remind', array( Reminders::class, 'run' ) ), 'hourly' );
at( null );

// Own wording.
fresh();
$sent = array();
$row  = rsvp( 0, array( 'place' => 'Hall' ) );
wp_update_post( array( 'ID' => $row->event_id, 'post_title' => 'Quiz night' ) );
update_option(
	'ashbev_emails',
	array(
		'reply_to' => 'owner@x.test',
		'booked'   => array(
			'subject' => 'Hi {name}: {event}',
			'message' => "<b>Bold</b> {name} / {event} / {when} / {place} / {people} / {link} / {site}\n\nBye",
		),
	)
);
$g    = book( $row, 'o@x.test', 3 );
$mail = $sent[0];
same( 'Hi Sam: Quiz night', $mail['subject'] );
has( '&lt;b&gt;Bold&lt;/b&gt; Sam / Quiz night / ' . esc_html( Details::when( $row ) ) . ' / Hall / 3 people / ' . esc_html( BookingPage::url( $g ) ) . ' / ' . esc_html( get_option( 'blogname' ) ), $mail['message'] );
lacks( '<b>Bold', $mail['message'] );
has( '>Bye</p>', $mail['message'], 'paragraphs' );
has( 'See your booking', $mail['message'], 'the button is always there' );
has( 'href="' . esc_url( BookingPage::url( $g ) ) . '"', $mail['message'] );
has( '>When<', $mail['message'], 'the details are always there' );
has( 'Reply-To: owner@x.test', implode( "\n", (array) $mail['headers'] ) );
$accent = sanitize_hex_color( (string) ( get_option( 'ashbev_style', array() )['accent'] ?? '' ) );
has( $accent ? $accent : '#2457ff', $mail['message'], 'the site\'s accent colour' );
update_option( 'ashbev_emails', array( 'booked' => array( 'subject' => '', 'message' => '' ) ) );
$mail = Message::make( $g, 'booked' );
same( 'You\'re in: Quiz night', $mail['subject'], 'blank means ours' );
lacks( 'Bold', $mail['html'] );
// A name with a line break.
update_option( 'ashbev_emails', array( 'booked' => array( 'subject' => '{name} is in', 'message' => '' ) ) );
$zed  = $guest( $row, 'z@x.test', "Zed\r\nBcc: evil@x.test" );
$sent = array();
Queue::add( array( $zed->id ), 'booked' );
Queue::run();
$mail = $sent[0];
same( 'z@x.test', $mail['to'] );
ok( ! preg_match( '/[\r\n]/', $mail['subject'] ), 'one line' );
lacks( 'evil', implode( "\n", (array) $mail['headers'] ), 'no header from a name' );
delete_option( 'ashbev_emails' );

// Settings.
Settings::add();
$html = Settings::emails();
foreach ( array( 'booked', 'waiting', 'place', 'reminder', 'changed', 'off' ) as $kind ) {
	has( "name=\"ashbev_emails[$kind][subject]\"", $html );
	has( "name=\"ashbev_emails[$kind][message]\"", $html );
}
has( 'Replies go to', $html );
has( 'name="ashbev_emails[reply_to]"', $html );
has( 'name="ashbev_remind"', $html );
has( 'checked', substr( $html, (int) strpos( $html, 'name="ashbev_remind"' ) - 80, 200 ), 'reminders on by default' );
has( '{name}', $html, 'says what can be filled in' );
$set = get_registered_settings();
same( 'ashbev_settings', $set['ashbev_emails']['group'] ?? '' );
same( 'ashbev_settings', $set['ashbev_remind']['group'] ?? '' );
same( 'no', Settings::clean_remind( null ), 'unticked' );
same( 'yes', Settings::clean_remind( '1' ) );
$clean = Settings::clean_emails(
	array(
		'reply_to' => "x@x.test\r\nBcc: evil@x.test",
		'booked'   => array( 'subject' => "Hi\r\nBcc: evil@x.test", 'message' => '<b>x</b>' ),
		'nope'     => array( 'subject' => 'x' ),
	)
);
same( '', $clean['reply_to'], 'not an email' );
ok( ! preg_match( '/[\r\n]/', $clean['booked']['subject'] ), 'a subject is one line' );
same( '<b>x</b>', $clean['booked']['message'], 'kept as typed, escaped when sent' );
ok( ! isset( $clean['nope'] ), 'only our kinds' );
same( 'owner@x.test', Settings::clean_emails( array( 'reply_to' => ' owner@x.test ' ) )['reply_to'] );
same( 'manage_options', apply_filters( 'option_page_capability_ashbev_settings', 'manage_options' ), 'only admins save' );
$editor = wp_insert_user( array( 'user_login' => 'mail_editor_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$editor = get_user_by( 'id', $editor );
$editor->add_role( 'ashbev_manager' );
wp_set_current_user( $editor->ID );
ok( ! current_user_can( 'manage_options' ), 'an events manager can\'t' );
wp_set_current_user( 1 );
wp_delete_user( $editor->ID );

done();
