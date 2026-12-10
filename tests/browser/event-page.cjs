/**
 * An event's own page, as a visitor sees it.
 */
const { base, php, ok, axe, noSideways, run, shot } = require( '../browser-lib.cjs' );

run( async ( browser ) => {
	const url = php( `
		update_option( "timezone_string", "UTC" );
		$im = imagecreatetruecolor( 1200, 700 ); imagefill( $im, 0, 0, imagecolorallocate( $im, 60, 90, 150 ) );
		ob_start(); imagejpeg( $im ); $up = wp_upload_bits( "ashbev-page.jpg", null, ob_get_clean() );
		require_once ABSPATH . "wp-admin/includes/image.php";
		$photo = wp_insert_attachment( array( "post_mime_type" => "image/jpeg", "post_title" => "Test" ), $up["file"] );
		wp_update_attachment_metadata( $photo, wp_generate_attachment_metadata( $photo, $up["file"] ) );
		$id = wp_insert_post( array( "post_type" => "ashbev_event", "post_status" => "publish", "post_title" => "Quiz night", "post_content" => "<!-- wp:paragraph --><p>Bring a team of four.</p><!-- /wp:paragraph -->" ) );
		set_post_thumbnail( $id, $photo );
		$day = gmdate( "Y-m-d", time() + 3 * 86400 );
		foreach ( array( "start" => "$day 19:00", "end" => "$day 21:00", "all_day" => "", "place" => "The Old Mill", "address" => "1 High Street", "join" => "link", "join_url" => "https://example.org/", "join_label" => "Get tickets", "rule" => array( "freq" => "weekly", "interval" => 1, "days" => array( (int) gmdate( "N", strtotime( $day ) ) ), "ends" => "never" ) ) as $k => $v ) { update_post_meta( $id, "_ashbev_$k", $v ); }
		\\Ashbi\\Events\\Dates\\Sync::event( $id );
		echo get_permalink( $id );
	` ).trim();
	for ( const [ name, size ] of [ [ 'phone', { width: 390, height: 844 } ], [ 'desk', { width: 1280, height: 900 } ] ] ) {
		const page = await ( await browser.newContext( { viewport: size, javaScriptEnabled: true } ) ).newPage();
		const left = [];
		page.on( 'request', ( r ) => new URL( r.url() ).host !== new URL( base ).host && left.push( r.url() ) );
		await page.goto( url );
		ok( await page.locator( 'main img[src*="ashbev-page"], .entry-content img[src*="ashbev-page"], article img[src*="ashbev-page"]' ).count() === 1, `${ name }: one photo` );
		ok( await page.getByText( 'Bring a team of four.' ).count() === 1, `${ name }: one description` );
		await noSideways( page, name );
		ok( await page.getByText( 'Written by' ).count() === 0, `${ name }: laid out as a page, not a blog post` );
		await page.click( 'summary:has-text("Add to calendar")' );
		await axe( page, name, '.ashbev-ui' );
		const box = await page.locator( '.ashbev-event__add ul' ).boundingBox();
		ok( box.x >= 0 && box.x + box.width <= size.width, `${ name }: the menu fits` );
		await shot( page, 'event-' + name );
		const file = await page.request.get( await page.getAttribute( '.ashbev-event__add a >> nth=0', 'href' ) );
		ok( file.status() === 200 && /calendar/.test( file.headers()[ 'content-type' ] ) && ( await file.text() ).startsWith( 'BEGIN:VCALENDAR' ), `${ name }: a calendar file` );
		ok( ( await page.request.get( base + '/?ashbev_ics=99999999' ) ).status() === 404, `${ name }: no such file` );
		await page.click( '.ashbev-event--more a >> nth=0' );
		ok( /ashbev_date=/.test( page.url() ), `${ name }: another date` );
		ok( JSON.parse( await page.textContent( 'script[type="application/ld+json"]' ) )[ '@graph' ].length === 10, `${ name }: search-engine data` );
		ok( left.filter( ( u ) => ! /gravatar|^blob:|w\.org/.test( u ) ).length === 0, `${ name }: nothing from other sites ${ left }` );
	}
} );
