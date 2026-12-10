/**
 * Making a design in the editor.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot } = require( '../browser-lib.cjs' );

run( async ( browser ) => {
	const made = php( `
		foreach ( get_posts( array( "post_type" => "ashbev_event", "post_status" => array( "any", "trash" ), "numberposts" => -1 ) ) as $p ) { wp_delete_post( $p->ID, true ); }
		foreach ( array( "Alpha", "Bravo", "Charlie" ) as $i => $name ) {
			$id = wp_insert_post( array( "post_type" => "ashbev_event", "post_status" => "publish", "post_title" => $name ) );
			foreach ( array( "start" => gmdate( "Y-m-d", time() + ( $i + 2 ) * 86400 ) . " 19:00", "end" => gmdate( "Y-m-d", time() + ( $i + 2 ) * 86400 ) . " 21:00", "all_day" => "", "rule" => array( "freq" => "none" ), "place" => "The Old Mill" ) as $k => $v ) { update_post_meta( $id, "_ashbev_$k", $v ); }
			\\Ashbi\\Events\\Dates\\Sync::event( $id );
		}
		foreach ( get_posts( array( "post_type" => "page", "title" => "My design", "post_status" => "any" ) ) as $p ) { wp_delete_post( $p->ID, true ); }
		echo wp_insert_post( array( "post_type" => "page", "post_title" => "My design", "post_status" => "draft", "post_content" => "<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->" ) );
	` ).trim();
	const page = await ( await browser.newContext( { viewport: { width: 1400, height: 900 } } ) ).newPage();
	const errors = [];
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	page.on( 'console', ( m ) => /Block validation|ashbev/.test( m.text() ) && 'error' === m.type() && errors.push( m.text() ) );
	await signIn( page );
	await page.goto( `${ base }/wp-admin/post.php?post=${ made }&action=edit` );
	const ready = async () => {
		await page.waitForFunction( () => window.wp?.blocks?.getBlockType( 'ashbev/design' ) && window.wp.data.select( 'core/editor' ).getCurrentPostId() );
		await page.evaluate( () => {
			wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'welcomeGuide', false );
			wp.data.dispatch( 'core/preferences' ).set( 'core', 'enableChoosePatternModal', false );
		} );
		await page.keyboard.press( 'Escape' );
		// The page is in a frame on newer WordPress.
		await page.waitForTimeout( 1500 );
		return await page.locator( 'iframe[name="editor-canvas"]' ).count() ? page.frameLocator( 'iframe[name="editor-canvas"]' ) : page;
	};
	let canvas = await ready();
	await page.evaluate( () => {
		wp.data.dispatch( 'core/block-editor' ).insertBlock( wp.blocks.createBlock( 'ashbev/design' ) );
	} );
	await canvas.locator( 'button:has-text("Photo card")' ).click();
	await canvas.locator( '[data-type="ashbev/detail"]' ).first().waitFor();
	ok( await canvas.locator( '[data-type="ashbev/detail"]' ).count() === 5, 'five details in the card' );
	await shot( page, 'design-editor' );

	// Change the date line to the place.
	await canvas.locator( '[data-type="ashbev/detail"]' ).nth( 2 ).click();
	await page.waitForTimeout( 500 );
	if ( ! await page.locator( '.block-editor-block-inspector' ).isVisible() ) {
		await page.click( 'button[aria-label="Settings"]' );
	}
	await page.getByLabel( 'What to show' ).selectOption( 'place' );
	ok( /Place|Old Mill/.test( await canvas.locator( '[data-type="ashbev/detail"]' ).nth( 2 ).textContent() ), 'shows what it will be' );
	const link = await page.evaluate( async () => {
		wp.data.dispatch( 'core/editor' ).editPost( { status: 'publish' } );
		await wp.data.dispatch( 'core/editor' ).savePost();
		return wp.data.select( 'core/editor' ).getPermalink();
	} );
	const id = await page.evaluate( () => wp.data.select( 'core/editor' ).getCurrentPostId() );

	await page.goto( link );
	const text = await page.textContent( '.ashbev-design' );
	ok( /Alpha[\s\S]*Bravo[\s\S]*Charlie/.test( text ), 'three real events' );
	ok( 3 === await page.getByText( 'The Old Mill' ).count(), 'the detail that was picked' );
	await axe( page, 'a design', '.ashbev-design' );
	await shot( page, 'design' );
	await page.setViewportSize( { width: 390, height: 800 } );
	await noSideways( page, 'a design on a phone' );
	await page.setViewportSize( { width: 1400, height: 900 } );

	await page.goto( `${ base }/wp-admin/post.php?post=${ id }&action=edit` );
	canvas = await ready();
	await canvas.locator( '[data-type="ashbev/detail"]' ).first().waitFor();
	const good = await page.evaluate( () => {
		const all = ( list ) => list.flatMap( ( b ) => [ b, ...all( b.innerBlocks ) ] );
		return all( wp.data.select( 'core/block-editor' ).getBlocks() ).every( ( b ) => b.isValid && b.name !== 'core/missing' );
	} );
	ok( good, 'no invalid blocks' );

	// Every ready-made design is valid too, and the list block draws in the editor.
	const bad = await page.evaluate( () => window.ashbevEditor.designs.filter( ( d ) => {
		const all = ( list ) => list.flatMap( ( b ) => [ b, ...all( b.innerBlocks ) ] );
		return ! all( wp.blocks.parse( d.content ) ).every( ( b ) => b.isValid );
	} ).map( ( d ) => d.name ) );
	ok( bad.length === 0, 'ready-made designs: ' + bad.join() );
	await page.evaluate( () => wp.data.dispatch( 'core/block-editor' ).insertBlock( wp.blocks.createBlock( 'ashbev/events', { layout: 'cards', look: 'bold' } ) ) );
	await canvas.locator( '[data-type="ashbev/events"] [data-ashbev-name]' ).first().waitFor();
	ok( true, 'the list draws in the editor' );
	await shot( page, 'list-editor' );
	ok( errors.length === 0, 'no errors: ' + errors.join( '\n' ) );
} );
