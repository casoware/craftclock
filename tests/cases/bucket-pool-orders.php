<?php
/**
 * Orders for variations that share one number of units that can be made: checkout, holds, payment, returns, edits and mail.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

$lines = static fn( WC_Order $order ): array => array_map( static fn( array $meta ): array => array( $meta['Availability'] ?? '', (int) ( $meta['_cwcc_ready_quantity'] ?? -1 ), (int) ( $meta['_cwcc_made_to_order_quantity'] ?? -1 ), (int) ( $meta['_cwcc_ready_taken'] ?? 0 ), (int) ( $meta['_cwcc_made_to_order_taken'] ?? 0 ) ), line_meta( reload_order( $order ) ) );
$held  = static fn( WC_Order $order ): int => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT SUM( stock_quantity ) FROM {$GLOBALS['wpdb']->wc_reserved_stock} WHERE order_id = %d", $order->get_id() ) );

foreach ( array( 'classic', 'blocks' ) as $path ) {
	$add = static fn( Shopper $shopper, WC_Product $product, int $quantity ): array => 'classic' === $path ? $shopper->post( '/?add-to-cart=' . $product->get_parent_id(), array( 'add-to-cart' => $product->get_parent_id(), 'variation_id' => $product->get_id(), 'quantity' => $quantity, 'attribute_length' => $product->get_attribute( 'length' ) ) ) : $shopper->add( $product, $quantity );
	$buy = static fn( Shopper $shopper ): ?WC_Order => Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );

	// The example: two are cut, two can be made.
	list( $cable, $length ) = pool_product( 2, array( '1 ft' => 2, '3 ft' => 0, '6 ft' => null ) );
	$shopper = new Shopper();
	$add( $shopper, $length['1 ft'], 2 );
	$add( $shopper, $length['3 ft'], 2 );
	$order = $buy( $shopper );
	check( "$path: pool first to the length without units", array( array( array( 'In Stock', 2, 0, 2, 0 ), array( 'Made to Order', 0, 2, 0, 2 ) ), array( 0, 0, 0, null ) ), array( $order ? $lines( $order ) : null, pool( $cable, $length ) ) );
	check( "$path: all sold out", array( 'outofstock', 'outofstock', 'outofstock', 'outofstock' ), array_map( static fn( WC_Product $product ): string => reload_product( $product )->get_stock_status(), array( $cable, ...array_values( $length ) ) ) );
	$order->update_status( 'cancelled' );
	check( "$path: cancelled", array( array( 2, 2, 0, null ), array( 'instock', 'instock', 'instock', 'instock' ) ), array( pool( $cable, $length ), array_map( static fn( WC_Product $product ): string => reload_product( $product )->get_stock_status(), array( $cable, ...array_values( $length ) ) ) ) );

	// More than there is, over two lengths. Each alone would do.
	$shopper = new Shopper();
	$add( $shopper, $length['3 ft'], 1 );
	$add( $shopper, $length['6 ft'], 2 );
	check( "$path: refused together", array( null, true, array( 2, 2, 0, null ) ), array( 'classic' === $path ? null : $buy( $shopper )?->get_id(), str_contains( 'classic' === $path ? $shopper->get( '/classic-cart/' )['body'] : wp_json_encode( $shopper->cart()['errors'] ?? array() ), 'There are not enough units of' ), pool( $cable, $length ) ) );

	// An unpaid order for one length holds units that another one wants.
	$first = new Shopper();
	$add( $first, $length['6 ft'], 1 );
	$unpaid = $buy( $first );
	$unpaid->update_status( 'pending' );
	wc_reserve_stock_for_order( $unpaid );
	check( "$path: returned and held", array( array( 2, 2, 0, null ), 1 ), array( pool( $cable, $length ), $held( $unpaid ) ) );
	$second = new Shopper();
	$add( $second, $length['3 ft'], 2 );
	check( "$path: only one is left", 1, array_sum( Stock::get_free_quantities( reload_product( $length['3 ft'] ) ) ) );
	$order = $buy( $second ); // WooCommerce lowers the quantity in some carts, and refuses in others.
	check( "$path: no more than that", true, ( $order ? $order->get_item_count() : 0 ) <= 1 );
	$order?->update_status( 'cancelled' );
	$third = new Shopper();
	$add( $third, $length['1 ft'], 3 );
	$order = $buy( $third );
	check( "$path: shelf and the rest of the pool", array( array( 2, 1, 2, 1 ), array( 1, 0, 0, null ) ), array( $order ? array_slice( $lines( $order )[0], 1 ) : null, pool( $cable, $length ) ) );
	$unpaid->payment_complete();
	check( "$path: the held one", array( array( 'Made to Order', 0, 1, 0, 1 ), array( 0, 0, 0, null ), 0 ), array( $lines( $unpaid )[0], pool( $cable, $length ), $held( $unpaid ) ) );

	// Refund with restock, of the made-to-order unit first.
	$item = current( reload_order( $order )->get_items() );
	wc_create_refund( array( 'order_id' => $order->get_id(), 'restock_items' => true, 'line_items' => array( $item->get_id() => array( 'qty' => 2, 'refund_total' => 20 ) ) ) );
	check( "$path: refunded", array( 1, 1, 0, null ), pool( $cable, $length ) );
}

// Edited lines.
list( $cable, $length ) = pool_product( 10, array( 'a' => 2, 'b' => null ) );
$order = create_order( array( array( $length['a'], 1 ), array( $length['b'], 1 ) ) );
check( 'by hand', array( array( array( 'Made to Order', 0, 1, 0, 1 ), array( 'Made to Order', 0, 1, 0, 1 ) ), array( 8, 2, null ) ), array( $lines( $order ), pool( $cable, $length ) ) );
$edit = static function ( WC_Order $order, int $index, int $quantity ): void {
	$item = array_values( reload_order( $order )->get_items() )[ $index ];
	$item->set_quantity( $quantity );
	$item->save();
	wc_maybe_adjust_line_item_product_stock( $item );
};
$edit( $order, 1, 4 );
check( 'raised', array( array( 'Made to Order', 0, 4, 0, 4 ), array( 5, 2, null ) ), array( $lines( $order )[1], pool( $cable, $length ) ) );
$edit( $order, 1, 2 );
check( 'lowered', array( array( 'Made to Order', 0, 2, 0, 2 ), array( 7, 2, null ) ), array( $lines( $order )[1], pool( $cable, $length ) ) );

// Another length on the line.
$item = array_values( $order->get_items() )[0];
$item->set_variation_id( $length['b']->get_id() );
$item->save();
check( 'another length', array( array( 'Made to Order', 0, 1, 0, 1 ), array( 7, 2, null ) ), array( $lines( $order )[0], pool( $cable, $length ) ) );

// The product changes its choice, and a length is counted from now on. The units still go back to the pool.
$product = reload_product( $cable );
Stock::set_availability( $product, 'follow', null );
$product->save();
$b = reload_product( $length['b'] );
$b->set_manage_stock( true );
$b->set_stock_quantity( 3 );
$b->save();
reload_order( $order )->update_status( 'cancelled' );
check( 'back to the pool after a change', array( 10, 2, 3 ), pool( $cable, $length ) );
check( 'what the shopper was told stays', 'Made to Order', $lines( $order )[0][0] );

// A length is deleted.
list( $cable, $length ) = pool_product( 10, array( 'a' => 2, 'b' => null ) );
$order = create_order( array( array( $length['a'], 3 ), array( $length['b'], 2 ) ) );
check( 'before', array( 5, 2, null ), pool( $cable, $length ) );
foreach ( $length as $variation ) {
	reload_product( $variation )->delete( true );
}
WC_Post_Data::do_deferred_product_sync();
check( 'without them', array( 5 ), pool( $cable, array() ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'units of deleted lengths go back to the pool', array( 10 ), pool( $cable, array() ) );

// Orders from before the product shared its number: WooCommerce took the units of a from its own count, those of b from the product.
list( $cable, $variations ) = variable_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 20 ), array( 'a', 'b' ) );
$count = static function ( WC_Product $variation, int $quantity ): void {
	$variation = reload_product( $variation );
	$variation->set_manage_stock( true );
	$variation->set_stock_quantity( $quantity );
	$variation->save();
};
$count( $variations[0], 5 );
$order = create_order( array( array( $variations[0], 2 ), array( $variations[1], 3 ) ) );
check( 'WooCommerce took them', array( 17, 3, null ), pool( $cable, $variations ) );
$product = reload_product( $cable );
Stock::set_availability( $product, 'buckets', null );
$product->save();
$count( $variations[1], 4 ); // The table in the editor does this in the same Update, after the product is saved.
$items = array_keys( $order->get_items() );
wc_create_refund( array( 'order_id' => $order->get_id(), 'restock_items' => true, 'line_items' => array_fill_keys( $items, array( 'qty' => 1, 'refund_total' => 10 ) ) ) );
check( 'refunded', array( 18, 4, 4 ), pool( $cable, $variations ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'cancelled', array( 20, 5, 4 ), pool( $cable, $variations ) );

// Units that the store does not have. The order exists, so it gets them, and the number goes below zero as in WooCommerce.
list( $cable, $length ) = pool_product( 1, array( 'a' => 1, 'b' => null ) );
$order = create_order( array( array( $length['b'], 3 ) ) );
check( 'missing', array( array( 'Made to Order', 0, 3, 0, 3 ), array( -2, 1, null ) ), array( $lines( $order )[0], pool( $cable, $length ) ) );
$small = create_order( array( array( $length['a'], 1 ) ) );
check( 'cut units are still sold', array( array( 'In Stock', 1, 0, 1, 0 ), array( -2, 0, null ) ), array( $lines( $small )[0], pool( $cable, $length ) ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'and returned', array( 1, 0, null ), pool( $cable, $length ) );
