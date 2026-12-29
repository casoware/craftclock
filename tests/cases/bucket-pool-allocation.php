<?php
/**
 * One number of units that can be made for all variations of a product: which lines get them, what is for sale, and statuses.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$split = static fn( array ...$lines ): array => array_map( 'array_values', Stock::allocate( array_map( static fn( array $line ): array => array( 'product' => reload_product( $line[0] ), 'quantity' => $line[1] ) + ( isset( $line[2] ) ? array( 'split' => array( 'ready' => $line[2], 'made_to_order' => $line[1] - $line[2] ) ) : array() ), $lines ) ) );
$short = static fn( array ...$lines ): ?array => Stock::find_shortage( array_map( static fn( array $line ): array => array( 'product' => reload_product( $line[0] ), 'quantity' => $line[1] ), $lines ), 0 );

list( $cable, $length ) = pool_product( 2, array( '1 ft' => 2, '3 ft' => 0, '6 ft' => null ) );
list( $one, $three, $six ) = array_values( $length );
check( 'nothing written but the mode', array( array( 2, 2, 0, null ), 'buckets', 'follow' ), array( pool( $cable, $length ), Stock::get_own_mode( $cable ), Stock::get_own_mode( $one ) ) );
check( 'modes', array( 'buckets', 'buckets', 'buckets', '' ), array( Stock::get_mode( $one ), Stock::get_mode( $three ), Stock::get_mode( $six ), Stock::get_mode( $cable ) ) );
check( 'states', array( 'ready_to_ship', 'made_to_order', 'made_to_order' ), array_map( array( Stock::class, 'get_state' ), array_values( $length ) ) );
check( 'from the shelf', array( array( 2, 0, '' ) ), $split( array( $one, 2 ) ) );
check( 'more than the shelf: all from the pool that can', array( array( 1, 2, 'limited' ) ), $split( array( $one, 3 ) ) );
check( 'no count of its own', array( array( 0, 2, '' ) ), $split( array( $six, 2 ) ) );
check( 'the pool goes to the length without units first', array( array( 2, 0, '' ), array( 0, 2, '' ) ), $split( array( $one, 2 ), array( $three, 2 ) ) );
check( 'what is left lets the other switch', array( array( 1, 1, 'switched' ), array( 0, 1, '' ) ), $split( array( $one, 2 ), array( $three, 1 ) ) );
check( 'two lengths without units', array( array( 0, 1, '' ), array( 0, 1, '' ) ), $split( array( $three, 1 ), array( $six, 1 ) ) );
check( 'a line that keeps its split uses up the pool', array( array( 0, 1, '' ), array( 1, 1, 'switched' ) ), $split( array( $six, 1, 0 ), array( $one, 2 ) ) );
check( 'enough', array( null, null, null ), array( $short( array( $one, 2 ), array( $three, 2 ) ), $short( array( $one, 4 ) ), $short( array( $three, 1 ), array( $six, 1 ) ) ) );
check( 'not enough together', array( array( 'key' => 1, 'available' => 1 ), array( 'key' => 1, 'available' => 0 ) ), array( $short( array( $one, 3 ), array( $three, 2 ) ), $short( array( $three, 2 ), array( $six, 1 ) ) ) );

// What a page shows, and how many can be ordered.
$text = static fn( WC_Product $product ): string => trim( wp_strip_all_tags( wc_get_stock_html( reload_product( $product ) ) ) );
check( 'texts', array( 'In Stock', 'Made to Order: 2-3 Weeks', 'Made to Order: 2-3 Weeks' ), array_map( $text, array_values( $length ) ) );
check( 'most that can be ordered', array( 4, 2, 2 ), array_map( static fn( WC_Product $product ): int => (int) apply_filters( 'woocommerce_quantity_input_max', $product->get_max_purchase_quantity(), $product ), array_values( $length ) ) );
check( 'classic cart', array( true, false, true, false ), array( $one->has_enough_stock( 4 ), $one->has_enough_stock( 5 ), $six->has_enough_stock( 2 ), $six->has_enough_stock( 3 ) ) );

// The tag makes no difference, and backorders of a length count for nothing.
list( $tagged, $lengths ) = pool_product( 0, array( 'a' => 1, 'b' => 0, 'c' => null ), array( 'tagged' => true ) );
$b = $lengths['b'];
$b->set_backorders( 'yes' );
$b->save();
WC_Post_Data::do_deferred_product_sync();
$status = static fn( WC_Product $product ): array => array(
	reload_product( $product )->get_stock_status(),
	$GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT stock_status FROM {$GLOBALS['wpdb']->wc_product_meta_lookup} WHERE product_id = %d", $product->get_id() ) ),
	has_term( 'outofstock', 'product_visibility', $product->get_id() ),
);
$in  = array( 'instock', 'instock', false );
$out = array( 'outofstock', 'outofstock', true );
check( 'pool empty: only what is cut', array( $in, $in, $out, $out ), array_map( $status, array( $tagged, ...array_values( $lengths ) ) ) );
check( 'pool empty: tagged, but in stock', 'In Stock', $text( $lengths['a'] ) );
check( 'no backorders', array( 'no', false, false ), array( reload_product( $b )->get_backorders(), reload_product( $b )->is_in_stock(), reload_product( $b )->has_enough_stock( 1 ) ) );

$set = static function ( WC_Product $product, array $props ): void {
	$product = reload_product( $product );
	$product->set_props( $props );
	$product->save();
	WC_Post_Data::do_deferred_product_sync();
};
$set( $lengths['a'], array( 'stock_quantity' => 0 ) );
check( 'nothing can be bought', array( $out, $out, $out, $out ), array_map( $status, array( $tagged, ...array_values( $lengths ) ) ) );
$set( $tagged, array( 'stock_quantity' => 3 ) );
check( 'raised', array( $in, $in, $in, $in ), array_map( $status, array( $tagged, ...array_values( $lengths ) ) ) );
wc_update_product_stock( reload_product( $tagged ), -4 );
WC_Post_Data::do_deferred_product_sync();
check( 'below zero is the same as none', array( $out, $out, $out, $out ), array_map( $status, array( $tagged, ...array_values( $lengths ) ) ) );
$set( $lengths['b'], array( 'stock_quantity' => 2 ) );
check( 'below zero: cut units are for sale', array( array( $in, $out, $in, $out ), array( array( 2, 0, '' ) ), null ), array( array_map( $status, array( $tagged, ...array_values( $lengths ) ) ), $split( array( $lengths['b'], 2 ) ), $short( array( $lengths['b'], 2 ) ) ) );

// Quick edit, bulk edit and imports.
$set( $tagged, array( 'manage_stock' => false, 'backorders' => 'yes', 'stock_quantity' => 5 ) );
$tagged = reload_product( $tagged );
check( 'always counted, never backorders', array( true, 'no', -4 ), array( $tagged->get_manage_stock(), $tagged->get_backorders(), $tagged->get_stock_quantity() ) );

// Only units that a length has itself are changed by its own mode.
list( $cable, $length ) = pool_product( 5, array( 'follow' => 1, 'own' => 0, 'made' => null, 'counted' => 3, 'ready' => null ) );
$mode = static function ( string $name, string $mode, ?int $made = null ) use ( &$length ): void {
	$product = reload_product( $length[ $name ] );
	Stock::set_availability( $product, $mode, $made );
	$product->save();
	WC_Post_Data::do_deferred_product_sync();
	$length[ $name ] = reload_product( $product );
};
store_own_counts( $length['own'] = reload_product( $length['own'] ), 4 );
$mode( 'made', 'made_to_order' );
$mode( 'counted', 'made_to_order' );
$mode( 'ready', 'ready' );
check( 'who uses the pool', array( $cable->get_id(), 0, $cable->get_id(), 0, 0 ), array_map( array( Stock::class, 'get_pool_id' ), array_values( $length ) ) );
check( 'lines', array( array( 0, 1, 'switched' ), array( 0, 4, '' ), array( 0, 2, '' ), array( 0, 3, '' ), array( 2, 0, '' ) ), $split( array( $length['follow'], 1 ), array( $length['own'], 4 ), array( $length['made'], 2 ), array( $length['counted'], 3 ), array( $length['ready'], 2 ) ) );
check( 'an item in stock only uses the pool too', array( array( 'key' => 1, 'available' => 1 ), null ), array( $short( array( $length['ready'], 4 ), array( $length['made'], 2 ) ), $short( array( $length['ready'], 4 ), array( $length['follow'], 2 ) ) ) );
check( 'and never shows the number', 'In Stock', $text( $length['ready'] ) );
set_settings( array( 'ready_text' => '' ) );
check( 'also without a text of its own', 'In stock', $text( $length['ready'] ) );

// Back to an ordinary product.
$set( $cable, array( 'stock_quantity' => 5 ) );
$set( $length['follow'], array( 'stock_quantity' => 0 ) );
check( 'before', 'instock', reload_product( $length['follow'] )->get_stock_status() );
$product = reload_product( $cable );
Stock::set_availability( $product, 'follow', null );
$product->save();
check( 'the number stays, and each has its own status again', array( 5, 'outofstock', 'instock', '' ), array( reload_product( $cable )->get_stock_quantity(), reload_product( $length['follow'] )->get_stock_status(), reload_product( $length['ready'] )->get_stock_status(), Stock::get_mode( reload_product( $length['follow'] ) ) ) );

// The value was never possible on a variable product, and means nothing on one that has it.
list( $old, $variations ) = variable_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ), array( 'x' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
update_post_meta( $old->get_id(), '_cwcc_availability', 'buckets' );
check( 'old value', array( 'follow', '', false ), array( Stock::get_own_mode( reload_product( $old ) ), Stock::get_mode( reload_product( $variations[0] ) ), reload_product( $variations[0] )->has_enough_stock( 1 ) ) );
