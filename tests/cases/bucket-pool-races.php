<?php
/**
 * Shoppers with different variations who check out at the same moment cannot buy more units than the product can still make.
 */

defined( 'ABSPATH' ) || exit;

foreach ( array( 'classic', 'blocks' ) as $path ) {
	foreach ( array( 'one unit is left' => 1, 'two are left' => 2 ) as $name => $pool ) {
		for ( $round = 1; $round <= 3; $round++ ) {
			list( $cable, $length ) = pool_product( $pool, array( 'a' => 0, 'b' => null, 'c' => 0, 'd' => null ) );
			$shoppers = array();
			foreach ( $length as $product ) {
				$shopper = new Shopper();
				$shopper->add( $product );
				$shoppers[] = $shopper;
			}
			$orders = array_filter( array_map( array( Shopper::class, 'order_from' ), Shopper::checkout_together( $shoppers, 'classic' === $path ) ) );
			// Now and then WooCommerce gives up on a hold that the database refused three times, and one unit stays.
			check( "$path $round: $name", array( true, array( $pool - count( $orders ), 0, null, 0, null ) ), array( count( $orders ) >= 1 && count( $orders ) <= $pool, pool( $cable, $length ) ) );
		}
	}
}
