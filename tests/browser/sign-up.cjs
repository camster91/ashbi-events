/**
 * Signing up and a guest's own page, on a phone.
 */
const fs = require( 'node:fs' );
const { base, php, ok, axe, noSideways, signIn, run, shot, wipe } = require( '../browser-lib.cjs' );

const phone = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true };
const looks = [ 'minimal', 'editorial', 'bold', 'glass', 'glow', 'brutal', 'aura' ];

run( async ( browser ) => {
	wipe();
	const id = php( 'echo Ashbi\\Events\\Event\\Fields::save( 0, array( "name" => "Pottery for beginners", "start" => "2035-01-10 19:00", "end" => "2035-01-10 21:00", "join" => "rsvp", "capacity" => "3", "question" => "Any allergies?", "place" => "The Mill" ), "publish" );' );
	const url = `${ base }/?post_type=ashbev_event&p=${ id }`;

	// Without JavaScript, from a page saved by a cache.
	let context = await browser.newContext( { ...phone, javaScriptEnabled: false } );
	let page = await context.newPage();
	await page.goto( url );
	await shot( page, 'sign-up-phone' );
	const saved = await page.content();
	await page.setContent( saved );
	await page.fill( '[name="ashbev[name]"]', 'Sam Lee' );
	await page.fill( '[name="ashbev[email]"]', 'sam@x.test' );
	await page.selectOption( '[name="ashbev[seats]"]', '2' );
	await page.click( '#ashbev-rsvp button' );
	await page.waitForURL( /ashbev_booking=[0-9a-f]{32}$/ );
	ok( ( await page.textContent( 'main' ) ).includes( 'You\'re in' ), 'booked without JavaScript' );
	const mine = page.url();
	const got = await page.request.get( mine );
	ok( /no-store/.test( got.headers()[ 'cache-control' ] ), 'not cached' );
	ok( 'no-referrer' === got.headers()[ 'referrer-policy' ], 'the link stays private' );
	ok( /noindex/.test( got.headers()[ 'x-robots-tag' ] ), 'not in search engines' );
	ok( 404 === ( await page.request.get( `${ base }/?ashbev_booking=nope` ) ).status(), 'a wrong link' );
	await context.close();

	// With JavaScript.
	context = await browser.newContext( phone );
	page = await context.newPage();
	await page.goto( url );
	const spam = await page.getByLabel( 'Leave this empty' ).evaluate( ( el ) => el.closest( '.ashbev-sr-only' ).getBoundingClientRect().width );
	ok( spam <= 1, 'the trap is out of sight' );
	await page.fill( '[name="ashbev[name]"]', 'Fast' );
	await page.fill( '[name="ashbev[email]"]', 'fast@x.test' );
	await page.evaluate( () => ( performance.now = () => 500 ) );
	await page.click( '#ashbev-rsvp button' );
	await page.waitForSelector( '[role=alert]' );
	ok( ( await page.textContent( '[role=alert]' ) ).includes( 'go through' ), 'too fast for a person' );
	ok( 'Fast' === await page.inputValue( '[name="ashbev[name]"]' ), 'what they typed is kept' );
	await page.fill( '[name="ashbev[email]"]', 'fast@nowhere' );
	await page.locator( '#ashbev-rsvp form' ).evaluate( ( f ) => ( f.noValidate = true ) );
	await page.click( '#ashbev-rsvp button' );
	await page.waitForSelector( '[aria-invalid=true]' );
	await axe( page, 'sign-up, put right' );
	await noSideways( page, 'sign-up, put right' );
	await shot( page, 'sign-up-wrong-phone' );

	// Full.
	php( `Ashbi\\Events\\Guests\\Booking::request( Ashbi\\Events\\Dates\\Store::rows( ${ id } )[0]->id, array( "name" => "Z", "email" => "z@x.test", "seats" => 1 ) );` );
	await page.goto( url );
	ok( ( await page.textContent( '#ashbev-rsvp' ) ).includes( 'This date is full' ), 'full' );
	await page.waitForTimeout( 3100 );
	await page.fill( '[name="ashbev[name]"]', 'Wanda' );
	await page.fill( '[name="ashbev[email]"]', 'w@x.test' );
	await page.click( '#ashbev-rsvp button' );
	await page.waitForURL( /ashbev_booking/ );
	ok( ( await page.textContent( 'main' ) ).includes( 'on the waiting list' ), 'waiting' );

	// A guest's page: the code says its address.
	await page.goto( mine );
	await noSideways( page, 'booking' );
	await axe( page, 'booking' );
	await shot( page, 'booking-phone' );
	const picture = ( await page.locator( '.ashbev-booking__code svg' ).screenshot() ).toString( 'base64' );
	await page.evaluate( fs.readFileSync( require.resolve( 'jsqr/dist/jsQR.js' ), 'utf8' ) );
	const says = await page.evaluate( async ( data ) => {
		const img = new Image();
		img.src = 'data:image/png;base64,' + data;
		await img.decode();
		const canvas = Object.assign( document.createElement( 'canvas' ), { width: img.width, height: img.height } );
		const ink = canvas.getContext( '2d' );
		ink.drawImage( img, 0, 0 );
		return window.jsQR( ink.getImageData( 0, 0, img.width, img.height ).data, img.width, img.height )?.data;
	}, picture );
	ok( says === mine, `the code reads ${ says }` );

	// Staff check in, with a thumb.
	const staff = await ( await browser.newContext( phone ) ).newPage();
	await signIn( staff );
	await staff.goto( mine );
	await staff.click( 'text=Check in' );
	await staff.waitForSelector( 'text=Checked in.' );
	await axe( staff, 'checked in' );
	await staff.goto( mine );
	ok( ( await staff.textContent( '.ashbev-booking__staff' ) ).includes( 'Already checked in' ), 'again' );
	await shot( staff, 'check-in-phone' );
	await staff.click( 'text=Undo' );
	await staff.waitForSelector( 'text=Check in' );

	// Cancelling takes two presses.
	await page.click( 'summary:has-text("Cancel my booking")' );
	await page.click( 'text=Yes, cancel it' );
	await page.waitForSelector( 'text=This booking is cancelled.' );
	ok( php( 'global $wpdb; echo $wpdb->get_var( "SELECT status FROM {$wpdb->prefix}ashbev_guests WHERE name = \'Wanda\'" );' ) === 'booked', 'the next in line got it' );

	// Every look, light and dark.
	const old = php( 'echo wp_json_encode( get_option( "ashbev_style", array() ) );' );
	php( `foreach ( Ashbi\\Events\\Guests\\Store::for_date( Ashbi\\Events\\Dates\\Store::rows( ${ id } )[0]->id ) as $g ) { Ashbi\\Events\\Guests\\Booking::cancel( $g->id ); }` );
	for ( const look of looks ) {
		for ( const theme of [ 'light', 'dark' ] ) {
			php( `update_option( "ashbev_style", array( "look" => "${ look }", "theme" => "${ theme }" ) );` );
			await page.goto( url );
			await axe( page, `form, ${ look } ${ theme }`, '.ashbev-event--signup', { runOnly: [ 'color-contrast', 'label' ] } );
			await noSideways( page, `form, ${ look } ${ theme }` );
		}
	}
	await shot( page, 'sign-up-aura-dark-phone' );
	php( `update_option( "ashbev_style", json_decode( '${ old }', true ) );` );
	wipe();
} );
