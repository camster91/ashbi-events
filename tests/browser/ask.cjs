/**
 * "Email guests about this?", on a phone.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot, wipe } = require( '../browser-lib.cjs' );

run( async ( browser ) => {
	wipe();
	php( 'delete_user_option( 1, Ashbi\\Events\\Admin\\Ask::META ); global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_mail" );' );
	const id = php( '$id = Ashbi\\Events\\Event\\Fields::save( 0, array( "name" => "Quiz night", "start" => "2035-01-10 19:00", "end" => "2035-01-10 21:00", "join" => "rsvp", "capacity" => "1" ), "publish" ); $r = Ashbi\\Events\\Dates\\Store::rows( $id )[0]; Ashbi\\Events\\Guests\\Booking::request( $r->id, array( "name" => "Sam", "email" => "s@x.test", "seats" => 1 ) ); Ashbi\\Events\\Guests\\Booking::request( $r->id, array( "name" => "Wanda", "email" => "w@x.test", "seats" => 1 ), true ); echo $id;' );
	const changes = () => php( 'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_mail WHERE kind IN (\'changed\',\'off\')" );' );
	const page = await ( await browser.newContext( { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true } ) ).newPage();
	await signIn( page );
	await page.goto( `${ base }/wp-admin/admin.php?page=ashbev-events` );
	ok( ! await page.isVisible( '.ashbev-ask' ), 'nothing to ask' );

	// Cancel the date: asked, and nothing queued yet.
	await page.click( '.ashbev-row button[name=do][value=cancel]' );
	await page.waitForURL( /ashbev_said=cancel/ );
	ok( ( await page.textContent( '.ashbev-ask h2' ) ).trim() === 'Email 2 guests about this?', 'asks, counting the person waiting' );
	ok( changes() === '0', 'nothing queued before Send' );
	await noSideways( page, 'question' );
	await axe( page, 'question', '.ashbev-ask' );
	await shot( page, 'ask-phone' );

	// Send.
	await page.click( '.ashbev-ask button.button-primary' );
	await page.waitForURL( /ashbev_said=emailed/ );
	ok( ! await page.isVisible( '.ashbev-ask' ), 'answered' );
	ok( changes() === '2', 'queued for both' );

	// Put it back, then Don't send.
	await page.click( '.ashbev-row button[name=do][value=restore]' );
	await page.waitForURL( /ashbev_said=restore/ );
	await page.click( '.ashbev-ask button:not(.button-primary)' );
	await page.waitForURL( /ashbev_said=quiet/ );
	ok( ! await page.isVisible( '.ashbev-ask' ), 'answered again' );
	ok( changes() === '2', 'nothing more queued' );
	ok( id > 0, 'made' );
	wipe();
} );
