<?php
/**
 * The guest list: numbers, search, adding by hand, removing, checking in, failed emails and the download.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Admin\GuestList;
use Ashbi\Events\Admin\Menu;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Store;
use Ashbi\Events\Mail\Queue;

global $wpdb;
fresh();
$GLOBALS['mail_ok'] = true;
add_filter( 'pre_wp_mail', static fn() => $GLOBALS['mail_ok'] ); // Nothing leaves the machine; false is a failed send.

$who = static fn( string $name, string $email, int $seats = 1, string $answer = '' ): array => array( 'name' => $name, 'email' => $email, 'seats' => $seats, 'answer' => $answer );

// Quiz night: 23 of 40 people in 12 bookings, and 2 waiting.
at( '2035-01-08 12:00' );
$row = rsvp( 40, array( 'question' => 'Any allergies?', 'place' => 'Town Hall' ) ); // 10 January, 7 pm.
wp_update_post( array( 'ID' => $row->event_id, 'post_title' => 'Quiz night' ) );
$zoe   = Booking::request( $row->id, $who( 'Zoë Brontë', 'zoe@x.test', 6, 'Crème brûlée' ) );
$ann   = Booking::request( $row->id, $who( 'Ann Lee', 'ann@x.test', 4 ) );
$ben   = Booking::request( $row->id, $who( 'Ben Ode', 'ben@x.test', 4, '-1+2' ) );
$hyper = Booking::request( $row->id, $who( '=HYPERLINK("http://evil.test","Click")', 'h@x.test' ) );
$solo  = array();
for ( $i = 1; $i <= 8; $i++ ) {
	$solo[ $i ] = Booking::request( $row->id, $who( "Guest $i", "g$i@x.test" ) );
}
// Waiting while there's room happens when sign-ups close; put them in line straight away.
$wait1 = Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'Wes Wait', 'email' => 'wes@x.test', 'seats' => 1, 'status' => 'waiting' ) );
$wait2 = Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'Val Wait', 'email' => 'val@x.test', 'seats' => 1, 'status' => 'waiting' ) );
same( 'booked', $hyper->status );

// Check in and undo.
same( $ann->id, GuestList::act( 'in', $ann->id ), 'check in' );
ok( null !== Store::get( $ann->id )->checked_utc, 'checked in' );
same( $ann->id, GuestList::act( 'in', $ann->id ), 'checking in twice is fine' );
same( $solo[1]->id, GuestList::act( 'in', $solo[1]->id ) );
same( $solo[2]->id, GuestList::act( 'in', $solo[2]->id ) );
same( $solo[2]->id, GuestList::act( 'out', $solo[2]->id ), 'undo' );
same( null, Store::get( $solo[2]->id )->checked_utc, 'undone' );
ok( is_wp_error( GuestList::act( 'in', $wait1->id ) ), 'someone waiting can\'t be checked in' );
ok( is_wp_error( GuestList::act( 'dance', $ann->id ) ), 'only known actions' );
ok( is_wp_error( GuestList::act( 'in', 999999 ) ), 'no such guest' );

// The numbers.
$html = GuestList::html( array( 'date' => $row->id ) );
has( '23 of 40 people, 2 waiting, 5 checked in', $html );
has( 'Quiz night', $html );
has( 'Zoë Brontë', $html );
has( 'Crème brûlée', $html, 'their answer' );
has( '=HYPERLINK(&quot;http://evil.test&quot;,&quot;Click&quot;)', $html, 'escaped' );
same( 14, substr_count( $html, 'class="ashbev-row ashbev-guest' ), 'everyone, once' );
has( 'value="out"', $html, 'Undo for those checked in' );
has( 'Undo', $html );
has( 'value="in"', $html );
has( 'Waiting', $html );
has( 'method="post"', $html );
has( 'name="_wpnonce"', $html );
lacks( 'href="' . esc_url( admin_url( 'admin.php' ) ) . '?do=', $html, 'no action is a link' );

// Without a date: upcoming dates with their numbers.
$all = GuestList::html( array() );
has( 'Quiz night', $all );
has( '23 of 40 people, 2 waiting', $all );
has( 'date=' . $row->id, $all );

// The event list links to the guests.
has( 'Guests (14)', EventList::html( array( 'tab' => '' ) ) );

// Search by name or email.
$found = GuestList::html( array( 'date' => $row->id, 's' => 'zoë' ) );
has( 'Zoë Brontë', $found );
lacks( 'ann@x.test', $found, 'only who matches' );
has( '23 of 40 people, 2 waiting, 5 checked in', $found, 'the numbers are for everyone' );
$found = GuestList::html( array( 'date' => $row->id, 's' => 'g7@x' ) );
has( 'Guest 7', $found );
lacks( 'Zoë', $found );
has( 'Nobody matches', GuestList::html( array( 'date' => $row->id, 's' => 'nobody-here' ) ) );

// The download.
$csv = GuestList::csv( $row->id );
same( "\xEF\xBB\xBF", substr( $csv, 0, 3 ), 'Excel sees UTF-8' );
$lines = array_map( static fn( string $l ): array => str_getcsv( $l, ',', '"', '' ), explode( "\r\n", rtrim( substr( $csv, 3 ), "\r\n" ) ) );
same( array( 'Name', 'Email', 'People', 'Status', 'Checked in', 'Signed up', 'Any allergies?' ), $lines[0], 'the header has the question' );
same( 15, count( $lines ), 'a line each' );
$by = array_column( array_slice( $lines, 1 ), null, 1 );
same( array( 'Zoë Brontë', 'zoe@x.test', '6', 'Coming', '', '2035-01-08 12:00', 'Crème brûlée' ), $by['zoe@x.test'], 'accents intact' );
same( '\'=HYPERLINK("http://evil.test","Click")', $by['h@x.test'][0], 'a formula is only text' );
same( '\'-1+2', $by['ben@x.test'][6], 'so is an answer' );
same( '2035-01-08 12:00', $by['ann@x.test'][4], 'when they came' );
same( 'Waiting', $by['wes@x.test'][3] );

// Removing asks first, then gives the place to whoever's next.
$barn = rsvp( 2 );
wp_update_post( array( 'ID' => $barn->event_id, 'post_title' => 'Barn dance' ) );
$a = book( $barn, 'a@x.test' );
$b = book( $barn, 'b@x.test' );
$w = Booking::request( $barn->id, $who( 'Wanda', 'w@x.test' ), true );
same( 'waiting', $w->status );
$html = GuestList::html( array( 'date' => $barn->id ) );
ok( (bool) preg_match( '~<details[^>]*>\s*<summary[^>]*>Remove.*?Yes, remove.*?</details>~s', $html ), 'remove asks first' );
same( 'booked', Store::get( $a->id )->status, 'showing the list changes nothing' );
same( $a->id, GuestList::act( 'remove', $a->id ) );
same( 'cancelled', Store::get( $a->id )->status, 'removed' );
same( 'booked', Store::get( $w->id )->status, 'the place went to whoever was waiting' );
ok( is_wp_error( GuestList::act( 'remove', $a->id ) ), 'once' );
lacks( 'a@x.test', GuestList::html( array( 'date' => $barn->id ) ), 'off the list' );

// Buttons, as pressed.
add_filter(
	'wp_redirect',
	static function ( $to ) {
		throw new RuntimeException( 'redirect:' . $to );
	},
	0
);
add_filter( 'wp_die_handler', static fn() => static function ( $message ) {
	throw new RuntimeException( 'die:' . ( is_string( $message ) ? $message : 'error' ) );
}, PHP_INT_MAX );
$press = static function ( array $post, int $date ): string {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET                      = array( 'page' => GuestList::PAGE, 'date' => (string) $date );
	$_POST                     = $post;
	$_REQUEST                  = $post;
	try {
		GuestList::load();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
$nonce = static fn(): string => wp_create_nonce( 'ashbev_guests' );

// Add by hand; when it's full, ask.
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( 'Cat Cole', 'c@x.test' ) ), $barn->id );
same( '', $got, 'full: stays on the page' );
same( null, Store::find( $barn->id, 'c@x.test' ), 'not added yet' );
$html = GuestList::html( array( 'date' => $barn->id ) );
has( 'This date is full. Add them anyway?', $html );
has( 'value="c@x.test"', $html, 'what was typed is kept' );
has( 'name="over"', $html );
has( 'Add anyway', $html );
ok( strpos( $html, '">Add</button>' ) < strpos( $html, 'name="over"' ), 'Enter presses plain Add, not Add anyway' );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'over' => '1', 'ashbev' => $who( 'Cat Cole', 'c@x.test' ) ), $barn->id );
has( 'redirect:', $got );
has( 'ashbev_said=added', $got );
same( 'booked', Store::find( $barn->id, 'c@x.test' )->status, 'added anyway' );
same( 'hand', Store::find( $barn->id, 'c@x.test' )->source );
$mails = static fn( int $guest_id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE guest_id = %d", $guest_id ) );
same( 1, $mails( Store::find( $barn->id, 'c@x.test' )->id ), 'emailed their booking' );
// "Email them their booking" is ticked to start with. Untick it, and nobody is emailed, even past "Add anyway".
$html = GuestList::html( array( 'date' => $barn->id ) );
has( 'Email them their booking', $html );
ok( (bool) preg_match( '~<input type="checkbox"[^>]*name="ashbev\[send\]" value="1" checked~', $html ), 'ticked to start with' );
has( '<input type="hidden" name="ashbev[send]" value="0">', $html, 'unticked still says so' );
$quiet = array( 'send' => '0' ) + $who( 'Quinn Quiet', 'q@x.test' );
same( '', $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $quiet ), $barn->id ), 'full: asks' );
$html = GuestList::html( array( 'date' => $barn->id ) );
has( 'Add them anyway?', $html );
ok( (bool) preg_match( '~<input type="checkbox"[^>]*name="ashbev\[send\]" value="1">~', $html ), 'still unticked when asked' );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'over' => '1', 'ashbev' => $quiet ), $barn->id );
has( 'ashbev_said=added_quiet', $got );
$quinn = Store::find( $barn->id, 'q@x.test' );
same( 'booked', $quinn->status ?? '', 'added' );
same( 0, $mails( (int) ( $quinn->id ?? 0 ) ), 'not emailed' );
$_GET = array( 'ashbev_said' => 'added_quiet' );
has( 'Added. We didn&#039;t email them.', Menu::notice(), 'the owner is told' );
// Ticked, as the form sends it.
has( 'ashbev_said=added', $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'over' => '1', 'ashbev' => array( 'send' => '1' ) + $who( 'Tess Told', 't@x.test' ) ), $barn->id ) );
same( 1, $mails( Store::find( $barn->id, 't@x.test' )->id ), 'emailed' );
$press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( '', 'bad' ) ), $barn->id );
$html = GuestList::html( array( 'date' => $barn->id ) );
has( 'Type your name.', $html );
has( 'aria-invalid="true"', $html );
$press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( 'Bea', 'b@x.test' ) ), $barn->id );
has( 'already on the list', GuestList::html( array( 'date' => $barn->id ) ) );

// Pressed buttons need a nonce.
$got = $press( array( 'do' => 'in', 'guest' => (string) $b->id ), $barn->id );
has( 'die:', $got, 'no nonce' );
$got = $press( array( '_wpnonce' => 'forged', 'do' => 'in', 'guest' => (string) $b->id ), $barn->id );
has( 'die:', $got, 'a forged nonce' );
same( null, Store::get( $b->id )->checked_utc );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'in', 'guest' => (string) $b->id ), $barn->id );
has( 'ashbev_said=in', $got );
ok( null !== Store::get( $b->id )->checked_utc, 'checked in, pressed' );
has( 'ashbev_seen=' . $b->id, $got, 'focus comes back to them' );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'out', 'guest' => (string) $b->id ), $barn->id );
has( 'ashbev_said=out', $got );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'remove', 'guest' => (string) $b->id ), $barn->id );
has( 'ashbev_said=removed', $got );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'csv' ), 0 );
has( 'die:', $got, 'no download without a date' );

// An email that didn't send: marked, with Resend.
$GLOBALS['mail_ok'] = false;
$lost               = Booking::add( $barn->id, $who( 'Lou Lost', 'lou@x.test' ), true );
$GLOBALS['mail_ok'] = true;
same( array( $lost->id ), array_keys( Queue::failed( array( $lost->id, $w->id ) ) ) );
$html = GuestList::html( array( 'date' => $barn->id ) );
has( 'Email didn&#039;t send', $html );
has( 'value="again"', $html );
has( 'Resend', $html );
same( 1, substr_count( $html, 'value="again"' ), 'only for them' );
$GLOBALS['mail_ok'] = false;
$no                 = GuestList::act( 'again', $lost->id );
ok( is_wp_error( $no ) && 'not_sent' === $no->get_error_code(), 'still didn\'t send' );
$GLOBALS['mail_ok'] = true;
same( $lost->id, GuestList::act( 'again', $lost->id ), 'resent' );
lacks( 'Email didn&#039;t send', GuestList::html( array( 'date' => $barn->id ) ), 'went' );
ok( is_wp_error( GuestList::act( 'again', $lost->id ) ), 'nothing to resend' );

// Only the latest email counts: a failed one followed by one that went is fine.
$GLOBALS['mail_ok'] = false;
$late               = Booking::add( $barn->id, $who( 'Lee Late', 'lee@x.test' ), true );
$GLOBALS['mail_ok'] = true;
ok( isset( Queue::failed( array( $late->id ) )[ $late->id ] ), 'missed' );
Queue::add( array( $late->id ), 'changed' );
Queue::run();
same( array(), Queue::failed( array( $late->id ) ), 'a later email went' );
lacks( 'Email didn&#039;t send', GuestList::html( array( 'date' => $barn->id ) ) );
wp_clear_scheduled_hook( 'ashbev_mail' );

// An email that's out of date isn't sent: the owner is told.
$GLOBALS['mail_ok'] = false;
$old                = Booking::request( $barn->id, $who( 'Olly', 'olly@x.test' ), true );
$GLOBALS['mail_ok'] = true;
same( 'waiting', $old->status );
Store::update( $old->id, array( 'status' => 'booked' ) ); // "You're on the waiting list" isn't true now.
$no = GuestList::act( 'again', $old->id );
ok( is_wp_error( $no ) && 'not_needed' === $no->get_error_code(), 'not needed' );
lacks( 'Email didn&#039;t send', GuestList::html( array( 'date' => $barn->id ) ) );

// When emails don't send, the owner sees it without opening each date, and can resend them all at once.
same( array(), Queue::unsent(), 'none missed yet' );
same( '', GuestList::unsent(), 'so nothing is said' );
$hall = rsvp( 10 );
wp_update_post( array( 'ID' => $hall->event_id, 'post_title' => 'Hall party' ) );
$GLOBALS['mail_ok'] = false;
$f1                 = Booking::add( $hall->id, $who( 'Fay One', 'f1@x.test' ), false );
$f2                 = Booking::add( $hall->id, $who( 'Fin Two', 'f2@x.test' ), false );
$f3                 = Booking::add( $row->id, $who( 'Flo Three', 'f3@x.test' ), true );
$GLOBALS['mail_ok'] = true;
same( 2, Queue::unsent()[ $hall->id ] ?? 0, 'counted by date' );
same( 1, Queue::unsent()[ $row->id ] ?? 0 );
$note = GuestList::unsent();
has( '3 emails didn&#039;t send.', $note );
has( 'See who', $note );
has( esc_url( Menu::url( GuestList::PAGE ) ) . '"', $note, 'two dates: to the list of dates' );
$all = GuestList::html( array() );
has( '2 emails didn&#039;t send', $all, 'on its row of all dates' );
has( '1 email didn&#039;t send', $all );
$html = GuestList::html( array( 'date' => $hall->id ) );
has( '2 emails didn&#039;t send', $html );
has( 'value="again_all"', $html );
has( 'Resend all that didn&#039;t send', $html );
lacks( 'again_all', GuestList::html( array( 'date' => $barn->id ) ), 'only where some didn\'t send' );
ob_start();
$_GET = array( 'page' => 'ashbev' );
EventList::screen();
GuestList::screen();
$_GET = array();
same( 2, substr_count( ob_get_clean(), '3 emails didn&#039;t send.' ), 'on the Events and Guests screens' );
has( 'die:', $press( array( 'do' => 'again_all' ), $hall->id ), 'resend all needs a nonce' );
same( 2, count( Queue::failed( array( $f1->id, $f2->id ) ) ) );
$got = $press( array( '_wpnonce' => $nonce(), 'do' => 'again_all' ), $hall->id );
has( 'ashbev_said=resent_all', $got );
same( array(), Queue::failed( array( $f1->id, $f2->id ) ), 'on their way again' );
same( 1, count( Queue::failed( array( $f3->id ) ) ), 'another date\'s are left alone' );
Queue::run();
wp_clear_scheduled_hook( 'ashbev_mail' );
same( array( $row->id => 1 ), Queue::unsent(), 'they went' );
$note = GuestList::unsent();
has( '1 email didn&#039;t send.', $note );
has( esc_url( Menu::url( GuestList::PAGE, array( 'date' => $row->id ) ) ), $note, 'one date: straight to it' );
Booking::cancel( $f3->id );
same( array(), Queue::unsent(), 'a cancelled booking needs no email' );

// An Events manager can do it all; a subscriber nothing.
require_once ABSPATH . 'wp-admin/includes/user.php';
$manager = wp_insert_user( array( 'user_login' => 'mgr' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => Access::ROLE ) );
$sub     = wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );

wp_set_current_user( $sub );
ok( is_wp_error( GuestList::act( 'in', $solo[3]->id ) ), 'subscriber: check in' );
ok( is_wp_error( GuestList::act( 'remove', $solo[3]->id ) ), 'subscriber: remove' );
same( 'booked', Store::get( $solo[3]->id )->status );
same( null, Store::get( $solo[3]->id )->checked_utc );
same( '', GuestList::html( array( 'date' => $row->id ) ), 'subscriber: sees nobody' );
$GLOBALS['mail_ok'] = false;
wp_set_current_user( 1 );
Booking::add( $row->id, $who( 'Sid Lost', 'sid@x.test' ), true );
wp_set_current_user( $sub );
$GLOBALS['mail_ok'] = true;
same( '', GuestList::unsent(), 'subscriber: isn\'t told about emails' );
has( 'die:', $press( array( '_wpnonce' => $nonce(), 'do' => 'in', 'guest' => (string) $solo[3]->id ), $row->id ), 'subscriber: pressed' );
has( 'die:', $press( array( '_wpnonce' => $nonce(), 'do' => 'csv' ), $row->id ), 'subscriber: download' );
has( 'die:', $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( 'Sly', 'sly@x.test' ) ), $row->id ), 'subscriber: add' );
same( null, Store::find( $row->id, 'sly@x.test' ) );
same( null, Store::get( $solo[3]->id )->checked_utc );

wp_set_current_user( $manager );
same( $solo[3]->id, GuestList::act( 'in', $solo[3]->id ), 'manager: check in' );
same( $solo[3]->id, GuestList::act( 'out', $solo[3]->id ), 'manager: undo' );
has( 'Zoë Brontë', GuestList::html( array( 'date' => $row->id ) ), 'manager: sees the list' );
has( 'ashbev_said=added', $press( array( '_wpnonce' => $nonce(), 'do' => 'add', 'ashbev' => $who( 'Mo', 'mo@x.test' ) ), $row->id ), 'manager: add' );
same( $solo[4]->id, GuestList::act( 'remove', $solo[4]->id ), 'manager: remove' );
$GLOBALS['mail_ok'] = false;
$m                  = Booking::add( $row->id, $who( 'Mia', 'mia@x.test' ) );
$GLOBALS['mail_ok'] = true;
same( $m->id, GuestList::act( 'again', $m->id ), 'manager: resend' );
has( 'mo@x.test', GuestList::csv( $row->id ), 'manager: download' );

wp_set_current_user( 1 );
wp_delete_user( $manager );
wp_delete_user( $sub );
$_POST = $_REQUEST = $_GET = array();
wp_clear_scheduled_hook( 'ashbev_mail' );
at( null );
fresh();
done();
