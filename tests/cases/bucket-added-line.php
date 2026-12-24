<?php
/**
 * A line is added to a paid order while another request cancels the order and sees the line before it is complete.
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/rest.php';

global $wpdb;
$key  = api_key( 'administrator' );
$meta = static fn( int $id ): array => $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE order_item_id = %d AND meta_key IN ( '_product_id', '_variation_id', '_qty', '_line_total', '_reduced_stock' ) ORDER BY meta_key", $id ), ARRAY_N );

foreach ( array(
	// Value before which the line stops, new status, whether it is a variation.
	array( '_product_id', 'cancelled', false ),
	array( '_product_id', 'pending', false ),
	array( '_variation_id', 'cancelled', true ),
	array( '_qty', 'cancelled', false ),
	array( '_line_total', 'failed', true ),
	array( '_line_tax_data', 'cancelled', false ),
	array( '_reduced_stock', 'cancelled', false ),
) as list( $pause, $status, $is_variation ) ) {
	if ( $is_variation ) {
		$item = variable_product( array(), array( '1 m', '2 m' ) )[1][0];
		set_buckets( $item, 3, 3 );
		$item = reload_product( $item );
	} else {
		$item = bucket_product( 3, 3 );
	}
	$order     = create_order( array( array( $item, 4 ) ) );
	$route     = "orders/{$order->get_id()}";
	$product   = array( 'product_id' => $item->get_parent_id() ?: $item->get_id(), 'variation_id' => $item->get_parent_id() ? $item->get_id() : 0 );
	$name      = "$status before $pause" . ( $is_variation ? ', variation' : '' );
	$responses = Shopper::rest_together(
		$key,
		array(
			array( 'PUT', $route, array( 'line_items' => array( $product + array( 'quantity' => 2 ) ) ), array( "X-Test-Pause: $pause" ) ),
			array( 'PUT', $route, array( 'status' => $status ), array( 'X-Test-Wait: 1' ) ),
		)
	);
	check( "$name: responses", array( 200, 200 ), array_column( $responses, 'status' ) );
	check( "$name: units", array( 3, 3 ), buckets( $item ) );
	$order = reload_order( $order );
	$lines = array_keys( $order->get_items() );
	check( "$name: order", array( $status, 2 ), array( $order->get_status(), count( $lines ) ) );
	check(
		"$name: the added line is whole and holds nothing",
		array( array( '_line_total', '20' ), array( '_product_id', (string) $product['product_id'] ), array( '_qty', '2' ), array( '_variation_id', (string) $product['variation_id'] ) ),
		$meta( end( $lines ) )
	);

	// Returned once: another cancellation finds nothing.
	wc_increase_stock_levels( $order );
	check( "$name: returned once", array( 3, 3 ), buckets( $item ) );
}

// The request that cancels has read a part of the line earlier, without saving it.
$item  = bucket_product( 3, 3 );
$order = create_order( array( array( $item, 2 ) ) );
$line  = current( $order->get_items() )->get_id();
wp_cache_flush();
wp_cache_set( $line, array( '_line_total' => array( '20' ) ), 'order_item_meta' );
wc_increase_stock_levels( wc_get_order( $order->get_id() ) );
check( 'read in part before: units', array( 3, 3 ), buckets( $item ) );
check( 'read in part before: the line holds nothing', '', current( reload_order( $order )->get_items() )->get_meta( '_reduced_stock' ) );
