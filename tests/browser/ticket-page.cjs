/**
 * A ticket booking's page and each ticket's own page, on a phone: private, one readable code per seat, and checking in
 * one seat. The tickets are made straight in the tables.
 */
const fs = require( 'node:fs' );
const { base, php, ok, axe, noSideways, signIn, run, shot, wipe } = require( '../browser-lib.cjs' );

const phone = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true };

/** What a code on the page says. */
async function reads( page, code ) {
	const picture = ( await code.screenshot() ).toString( 'base64' );
	await page.evaluate( fs.readFileSync( require.resolve( 'jsqr/dist/jsQR.js' ), 'utf8' ) );
	return page.evaluate( async ( data ) => {
		const img = new Image();
		img.src = 'data:image/png;base64,' + data;
		await img.decode();
		const canvas = Object.assign( document.createElement( 'canvas' ), { width: img.width, height: img.height } );
		const ink = canvas.getContext( '2d' );
		ink.drawImage( img, 0, 0 );
		return window.jsQR( ink.getImageData( 0, 0, img.width, img.height ).data, img.width, img.height )?.data;
	}, picture );
}

run( async ( browser ) => {
	wipe();
	const made = JSON.parse( php( `
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_tickets" );
		$id = wp_insert_post( array( "post_type" => "ashbev_event", "post_status" => "publish", "post_title" => "Spring gala" ) );
		foreach ( array( "start" => "2035-03-09 19:00", "end" => "2035-03-09 21:00", "all_day" => "", "rule" => array( "freq" => "none" ), "join" => "tickets", "capacity" => 10, "place" => "The Mill", "tickets" => array( array( "id" => "a1b2c3d4", "name" => "Adult", "price" => "10", "limit" => 0 ) ) ) as $k => $v ) { update_post_meta( $id, "_ashbev_$k", $v ); }
		Ashbi\\Events\\Dates\\Sync::event( $id );
		$row = Ashbi\\Events\\Dates\\Store::rows( $id )[0];
		$g = Ashbi\\Events\\Guests\\Store::add( array( "date_id" => $row->id, "event_id" => $id, "name" => "Sam Lee", "email" => "sam@x.test", "seats" => 2, "status" => "booked", "source" => "order", "place_utc" => Ashbi\\Events\\Guests\\Store::utc() ) );
		Ashbi\\Events\\Tickets\\Store::add( $g->id, 0, 0, $row->id, "a1b2c3d4", 2, "valid" );
		echo wp_json_encode( array( "booking" => Ashbi\\Events\\Guests\\BookingPage::url( $g ), "tickets" => array_map( array( Ashbi\\Events\\Tickets\\TicketPage::class, "url" ), Ashbi\\Events\\Tickets\\Store::for_guest( $g->id ) ) ) );
	` ) );
	const [ first, second ] = made.tickets;

	const page = await ( await browser.newContext( phone ) ).newPage();
	const got = await page.request.get( first );
	ok( 200 === got.status(), 'a ticket\'s page' );
	ok( /no-store/.test( got.headers()[ 'cache-control' ] ), 'not cached' );
	ok( 'no-referrer' === got.headers()[ 'referrer-policy' ], 'the link stays private' );
	ok( /noindex/.test( got.headers()[ 'x-robots-tag' ] ), 'not in search engines' );
	ok( 404 === ( await page.request.get( `${ base }/?ashbev_ticket=nope` ) ).status(), 'a wrong link' );

	// The booking: a code for each seat, each reading its own ticket's address.
	await page.goto( made.booking );
	await noSideways( page, 'ticket booking' );
	await axe( page, 'ticket booking' );
	await shot( page, 'ticket-booking-phone' );
	const codes = page.locator( '.ashbev-booking__code svg' );
	ok( 2 === await codes.count(), 'two codes' );
	ok( first === await reads( page, codes.nth( 0 ) ), 'the first code reads its ticket' );
	ok( second === await reads( page, codes.nth( 1 ) ), 'the second code reads its ticket' );

	// A ticket's own page.
	await page.goto( first );
	await noSideways( page, 'ticket' );
	await axe( page, 'ticket' );
	ok( first === await reads( page, page.locator( '.ashbev-booking__code svg' ) ), 'its code reads its address' );

	// Staff check in one seat.
	const staff = await ( await browser.newContext( phone ) ).newPage();
	await signIn( staff );
	await staff.goto( first );
	await staff.click( 'text=Check in' );
	await staff.waitForSelector( 'text=Checked in.' );
	await axe( staff, 'ticket checked in' );
	await shot( staff, 'ticket-check-in-phone' );
	await staff.goto( second );
	ok( ! ( await staff.textContent( '.ashbev-booking__staff' ) ).includes( 'Already' ), 'the other seat isn\'t' );
	await staff.goto( first );
	ok( ( await staff.textContent( '.ashbev-booking__staff' ) ).includes( 'Already checked in' ), 'again' );
	php( 'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_tickets" );' );
	wipe();
} );
