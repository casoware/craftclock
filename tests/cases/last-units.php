<?php
/**
 * Shoppers who check out at the same moment cannot buy more than the stock.
 */

defined( 'ABSPATH' ) || exit;

foreach ( array( 'classic', 'blocks' ) as $path ) {
	$product  = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 2 ) );
	$shoppers = array();
	for ( $i = 0; $i < 4; $i++ ) {
		$shoppers[ $i ] = new Shopper();
		'classic' === $path ? $shoppers[ $i ]->classic_add( $product ) : $shoppers[ $i ]->add( $product );
	}

	$responses = Shopper::checkout_together( $shoppers, 'classic' === $path );
	$orders    = array_filter( array_map( array( Shopper::class, 'order_from' ), $responses ) );

	check( "$path: two of four get an order", 2, count( $orders ) );
	check( "$path: none are left", 0, reload_product( $product )->get_stock_quantity() );
}
