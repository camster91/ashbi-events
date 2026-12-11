<?php
/**
 * Set WooCommerce up for the tests, once it's installed. Run with `wp eval-file`. Safe to run again.
 * No live payments: only cheque, bank transfer and cash on delivery.
 */

update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_store_pages_only', 'no' );
update_option( 'woocommerce_currency', 'USD' );
update_option( 'woocommerce_onboarding_profile', array( 'skipped' => true ) );
update_option( 'woocommerce_task_list_hidden', 'yes' );
update_option( 'woocommerce_show_marketplace_suggestions', 'no' );
update_option( 'woocommerce_allow_tracking', 'no' );
delete_transient( '_wc_activation_redirect' );
// No mini cart added to the theme's header by itself: its markup isn't ours to check in the browser tests.
update_option( 'woocommerce_hooked_blocks_version', 'no' );

$gateways = WC()->payment_gateways()->payment_gateways();
foreach ( array( 'cheque', 'bacs', 'cod' ) as $id ) {
	if ( ! isset( $gateways[ $id ] ) ) {
		fwrite( STDERR, "No {$id} payment method.\n" );
		exit( 1 );
	}
	$gateways[ $id ]->update_option( 'enabled', 'yes' );
}
$gateways['cod']->update_option( 'enable_for_virtual', 'yes' );

// The old-style checkout, for tests of both checkouts. WooCommerce's own Checkout page uses the block.
$page = (int) get_option( 'ashbev_test_classic_checkout' );
if ( ! $page || 'publish' !== get_post_status( $page ) ) {
	$page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Classic checkout',
			'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
		)
	);
	update_option( 'ashbev_test_classic_checkout', $page );
}
echo 'WooCommerce ' . WC_VERSION . " is set up for the tests.\n";
