/**
 * From a fresh install to a page with an event on it, in nine clicks or fewer.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot } = require( '../browser-lib.cjs' );

const clear = 'foreach ( get_posts( array( "post_type" => array( "ashbev_event" ), "post_status" => array( "any", "trash" ), "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); } foreach ( get_posts( array( "post_type" => "page", "title" => "Events", "post_status" => "any", "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); } delete_option( "ashbev_page" ); delete_option( "ashbev_style" );';

run( async ( browser ) => {
	php( clear );
	const page = await ( await browser.newContext( { viewport: { width: 1280, height: 900 } } ) ).newPage();
	const errors = [];
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	await signIn( page );
	let clicks = 0;
	const click = async ( what ) => {
		clicks++;
		await page.click( what );
		await page.waitForLoadState( 'load' );
	};
	const shows = ( what ) => page.waitForSelector( what, { timeout: 10000 } ).then( () => true, () => false );

	await click( '#adminmenu a.menu-top:has-text("Events")' );
	await click( 'text=Add your first event' );
	await page.waitForSelector( '[name="ashbev[name]"]' );
	await page.fill( '[name="ashbev[name]"]', 'Harvest fair' );
	await page.fill( '[name="ashbev[start_date]"]', '2035-03-02' );
	await page.fill( '[name="ashbev[start_time]"]', '10:00' );
	await click( 'button:has-text("Publish")' );
	ok( await shows( 'text=Put your events on your site' ), 'offers a page' );
	await axe( page, 'list with the offer', '.ashbev-admin' );
	await click( 'button:has-text("Create Events page")' );
	ok( await shows( 'text=Your Events page is a draft' ), 'a draft' );
	await click( '.ashbev-panel button:has-text("Publish")' );
	await page.waitForSelector( '.notice a:has-text("See it")' );
	await click( '.notice a:has-text("See it")' );
	ok( await shows( '[data-ashbev-name]:has-text("Harvest fair")' ), 'the page shows the event' );
	ok( clicks <= 9, `nine clicks or fewer (${ clicks })` );

	// The Design screen.
	await page.goto( base + '/wp-admin/admin.php?page=ashbev-design' );
	ok( await shows( '.ashbev-studio__host [data-ashbev-name]:has-text("Harvest fair")' ), 'a preview with your events' );
	await axe( page, 'design', '.ashbev-studio' );
	const before = await page.textContent( '.ashbev-studio__code' );
	await page.click( '.ashbev-studio__match' );
	ok( ( await page.textContent( '.ashbev-studio__match-note' ) ).length > 10, 'match my site says what it did' );
	ok( before === '[ashbi_events]', 'nothing picked yet' );
	ok( php( 'echo get_option( "ashbev_style" ) ? "saved" : "not";' ).includes( 'not' ), 'nothing saved until used' );
	await page.click( '[data-value="glow"]' );
	ok( await shows( '.ashbev-studio__host [data-ashbev-look="glow"]' ), 'the preview follows' );
	const at = page.url();
	await page.click( '.ashbev-studio__host [data-ashbev-name] a, .ashbev-studio__host a' );
	ok( page.url() === at, 'a link in the preview stays here' );
	await shot( page, 'design' );
	await page.click( 'button:has-text("Use this design")' );
	ok( await shows( 'text=Event pages have your design now.' ), 'used' );
	ok( php( 'echo get_option( "ashbev_style" )["look"];' ).includes( 'glow' ), 'saved' );

	// Nobody has a page yet: the page takes what's picked.
	php( 'wp_delete_post( get_option( "ashbev_page" ), true );' );
	await page.goto( base + '/wp-admin/admin.php?page=ashbev-design' );
	await page.click( '[data-value="brutal"]' );
	await page.click( '[data-key="corners"] [data-value="round"]' );
	await page.click( 'button:has-text("Create Events page")' );
	ok( await shows( 'text=Your Events page is a draft' ), 'made from the design screen' );
	const made = php( 'echo get_post( get_option( "ashbev_page" ) )->post_content;' );
	ok( made.includes( '"look":"brutal"' ) && made.includes( '"corners":"round"' ), 'with what was picked' );

	await page.setViewportSize( { width: 390, height: 844 } );
	await page.waitForTimeout( 500 );
	await noSideways( page, 'design on a phone' );
	await shot( page, 'design-phone' );
	ok( ! errors.length, 'no script errors: ' + errors.join() );
	php( clear );
} );
