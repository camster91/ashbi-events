<?php
/**
 * Every tests/orders/*.php, with orders kept in WooCommerce's own order tables (HPOS). Skipped without WooCommerce.
 */

require dirname( __DIR__ ) . '/wp.php';

use Automattic\WooCommerce\Utilities\OrderUtil;

if ( ! shop() ) {
	done();
	return;
}
$was = OrderUtil::custom_orders_table_usage_is_enabled();
fresh(); // Storage only changes with no orders.
storage( 'hpos' );
same( true, OrderUtil::custom_orders_table_usage_is_enabled(), 'orders are kept in WooCommerce\'s own tables' );
foreach ( glob( dirname( __DIR__ ) . '/orders/*.php' ) ?: array() as $test ) {
	fresh();
	// Each on its own, so one file's variables can't reach the next.
	( static function () use ( $test ): void {
		require $test;
	} )();
}
fresh();
storage( $was ? 'hpos' : 'posts' );
done();
