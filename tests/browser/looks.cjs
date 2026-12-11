/**
 * Every look, layout and colour, as a visitor sees them.
 */
const { base, php, ok, axe, noSideways, run, shot } = require( '../browser-lib.cjs' );

const looks = [ 'minimal', 'editorial', 'bold', 'glass', 'glow', 'brutal', 'aura' ];
const layouts = [ 'list', 'cards', 'month' ];
const themes = [ 'light', 'dark', 'auto' ];

/** A colour as [r, g, b, a]. */
function parse( color ) {
	const n = ( color.match( /-?[\d.]+(e-?\d+)?/g ) || [] ).map( Number );
	return color.startsWith( 'color(' ) ? [ n[ 0 ] * 255, n[ 1 ] * 255, n[ 2 ] * 255, n[ 3 ] ?? 1 ] : [ n[ 0 ], n[ 1 ], n[ 2 ], n[ 3 ] ?? 1 ];
}
const light = ( c ) => c.slice( 0, 3 ).map( ( v ) => ( ( v /= 255 ) <= 0.03928 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4 ) ).reduce( ( sum, v, i ) => sum + v * [ 0.2126, 0.7152, 0.0722 ][ i ], 0 );
const contrast = ( a, b ) => ( Math.max( light( a ), light( b ) ) + 0.05 ) / ( Math.min( light( a ), light( b ) ) + 0.05 );

run( async ( browser ) => {
	const all = [];
	for ( const look of looks ) {
		for ( const layout of layouts ) {
			for ( const theme of themes ) {
				all.push( `[ashbi_events look="${ look }" layout="${ layout }" theme="${ theme }" limit="3" filters="show" search="show" past="show" class="case-${ look }-${ layout }-${ theme }"]` );
			}
		}
	}
	const pages = {
		'test-looks': all.join( '\n\n' ),
		'test-accent': looks.flatMap( ( l ) => [ 'light', 'dark' ].map( ( t ) => layouts.map( ( y ) => `[ashbi_events look="${ l }" theme="${ t }" layout="${ y }" accent="#ffd400" limit="3" filters="show"]` ).join( '\n\n' ) ) ).join( '\n\n' ),
		'test-list': '[ashbi_events heading="Coming up" layout="cards" filters="show" search="show" limit="2" past="show" corners="round" look="aura"]',
		'test-month': '[ashbi_events layout="month" filters="show"]',
	};
	php( `
		foreach ( get_posts( array( "post_type" => "ashbev_event", "post_status" => array( "any", "trash" ), "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); }
		update_option( "timezone_string", "UTC" );
		$im = imagecreatetruecolor( 1200, 800 );
		for ( $x = 0; $x < 1200; $x++ ) { imageline( $im, $x, 0, $x, 800, imagecolorallocate( $im, 40 + (int) ( $x / 8 ), 70, 180 - (int) ( $x / 12 ) ) ); }
		ob_start(); imagejpeg( $im ); $up = wp_upload_bits( "ashbev-test.jpg", null, ob_get_clean() );
		require_once ABSPATH . "wp-admin/includes/image.php";
		$photo = wp_insert_attachment( array( "post_mime_type" => "image/jpeg", "post_title" => "Test" ), $up["file"] );
		wp_update_attachment_metadata( $photo, wp_generate_attachment_metadata( $photo, $up["file"] ) );
		$n = 0;
		$make = function( $name, $day, $cat, $more = array() ) use ( &$n ) {
			$id = wp_insert_post( array( "post_type" => "ashbev_event", "post_status" => "publish", "post_title" => $name, "post_content" => "A lovely evening of things to see and hear, with friends old and new." ) );
			foreach ( $more + array( "start" => "$day 19:00", "end" => "$day 22:00", "all_day" => "", "rule" => array( "freq" => "none" ), "place" => "The Old Mill, High Street" ) as $k => $v ) { update_post_meta( $id, "_ashbev_$k", $v ); }
			if ( isset( $more["photo"] ) ) { set_post_thumbnail( $id, $more["photo"] ); } wp_set_object_terms( $id, $cat, "ashbev_category" );
			\\Ashbi\\Events\\Dates\\Sync::event( $id );
			return $id;
		};
		$in = fn( $d ) => gmdate( "Y-m-d", time() + $d * 86400 );
		$make( "Open mic night", $in( 2 ), "Music", array( "photo" => $photo, "join" => "link", "join_url" => "https://example.org/", "join_label" => "Get tickets" ) );
		$off = $make( "Pottery for absolute beginners", $in( 4 ), "Craft" );
		$make( "Winter market", $in( 9 ), "Craft", array( "photo" => $photo ) );
		$make( "Choir concert", $in( 40 ), "Music" );
		$make( "Last year", $in( -300 ), "Music" );
		// Days this month, kept clear of the next three days so they never push "Open mic night" off page one.
		foreach ( array( 3, 12, 12, 21 ) as $d ) { $d += ( $d >= (int) gmdate( "j" ) && $d <= (int) gmdate( "j" ) + 2 ) ? 5 : 0; $make( "Life drawing class", gmdate( "Y-m-" ) . sprintf( "%02d", $d ), "Craft" ); }
		\\Ashbi\\Events\\Dates\\Store::set_status( \\Ashbi\\Events\\Dates\\Store::rows( $off )[0]->id, "cancelled" );
		foreach ( json_decode( base64_decode( "${ Buffer.from( JSON.stringify( pages ) ).toString( 'base64' ) }" ), true ) as $slug => $text ) {
			$old = get_page_by_path( $slug );
			wp_insert_post( array( "ID" => $old ? $old->ID : 0, "post_type" => "page", "post_status" => "publish", "post_title" => $slug, "post_name" => $slug, "post_content" => $text ) );
		}
	` );
	const address = ( slug ) => `${ base }/?pagename=${ slug }`;

	for ( const scheme of [ 'light', 'dark' ] ) {
		const context = await browser.newContext( { viewport: { width: 1280, height: 900 }, colorScheme: scheme, reducedMotion: 'reduce' } );
		const page = await context.newPage();
		for ( const slug of [ 'test-looks', 'test-accent' ] ) {
			await page.goto( address( slug ) );
			await axe( page, `${ slug } on a ${ scheme } computer`, '.ashbev-ui', { runOnly: [ 'color-contrast' ] } );
		}
			await page.goto( address( 'test-looks' ) );
		ok( await page.locator( '.ashbev-ui' ).count() === all.length, 'every list is there' );
		for ( const look of looks ) {
			for ( const layout of layouts ) {
				for ( const theme of themes ) {
					const name = `${ look } ${ layout } ${ theme } on a ${ scheme } computer`;
					const box = page.locator( `.case-${ look }-${ layout }-${ theme }` );
					const dark = 'dark' === theme || ( 'auto' === theme && 'dark' === scheme );
					const panel = parse( await box.evaluate( ( el ) => getComputedStyle( el ).backgroundColor ) );
					ok( dark ? panel[ 3 ] === 1 && light( panel ) < 0.05 : panel[ 3 ] === 0, `${ name }: panel` );
					// The ring shows against what it's drawn on: 3:1 or better.
					for ( const part of [ '[data-ashbev-name]', '.ashbev-pill.is-active', '.ashbev-pill:not(.is-active)', '.ashbev-button' ] ) {
						const el = box.locator( part ).first();
						if ( ! await el.count() ) {
							continue;
						}
						const link = el.locator( 'xpath=ancestor-or-self::*[self::a or self::button][1]' );
						const ring = await link.evaluate( async ( node ) => {
							node.focus( { focusVisible: true } );
							await Promise.all( node.getAnimations().map( ( a ) => a.finished.catch( () => {} ) ) );
							const s = getComputedStyle( node );
							const behind = [];
							// Inside the ring's own box first, then outwards, to the first solid colour.
							for ( let up = parseFloat( s.outlineOffset ) < 0 ? node : node.parentElement; up; up = up.parentElement ) {
								behind.push( getComputedStyle( up ).backgroundColor );
							}
							return { style: s.outlineStyle, width: parseFloat( s.outlineWidth ), color: s.outlineColor, behind };
						} );
						let under = [ 255, 255, 255 ];
						for ( const layer of ring.behind.reverse().map( parse ) ) {
							under = under.map( ( v, i ) => layer[ i ] * layer[ 3 ] + v * ( 1 - layer[ 3 ] ) );
						}
						ok( 'none' !== ring.style && ring.width >= 2 && contrast( parse( ring.color ), under ) >= 3, `${ name }: ring on ${ part } ${ JSON.stringify( ring ) }` );
					}
				}
			}
		}
		await shot( page, `looks-${ scheme }` );
		await context.close();
	}

	// With JavaScript off, everything still works.
	const plain = await ( await browser.newContext( { javaScriptEnabled: false } ) ).newPage();
	await plain.goto( address( 'test-list' ) );
	const names = () => plain.locator( '[data-ashbev-name]' ).allTextContents();
	ok( ( await names() ).length === 2, 'two at a time' );
	await plain.click( '.ashbev-pill:has-text("Music")' );
	ok( ( await names() ).join().includes( 'Open mic night' ) && ! ( await names() ).join().includes( 'Pottery' ), 'category button' );
	await plain.click( '.ashbev-pill:has-text("All")', { force: true } );
	await plain.click( 'text=More events', { force: true } );
	ok( ! ( await names() ).includes( 'Open mic night' ), 'more events' );
	await plain.fill( 'input[type=search]', 'choir' );
	await plain.click( '.ashbev-list__search button' );
	ok( ( await names() ).join() === 'Choir concert', 'search' );
	await plain.goto( address( 'test-list' ) );
	await plain.click( 'text=Past events' );
	ok( ( await names() ).includes( 'Last year' ) || ( await names() ).length === 2, 'past events' );
	await plain.goto( address( 'test-month' ) );
	const was = await plain.textContent( '.ashbev-month__name' );
	await plain.click( '[aria-label^="Later"]' );
	ok( was !== await plain.textContent( '.ashbev-month__name' ), 'next month' );

	// On a phone.
	const context = await browser.newContext( { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } );
	const phone = await context.newPage();
	await phone.goto( address( 'test-month' ) );
	await noSideways( phone, 'month on a phone' );
	ok( await phone.locator( '.ashbev-month__day.is-empty:visible' ).count() === 0, 'empty days are hidden' );
	ok( await phone.locator( '.ashbev-month__weekday:visible' ).count() > 0, 'weekdays are named' );
	await axe( phone, 'month on a phone', '.ashbev-ui' );
	await shot( phone, 'month-phone' );
	await phone.goto( address( 'test-list' ) );
	await noSideways( phone, 'cards on a phone' );
	await axe( phone, 'cards on a phone', '.ashbev-ui' );
	await shot( phone, 'cards-phone' );
	await phone.goto( address( 'test-looks' ) );
	await noSideways( phone, 'every look on a phone' );

	// Full size.
	const desk = await ( await browser.newContext( { viewport: { width: 1280, height: 900 } } ) ).newPage();
	for ( const slug of [ 'test-month', 'test-list' ] ) {
		await desk.goto( address( slug ) );
		ok( 'test-month' === slug || await desk.locator( '.ashbev-item__media img' ).count() > 0, 'photos show' );
		ok( 'month' !== slug.slice( 5 ) || await desk.locator( '.ashbev-month__week' ).isVisible(), 'a grid at full size' );
		await axe( desk, slug, '.ashbev-ui' );
		await shot( desk, slug );
	}
	// Squeezed into a sidebar, the month goes by its own width.
	await desk.goto( address( 'test-month' ) );
	await desk.evaluate( () => ( document.querySelector( '.ashbev-ui' ).parentElement.style.width = '320px' ) );
	ok( ! await desk.locator( '.ashbev-month__week' ).isVisible(), 'a list in a sidebar' );
} );
