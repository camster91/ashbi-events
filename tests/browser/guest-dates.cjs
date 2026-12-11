/**
 * Changing an event people have signed up for, on a phone.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot, wipe } = require( '../browser-lib.cjs' );

run( async ( browser ) => {
	wipe();
	const id = php( '$id = Ashbi\\Events\\Event\\Fields::save( 0, array( "name" => "Class", "start" => "2035-01-01 19:00", "end" => "2035-01-01 21:00", "rule" => array( "freq" => "weekly", "days" => array( 2 ), "count" => 3 ), "join" => "rsvp" ), "publish" ); foreach ( array_slice( Ashbi\\Events\\Dates\\Store::rows( $id ), 0, 2 ) as $r ) { Ashbi\\Events\\Guests\\Booking::request( $r->id, array( "name" => "Sam", "email" => "s@x.test", "seats" => 2 ) ); } echo $id;' );
	const page = await ( await browser.newContext( { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true } ) ).newPage();
	await signIn( page );
	await page.goto( `${ base }/wp-admin/admin.php?page=ashbev-event&event=${ id }` );

	// The sign-up boxes show only for sign-ups.
	ok( await page.isVisible( '[name="ashbev[capacity]"]' ), 'capacity shows' );
	ok( ! await page.isVisible( '[name="ashbev[join_url]"]' ), 'link hidden' );
	await page.selectOption( '[name="ashbev[join]"]', 'none' ).catch( () => page.check( '[name="ashbev[join]"][value=none]' ) );
	ok( ! await page.isVisible( '[name="ashbev[question]"]' ), 'question hidden' );
	await page.selectOption( '[name="ashbev[join]"]', 'rsvp' ).catch( () => page.check( '[name="ashbev[join]"][value=rsvp]' ) );

	// Tuesdays to Wednesdays.
	await page.uncheck( '[name="ashbev[repeat][days][]"][value="2"]' );
	await page.check( '[name="ashbev[repeat][days][]"][value="3"]' );
	await page.fill( '[name="ashbev[name]"]', 'New name' );
	await page.click( 'button[name=save][value=publish]' );
	await page.waitForSelector( '.ashbev-guests-ask' );
	ok( await page.inputValue( '[name="ashbev[name]"]' ) === 'New name', 'what was typed is still there' );
	ok( await page.isChecked( '.ashbev-guests-ask fieldset:first-child [value=move]' ), 'moving is suggested' );
	await noSideways( page, 'question' );
	await axe( page, 'question', '.ashbev-guests-ask' );
	await shot( page, 'guests-question-phone' );
	await page.focus( '.ashbev-guests-ask fieldset:nth-child(2) [value=move]' );
	await page.keyboard.press( 'ArrowDown' );
	ok( await page.isChecked( '.ashbev-guests-ask fieldset:nth-child(2) [value=keep]' ), 'by keyboard' );
	await page.click( 'button[name=save][value=publish]' );
	await page.waitForURL( /ashbev_said=published/ );
	ok( php( `echo implode( " ", array_column( Ashbi\\Events\\Dates\\Store::rows( ${ id } ), "start_local" ) );` ) === '2035-01-03 19:00 2035-01-09 19:00 2035-01-10 19:00 2035-01-17 19:00', 'moved one, kept one' );
	wipe();
} );
