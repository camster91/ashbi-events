/**
 * Adding and changing an event, on a phone.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot } = require( '../browser-lib.cjs' );

const phone = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true };
const form = base + '/wp-admin/admin.php?page=ashbev-event';
const list = base + '/wp-admin/admin.php?page=ashbev-events';

run( async ( browser ) => {
	php( 'foreach ( get_posts( array( "post_type" => "ashbev_event", "post_status" => array( "any", "trash" ), "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); } update_option( "timezone_string", "UTC" );' );
	const context = await browser.newContext( phone );
	const page = await context.newPage();
	const errors = [];
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	await signIn( page );

	await page.goto( list );
	await noSideways( page, 'empty list' );
	await axe( page, 'empty list', '.ashbev-admin' );
	await page.tap( 'text=Add your first event' );
	await page.waitForURL( /page=ashbev-event(&|$)/ );
	await page.waitForLoadState( 'load' );

	// Choices that don't apply are hidden.
	ok( ! await page.isVisible( '[name="ashbev[repeat][interval]"]' ), 'weeks hidden at first' );
	await noSideways( page, 'form' );
	await axe( page, 'form', { include: [ [ '.ashbev-admin' ] ], exclude: [ [ '.wp-editor-wrap' ] ] } );
	await shot( page, 'form-phone' );

	// A photo too big for the site is caught before anything's sent.
	await page.evaluate( () => {
		const files = new DataTransfer();
		window.ashbevForm.max = '1000'; // Real limits can be a gigabyte.
		files.items.add( new File( [ new Uint8Array( 1001 ) ], 'big.jpg', { type: 'image/jpeg' } ) );
		const input = document.querySelector( '#ashbev-photo' );
		input.files = files.files;
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
	ok( ( await page.evaluate( () => document.querySelector( '#ashbev-photo' ).validationMessage ) ).includes( 'too big' ), 'a photo too big' );
	await page.evaluate( () => {
		const input = document.querySelector( '#ashbev-photo' );
		input.value = '';
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
	ok( await page.evaluate( () => document.querySelector( '#ashbev-photo' ).validity.valid ), 'and it can be taken off' );
	// What PHP does when it slips through: everything that was sent is gone.
	const empty = await page.request.post( form );
	ok( ( await empty.text() ).includes( 'photo is too big' ), 'says why' );

	// A weekly event. The weekday follows the day picked.
	await page.fill( '[name="ashbev[name]"]', 'Open <5 night' );
	await page.fill( '[name="ashbev[start_date]"]', '2035-03-02' ); // A Friday.
	await page.fill( '[name="ashbev[start_time]"]', '22:00' );
	await page.fill( '[name="ashbev[end_time]"]', '02:00' );
	await page.selectOption( '[name="ashbev[repeat][freq]"]', 'weekly' );
	ok( await page.isChecked( '[name="ashbev[repeat][days][]"][value="5"]' ), 'Friday is ticked' );
	ok( await page.isVisible( '[name="ashbev[repeat][interval]"]' ), 'weeks shown' );
	await page.selectOption( '[name="ashbev[repeat][ends]"]', 'after' );
	await page.fill( '[name="ashbev[repeat][count]"]', '3' );
	await page.fill( '[name="ashbev[place]"]', 'The Old Mill' );
	await page.fill( '[name="ashbev[new_category]"]', 'Music' );
	await noSideways( page, 'filled form' );
	await page.tap( 'button:has-text("Publish")' );
	await page.waitForURL( /ashbev-events/ );
	ok( await page.isVisible( 'text=Your event is live.' ), 'said so' );
	ok( await page.locator( '.ashbev-row' ).count() === 3, 'three dates' );
	ok( ( await page.textContent( '.ashbev-row' ) ).includes( 'Fri, Mar 2, 2035, 10:00 pm – 2:00 am · The Old Mill' ), 'reads right: ' + await page.textContent( '.ashbev-row' ) );
	await noSideways( page, 'list' );
	await axe( page, 'list', '.ashbev-admin' );
	await shot( page, 'list-phone' );

	// Change one date's time: four taps or fewer, not counting typing.
	let taps = 0;
	const tap = async ( what ) => {
		taps++;
		await page.locator( what ).first().tap();
	};
	const second = '.ashbev-row:nth-child(2) ';
	await tap( second + 'a:has-text("Edit")' );
	await page.waitForURL( /date=/ );
	await noSideways( page, 'which dates' );
	await axe( page, 'which dates', '.ashbev-admin' );
	await tap( 'a:has-text("Just this date")' );
	await page.waitForURL( /scope=one/ );
	await axe( page, 'one date', '.ashbev-admin' );
	await tap( '[name="ashbev[start_time]"]' );
	await page.fill( '[name="ashbev[start_time]"]', '21:00' );
	await tap( 'button:has-text("Save")' );
	await page.waitForURL( /ashbev_said=date/ );
	ok( taps <= 4, `${ taps } taps to change a time` );
	const rows = await page.locator( '.ashbev-row' ).allTextContents();
	ok( rows[ 1 ].includes( '9:00 pm – 2:00 am' ), 'that date changed: ' + rows[ 1 ] );
	ok( rows[ 0 ].includes( '10:00 pm' ) && rows[ 2 ].includes( '10:00 pm' ), 'the others did not' );

	// The whole event: its boxes come back as they were.
	await page.tap( '.ashbev-row a:has-text("Edit")' );
	await page.tap( 'a:has-text("All upcoming dates")' );
	await page.waitForURL( /scope=all/ );
	ok( await page.inputValue( '[name="ashbev[name]"]' ) === 'Open <5 night', 'name: ' + await page.inputValue( '[name="ashbev[name]"]' ) );
	ok( await page.inputValue( '[name="ashbev[end_date]"]' ) === '', 'past midnight needs no last day' );
	ok( await page.inputValue( '[name="ashbev[repeat][count]"]' ) === '3', 'three times' );
	ok( await page.isChecked( '.ashbev-tick:has-text("Music") input' ), 'category ticked' );
	// Refused: everything typed is still there.
	await page.fill( '[name="ashbev[place]"]', 'Somewhere else' );
	await page.uncheck( '[name="ashbev[repeat][days][]"][value="5"]' );
	await page.tap( 'button:has-text("Save")' );
	await page.waitForSelector( '.ashbev-problems' );
	ok( ( await page.textContent( '.ashbev-problems' ) ).includes( 'Pick at least one day' ), 'says what to fix' );
	ok( await page.inputValue( '[name="ashbev[place]"]' ) === 'Somewhere else', 'place kept' );
	ok( await page.inputValue( '[name="ashbev[start_time]"]' ) === '22:00', 'time kept' );
	ok( ! await page.isChecked( '[name="ashbev[repeat][days][]"][value="5"]' ), 'unticked day kept' );
	await axe( page, 'refused', { include: [ [ '.ashbev-admin' ] ], exclude: [ [ '.wp-editor-wrap' ] ] } );
	ok( php( 'echo get_post_meta( get_posts( array( "post_type" => "ashbev_event" ) )[0]->ID, "_ashbev_place", true );' ) === 'The Old Mill', 'nothing was saved' );

	// Cancel and restore.
	page.on( 'dialog', ( d ) => d.accept() );
	await page.goto( list );
	await page.tap( second + 'button:has-text("Cancel")' );
	await page.waitForURL( /ashbev_said=cancel/ );
	ok( ( await page.textContent( second ) ).includes( 'Cancelled' ), 'marked cancelled' );
	await page.tap( second + 'button:has-text("Restore")' );
	await page.waitForURL( /ashbev_said=restore/ );
	ok( ! ( await page.textContent( second ) ).includes( 'Cancelled' ), 'back on' );
	// Duplicate leads to the copy; drafts can be published together.
	await page.tap( second + 'button:has-text("Duplicate")' );
	await page.waitForURL( /ashbev_said=copied/ );
	ok( await page.inputValue( '[name="ashbev[name]"]' ) === 'Open <5 night (copy)', 'copied' );
	await page.goto( list + '&tab=drafts' );
	await axe( page, 'drafts', '.ashbev-admin' );
	await page.check( '[data-ashbev-all]' );
	await page.tap( 'button:has-text("Publish ticked")' );
	await page.waitForURL( /ashbev_said=publish/ );
	ok( await page.isVisible( 'text=No drafts.' ), 'all published' );

	// Selling tickets (WooCommerce is on): two types, added by keyboard.
	await page.goto( form );
	await page.waitForLoadState( 'load' );
	ok( ! await page.isVisible( '[name="ashbev[tickets][0][name]"]' ), 'ticket boxes hidden at first' );
	ok( await page.locator( '[name$="[name]"][name^="ashbev[tickets]"]' ).count() === 1, 'one blank ticket row with JavaScript' );
	await page.fill( '[name="ashbev[name]"]', 'Gala' );
	await page.fill( '[name="ashbev[start_date]"]', '2035-04-06' );
	await page.fill( '[name="ashbev[start_time]"]', '19:00' );
	await page.selectOption( '[name="ashbev[join]"]', 'tickets' );
	ok( await page.isVisible( '[name="ashbev[capacity]"]' ), 'how many can come, for tickets too' );
	await page.focus( '[name="ashbev[tickets][0][name]"]' );
	await page.keyboard.type( 'Adult' );
	await page.keyboard.press( 'Tab' );
	await page.keyboard.type( '10' );
	await page.keyboard.press( 'Tab' );
	await page.keyboard.press( 'Tab' );
	ok( ( await page.evaluate( () => document.activeElement.textContent ) ).includes( 'Add another ticket' ), 'then the button for another: ' + await page.evaluate( () => document.activeElement.outerHTML.slice( 0, 120 ) ) );
	await page.keyboard.press( 'Enter' );
	ok( await page.evaluate( () => document.activeElement.name ) === 'ashbev[tickets][1][name]', 'a new row, ready to type in' );
	await page.keyboard.type( 'Child' );
	await page.keyboard.press( 'Tab' );
	await page.keyboard.type( '5' );
	const wide = await page.evaluate( () => Array.from( document.querySelectorAll( '.ashbev-admin *' ) ).filter( ( e ) => e.getBoundingClientRect().right > document.documentElement.clientWidth + 1 ).slice( 0, 6 ).map( ( e ) => e.tagName + '.' + e.className + ' ' + Math.round( e.getBoundingClientRect().width ) ).join( ', ' ) );
	ok( wide === '', 'nothing wider than the phone: ' + wide );
	await noSideways( page, 'tickets' );
	await axe( page, 'tickets', { include: [ [ '.ashbev-admin' ] ], exclude: [ [ '.wp-editor-wrap' ] ] } );
	await shot( page, 'tickets-phone' );
	await page.tap( 'button:has-text("Publish")' );
	await page.waitForURL( /ashbev_said=published/ );
	const sold = php( '$e = get_page_by_path( "gala", OBJECT, "ashbev_event" ); echo wp_json_encode( array_values( array_map( static fn( $t ) => array( $t["name"], $t["price"], Ashbi\\Events\\Tickets\\Products::of( $e->ID, $t["id"] ) > 0 ), Ashbi\\Events\\Tickets\\Types::get( $e->ID ) ) ) );' );
	ok( sold === '[["Adult","10",true],["Child","5",true]]', 'two ticket types, each with its product: ' + sold );

	ok( errors.length === 0,'no script errors: ' + errors.join( ' ' ) );
	await context.close();

	// An Events manager gets to the form, and WordPress's own "Edit" leads there. No JavaScript.
	const id = php( 'if ( ! username_exists( "em" ) ) { wp_insert_user( array( "user_login" => "em", "user_pass" => "password", "role" => "ashbev_manager" ) ); } echo get_posts( array( "post_type" => "ashbev_event", "numberposts" => 1 ) )[0]->ID;' );
	const plain = await ( await browser.newContext( { ...phone, javaScriptEnabled: false } ) ).newPage();
	await signIn( plain, 'em' );
	await plain.goto( base + `/wp-admin/post.php?post=${ id }&action=edit` );
	ok( plain.url().includes( 'page=ashbev-event' ), 'WordPress\'s Edit leads to ours: ' + plain.url() );
	await plain.goto( form );
	await noSideways( plain, 'form without JavaScript' );
	ok( await plain.isVisible( '[name="ashbev[repeat][interval]"]' ), 'everything shows without JavaScript' );
	await plain.fill( '[name="ashbev[name]"]', 'Plain' );
	await plain.fill( '[name="ashbev[start_date]"]', '2035-01-01' );
	await plain.fill( '[name="ashbev[start_time]"]', '09:00' );
	await plain.setInputFiles( '#ashbev-photo', { name: 'dot.png', mimeType: 'image/png', buffer: Buffer.from( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64' ) } );
	await plain.click( 'button:has-text("Publish")' );
	ok( plain.url().includes( 'ashbev_said=published' ), 'saved without JavaScript: ' + plain.url() );
	ok( ( await plain.textContent( '.ashbev-row' ) ).includes( 'Mon, Jan 1, 2035, 9:00 am – 10:00 am' ), 'an hour long' );
	ok( php( 'echo has_post_thumbnail( get_page_by_path( "plain", OBJECT, "ashbev_event" ) ) ? "yes" : "no";' ) === 'yes', 'with its photo' );
} );
