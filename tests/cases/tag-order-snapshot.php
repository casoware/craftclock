<?php
/**
 * A store that only uses the tag: what both checkouts store on the order.
 */

defined( 'ABSPATH' ) || exit;

$tagged              = simple_product( array( 'tagged' => true ) );
$plain               = simple_product();
list( , $of_tagged ) = variable_product( array( 'tagged' => true ) );
$made                = array( 'Availability' => 'Made to Order', 'Production Lead Time' => '2-3 Weeks' );

foreach ( array( 'classic', 'blocks' ) as $path ) {
	$order_for = static function ( array $products ) use ( $path ): WC_Order {
		$shopper = new Shopper();
		foreach ( $products as $product ) {
			'classic' === $path ? $shopper->classic_add( $product ) : $shopper->add( $product );
		}
		$response = 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout();
		return Shopper::order_from( $response ) ?? throw new RuntimeException( "Checkout refused: {$response['body']}" );
	};

	$order = $order_for( array( $tagged, $plain, $of_tagged[1] ) );
	check( "$path: order status", 'processing', $order->get_status() );
	check( "$path: order flag", 'yes', $order->get_meta( '_cwcc_has_made_to_order' ) );
	check(
		"$path: line meta",
		array( $made, array( 'Availability' => 'In Stock' ), array( 'length' => '2 m' ) + $made ),
		line_meta( $order )
	);

	$order = $order_for( array( $plain ) );
	check( "$path: plain order flag", 'no', $order->get_meta( '_cwcc_has_made_to_order' ) );
	check( "$path: plain line meta", array( array( 'Availability' => 'In Stock' ) ), line_meta( $order ) );
}
