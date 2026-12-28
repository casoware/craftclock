<?php
/**
 * Availability modes: where they come from, what they mean, and the stock status they lead to.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$in_lookup = static function ( WC_Product $product ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT stock_status FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $product->get_id() ) );
};
$set = static function ( WC_Product $product, ?string $mode, ?int $quantity = null ): WC_Product {
	$product = reload_product( $product );
	Stock::set_availability( $product, $mode, $quantity );
	$product->save();
	return reload_product( $product );
};

// No mode: the tag decides.
$plain  = simple_product();
$tagged = simple_product( array( 'tagged' => true ) );
check( 'default own mode', 'follow', Stock::get_own_mode( $plain ) );
check( 'default mode', '', Stock::get_mode( $plain ) );
check( 'states by tag', array( 'ready_to_ship', 'made_to_order' ), array( Stock::get_state( $plain ), Stock::get_state( $tagged ) ) );
check( 'WooCommerce loads its own class', WC_Product_Simple::class, get_class( $plain ) );

// Modes win over the tag, and variations follow their product.
check( 'ready wins over the tag', 'ready_to_ship', Stock::get_state( $set( $tagged, 'ready' ) ) );
check( 'made to order without the tag', 'made_to_order', Stock::get_state( $set( $plain, 'made_to_order' ) ) );
check( 'back to follow', array( 'follow', '' ), array( Stock::get_own_mode( $plain = $set( $plain, 'follow' ) ), $plain->get_meta( Stock::MODE_META ) ) );

list( $parent, $variations ) = variable_product( array( 'tagged' => true ) );
$set( $parent, 'ready' );
$variations[0] = $set( $variations[0], null );
$variations[1] = $set( $variations[1], 'made_to_order' );
$variations[2] = $set( $variations[2], 'buckets', 4 );
check( 'variation follows its product', array( 'follow', 'ready' ), array( Stock::get_own_mode( $variations[0] ), Stock::get_mode( $variations[0] ) ) );
check( 'variation with its own mode', 'made_to_order', Stock::get_mode( $variations[1] ) );
check( 'only the last counts units', array( false, false, true ), array_map( array( Stock::class, 'is_bucket' ), $variations ) );
check( 'buckets turn on stock management', array( true, 'no', 0 ), array( $variations[2]->get_manage_stock(), $variations[2]->get_backorders(), $variations[2]->get_stock_quantity() ) );
check( 'split by mode', array( array( 'ready' => 3, 'made_to_order' => 0 ), array( 'ready' => 0, 'made_to_order' => 3 ), array( 'ready' => 0, 'made_to_order' => 3 ) ), array_map( static fn( $v ) => array_slice( Stock::allocate( array( array( 'product' => $v, 'quantity' => 3 ) ) )[0], 0, 2 ), $variations ) );

// Values that make no sense.
$refused = static function ( WC_Product $product, ?string $mode, ?int $quantity ): bool {
	try {
		Stock::set_availability( $product, $mode, $quantity );
	} catch ( InvalidArgumentException ) {
		return true;
	}
	return false;
};
check( 'unknown mode', true, $refused( $plain, 'sometimes', null ) );
check( 'negative quantity', true, $refused( $plain, null, -1 ) );
check( 'a second quantity on a variable product', true, $refused( $parent, 'buckets', 1 ) );
check( 'buckets on a grouped product', true, $refused( new WC_Product_Grouped(), 'buckets', 1 ) );
$parent->update_meta_data( Stock::MODE_META, 'buckets' );
$parent->save();
check( 'buckets forced onto a variable product mean follow', '', Stock::get_mode( reload_product( $parent ) ) );
check( 'and its variations use the tag', 'made_to_order', Stock::get_state( reload_product( $variations[0] ) ) );
$parent->delete( true ); // The repair of other cases would come to it first.

// Status in the product, the lookup table and the parent.
foreach ( array( array( 2, 5, 'ready_to_ship', 'instock' ), array( 0, 5, 'made_to_order', 'instock' ), array( 2, 0, 'ready_to_ship', 'instock' ), array( 0, 0, 'out_of_stock', 'outofstock' ) ) as list( $ready, $made, $state, $status ) ) {
	list( $parent, list( $item ) ) = variable_product( array(), array( '1 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
	set_buckets( $item, $ready, $made );
	WC_Post_Data::do_deferred_product_sync();
	$item = reload_product( $item );
	check( "$ready + $made state", $state, Stock::get_state( $item ) );
	check( "$ready + $made status", array( $status, $status, $status ), array( $item->get_stock_status(), $in_lookup( $item ), reload_product( $parent )->get_stock_status() ) );
}

// "Hide out of stock items" follows.
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$listed = array();
foreach ( array( bucket_product( 0, 1 ), bucket_product( 0, 0 ) ) as $item ) {
	$listed[] = $item->is_visible();
}
check( 'listed while units can be made', array( true, false ), $listed );
update_option( 'woocommerce_hide_out_of_stock_items', 'no' );

// Backorders would sell without limit, so they stay off however they were turned on.
$item = bucket_product( 0, 0 );
$item->set_backorders( 'yes' );
$item->save();
$item = reload_product( $item );
check( 'backorders stay off', array( 'no', 'outofstock' ), array( $item->get_backorders(), $item->get_stock_status() ) );

// A stale object that saves something else does not undo the status or the quantity.
$item  = bucket_product( 0, 1 );
$stale = reload_product( $item );
set_buckets( $item, 0, 0 );
$stale->set_name( 'Renamed' );
$stale->save();
check( 'stale save keeps the counts', array( array( 0, 0 ), 'outofstock' ), array( buckets( $item ), reload_product( $item )->get_stock_status() ) );
