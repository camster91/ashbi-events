<?php
/**
 * Ticket types in the event form, and their hidden WooCommerce products. The first part runs without WooCommerce too.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Admin\EventForm;
use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Tickets;
use Ashbi\Events\Tickets\Products;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\Types;

fresh();
at( '2027-01-01 00:00' );

/** The event form, as it shows. */
function form_for( int $id ): string {
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_GET                      = array( 'page' => EventForm::PAGE ) + ( $id ? array( 'event' => (string) $id ) : array() );
	foreach ( array( 'wrong' => array(), 'asks' => array(), 'typed' => null ) as $kept => $empty ) { // A new visit.
		( new ReflectionProperty( EventForm::class, $kept ) )->setValue( null, $empty );
	}
	ob_start();
	EventForm::screen();
	return ob_get_clean();
}

/** Tickets sold straight into the tables, as a paid order leaves them. */
function sell( object $row, string $type, int $count = 1 ): void {
	static $n = 0;
	++$n;
	$guest = Guests\Store::add( array( 'date_id' => $row->id, 'event_id' => $row->event_id, 'name' => 'S', 'email' => "buyer{$n}@x.test", 'seats' => $count, 'status' => 'booked', 'source' => 'order', 'order_id' => $n ) );
	Tickets\Store::set( Tickets\Store::add( $guest->id, $n, $n * 10, $row->id, $type, $count ), 'valid' );
}

$gala = array( 'name' => 'Gala', 'start' => '2027-03-05 19:00', 'join' => 'tickets', 'capacity' => '100' );
$two  = array(
	array( 'name' => 'Adult', 'price' => '12.50', 'limit' => '' ),
	array( 'name' => 'Child', 'price' => '0', 'limit' => '20' ),
);

// What's wrong is said, all at once, under "tickets".
function refuses( string $message, array $raw ): void {
	$got = Fields::check( $raw );
	ok( is_wp_error( $got ), "refuses: $message" );
	if ( is_wp_error( $got ) ) {
		has( $message, implode( ' | ', $got->get_error_messages() ) );
	}
}
$wrong = Fields::check( array( 'name' => 'X', 'start' => '2027-03-05 19:00', 'join' => 'tickets', 'tickets' => array( array( 'name' => '', 'price' => 'ten', 'limit' => '-1' ) ) ) );
same( array( 'tickets' ), is_wp_error( $wrong ) ? $wrong->get_error_codes() : array(), 'one place for ticket problems' );
if ( is_wp_error( $wrong ) ) {
	$said = implode( ' ', $wrong->get_error_messages() );
	has( 'Give each ticket a name.', $said );
	has( 'Type a price, such as 12.50, or 0 for free.', $said );
	has( 'Type how many of this ticket each date can sell, or leave it blank for no limit.', $said );
}
refuses( 'Add at least one ticket type.', $gala + array( 'tickets' => array() ) );
refuses( 'Add at least one ticket type.', $gala + array( 'tickets' => array( array( 'name' => '', 'price' => '', 'limit' => '' ), array( 'name' => ' ', 'price' => '', 'limit' => '' ) ) ) );
foreach ( array( 'ten', '', '-1', '1.234', '1,50' ) as $bad ) {
	refuses( 'Type a price, such as 12.50, or 0 for free.', $gala + array( 'tickets' => array( array( 'name' => 'Adult', 'price' => $bad, 'limit' => '' ) ) ) );
}
foreach ( array( '-1', 'abc', '1.5', '0' ) as $bad ) {
	refuses( 'Type how many of this ticket each date can sell, or leave it blank for no limit.', $gala + array( 'tickets' => array( array( 'name' => 'Adult', 'price' => '5', 'limit' => $bad ) ) ) );
}
refuses( 'Type how many people can come, or leave it blank for no limit.', array( 'capacity' => 'abc', 'tickets' => $two ) + $gala );
ok( ! is_wp_error( Fields::check( array( 'join' => 'rsvp', 'tickets' => array( array( 'name' => '', 'price' => 'ten' ) ) ) + $gala ) ), 'not selling tickets, not checked' );

// Without WooCommerce a new event can't start selling tickets (no-shop.php), so there these start from one that does.
$fresh = static fn( array $raw ): int|WP_Error => Fields::save( Shop::ready() ? 0 : event( array( 'start' => $raw['start'], 'end' => $raw['start'], 'join' => 'tickets' ) ), $raw, 'publish' );

// Saved, by id in order.
$id    = $fresh( $gala + array( 'tickets' => $two ) );
$types = array_values( Fields::get( $id )['tickets'] );
same( array( 'Adult', '12.50', 0 ), array( $types[0]['name'], $types[0]['price'], $types[0]['limit'] ) );
same( array( 'Child', '0', 20 ), array( $types[1]['name'], $types[1]['price'], $types[1]['limit'] ) );
ok( 1 === preg_match( '/^[0-9a-f]{8}$/', $types[0]['id'] ) && $types[0]['id'] !== $types[1]['id'], 'short ids of their own' );
same( array_column( $types, 'id' ), array_keys( Types::get( $id ) ), 'by id' );
same( array( 'tickets', 100 ), array( Fields::get( $id )['join'], Fields::get( $id )['capacity'] ), 'capacity counts for tickets too' );
same( array( true, true, false ), array( Places::counted( $id ), Places::sells( $id ), Places::takes( $id ) ) );
$row = rows( $id )[0];
same( Shop::ready(), Places::on_sale( $row ), 'on sale when WooCommerce is' );
ok( ! Places::is_open( $row ), 'sign-ups stay RSVP only' );
$rsvp = rsvp( 5 );
same( array( true, false, false ), array( Places::counted( $rsvp->event_id ), Places::sells( $rsvp->event_id ), Places::on_sale( $rsvp ) ) );

// Ids survive re-saves: from the form's hidden ids, or by name when no row sends one. Never by place.
$ids = array_column( $types, 'id' );
same( $id, Fields::save( $id, $gala + array( 'tickets' => $two ) ) );
same( $ids, array_keys( Types::get( $id ) ), 'saved again' );
Fields::save( $id, $gala + array( 'tickets' => array( array( 'id' => $ids[1] ) + $two[1], array( 'id' => $ids[0] ) + $two[0] ) ) );
same( array( $ids[1], $ids[0] ), array_keys( Types::get( $id ) ), 'moved, by id' );
Fields::save( $id, $gala + array( 'tickets' => $two ) );
same( $ids, array_keys( Types::get( $id ) ), 'by name' );
Fields::save( $id, $gala + array( 'tickets' => array( array( 'id' => $ids[0], 'name' => 'Adults' ) + $two[0], array( 'id' => $ids[1] ) + $two[1] ) ) );
same( $ids, array_keys( Types::get( $id ) ), 'renamed, by id' );
same( 'Adults', Types::get( $id )[ $ids[0] ]['name'] );
Fields::save( $id, $gala + array( 'tickets' => array( array( 'id' => $ids[1] ) + $two[1], array( 'name' => 'Adults' ) + $two[0] ) ) );
$now = Types::get( $id );
same( array( 'Child', 'Adults' ), array_column( $now, 'name' ) );
ok( ! isset( $now[ $ids[0] ] ), 'once rows send their ids, one left out is removed: a row without one is new, whatever its name' );
$was = array_keys( $now )[1];
Fields::save( $id, $gala + array( 'tickets' => array( $two[1], array( 'name' => 'Senior' ) + $two[0] ) ) );
$now = Types::get( $id );
same( array( 'Child', 'Senior' ), array_column( $now, 'name' ) );
same( $ids[1], array_keys( $now )[0], 'by name, when no row sends an id' );
ok( ! isset( $now[ $was ] ), 'never by place: Senior is new, not Adult renamed' );
$made = array();
for ( $i = 0; $i < 300; $i++ ) {
	$made[] = (string) array_key_first( Types::settle( array( array( 'id' => '', 'name' => 'A', 'price' => '1', 'limit' => 0 ) ), array() ) );
}
same( array(), array_filter( $made, 'ctype_digit' ), 'new ids are never all digits, which PHP would make numbers as array keys' );
$digits = array( 'id' => '12345678', 'name' => 'Adult', 'price' => '1', 'limit' => 0 );
same( array( '12345678' ), array_map( 'strval', array_keys( Types::settle( array( array( 'id' => '' ) + $digits ), array( '12345678' => $digits ) ) ) ), 'an old all-digit id is still found by name' );
Fields::save( $id, $gala + array( 'tickets' => array( array( 'id' => 'abcdef12' ) + $two[0], $two[1] ) ) );
ok( ! isset( Types::get( $id )['abcdef12'] ), 'an id it never gave out is not taken' );
Fields::save( $id, $gala + array( 'tickets' => $two ) );
$ids = array_keys( Types::get( $id ) );
$copy = EventList::act( 'duplicate', $id );
if ( Shop::ready() ) {
	same( array( 'Adult', 'Child' ), array_column( Types::get( $copy ), 'name' ), 'copied' );
} else {
	same( 'Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again.', is_wp_error( $copy ) ? $copy->get_error_message() : '', 'no copy that would sell tickets without WooCommerce' );
}

// A type sold for an upcoming date can't go, and how people join can't change.
$row = rows( $id )[0];
sell( $row, $ids[1] );
$less = Fields::save( $id, $gala + array( 'tickets' => array( $two[0] ) ) );
same( 'People have bought Child tickets for upcoming dates, so it can\'t be removed.', is_wp_error( $less ) ? $less->get_error_message( 'tickets' ) : '', 'sold, kept' );
same( $ids, array_keys( Types::get( $id ) ) );
$less = Fields::save( $id, $gala + array( 'tickets' => array( $two[0], array( 'id' => $ids[1], 'remove' => '1' ) + $two[1] ) ) );
same( 'tickets', is_wp_error( $less ) ? $less->get_error_code() : '', 'nor removed by its tick' );
// Removed, or cleared, with a new type added in the same save: the new one doesn't take its id.
$senior = array( 'name' => 'Senior', 'price' => '7', 'limit' => '' );
foreach ( array( 'ticked' => array( 'id' => $ids[1], 'remove' => '1' ) + $two[1], 'cleared' => array( 'id' => $ids[1], 'name' => '', 'price' => '', 'limit' => '' ) ) as $how => $gone ) {
	$less = Fields::save( $id, $gala + array( 'tickets' => array( array( 'id' => $ids[0] ) + $two[0], $gone, $senior ) ) );
	same( 'People have bought Child tickets for upcoming dates, so it can\'t be removed.', is_wp_error( $less ) ? $less->get_error_message( 'tickets' ) : '', "$how, with a new type after it: still refused" );
	same( array( 'Adult', 'Child' ), array_column( Types::get( $id ), 'name' ), "$how: nothing re-labelled" );
	same( '0', Types::get( $id )[ $ids[1] ]['price'] );
}
$join = Fields::save( $id, array( 'join' => 'rsvp' ) + $gala );
same( 'People have already signed up, so this can\'t change. Cancel the upcoming dates first.', is_wp_error( $join ) ? $join->get_error_message( 'join' ) : '', 'join can\'t change once tickets are sold' );
same( 'tickets', Fields::get( $id )['join'] );
same( $id, Fields::save( $id, $gala + array( 'tickets' => array( array( 'price' => '1' ) + $two[0], $two[1] ) ) ), 'other changes save' );
// Sold only for dates that are over: it can go.
at( '2027-03-06 00:00' );
same( $id, Fields::save( $id, $gala + array( 'tickets' => array( $two[0], array( 'id' => $ids[1], 'remove' => '1' ) + $two[1] ) ) ), 'removed by its tick' );
same( array( $ids[0] ), array_keys( Types::get( $id ) ) );
at( '2027-01-01 00:00' );

// The form: the rows already there, plus two blank, with their ids.
$id   = $fresh( $gala + array( 'tickets' => $two ) );
$ids  = array_keys( Types::get( $id ) );
$html = form_for( $id );
has( 'name="ashbev[tickets][0][id]" value="' . $ids[0] . '"', $html );
has( 'name="ashbev[tickets][1][name]" value="Child"', $html );
has( 'name="ashbev[tickets][3][name]" value=""', $html, 'two blank rows' );
lacks( 'ashbev[tickets][4]', $html );

if ( ! Shop::ready() ) {
	// Without WooCommerce: a ticket event keeps its choice, and says why nothing sells.
	same( '', Types::price_text( $id ), 'no prices without WooCommerce' );
	same( 0, Products::of( $id, $ids[0] ) );
	has( esc_html( 'WooCommerce is off, so tickets can\'t be sold. Turn it on in Plugins.' ), $html );
	has( '<option value="tickets" selected', $html, 'keeps its choice' );
	lacks( 'value="tickets"', form_for( 0 ), 'not offered for a new event' );
	lacks( 'WooCommerce is off', form_for( $rsvp->event_id ), 'nothing said for others' );
	fresh();
	done();
	return;
}
has( '<option value="tickets"', form_for( 0 ), 'offered' );
lacks( 'WooCommerce is off', $html );

// One hidden, virtual product each.
$adult = wc_get_product( Products::of( $id, $ids[0] ) );
ok( $adult instanceof WC_Product_Simple, 'a product' );
same( array( 'hidden', true, '12.50', 'Gala: Adult', 'publish' ), array( $adult->get_catalog_visibility(), $adult->is_virtual(), $adult->get_price(), $adult->get_name(), $adult->get_status() ) );
same( array( 'event' => $id, 'type' => $ids[0] ), Products::which( $adult->get_id() ) );
$theirs = new WC_Product_Simple();
$theirs->set_name( 'Mug' );
$theirs->set_regular_price( '9' );
same( null, Products::which( $theirs->save() ), 'not ours' );
same( 0, Products::of( $id, 'abcdef12' ) );

// Prices.
same( '$0 to $12.50', Types::price_text( $id ) );
same( '$5 to $10', Types::price_text( tickets( 3 )->event_id ) );
same( '$10', Types::price_text( tickets( 3, array( array( 'name' => 'Seat', 'price' => '10', 'limit' => '' ) ) )->event_id ) );
same( 'Free', Types::price_text( tickets( 3, array( array( 'name' => 'Seat', 'price' => '0', 'limit' => '' ), array( 'name' => 'Kid', 'price' => '0.00', 'limit' => '' ) ) )->event_id ) );
same( '', Types::price_text( $rsvp->event_id ) );

// The form owns the name and price; the owner's tax class and other settings stay.
if ( ! in_array( 'reduced-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
	WC_Tax::create_tax_class( 'Reduced rate' );
}
$adult->set_tax_class( 'reduced-rate' );
$adult->set_sale_price( '1' );
$adult->set_short_description( 'Bring a coat.' );
$adult->save();
Fields::save( $id, array( 'name' => 'Gala night' ) + $gala + array( 'tickets' => array( array( 'price' => '15' ) + $two[0], $two[1] ) ) );
$adult = wc_get_product( Products::of( $id, $ids[0] ) );
same( array( 'Gala night: Adult', '15', '15', 'reduced-rate', 'Bring a coat.', 'hidden' ), array( $adult->get_name(), $adult->get_regular_price(), $adult->get_price(), $adult->get_tax_class(), $adult->get_short_description(), $adult->get_catalog_visibility() ) );

// An unsold type taken away: its product goes private.
$child = Products::of( $id, $ids[1] );
Fields::save( $id, $gala + array( 'tickets' => array( $two[0] ) ) );
same( 'private', wc_get_product( $child )->get_status() );
same( $child, Products::of( $id, $ids[1] ), 'still found' );
same( 'publish', wc_get_product( Products::of( $id, $ids[0] ) )->get_status() );
Fields::save( $id, array( 'join' => 'none' ) + $gala );
same( 'private', wc_get_product( Products::of( $id, $ids[0] ) )->get_status(), 'not selling tickets: none on sale' );
Fields::save( $id, $gala + array( 'tickets' => $two ) );
same( 'publish', wc_get_product( Products::of( $id, $ids[0] ) )->get_status(), 'back' );

// Removed, with a new type added in the same save: the removed one's product isn't renamed or repriced.
$swap  = Fields::save( 0, $gala + array( 'tickets' => $two ), 'publish' );
$was   = array_keys( Types::get( $swap ) );
$child = Products::of( $swap, $was[1] );
Fields::save( $swap, $gala + array( 'tickets' => array( array( 'id' => $was[0] ) + $two[0], array( 'id' => $was[1], 'remove' => '1' ) + $two[1], array( 'name' => 'Senior', 'price' => '7', 'limit' => '' ) ) ) );
same( array( 'Adult', 'Senior' ), array_column( Types::get( $swap ), 'name' ) );
ok( ! isset( Types::get( $swap )[ $was[1] ] ), 'Senior has an id of its own' );
$product = wc_get_product( $child );
same( array( 'Gala: Child', '0', 'private' ), array( $product->get_name(), $product->get_regular_price(), $product->get_status() ), 'Child\'s product is as it was, and private' );
ok( ! in_array( Products::of( $swap, array_keys( Types::get( $swap ) )[1] ), array( 0, $child ), true ), 'Senior has a product of its own' );

// Bought only from the event's page: not with ?add-to-cart= or the Store API.
$choose = 'Choose a date on the event\'s page to buy tickets.';
wc_load_cart();
WC()->cart->empty_cart();
wc_clear_notices();
$_REQUEST['add-to-cart'] = (string) $adult->get_id();
WC_Form_Handler::add_to_cart_action();
unset( $_REQUEST['add-to-cart'] );
has( $choose, implode( ' ', wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) ) );
same( 0, count( WC()->cart->get_cart() ), 'not added' );
wc_clear_notices();
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
$request->set_param( 'id', $adult->get_id() );
$request->set_param( 'quantity', 1 );
$answer = rest_do_request( $request );
has( $choose, (string) wp_json_encode( $answer->get_data() ), 'Store API' );
ok( $answer->get_status() >= 400, 'refused: ' . $answer->get_status() );
same( 0, count( WC()->cart->get_cart() ), 'not added there either' );
$_REQUEST['add-to-cart'] = (string) $theirs->get_id();
WC_Form_Handler::add_to_cart_action();
unset( $_REQUEST['add-to-cart'] );
same( 1, count( WC()->cart->get_cart() ), 'other products still add' );
WC()->cart->empty_cart();

// WooCommerce refusing a product doesn't lose a new event or make a second one: the form goes to the event's own
// screen and says so there, and saving again saves the same event.
$refuse = static fn( $maybe, $data ) => 'product' === ( $data['post_type'] ?? '' ) ? true : $maybe;
$go     = static function ( $to ) {
	throw new RuntimeException( (string) $to );
};
add_filter( 'wp_redirect', $go, 0 );
$press = static function ( int $event, array $tickets ): string {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_GET                      = array( 'page' => EventForm::PAGE ) + ( $event ? array( 'event' => (string) $event ) : array() );
	$_POST                     = array(
		'_wpnonce' => wp_create_nonce( 'ashbev_event_' . $event ),
		'save'     => 'publish',
		'ashbev'   => array( 'name' => 'Quiz', 'start_date' => '2027-04-01', 'start_time' => '19:00', 'join' => 'tickets', 'capacity' => '', 'tickets' => $tickets ),
	);
	$_REQUEST = $_POST;
	foreach ( array( 'wrong' => array(), 'asks' => array(), 'typed' => null ) as $kept => $empty ) {
		( new ReflectionProperty( EventForm::class, $kept ) )->setValue( null, $empty );
	}
	try {
		EventForm::load();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	ob_start();
	EventForm::screen();
	return 'not sent on: ' . wp_strip_all_tags( (string) ob_get_clean() );
};
$quizzes = static fn(): array => get_posts( array( 'post_type' => Ashbi\Events\Event\Type::POST, 'title' => 'Quiz', 'post_status' => 'any', 'fields' => 'ids' ) );
$problem = esc_html( 'Your tickets couldn\'t be set up in WooCommerce. Save again to try once more.' );
add_filter( 'wp_insert_post_empty_content', $refuse, 10, 2 );
$to = $press( 0, $two );
remove_filter( 'wp_insert_post_empty_content', $refuse, 10 );
same( 1, count( $quizzes() ), 'the event is saved' );
$quiz = (int) ( $quizzes()[0] ?? 0 );
has( 'page=' . EventForm::PAGE . '&event=' . $quiz . '&', $to, 'and the form goes to its own screen' );
same( array( 'publish', 2 ), array( get_post_status( $quiz ), count( Types::get( $quiz ) ) ) );
same( 0, Products::of( $quiz, (string) array_key_first( Types::get( $quiz ) ) ), 'no product yet' );
has( $problem, form_for( $quiz ), 'the problem shows there' );
lacks( $problem, form_for( $id ), 'and only there' );
$was = array_keys( Types::get( $quiz ) );
$to  = $press( $quiz, array( array( 'id' => $was[0] ) + $two[0], array( 'id' => $was[1] ) + $two[1] ) );
has( 'ashbev_said=published', $to, 'saved again' );
same( array( $quiz ), $quizzes(), 'the same event, not a second one' );
same( $was, array_keys( Types::get( $quiz ) ) );
ok( Products::of( $quiz, $was[0] ) > 0 && Products::of( $quiz, $was[1] ) > 0, 'products made this time' );
lacks( $problem, form_for( $quiz ), 'and the problem has gone' );
remove_filter( 'wp_redirect', $go, 0 );
$_POST = $_REQUEST = $_GET = array();
unset( $_SERVER['REQUEST_METHOD'] );

fresh();
done();
