<?php
/**
 * Simultaneous checkouts for the last units, of a simple product or a variation.
 */

defined( 'ABSPATH' ) || exit;

/** Sum of a line meta over orders. */
$sum = static fn( array $orders, string $key ): int => array_sum( array_map( static fn( WC_Order $order ): int => (int) current( $order->get_items() )->get_meta( $key ), $orders ) );

foreach ( array( array( 'classic', false ), array( 'blocks', false ), array( 'classic', true ), array( 'blocks', true ) ) as list( $path, $is_variation ) ) {
	foreach ( array(
		// ready, made to order, shoppers, quantity each, units sold in the end.
		'last ready unit'         => array( 1, 5, 4, 1, 4 ),
		'last made-to-order unit' => array( 0, 2, 5, 1, 2 ),
		'last of both'            => array( 1, 1, 4, 1, 2 ),
		'two each'                => array( 1, 4, 4, 2, 'classic' === $path ? 4 : 5 ), // The Store API lowers the quantity for the last one.
		'half mixed'              => array( 2, 3, 6, 1, 5 ), // Every other cart has an item that makes the order made to order.
	) as $name => list( $ready, $made, $count, $quantity, $possible ) ) {
		if ( $is_variation ) {
			$name                    = "variation, $name";
			list( , list( $item ) )  = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true ) );
			set_buckets( $item, $ready, $made );
			$item = reload_product( $item );
		} else {
			$item = bucket_product( $ready, $made );
		}
		$tagged   = simple_product( array( 'tagged' => true ) );
		$shoppers = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$shoppers[ $i ] = new Shopper();
			'classic' === $path ? $shoppers[ $i ]->classic_add( $item, $quantity ) : $shoppers[ $i ]->add( $item, $quantity );
			if ( str_ends_with( $name, 'half mixed' ) && $i % 2 ) {
				'classic' === $path ? $shoppers[ $i ]->classic_add( $tagged ) : $shoppers[ $i ]->add( $tagged );
			}
		}

		// Whoever is refused tries again, all together, until nobody gets further.
		$orders = array();
		for ( $round = 0; $round < 9 && $shoppers; $round++ ) {
			try {
				$responses = Shopper::checkout_together( array_values( $shoppers ), 'classic' === $path );
			} catch ( RuntimeException ) {
				break; // The classic checkout page has no form once the cart cannot be bought any more.
			}
			$shoppers = array_values( $shoppers );
			foreach ( $responses as $i => $response ) {
				$order = Shopper::order_from( $response );
				if ( $order ) {
					$orders[] = $order;
					unset( $shoppers[ $i ] );
				}
			}
			check( "$path, $name, round $round: ready units promised", true, $sum( $orders, '_cwcc_ready_quantity' ) <= $ready );
		}

		$sold = array_sum( array_map( static fn( WC_Order $order ): int => current( $order->get_items() )->get_quantity(), $orders ) );
		check( "$path, $name: units sold", $possible, $sold );
		list( $ready_left, $made_left ) = buckets( $item );
		check( "$path, $name: units add up", $ready + $made, $ready_left + $made_left + $sold );
		check( "$path, $name: never below zero", true, $ready_left >= 0 && $made_left >= 0 );
		check( "$path, $name: taken as promised", array( $sum( $orders, '_cwcc_ready_quantity' ), $sum( $orders, '_cwcc_made_to_order_quantity' ) ), array( $ready - $ready_left, $made - $made_left ) );
	}
}
