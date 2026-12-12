<?php
/**
 * Guests' privacy: WordPress's export and erase tools, deleting old guests, and the privacy-policy words.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\Settings;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Privacy;
use Ashbi\Events\Guests\Store;
use Ashbi\Events\Install;
use Ashbi\Events\Tickets;

global $wpdb;
fresh();
delete_option( Privacy::OPTION );
wp_unschedule_hook( Privacy::HOOK );
add_filter( 'pre_wp_mail', '__return_true' ); // Booked emails go at once; none leave the machine.
$mail  = static fn( int $guest_id ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE guest_id = %d", $guest_id ) );
$kinds = static fn( int $guest_id ): array => $wpdb->get_col( $wpdb->prepare( "SELECT kind FROM {$wpdb->prefix}ashbev_mail WHERE guest_id = %d ORDER BY id", $guest_id ) );
$add   = static fn( object $row, string $email, string $status = 'booked' ): object => Store::add(
	array(
		'date_id'   => $row->id,
		'event_id'  => $row->event_id,
		'name'      => 'Pat',
		'email'     => $email,
		'status'    => $status,
		'place_utc' => Store::utc(),
	)
);

// WordPress knows about both tools.
$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
ok( isset( $exporters['ashbi-events'], $erasers['ashbi-events'] ), 'export and erase are registered' );
$export = $exporters['ashbi-events']['callback'];
$erase  = $erasers['ashbi-events']['callback'];

// Export: every booking for an email, whatever its state, and nobody else's.
$row   = rsvp( 2 );
$other = rsvp( 5 );
$third = rsvp( 3 );
$mine  = book( $row, 'a@x.test', 2 );
$wait  = Booking::request( $row->id, array( 'name' => 'Wren', 'email' => 'w@x.test', 'seats' => 1 ), true );
same( 'waiting', $wait->status );
book( $other, 'a@x.test' );
$theirs = book( $other, 'z@x.test' );
$gone   = Booking::request( $third->id, array( 'name' => 'Sam', 'email' => 'a@x.test', 'seats' => 1, 'answer' => 'No nuts, please' ) );
Booking::cancel( $gone->id );
$out = $export( 'A@X.test', 1 );
same( true, $out['done'] );
same( 3, count( $out['data'] ), 'three bookings, cancelled too' );
same( 'ashbev-bookings', $out['data'][0]['group_id'] );
ok( '' !== $out['data'][0]['group_label'], 'a group label' );
$flat = wp_json_encode( $out['data'] );
has( 'a@x.test', $flat );
has( 'No nuts, please', $flat, 'their answer' );
has( 'Cancelled', $flat );
lacks( 'z@x.test', $flat, 'nobody else' );
lacks( $mine->token, $flat, 'no private link' );
$names = array_column( $out['data'][0]['data'], 'name' );
foreach ( array( 'Event', 'Date', 'Name', 'Email', 'People' ) as $name ) {
	ok( in_array( $name, $names, true ), "export has $name" );
}
same( array(), $export( 'nobody@x.test', 1 )['data'] );
same( true, $export( 'nobody@x.test', 1 )['done'] );

// Paged: a hundred at a time.
for ( $i = 0; $i < Privacy::PAGE + 1; $i++ ) {
	$add( $other, 'many@x.test', 'cancelled' );
}
$one = $export( 'many@x.test', 1 );
same( array( Privacy::PAGE, false ), array( count( $one['data'] ), $one['done'] ) );
$two = $export( 'many@x.test', 2 );
same( array( 1, true ), array( count( $two['data'] ), $two['done'] ) );
same( array(), array_intersect( array_column( $one['data'], 'item_id' ), array_column( $two['data'], 'item_id' ) ), 'no booking twice' );

// Erase: their bookings and emails go, and their places go to whoever's next.
ok( $mail( $mine->id ) > 0, 'they had an email' );
$out = $erase( 'a@x.test', 1 );
same( array( true, false, true ), array( $out['items_removed'], $out['items_retained'], $out['done'] ) );
same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Store::table() . ' WHERE email = %s', 'a@x.test' ) ) );
same( 0, $mail( $mine->id ), 'their emails go too' );
same( 'booked', Store::get( $wait->id )->status, 'the line moves up' );
same( array( 'waiting', 'place' ), $kinds( $wait->id ), 'and hears about it' );
same( 'booked', Store::get( $theirs->id )->status, 'nobody else is touched' );
same( array( false, false, true ), array_values( array_intersect_key( $erase( 'a@x.test', 1 ), array_flip( array( 'items_removed', 'items_retained', 'done' ) ) ) ), 'nothing left' );

// Paged too: WordPress asks again until it's done.
$page = 1;
do {
	$out = $erase( 'many@x.test', $page++ );
} while ( ! $out['done'] && $page < 5 );
same( 3, $page, 'two pages' );
same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Store::table() . ' WHERE email = %s', 'many@x.test' ) ) );

// A booking whose date is gone is still erased.
$lost = $add( (object) array( 'id' => 999999, 'event_id' => $other->event_id ), 'lost@x.test' );
same( true, $erase( 'lost@x.test', 1 )['items_removed'] );
same( null, Store::get( $lost->id ) );

// Erasing gives a seat out only once, even with sign-ups at the same time.
for ( $round = 0; $round < 2; $round++ ) {
	$one = rsvp( 1 );
	book( $one, 'e@x.test' );
	Booking::request( $one->id, array( 'name' => 'Next', 'email' => 'n@x.test', 'seats' => 1 ), true );
	$go = array( elsewhere( "\$e = apply_filters( 'wp_privacy_personal_data_erasers', array() )['ashbi-events']['callback']( 'e@x.test', 1 ); echo \$e['items_removed'] ? 'erased' : 'kept';" ) );
	for ( $i = 0; $i < 3; $i++ ) {
		$go[] = elsewhere( "\$g = Ashbi\\Events\\Guests\\Booking::request( {$one->id}, array( 'name' => 'S', 'email' => 'q{$i}@x.test', 'seats' => 1 ), true ); echo is_wp_error( \$g ) ? 'no' : \$g->status;" );
	}
	$said = array_map( static fn( $wait ) => $wait(), $go );
	same( 'erased', $said[0] );
	same( 1, (int) Store::seats( array( $one->id ) )[ $one->id ]['booked'], 'one seat, one person' );
}

// Old guests: deleted 12 months after their date ends, with their emails.
fresh();
at( '2030-01-01 09:00' );
$event = event( array( 'start' => '2030-01-10 10:00', 'end' => '2030-01-10 12:00', 'join' => 'rsvp', 'capacity' => 50 ) );
$later = event( array( 'start' => '2030-06-10 10:00', 'end' => '2030-06-10 12:00', 'join' => 'rsvp', 'capacity' => 50 ) );
$old   = book( rows( $event )[0], 'old@x.test' );
$new   = book( rows( $later )[0], 'new@x.test' );
ok( $mail( $old->id ) > 0, 'an email to go with it' );
same( '12', Privacy::months(), '12 months unless the owner changes it' );
at( '2031-01-10 11:00' ); // A year after it started, but not after it ended.
same( 0, Privacy::tidy() );
ok( null !== Store::get( $old->id ), 'kept until a year after the end' );
at( '2031-01-10 12:01' );
same( 1, Privacy::tidy() );
same( null, Store::get( $old->id ), 'deleted' );
same( 0, $mail( $old->id ), 'emails too' );
ok( null !== Store::get( $new->id ), 'a later one stays' );

// The owner's choice.
update_option( Privacy::OPTION, 'keep' );
at( '2040-01-01 00:00' );
same( 0, Privacy::tidy(), '"Keep them" keeps them' );
ok( null !== Store::get( $new->id ), 'still here' );
update_option( Privacy::OPTION, '1' );
at( '2030-07-10 11:59' );
same( 0, Privacy::tidy() );
at( '2030-07-10 12:01' );
same( 1, Privacy::tidy(), 'one month' );

// In batches. What's left goes in the next run, which comes soon.
$row = rows( $later )[0];
for ( $i = 0; $i < 5; $i++ ) {
	$add( $row, "b$i@x.test" );
}
wp_unschedule_hook( Privacy::HOOK );
same( 4, Privacy::tidy( 2, 2 ), 'two batches of two' );
ok( (bool) wp_next_scheduled( Privacy::HOOK, array( 'more' ) ), 'the rest soon' );
same( 1, Privacy::tidy( 2, 2 ) );
same( 0, (int) Store::seats( array( $row->id ) )[ $row->id ]['bookings'] );
delete_option( Privacy::OPTION );
at( null );

// Every day, even while the rest is waiting.
delete_option( 'ashbev_version' );
Install::maybe_upgrade();
same( 'daily', wp_get_schedule( Privacy::HOOK ) );
ok( (bool) has_action( Privacy::HOOK ), 'something listens' );

// Calendar files left behind by a send that died: the daily job removes ours, once they're an hour old, and nothing else.
$tmp    = trailingslashit( get_temp_dir() );
$leave  = static function ( string $name, int $age, string $file = 'event.ics' ) use ( $tmp ): string {
	$dir = $tmp . $name;
	wp_mkdir_p( $dir );
	file_put_contents( "$dir/$file", 'BEGIN:VCALENDAR' );
	touch( "$dir/$file", time() - $age );
	touch( $dir, time() - $age );
	return $dir;
};
$old    = $leave( 'ashbev-' . bin2hex( random_bytes( 8 ) ), 2 * HOUR_IN_SECONDS );
$young  = $leave( 'ashbev-' . bin2hex( random_bytes( 8 ) ), 10 * MINUTE_IN_SECONDS );
$theirs = $leave( 'other-' . bin2hex( random_bytes( 8 ) ), 2 * HOUR_IN_SECONDS );
$like   = $leave( 'ashbev-notours', 2 * HOUR_IN_SECONDS );
$more   = $leave( 'ashbev-' . bin2hex( random_bytes( 8 ) ), 2 * HOUR_IN_SECONDS, 'notes.txt' );
Privacy::cron();
ok( ! file_exists( $old ), 'an old one of ours goes' );
ok( file_exists( "$young/event.ics" ), 'one being sent now stays' );
ok( file_exists( "$theirs/event.ics" ), 'someone else\'s stays' );
ok( file_exists( "$like/event.ics" ), 'only our exact names' );
ok( file_exists( "$more/notes.txt" ), 'only our own file' );
foreach ( array( $young, $theirs, $like, $more ) as $dir ) {
	array_map( 'unlink', glob( "$dir/*" ) );
	rmdir( $dir );
}
// A host that hides the temp folder (open_basedir) makes glob() answer false: the daily job still runs.
$hidden = elsewhere( "get_temp_dir(); ini_set( 'open_basedir', ABSPATH ); echo Ashbi\\Events\\Mail\\Queue::leftovers();" );
same( '0', trim( $hidden() ), 'a hidden temp folder is skipped, not an error' );
// The emails' calendar files are named so they can be found.
$sent = array();
add_filter(
	'pre_wp_mail',
	static function ( $short, array $atts ) use ( &$sent ) {
		$sent = array_merge( $sent, (array) $atts['attachments'] );
		return true;
	},
	5,
	2
);
fresh();
book( rsvp( 10 ), 'ics@x.test' );
ok( (bool) $sent, 'a calendar file went' );
foreach ( $sent as $path ) {
	ok( (bool) preg_match( '~^' . preg_quote( $tmp, '~' ) . 'ashbev-[0-9a-f]{16}/event\.ics$~', $path ), 'ours, by name' );
	ok( ! file_exists( $path ), 'and gone once sent' );
}

// Ticket buyers, straight in the tables (with or without WooCommerce): the export has their tickets and order number,
// erasing takes their tickets and leaves the order to WooCommerce, and the clean-up takes tickets with their guests.
fresh();
at( '2035-01-08 12:00' );
$gala  = event(
	array(
		'start'    => '2035-01-10 19:00',
		'end'      => '2035-01-10 21:00',
		'join'     => 'tickets',
		'capacity' => 10,
		'tickets'  => array(
			array( 'id' => 'a1b2c3d4', 'name' => 'Adult', 'price' => '10', 'limit' => 0 ),
			array( 'id' => 'b2c3d4e5', 'name' => 'Child', 'price' => '5', 'limit' => 0 ),
		),
	),
	array( 'post_title' => 'Gala' )
);
$grow  = rows( $gala )[0];
$buyer = Store::add( array( 'date_id' => $grow->id, 'event_id' => $gala, 'name' => 'Tia', 'email' => 'tix@x.test', 'seats' => 3, 'status' => 'booked', 'source' => 'order', 'order_id' => 987654, 'place_utc' => Store::utc() ) );
$sold  = array_merge( Tickets\Store::add( $buyer->id, 987654, 1, $grow->id, 'a1b2c3d4', 2, 'valid' ), Tickets\Store::add( $buyer->id, 987654, 2, $grow->id, 'b2c3d4e5', 1, 'valid' ) );
$waits = Store::add( array( 'date_id' => $grow->id, 'event_id' => $gala, 'name' => 'Tia', 'email' => 'tix@x.test', 'seats' => 1, 'status' => 'held', 'source' => 'order', 'order_id' => 987655, 'until_utc' => '2035-01-08 13:00:00' ) );
$held  = Tickets\Store::add( $waits->id, 987655, 3, $grow->id, 'b2c3d4e5', 1 );
$out   = $export( 'tix@x.test', 1 );
same( 2, count( $out['data'] ) );
$flat  = wp_json_encode( $out['data'] );
$names = array_column( $out['data'][0]['data'], 'name' );
ok( in_array( 'Order', $names, true ) && in_array( 'Tickets', $names, true ), 'export has Order and Tickets' );
has( '#987654', $flat, 'the order number' );
has( '2 Adult, 1 Child', $flat, 'what they bought' );
has( '#987655', $flat );
has( 'Waiting for payment', $flat );
foreach ( array_map( array( Tickets\Store::class, 'get' ), $sold ) as $ticket ) {
	lacks( $ticket->token, $flat, 'no ticket\'s private link' );
}
$out = $erase( 'tix@x.test', 1 );
same( array( true, false, true ), array( $out['items_removed'], $out['items_retained'], $out['done'] ) );
same( array(), array_merge( Tickets\Store::for_guest( $buyer->id ), Tickets\Store::for_guest( $waits->id ) ), 'their tickets go' );
same( null, Tickets\Store::get( $held[0] ) );
has( 'WooCommerce', implode( ' ', $out['messages'] ), 'says the orders stay with WooCommerce' );
same( array(), $erase( 'nobody@x.test', 1 )['messages'], 'nothing said when there were no orders' );

// The clean-up takes tickets with their guests.
$buyer = Store::add( array( 'date_id' => $grow->id, 'event_id' => $gala, 'name' => 'Tia', 'email' => 'tix@x.test', 'seats' => 1, 'status' => 'booked', 'source' => 'order', 'order_id' => 987656, 'place_utc' => Store::utc() ) );
$sold  = Tickets\Store::add( $buyer->id, 987656, 1, $grow->id, 'a1b2c3d4', 1, 'valid' );
at( '2036-01-10 21:01' );
same( 1, Privacy::tidy() );
same( null, Store::get( $buyer->id ) );
same( null, Tickets\Store::get( $sold[0] ), 'its ticket went with it' );
same( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tickets\Store::table() ), 'no tickets left behind' );
at( null );

// With WooCommerce: a real order stays as it was.
if ( Tickets\Shop::ready() ) {
	fresh();
	$real  = tickets( 5 );
	$order = buy( $real, array( 'Adult' => 2, 'Child' => 1 ) );
	$order->payment_complete( 'privacy-1' );
	$order  = wc_get_order( $order->get_id() );
	$status = $order->get_status();
	same( 3, count( Tickets\Store::for_order( $order->get_id() ) ) );
	$flat = wp_json_encode( $export( 'sam@x.test', 1 )['data'] );
	has( wp_json_encode( Tickets\Shop::number( $order->get_id() ) ), $flat, 'the order\'s own number' );
	has( '2 Adult, 1 Child', $flat );
	$out = $erase( 'sam@x.test', 1 );
	same( true, $out['items_removed'] );
	has( 'WooCommerce', implode( ' ', $out['messages'] ) );
	same( array(), Tickets\Store::for_order( $order->get_id() ), 'tickets gone' );
	same( array(), Store::for_orders( array( $order->get_id() ) ), 'booking gone' );
	$again = wc_get_order( $order->get_id() );
	ok( $again instanceof WC_Order, 'the order stays' );
	same( $status, $again ? $again->get_status() : '', 'as it was' );
	same( 'sam@x.test', $again ? $again->get_billing_email() : '', 'WooCommerce decides about its own details' );
	same( array(), wc_get_orders( array( 'type' => 'shop_order_refund', 'parent' => $order->get_id(), 'return' => 'ids' ) ), 'nothing refunded' );
	has( 'WooCommerce keeps', Privacy::policy_text(), 'the policy says WooCommerce keeps orders' );
	fresh();
} else {
	lacks( 'WooCommerce', Privacy::policy_text(), 'no shop, nothing said about one' );
}

// The setting.
$html = Settings::keep();
foreach ( array( '1', '3', '6', '12', '24', 'keep' ) as $value ) {
	has( 'value="' . $value . '"', $html );
}
has( 'Keep them', $html );
has( 'value="12" selected', $html, '12 months to begin with' );
update_option( Privacy::OPTION, '6' );
has( 'value="6" selected', Settings::keep() );
delete_option( Privacy::OPTION );
same( '6', Settings::clean_keep( '6' ) );
same( 'keep', Settings::clean_keep( 'keep' ) );
same( '12', Settings::clean_keep( '7' ), 'only the choices' );
same( '12', Settings::clean_keep( array( 'x' ) ) );

// Suggested words for the site's privacy policy.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
ok( (bool) has_action( 'admin_init', array( Privacy::class, 'policy' ) ), 'offered on admin screens' );
define( 'WP_ADMIN', true ); // WordPress only takes it on an admin screen,
$GLOBALS['wp_actions']['admin_init'] = 1; // once admin_init has run.
Privacy::policy();
$policy = wp_json_encode( WP_Privacy_Policy_Content::get_suggested_policy_text() );
has( 'Ashbi Events', $policy );
has( '10 minutes', $policy, 'the connection check' );
has( '12 months', $policy, 'how long guests are kept' );
has( 'waiting list', $policy );
done();
