<?php
/**
 * Stock of ordinary managed products: WooCommerce alone counts it.
 */

defined( 'ABSPATH' ) || exit;

$stock = static fn( WC_Product $product ): int => (int) reload_product( $product )->get_stock_quantity();

$managed             = array( 'manage_stock' => true, 'stock_quantity' => 10 );
$plain               = simple_product( $managed );
$tagged              = simple_product( $managed + array( 'tagged' => true ) );
list( , $variations ) = variable_product( array(), array( '1 m', '2 m' ), $managed );

foreach ( array( 'classic', 'blocks' ) as $path ) {
	$shopper = new Shopper();
	foreach ( array( $plain, $tagged, $variations[0] ) as $product ) {
		'classic' === $path ? $shopper->classic_add( $product, 3 ) : $shopper->add( $product, 3 );
	}
	$order = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
	check( "$path: ordering takes stock", array( 7, 7, 7, 10 ), array_map( $stock, array( $plain, $tagged, ...$variations ) ) );

	$order->update_status( 'cancelled' );
	check( "$path: cancelling returns it", array( 10, 10, 10, 10 ), array_map( $stock, array( $plain, $tagged, ...$variations ) ) );
}

$order = create_order( array( array( $plain, 4 ) ) );
check( 'order made by hand takes stock', 6, $stock( $plain ) );
check( 'and gets no snapshot', array( array(), '' ), array( array_diff_key( line_meta( $order )[0], array( '_reduced_stock' => 0 ) ), $order->get_meta( '_cwcc_has_made_to_order' ) ) );

$item = current( $order->get_items() );
wc_create_refund(
	array(
		'order_id'      => $order->get_id(),
		'amount'        => 10,
		'restock_items' => true,
		'line_items'    => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 10 ) ),
	)
);
check( 'refund with restock returns a unit', 7, $stock( $plain ) );
