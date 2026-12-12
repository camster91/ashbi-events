/**
 * Buying tickets on a phone, signed out, through WooCommerce's own cart and checkouts: the Checkout block with cash on
 * delivery, the old checkout with a cheque, losing the race for the last seat, and choosing tickets without
 * JavaScript. Every code on the order-received page reads as its own ticket's address.
 */
const { base, php, ok, axe, noSideways, signIn, run, shot, wipe, reads, checkout, placeOrder } = require( '../browser-lib.cjs' );

const phone = { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true };

/** A ticket event two days from now, Adult $10 only, saved as the form saves it. */
function event( name, capacity ) {
	return JSON.parse( php( `
		$day = gmdate( "Y-m-d", time() + 2 * DAY_IN_SECONDS );
		$id  = Ashbi\\Events\\Event\\Fields::save( 0, array( "name" => "${ name }", "start" => "$day 19:00", "end" => "$day 21:00", "join" => "tickets", "capacity" => "${ capacity }", "tickets" => array( array( "name" => "Adult", "price" => "10", "limit" => "" ) ) ), "publish" );
		if ( is_wp_error( $id ) ) { echo wp_json_encode( $id->get_error_messages() ); return; }
		$row = Ashbi\\Events\\Dates\\Store::rows( $id )[0];
		echo wp_json_encode( array( "url" => get_permalink( $id ), "date" => (int) $row->id, "adult" => (string) array_key_first( Ashbi\\Events\\Tickets\\Types::get( $id ) ), "starts" => Ashbi\\Events\\Display\\Details::starts( $row ) ) );
	` ) );
}

/** The order's id, from the order-received page's address. */
const orderOf = ( page ) => Number( ( page.url().match( /order-received[/=](\d+)/ ) || [] )[ 1 ] );

/** Each of an order's valid tickets' addresses, oldest first: the order their codes show in. */
const ticketsOf = ( order ) => JSON.parse( php( `
	$out = array();
	foreach ( Ashbi\\Events\\Guests\\Store::for_orders( array( ${ order } ) ) as $g ) {
		foreach ( Ashbi\\Events\\Tickets\\Store::for_guest( (int) $g->id ) as $t ) {
			if ( "valid" === $t->status ) { $out[] = Ashbi\\Events\\Tickets\\TicketPage::url( $t ); }
		}
	}
	echo wp_json_encode( $out );
` ) );

const status = ( order ) => php( `echo wc_get_order( ${ order } )->get_status();` ).trim();

/** On an event's page, pick how many Adult tickets and press "Buy tickets". */
async function choose( page, made, count ) {
	await page.goto( made.url );
	await page.fill( `#ashbev-ticket-${ made.adult }`, String( count ) );
	await page.click( '#ashbev-tickets form button' );
}

/** The codes in the order page's "Your tickets", once they're there. */
async function codes( page ) {
	await page.waitForSelector( '.ashbev-receipt', { timeout: 30000 } );
	return page.locator( '.ashbev-receipt .ashbev-booking__code' );
}

run( async ( browser ) => {
	wipe();
	const shop = JSON.parse( php( `
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_tickets" );
		$classic = (int) get_option( "ashbev_test_classic_checkout" );
		if ( ! $classic || "publish" !== get_post_status( $classic ) ) {
			$classic = wp_insert_post( array( "post_type" => "page", "post_status" => "publish", "post_title" => "Classic checkout", "post_content" => "<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->" ) );
			update_option( "ashbev_test_classic_checkout", $classic );
		}
		$was = array();
		foreach ( array( "woocommerce_default_country" => "US:CA", "woocommerce_default_customer_address" => "base" ) as $k => $v ) { $was[ $k ] = get_option( $k ); update_option( $k, $v ); }
		echo wp_json_encode( array( "classic" => $classic, "checkout" => (int) get_option( "woocommerce_checkout_page_id" ), "cart" => wc_get_cart_url(), "was" => $was, "style" => get_option( "ashbev_style", array() ) ) );
	` ) );
	const gala = event( 'Spring gala', 10 );
	ok( gala.url && gala.adult, 'a ticket event ' + JSON.stringify( gala ) );
	const toCart = ( page ) => page.waitForURL( ( u ) => u.href.startsWith( shop.cart ), { timeout: 30000 } );

	// The Checkout block, cash on delivery: two Adult tickets to pay for at the door.
	const buyer = await ( await browser.newContext( phone ) ).newPage();
	await buyer.goto( gala.url );
	await noSideways( buyer, 'event page' );
	await axe( buyer, 'event page' );
	await buyer.fill( `#ashbev-ticket-${ gala.adult }`, '2' );
	await buyer.waitForSelector( '[data-ashbev-total]:not([hidden])' );
	ok( /20\.00/.test( await buyer.textContent( '[data-ashbev-total] output' ) ), 'the total adds up' );
	await shot( buyer, 'buy-event-phone' );
	await buyer.click( '#ashbev-tickets form button' );
	await toCart( buyer );
	await buyer.getByText( gala.starts ).first().waitFor( { timeout: 30000 } );
	ok( true, 'the cart shows the date' );
	await noSideways( buyer, 'cart' );
	await axe( buyer, 'cart' );
	await shot( buyer, 'buy-cart-phone' );
	await buyer.click( '.wc-block-cart__submit-button' );
	await checkout( buyer, 'block', 'cod', false );
	await noSideways( buyer, 'checkout' );
	await shot( buyer, 'buy-checkout-phone' );
	await placeOrder( buyer, 'block' );
	await buyer.waitForURL( /order-received/, { timeout: 30000 } );
	const paid = orderOf( buyer );
	ok( 'processing' === status( paid ), 'cash on delivery: processing' );
	let got = await codes( buyer );
	ok( 2 === await got.count(), 'two codes on the order-received page' );
	ok( 2 === await buyer.locator( '.ashbev-receipt .ashbev-booking__code', { hasText: 'Pay at the door' } ).count(), 'both marked "Pay at the door"' );
	const want = ticketsOf( paid );
	ok( 2 === want.length, 'two tickets issued' );
	for ( let i = 0; i < want.length; i++ ) {
		ok( want[ i ] === await reads( buyer, got.nth( i ).locator( 'svg' ) ), `code ${ i + 1 } reads its ticket's address` );
	}
	await noSideways( buyer, 'order received' );
	await axe( buyer, 'order received' );
	await shot( buyer, 'buy-order-received-phone' );
	const received = buyer.url();

	// Light and dark: the event page, a cart and the order page.
	for ( const theme of [ 'light', 'dark' ] ) {
		php( `update_option( "ashbev_style", array_merge( (array) get_option( "ashbev_style", array() ), array( "theme" => "${ theme }" ) ) );` );
		const page = await ( await browser.newContext( { ...phone, colorScheme: theme } ) ).newPage();
		await page.goto( gala.url );
		await axe( page, `event page, ${ theme }` );
		await noSideways( page, `event page, ${ theme }` );
		await choose( page, gala, 1 );
		await toCart( page );
		await page.getByText( gala.starts ).first().waitFor( { timeout: 30000 } );
		await axe( page, `cart, ${ theme }` );
		await noSideways( page, `cart, ${ theme }` );
		await page.goto( received );
		await codes( page );
		await axe( page, `order received, ${ theme }` );
		await noSideways( page, `order received, ${ theme }` );
		if ( 'dark' === theme ) {
			await page.goto( gala.url );
			await shot( page, 'buy-event-dark-phone' );
		}
		await page.context().close();
	}
	php( `update_option( "ashbev_style", json_decode( '${ JSON.stringify( shop.style ) }', true ) );` );

	// Without JavaScript, choosing tickets still fills the cart.
	const plain = await ( await browser.newContext( { ...phone, javaScriptEnabled: false } ) ).newPage();
	await plain.goto( gala.url );
	await noSideways( plain, 'event page without JavaScript' );
	await choose( plain, gala, 3 );
	await toCart( plain );
	const cart = await ( await plain.request.get( `${ base }/?rest_route=/wc/store/v1/cart` ) ).json();
	ok( 1 === cart.items?.length && 3 === cart.items[ 0 ].quantity, 'without JavaScript: 3 tickets in the cart ' + JSON.stringify( cart.items?.map( ( i ) => i.quantity ) ) );
	ok( cart.items?.[ 0 ]?.item_data?.some( ( d ) => d.value === gala.starts ), 'without JavaScript: the cart line has the date' );
	await plain.context().close();

	// In the Cart block, changing how many tickets: 2 to 3 works, and the line keeps its date.
	const more = await ( await browser.newContext( phone ) ).newPage();
	await choose( more, gala, 2 );
	await toCart( more );
	await more.getByText( gala.starts ).first().waitFor( { timeout: 30000 } );
	const lines = async () => ( await ( await more.request.get( `${ base }/?rest_route=/wc/store/v1/cart` ) ).json() ).items || [];
	await more.click( '.wc-block-components-quantity-selector__button--plus' );
	let now = [];
	for ( let i = 0; i < 30; i++ ) {
		now = await lines();
		if ( 3 === now[ 0 ]?.quantity ) {
			break;
		}
		await more.waitForTimeout( 500 );
	}
	ok( 1 === now.length && 3 === now[ 0 ].quantity, 'the cart has 3 tickets now ' + JSON.stringify( now.map( ( i ) => i.quantity ) ) );
	ok( now[ 0 ]?.item_data?.some( ( d ) => d.value === gala.starts ), 'the line still has its date' );
	ok( 0 === await more.getByText( 'Choose a date on the event\'s page to buy tickets.' ).count(), 'no "Choose a date" error' );
	ok( 3 === Number( await more.inputValue( '.wc-block-components-quantity-selector__input' ) ), 'the cart shows 3' );
	// Adding a ticket with no date, straight through the Store API: still refused.
	const product = Number( php( `echo Ashbi\\Events\\Tickets\\Products::of( Ashbi\\Events\\Dates\\Store::get( ${ gala.date } )->event_id, "${ gala.adult }" );` ) );
	const nonce = ( await more.request.get( `${ base }/?rest_route=/wc/store/v1/cart` ) ).headers().nonce;
	const added = await more.request.post( `${ base }/?rest_route=/wc/store/v1/cart/add-item`, { headers: { Nonce: nonce }, data: { id: product, quantity: 1 } } );
	const said = await added.json().catch( () => ( {} ) );
	ok( 400 === added.status() && String( said.message ).includes( 'Choose a date on the event' ), 'a ticket with no date is still refused ' + added.status() + ' ' + said.message );
	now = await lines();
	ok( 1 === now.length && 3 === now[ 0 ].quantity, 'the cart is as it was' );
	await more.reload();
	await more.getByText( gala.starts ).first().waitFor( { timeout: 30000 } );
	ok( 3 === Number( await more.inputValue( '.wc-block-components-quantity-selector__input' ) ), 'still 3 after a reload' );
	await more.context().close();

	// The old checkout, by cheque: on hold, tickets once it's paid.
	php( `update_option( "woocommerce_checkout_page_id", ${ shop.classic } );` );
	try {
		const cheque = await ( await browser.newContext( phone ) ).newPage();
		await choose( cheque, gala, 2 );
		await toCart( cheque );
		await cheque.goto( php( 'echo wc_get_checkout_url();' ).trim() );
		await checkout( cheque, 'classic', 'cheque' );
		const held = orderOf( cheque );
		ok( 'on-hold' === status( held ), 'cheque: on hold' );
		await codes( cheque );
		ok( 0 === await cheque.locator( '.ashbev-receipt .ashbev-booking__code' ).count(), 'no codes before it\'s paid' );
		ok( ( await cheque.textContent( '.ashbev-receipt' ) ).includes( 'Your tickets appear here once it\'s paid.' ), 'it says the tickets come once it\'s paid' );
		await noSideways( cheque, 'order on hold' );
		await axe( cheque, 'order on hold' );
		await shot( cheque, 'buy-order-on-hold-phone' );
		php( `wc_get_order( ${ held } )->update_status( "processing" );` );
		await cheque.reload();
		got = await codes( cheque );
		ok( 2 === await got.count(), 'paid: two codes' );
		const issued = ticketsOf( held );
		for ( let i = 0; i < issued.length; i++ ) {
			ok( issued[ i ] === await reads( cheque, got.nth( i ).locator( 'svg' ) ), `cheque code ${ i + 1 } reads its ticket's address` );
		}
		ok( 0 === await cheque.getByText( 'Pay at the door' ).count(), 'paid by cheque: nothing to pay at the door' );
		await axe( cheque, 'order paid' );
		await shot( cheque, 'buy-order-paid-phone' );
		await cheque.context().close();
	} finally {
		php( `update_option( "woocommerce_checkout_page_id", ${ shop.checkout } );` );
	}

	// The guest list, with both orders on it.
	const staff = await ( await browser.newContext( phone ) ).newPage();
	await signIn( staff );
	await staff.goto( `${ base }/wp-admin/admin.php?page=ashbev-guests&date=${ gala.date }` );
	await noSideways( staff, 'guest list' );
	await shot( staff, 'buy-guest-list-phone' );
	await staff.context().close();

	// The last seat: two people at the checkout, and the second to place the order loses it. Cash on delivery, so the
	// winner's order is processing, which WooCommerce counts as paid: a loser's order that got placed or paid would show.
	const last = event( 'Last seat', 1 );
	const [ first, second ] = await Promise.all( [ 0, 1 ].map( async () => ( await browser.newContext( phone ) ).newPage() ) );
	for ( const page of [ first, second ] ) {
		await choose( page, last, 1 );
		await toCart( page );
		await page.click( '.wc-block-cart__submit-button' );
		await checkout( page, 'block', 'cod', false );
	}
	await placeOrder( first, 'block' );
	await first.waitForURL( /order-received/, { timeout: 30000 } );
	const winner = orderOf( first );
	await placeOrder( second, 'block' );
	await second.getByText( 'Someone just took the last spot.', { exact: true } ).first().waitFor( { timeout: 30000 } );
	ok( true, 'the second sees "Someone just took the last spot."' );
	ok( ! /order-received/.test( second.url() ), 'and stays at the checkout' );
	await noSideways( second, 'lost the race' );
	await shot( second, 'buy-last-spot-phone' );
	const after = JSON.parse( php( `
		global $wpdb;
		$paid = array(); $orders = array();
		foreach ( wc_get_orders( array( "limit" => -1, "status" => array_merge( array_keys( wc_get_order_statuses() ), array( "checkout-draft", "wc-checkout-draft" ) ) ) ) as $o ) {
			foreach ( Ashbi\\Events\\Tickets\\Orders::lines( $o ) as $l ) {
				if ( ${ last.date } === $l["date"] ) { $orders[ $o->get_id() ] = $o->get_status(); if ( $o->is_paid() ) { $paid[] = $o->get_id(); } }
			}
		}
		$paid = array_values( array_unique( $paid ) );
		$seats = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( seats ), 0 ) FROM {$wpdb->prefix}ashbev_guests WHERE date_id = %d AND status IN ( 'held', 'booked' )", ${ last.date } ) );
		echo wp_json_encode( array( "paid" => $paid, "orders" => $orders, "seats" => $seats ) );
	` ) );
	ok( 'processing' === after.orders[ winner ], 'the first is placed and paid at the door ' + JSON.stringify( after ) );
	ok( 1 === after.paid.length && winner === after.paid[ 0 ], 'only the first order for the last seat is paid ' + JSON.stringify( after ) );
	const others = Object.keys( after.orders ).map( Number ).filter( ( id ) => id !== winner );
	ok( others.every( ( id ) => 'checkout-draft' === after.orders[ id ] ), 'the second order was never placed ' + JSON.stringify( after ) );
	ok( 1 === after.seats, 'one seat held, not two' );

	// Clean up: no orders, tickets or events left for the other tests; WooCommerce as it was.
	php( `
		global $wpdb;
		foreach ( wc_get_orders( array( "limit" => -1, "status" => "any" ) ) as $o ) { $o->delete( true ); }
		$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_tickets" );
		foreach ( json_decode( '${ JSON.stringify( shop.was ) }', true ) as $k => $v ) { false === $v ? delete_option( $k ) : update_option( $k, $v ); }
	` );
	wipe();
} );
