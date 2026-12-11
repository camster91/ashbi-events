/**
 * The guest list, on a phone: find a guest, check them in and undo, by keyboard.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot, wipe } = require( '../browser-lib.cjs' );

const phone = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true };

/** Press Tab until the focus is on something that matches, or give up. */
async function tabTo( page, selector ) {
	for ( let i = 0; i < 40; i++ ) {
		await page.keyboard.press( 'Tab' );
		if ( await page.evaluate( ( s ) => document.activeElement && document.activeElement.matches( s ), selector ) ) {
			return true;
		}
	}
	return false;
}

/** The download, asked for the way the button asks: a POST with the page's nonce. */
async function download( page, url, withNonce = true ) {
	const nonce = await page.getAttribute( '.ashbev-guests__download [name=_wpnonce]', 'value' );
	return page.request.post( url, { form: withNonce ? { _wpnonce: nonce, do: 'csv' } : { do: 'csv' }, headers: { Referer: url }, maxRedirects: 0 } );
}

run( async ( browser ) => {
	wipe();
	php( 'global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_mail" ); $u = get_user_by( "login", "guestlist_mgr" ); if ( $u ) { require_once ABSPATH . "wp-admin/includes/user.php"; wp_delete_user( $u->ID ); }' );
	const date = php( `$id = Ashbi\\Events\\Event\\Fields::save( 0, array( "name" => "Quiz night", "start" => "2035-01-10 19:00", "end" => "2035-01-10 21:00", "join" => "rsvp", "capacity" => "3", "question" => "Any allergies?" ), "publish" );
		$r = Ashbi\\Events\\Dates\\Store::rows( $id )[0];
		$add = static fn( $n, $e, $s = 1, $w = false ) => Ashbi\\Events\\Guests\\Booking::request( $r->id, array( "name" => $n, "email" => $e, "seats" => $s, "answer" => "None" ), $w );
		add_filter( "pre_wp_mail", "__return_true" );
		$add( "Sam Lee", "sam@x.test" );
		$add( "Zoë Brontë", "zoe@x.test" );
		add_filter( "pre_wp_mail", "__return_false", 11 );
		$add( "Lou Lost", "lou@x.test" );
		remove_filter( "pre_wp_mail", "__return_false", 11 );
		$add( "Wanda Wait", "wanda@x.test", 1, true );
		echo $r->id;` );
	const url = `${ base }/wp-admin/admin.php?page=ashbev-guests&date=${ date }`;
	const checked = ( email ) => php( `global $wpdb; echo $wpdb->get_var( $wpdb->prepare( "SELECT checked_utc IS NOT NULL FROM {$wpdb->prefix}ashbev_guests WHERE email = %s", "${ email }" ) );` );

	const context = await browser.newContext( phone );
	const page = await context.newPage();
	await signIn( page );

	// From the event list.
	await page.goto( `${ base }/wp-admin/admin.php?page=ashbev-events` );
	await page.getByRole( 'link', { name: /Guests \(4\)/ } ).click();
	await page.waitForURL( /page=ashbev-guests&date=/ );
	ok( ( await page.textContent( '.ashbev-guests__numbers' ) ).includes( '3 of 3 people, 1 waiting, 0 checked in' ), 'the numbers' );
	ok( ( await page.textContent( '.ashbev-guests' ) ).includes( 'Email didn\'t send' ), 'a failed email shows' );
	ok( await page.isVisible( 'button[value=again]' ), 'with Resend' );
	await noSideways( page, 'guest list' );
	await axe( page, 'guest list', '.wrap' );
	await shot( page, 'guest-list-phone' );

	// Find a guest, check them in, undo: by keyboard.
	await page.focus( '#ashbev-guest-find' );
	await page.keyboard.type( 'zoë' );
	await page.keyboard.press( 'Enter' );
	await page.waitForURL( /s=zo/ );
	ok( 1 === await page.locator( '.ashbev-guest' ).count(), 'found one' );
	await page.focus( '#ashbev-guest-find' );
	ok( await tabTo( page, 'button[value=in]' ), 'Check in, by Tab' );
	await page.keyboard.press( 'Enter' );
	await page.waitForURL( /ashbev_said=in/ );
	ok( '1' === checked( 'zoe@x.test' ), 'checked in' );
	ok( await page.evaluate( () => document.activeElement.matches( 'button[value=out]' ) ), 'focus is on Undo' );
	ok( ( await page.textContent( '.ashbev-guests__numbers' ) ).includes( '1 checked in' ), 'counted' );
	ok( 1 === await page.locator( '.ashbev-guest' ).count(), 'still only who was found' );
	await axe( page, 'checked in', '.wrap' );
	await page.keyboard.press( 'Enter' );
	await page.waitForURL( /ashbev_said=out/ );
	ok( '0' === checked( 'zoe@x.test' ), 'undone' );
	ok( await page.evaluate( () => document.activeElement.matches( 'button[value=in]' ) ), 'focus is back on Check in' );

	// Remove asks first; the place goes to whoever was waiting.
	await page.goto( url );
	const sam = page.locator( '.ashbev-guest', { hasText: 'sam@x.test' } );
	ok( ! await sam.locator( 'button[value=remove]' ).isVisible(), 'asks first' );
	await sam.locator( 'summary' ).click();
	await sam.locator( 'button[value=remove]' ).click();
	await page.waitForURL( /ashbev_said=removed/ );
	ok( ! ( await page.textContent( '.ashbev-guests' ) ).includes( 'sam@x.test' ), 'removed' );
	ok( ( await page.textContent( '.ashbev-guests__numbers' ) ).includes( '3 of 3 people, 0 waiting, 0 checked in' ), 'Wanda has the place' );

	// Full: adding asks; pressing Enter never goes over, only the button does.
	const people = () => php( `global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ashbev_guests WHERE email = 'pat@x.test' AND status != 'cancelled'" );` );
	await page.click( '.ashbev-guests__add summary' );
	await page.fill( '#ashbev-add-name', 'Pat' );
	await page.fill( '#ashbev-add-email', 'pat@x.test' );
	await page.press( '#ashbev-add-email', 'Enter' );
	await page.waitForSelector( '.ashbev-guests__add [role=alert]' );
	ok( ( await page.textContent( '.ashbev-guests__add [role=alert]' ) ).includes( 'This date is full. Add them anyway?' ), 'asks when full' );
	await page.fill( '#ashbev-add-name', 'Pat Ng' );
	await Promise.all( [ page.waitForLoadState( 'load' ), page.press( '#ashbev-add-name', 'Enter' ) ] );
	await page.waitForSelector( '.ashbev-guests__add [role=alert]' );
	ok( '0' === people(), 'Enter in the full prompt doesn\'t add them' );
	ok( ( await page.textContent( '.ashbev-guests__add [role=alert]' ) ).includes( 'Add them anyway?' ), 'asks again' );
	await page.click( 'button[name=over]' );
	await page.waitForURL( /ashbev_said=added/ );
	ok( '1' === people(), 'Add anyway adds them' );
	php( `global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}ashbev_guests SET status = 'cancelled' WHERE email = 'pat@x.test'" );` );

	// The download.
	const [ file ] = await Promise.all( [ page.waitForEvent( 'download' ), page.click( '.ashbev-guests__download button' ) ] );
	ok( /\.csv$/.test( file.suggestedFilename() ), 'a CSV file: ' + file.suggestedFilename() );
	const got = await download( page, url );
	const body = await got.body();
	ok( 0xef === body[ 0 ] && 0xbb === body[ 1 ] && 0xbf === body[ 2 ], 'starts with the UTF-8 mark' );
	ok( body.toString( 'utf8' ).includes( 'Zoë Brontë' ), 'accents intact' );
	ok( body.toString( 'utf8' ).includes( 'Any allergies?' ), 'the question' );
	ok( /no-store/.test( got.headers()[ 'cache-control' ] ), 'not kept: ' + got.headers()[ 'cache-control' ] );
	ok( /attachment/.test( got.headers()[ 'content-disposition' ] ), 'a download' );
	const forged = await download( page, url, false );
	ok( ! ( await forged.text() ).includes( 'zoe@x.test' ), 'no download without a nonce' );
	ok( 403 === forged.status(), 'refused: ' + forged.status() );
	const opened = await page.request.get( url + '&do=csv&_wpnonce=x' );
	ok( ! /attachment/.test( opened.headers()[ 'content-disposition' ] || '' ), 'not by a link' );
	await context.close();

	// An Events manager can do it all.
	php( 'wp_insert_user( array( "user_login" => "guestlist_mgr", "user_pass" => "password", "role" => "ashbev_manager" ) );' );
	const other = await browser.newContext( phone );
	const mgr = await other.newPage();
	await signIn( mgr, 'guestlist_mgr', 'password' );
	await mgr.goto( url );
	await mgr.locator( '.ashbev-guest', { hasText: 'wanda@x.test' } ).locator( 'button[value=in]' ).click();
	await mgr.waitForURL( /ashbev_said=in/ );
	ok( '1' === checked( 'wanda@x.test' ), 'manager: checked in' );
	ok( ( await ( await download( mgr, url ) ).text() ).includes( 'wanda@x.test' ), 'manager: download' );
	await other.close();

	php( 'require_once ABSPATH . "wp-admin/includes/user.php"; wp_delete_user( get_user_by( "login", "guestlist_mgr" )->ID ); global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_mail" );' );
	wipe();
} );
