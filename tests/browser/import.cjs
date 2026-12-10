/**
 * Bringing events in, on a phone: pick a file, look, import.
 */
const path = require( 'path' );
const fs = require( 'fs' );
const os = require( 'os' );
const { base, php, ok, axe, noSideways, signIn, run, shot } = require( '../browser-lib.cjs' );

run( async ( browser ) => {
	php( 'foreach ( get_posts( array( "post_type" => "ashbev_event", "post_status" => array( "any", "trash" ), "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); } delete_option( "ashbev_import_1" );' );
	const context = await browser.newContext( { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true } );
	const page = await context.newPage();
	await signIn( page );
	await page.goto( base + '/wp-admin/admin.php?page=ashbev-import' );
	await noSideways( page, 'import' );
	await axe( page, 'import', '.ashbev-admin' );
	await shot( page, 'import-phone' );

	// Something that isn't a calendar.
	const bad = path.join( os.tmpdir(), 'ashbev-bad.csv' );
	fs.writeFileSync( bad, 'a,b\n1,2\n' );
	await page.setInputFiles( '#ashbev-file', bad );
	await page.tap( 'button:has-text("See what\'s in it")' );
	ok( await page.waitForSelector( 'text=Your file needs a column called "name".', { timeout: 10000 } ).then( () => true, () => false ), 'says what\'s missing' );

	// Sixty events: three goes, but one tap.
	const many = path.join( os.tmpdir(), 'ashbev-many.csv' );
	let rows = 'Start,Name\n';
	for ( let i = 1; i <= 60; i++ ) {
		rows += `2035-03-${ String( i % 28 + 1 ).padStart( 2, '0' ) },Show ${ i }\n`;
	}
	fs.writeFileSync( many, rows );
	await page.setInputFiles( '#ashbev-file', many );
	await page.tap( 'button:has-text("See what\'s in it")' );
	ok( await page.waitForSelector( 'text=60 events to bring in', { timeout: 10000 } ).then( () => true, () => false ), 'a look first' );
	await noSideways( page, 'preview' );
	await axe( page, 'preview', '.ashbev-admin' );
	await page.tap( 'button:has-text("Import as drafts")' );
	await page.waitForURL( /added=60/ );
	ok( await page.waitForSelector( 'text=60 events are in your drafts.', { timeout: 10000 } ).then( () => true, () => false ), 'done' );
	await page.tap( 'text=Check and publish them' );
	await page.waitForURL( /tab=drafts/ );
	ok( await page.locator( '.ashbev-row' ).count() > 0, 'in the drafts' );

	// Again: nothing to do.
	await page.goto( base + '/wp-admin/admin.php?page=ashbev-import' );
	await page.setInputFiles( '#ashbev-file', many );
	await page.tap( 'button:has-text("See what\'s in it")' );
	ok( await page.waitForSelector( 'text=You have all of these already', { timeout: 10000 } ).then( () => true, () => false ), 'not twice' );
	await page.tap( 'button:has-text("Start again")' );
	ok( await page.waitForSelector( '#ashbev-file', { timeout: 10000 } ).then( () => true, () => false ), 'start again' );
	php( 'foreach ( get_posts( array( "post_type" => "ashbev_event", "post_status" => "any", "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); }' );
} );
