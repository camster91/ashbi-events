<?php
/**
 * Helpers for the tests that run inside WordPress.
 */

require_once __DIR__ . '/lib.php';

$GLOBALS['ashbev_test_now'] = null;
add_filter( 'ashbev_now', static fn( $now ) => $GLOBALS['ashbev_test_now'] ?? $now );

/** Pretend it's this time (in UTC). */
function at( ?string $utc ): void {
	$GLOBALS['ashbev_test_now'] = null === $utc ? null : strtotime( $utc . ' UTC' );
}

/** Start clean: no events, dates, categories, guests, tickets or orders, an empty cart, UTC, admin signed in. */
function fresh( string $zone = 'UTC' ): void {
	global $wpdb;
	if ( Ashbi\Events\Tickets\Shop::ready() ) {
		$statuses = array_merge( array_keys( wc_get_order_statuses() ), array( 'trash', 'draft', 'auto-draft', 'checkout-draft' ) );
		$orders   = wc_get_orders( array( 'type' => array( 'shop_order_refund', 'shop_order' ), 'status' => $statuses, 'limit' => -1, 'return' => 'ids' ) );
		foreach ( $orders as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
	}
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_tickets" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_guests" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_mail" );
	// Spam limits and other short-lived notes, so a test can run twice within 10 minutes.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%ashbev\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%ashbev\\_%'" );
	delete_option( 'ashbev_needs' );
	wp_cache_flush();
	foreach ( get_posts( array( 'post_type' => 'ashbev_event', 'post_status' => array( 'any', 'trash', 'auto-draft' ), 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( get_terms( array( 'taxonomy' => 'ashbev_category', 'hide_empty' => false, 'fields' => 'ids' ) ) as $id ) {
		wp_delete_term( $id, 'ashbev_category' );
	}
	$wpdb->query( "DELETE FROM {$wpdb->prefix}ashbev_dates" );
	update_option( 'gmt_offset', '' );
	update_option( 'timezone_string', $zone );
	at( null );
	wp_set_current_user( 1 );
}

/**
 * Is WooCommerce on and new enough to sell tickets? A test that needs it starts with
 * `if ( ! shop() ) { done(); return; }`, which passes as skipped.
 */
function shop(): bool {
	$ready = Ashbi\Events\Tickets\Shop::ready();
	if ( ! $ready ) {
		$GLOBALS['ashbev_t']['skip'] = true;
	}
	return $ready;
}

/**
 * Is WooCommerce off? A test of life without it starts with `if ( ! no_shop() ) { done(); return; }`, which passes as
 * skipped where WooCommerce is on.
 */
function no_shop(): bool {
	$off = ! Ashbi\Events\Tickets\Shop::ready();
	if ( ! $off ) {
		$GLOBALS['ashbev_t']['skip'] = true;
	}
	return $off;
}

/** Keep WooCommerce orders in its own tables ('hpos') or as posts ('posts'). Only with no orders. */
function storage( string $kind ): void {
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	update_option( 'woocommerce_custom_orders_table_enabled', 'hpos' === $kind ? 'yes' : 'no' );
	wp_cache_flush();
}

/** Make an event straight in the database, then its dates. */
function event( array $meta, array $post = array() ): int {
	$id = wp_insert_post( $post + array( 'post_type' => 'ashbev_event', 'post_status' => 'publish', 'post_title' => 'Event' ) );
	meta( $id, $meta + array( 'all_day' => '', 'rule' => array( 'freq' => 'none' ) ) );
	return $id;
}

/** Change an event's details and sync. */
function meta( int $id, array $meta ): void {
	foreach ( $meta as $key => $value ) {
		update_post_meta( $id, "_ashbev_$key", $value );
	}
	Ashbi\Events\Dates\Sync::event( $id );
}

/** An event's rows, soonest first. */
function rows( int $id ): array {
	return Ashbi\Events\Dates\Store::rows( $id );
}

/** One column of an event's rows. */
function col( int $id, string $key ): array {
	return array_map( static fn( $r ) => $r->$key, rows( $id ) );
}

/** Start PHP code in another process. Call the result to wait for what it printed. */
function elsewhere( string $code ): callable {
	$cmd  = implode( ' ', array_map( 'escapeshellarg', array( WP_CLI\Utils\get_php_binary(), '-d', 'error_reporting=8191', '-d', 'display_errors=0', '-d', 'memory_limit=1G', $GLOBALS['argv'][0], '--path=' . ABSPATH, '--skip-themes', 'eval', $code ) ) );
	$proc = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	return static function () use ( $proc, $pipes ): string {
		$out = stream_get_contents( $pipes[1] );
		$out .= stream_get_contents( $pipes[2] );
		proc_close( $proc );
		return $out;
	};
}

/** A published one-off event people sign up for, two days from now. Returns its date. */
function rsvp( int $capacity, array $meta = array() ): object {
	$day = gmdate( 'Y-m-d', Ashbi\Events\Dates\Sync::now() + 2 * DAY_IN_SECONDS );
	return rows( event( $meta + array( 'start' => "$day 19:00", 'end' => "$day 21:00", 'join' => 'rsvp', 'capacity' => $capacity ) ) )[0];
}

/** Sign someone up. */
function book( object $row, string $email, int $seats = 1 ): object {
	return Ashbi\Events\Guests\Booking::request( $row->id, array( 'name' => 'Sam', 'email' => $email, 'seats' => $seats ) );
}

/**
 * A published one-off event selling tickets, two days from now, saved as the form saves it. Adult $10 and Child $5
 * unless other types are given (rows as the form sends them). Returns its date.
 */
function tickets( int $capacity, array $types = array() ): object {
	$day   = gmdate( 'Y-m-d', Ashbi\Events\Dates\Sync::now() + 2 * DAY_IN_SECONDS );
	$types = $types ? $types : array(
		array( 'name' => 'Adult', 'price' => '10', 'limit' => '' ),
		array( 'name' => 'Child', 'price' => '5', 'limit' => '' ),
	);
	$id    = Ashbi\Events\Event\Fields::save( 0, array( 'name' => 'Gala', 'start' => "$day 19:00", 'end' => "$day 21:00", 'join' => 'tickets', 'capacity' => $capacity ? (string) $capacity : '', 'tickets' => $types ), 'publish' );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( implode( ' ', $id->get_error_messages() ) );
	}
	return rows( $id )[0];
}

/** The id of a date's ticket type, by its name, or '' when there's none. */
function type_id( object $row, string $name ): string {
	foreach ( Ashbi\Events\Tickets\Types::get( $row->event_id ) as $id => $type ) {
		if ( $type['name'] === $name ) {
			return (string) $id;
		}
	}
	return '';
}

/** Add a date's tickets of one type to an order, as the checkout does: the date and type go on the line. */
function line( WC_Order $order, object $row, string $name, int $count ): void {
	$product = wc_get_product( Ashbi\Events\Tickets\Products::of( $row->event_id, type_id( $row, $name ) ) );
	$total   = (string) wc_get_price_excluding_tax( $product, array( 'qty' => $count ) );
	$item    = new WC_Order_Item_Product();
	$item->set_props( array( 'product' => $product, 'quantity' => $count, 'subtotal' => $total, 'total' => $total ) );
	Ashbi\Events\Tickets\Cart::order_line( $item, '', array( 'product_id' => $product->get_id(), Ashbi\Events\Tickets\Cart::DATE => $row->id ) );
	$order->add_item( $item );
}

/** An order for a date's tickets (type name => how many), waiting for payment but not placed yet. Billed to Sam. */
function order( object $row, array $qty, string $gateway = 'cheque' ): WC_Order {
	$order = wc_create_order();
	foreach ( $qty as $name => $count ) {
		line( $order, $row, (string) $name, $count );
	}
	$order->set_billing_first_name( 'Sam' );
	$order->set_billing_email( 'sam@x.test' );
	$order->set_payment_method( $gateway );
	$order->calculate_totals();
	$order->set_status( 'pending' );
	$order->save();
	return $order;
}

/** Place an order for a date's tickets, as the checkout does. The order, or what stopped it. */
function buy( object $row, array $qty, string $gateway = 'cheque' ): WC_Order|WP_Error {
	$order = order( $row, $qty, $gateway );
	try {
		Ashbi\Events\Tickets\Orders::placed( $order );
	} catch ( Exception $e ) {
		return new WP_Error( method_exists( $e, 'getErrorCode' ) ? (string) $e->getErrorCode() : (string) $e->getCode(), $e->getMessage() );
	}
	return $order;
}
