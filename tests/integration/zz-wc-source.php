<?php
/**
 * TEMPORARY: print the parts of WooCommerce's source the holds rely on. Removed before the final commit.
 */

require dirname( __DIR__ ) . '/wp.php';
if ( ! shop() ) {
	done();
	return;
}
echo 'WooCommerce ' . WC_VERSION . "\n";
$wc = WP_PLUGIN_DIR . '/woocommerce';
foreach ( array( 'src/StoreApi/Routes/V1/Checkout.php', 'src/StoreApi/Utilities/CheckoutTrait.php', 'src/StoreApi/Routes/V1/CheckoutOrder.php', 'src/StoreApi/Routes/V1/AbstractCartRoute.php', 'includes/class-wc-form-handler.php' ) as $file ) {
	$path = "$wc/$file";
	echo "--- $file\n";
	if ( ! is_readable( $path ) ) {
		echo "(none)\n";
		continue;
	}
	foreach ( file( $path ) as $n => $text ) {
		if ( preg_match( '/order_processed|update_status\(|function get_route_post_response|function get_route_response|function process_payment|requires_nonce|disable_nonce|wc_notice_count|before_pay_action|create_or_update_draft_order\(|validate_cart\(|function load_cart_session|check_cart_items/', $text ) ) {
			printf( "%5d %s", $n + 1, $text );
		}
	}
}
ok( true, 'printed' );
done();
