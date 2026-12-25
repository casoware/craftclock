<?php
/**
 * An order for ready and made-to-order units, on both checkouts, next to ordinary items.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

foreach ( array( 'classic', 'blocks' ) as $path ) {
	$bucket               = bucket_product( 2, 5 );
	$tagged               = simple_product( array( 'tagged' => true ) );
	$plain                = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 9 ) );
	list( , $variations ) = variable_product();
	foreach ( array( 'ready', 'made_to_order', 'buckets' ) as $i => $mode ) {
		Stock::set_availability( $variations[ $i ], $mode, null );
		$variations[ $i ]->save();
	}
	set_buckets( $variations[2], 3, 1 );

	$shopper = new Shopper();
	foreach ( array( array( $bucket, 6 ), array( $tagged, 1 ), array( $plain, 2 ), array( $variations[0], 1 ), array( $variations[1], 2 ), array( $variations[2], 1 ) ) as list( $product, $quantity ) ) {
		'classic' === $path ? $shopper->classic_add( $product, $quantity ) : $shopper->add( $product, $quantity );
	}
	$response = 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout();
	$order    = Shopper::order_from( $response ) ?? throw new RuntimeException( "Checkout refused: {$response['body']}" );

	$want = array(
		array( 'Availability' => '1 In Stock, 5 Made to Order', 'Production Lead Time' => '2-3 Weeks', '_cwcc_ready_quantity' => '1', '_cwcc_made_to_order_quantity' => '5', '_cwcc_ready_taken' => '1', '_cwcc_made_to_order_taken' => '5', '_reduced_stock' => '6' ),
		array( 'Availability' => 'Made to Order', 'Production Lead Time' => '2-3 Weeks' ),
		array( 'Availability' => 'In Stock', '_reduced_stock' => '2' ),
		array( 'Availability' => 'In Stock', '_cwcc_ready_quantity' => '1', '_cwcc_made_to_order_quantity' => '0' ),
		array( 'Availability' => 'Made to Order', 'Production Lead Time' => '2-3 Weeks', '_cwcc_ready_quantity' => '0', '_cwcc_made_to_order_quantity' => '2' ),
		array( 'Availability' => 'Made to Order', 'Production Lead Time' => '2-3 Weeks', '_cwcc_ready_quantity' => '0', '_cwcc_made_to_order_quantity' => '1', '_cwcc_ready_taken' => '0', '_cwcc_made_to_order_taken' => '1', '_reduced_stock' => '1' ),
	);
	foreach ( line_meta( $order ) as $i => $meta ) {
		unset( $meta['length'] );
		if ( isset( $want[ $i ]['_cwcc_ready_quantity'] ) ) {
			$want[ $i ]['_cwcc_product_id'] = (string) array_values( $order->get_items() )[ $i ]->get_product()->get_id();
		}
		ksort( $meta );
		ksort( $want[ $i ] );
		check( "$path: line $i", $want[ $i ], array_map( 'strval', $meta ) );
	}
	check( "$path: order flag", 'yes', $order->get_meta( '_cwcc_has_made_to_order' ) );
	check( "$path: counts", array( array( 1, 0 ), array( 3, 0 ), 7 ), array( buckets( $bucket ), buckets( $variations[2] ), reload_product( $plain )->get_stock_quantity() ) );
	check( "$path: order is marked reduced", true, $order->get_order_stock_reduced() );

	$page = visible_text( $shopper->get( $order->get_checkout_order_received_url() )['body'] );
	check( "$path: confirmation shows the split", true, (bool) preg_match( '/1 In Stock, 5 Made to Order/', $page ) );
	check( "$path: and no internal keys", false, str_contains( $page, '_cwcc_' ) );
	$mail = implode( array_column( mails(), 'message' ) );
	check( "$path: mail shows the split", true, str_contains( $mail, '1 In Stock, 5 Made to Order' ) );
	reset_mail();

	// Only ready units.
	set_buckets( $variations[2], 2, 1 );
	$shopper = new Shopper();
	'classic' === $path ? $shopper->classic_add( $variations[2], 2 ) : $shopper->add( $variations[2], 2 );
	$order = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
	check( "$path: ready order flag", 'no', $order->get_meta( '_cwcc_has_made_to_order' ) );
	check( "$path: counts", array( 0, 1 ), buckets( $variations[2] ) );
	check( "$path: still for sale", 'instock', reload_product( $variations[2] )->get_stock_status() );
	check( "$path: no low stock or sold out mail yet but low stock", array(), array_filter( array_column( mails(), 'subject' ), static fn( $s ) => str_contains( $s, 'out of stock' ) || str_contains( strtolower( $s ), 'backorder' ) ) );
}

// The admin order screen does not list the bookkeeping as custom fields.
$hidden = apply_filters( 'woocommerce_hidden_order_itemmeta', array() );
check( 'hidden meta', array(), array_diff( array( '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', '_cwcc_ready_taken', '_cwcc_made_to_order_taken', '_cwcc_product_id' ), $hidden ) );
