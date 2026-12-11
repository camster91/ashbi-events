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
$wc   = WP_PLUGIN_DIR . '/woocommerce/src/StoreApi/Routes/V1/Checkout.php';
$text = file( $wc );
$show = static function ( string $pattern, int $after ) use ( $text ): void {
	foreach ( $text as $n => $line ) {
		if ( preg_match( $pattern, $line ) ) {
			echo "---\n";
			for ( $i = $n; $i < min( count( $text ), $n + $after ); $i++ ) {
				printf( "%5d %s", $i + 1, $text[ $i ] );
			}
		}
	}
};
$show( '/function get_route_response|function get_route_update_response|function create_or_update_draft_order|function get_draft_order/', 40 );
$show( '/function get_route_post_response/', 30 );
ok( true, 'printed' );
done();
