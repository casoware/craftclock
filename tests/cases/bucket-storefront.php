<?php
/**
 * Product page text and cart lines of items with a mode, and the limits of what can be added.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$text = static fn( WC_Product $product ): string => reload_product( $product )->get_availability()['availability'];
$with = static function ( string $mode, array $props = array() ): WC_Product {
	$product = simple_product( $props );
	Stock::set_availability( $product, $mode, null );
	$product->save();
	return $product;
};
$lines = static fn( WC_Cart $cart ): array => array_values( array_map( static fn( array $item ): array => array_column( apply_filters( 'woocommerce_get_item_data', array(), $item ), 'value', 'key' ), $cart->get_cart() ) );

$both    = bucket_product( 2, 5 );
$ready   = bucket_product( 2, 0 );
$made    = bucket_product( 0, 5 );
$empty   = bucket_product( 0, 0 );
$managed = array( 'manage_stock' => true, 'stock_quantity' => 5 );
check( 'ready with more behind', 'In Stock', $text( $both ) );
check( 'ready only', 'In Stock', $text( $ready ) );
check( 'made to order', 'Made to Order: 2-3 Weeks', $text( $made ) );
check( 'none', 'Out of stock', $text( $empty ) );
check( 'mode ready', 'In Stock', $text( $with( 'ready', $managed + array( 'tagged' => true ) ) ) );
check( 'mode made to order', 'Made to Order: 2-3 Weeks', $text( $with( 'made_to_order' ) ) );
check( 'mode made to order, sold out', 'Out of stock', $text( $with( 'made_to_order', array( 'manage_stock' => true, 'stock_quantity' => 0 ) ) ) );
check( 'no mode', '5 in stock', $text( simple_product( $managed ) ) );

$page = visible_text( ( new Shopper() )->get( get_permalink( $made->get_id() ) )['body'] );
check( 'product page shows it', true, str_contains( $page, 'Made to Order: 2-3 Weeks' ) );
check( 'and never 0 in stock', false, str_contains( $page, '0 in stock' ) );

set_settings( array( 'in_stock_value' => 'On the Shelf', 'ready_text' => '', 'made_to_order_text' => '' ) );
check( 'empty texts', array( '2 in stock', '2 in stock', '' ), array( $text( $both ), $text( $ready ), $text( $made ) ) );
set_settings( array( 'ready_text' => '{in_stock_value}!', 'made_to_order_text' => '{made_to_order_label} in {lead_time}' ) );
check( 'own texts', array( 'On the Shelf!', 'Made to Order in 2-3 Weeks' ), array( $text( $both ), $text( $made ) ) );
reset_store();

// Lines.
check( 'ready', array( array( 'Availability' => 'In Stock' ) ), $lines( local_cart( array( array( $both, 2 ) ) ) ) );
check( 'more than are ready', array( array( 'Made to Order' => '2-3 Weeks', 'Note' => 'Only 2 available to ship immediately' ) ), $lines( local_cart( array( array( $both, 5 ) ) ) ) );
check( 'more than can be made', array( array( 'In Stock' => '1', 'Made to Order' => '5 (2-3 Weeks)' ) ), $lines( local_cart( array( array( $both, 6 ) ) ) ) );
check( 'made', array( array( 'Made to Order' => '2-3 Weeks' ) ), $lines( local_cart( array( array( $made, 5 ) ) ) ) );
set_settings( array( 'lead_time' => '', 'show_in_stock' => false ) );
check( 'no lead time', array( array( 'In Stock' => '2', 'Made to Order' => '5' ), array( 'Availability' => 'Made to Order' ), array() ), $lines( local_cart( array( array( $both, 7 ), array( $made, 1 ), array( $ready, 1 ) ) ) ) );
reset_store();

// Several lines of one item share its ready units, in cart order.
add_filter( 'woocommerce_add_cart_item_data', $separate = static fn( array $data ): array => $data + array( 'line' => wp_rand() ) );
$cart = local_cart( array( array( $both, 1 ), array( $made, 1 ), array( $both, 3 ), array( $both, 3 ) ) );
check(
	'lines share the ready units',
	array( array( 'Availability' => 'In Stock' ), array( 'Made to Order' => '2-3 Weeks' ), array( 'In Stock' => '1', 'Made to Order' => '2 (2-3 Weeks)' ), array( 'Made to Order' => '2-3 Weeks', 'Note' => 'Only 2 available to ship immediately' ) ),
	$lines( $cart )
);
check( 'cart check passes', true, $cart->check_cart_item_stock() );
wc_clear_notices();
check( 'one more is refused', false, $cart->add_to_cart( $both->get_id(), 1 ) );
$notice = wc_get_notices( 'error' )[0]['notice'] ?? '';
check( 'with the real total', true, str_contains( $notice, '7' ) && ! str_contains( $notice, '2 in stock' ) );
remove_filter( 'woocommerce_add_cart_item_data', $separate );
wc_clear_notices();

// Limits.
check( 'largest quantity', array( 7, 2, 5 ), array_map( static fn( $p ) => $p->get_max_purchase_quantity(), array( $both, $ready, $made ) ) );
WC()->cart->empty_cart();
check( 'classic add of too many', array( false, true ), array( WC()->cart->add_to_cart( $both->get_id(), 8 ), str_contains( wc_get_notices( 'error' )[0]['notice'], '7' ) ) );
wc_clear_notices();

$shopper = new Shopper();
check( 'blocks add of too many', 400, $shopper->add( $both, 8 )['status'] );
check( 'blocks add of all', 201, $shopper->add( $both, 7 )['status'] );
$shopper->add( $made, 1 );
$items = $shopper->cart()['items'];
check( 'blocks limit', array( 7, 5 ), array_column( array_column( $items, 'quantity_limits' ), 'maximum' ) );
check( 'no "left in stock" badge', array( null, null ), array_column( $items, 'low_stock_remaining' ) );
check( 'no backorder badge', array( false, false ), array_column( $items, 'show_backorder_badge' ) );
check( 'notice', true, $shopper->cart()['extensions']['casoware-craftclock']['has_made_to_order'] );
$shopper = new Shopper();
$shopper->add( $ready );
check( 'low stock badge as usual without made-to-order units', array( 2 ), array_column( $shopper->cart()['items'], 'low_stock_remaining' ) );
check( 'no notice for ready units', false, $shopper->cart()['extensions']['casoware-craftclock']['has_made_to_order'] );
$both->set_low_stock_amount( 1 );
$both->save();
check( 'the low stock threshold itself is unchanged', array( 1, 1 ), array( wc_get_low_stock_amount( reload_product( $both ) ), rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/products/' . $both->get_id() ) )->get_data()['low_stock_amount'] ?? 1 ) );

// Units held by an unfinished order count against what it was promised, or against the ready ones before that is decided.
$held  = bucket_product( 2, 5 );
$other = create_order( array( array( $held, 2 ) ), 'pending' );
wc_reserve_stock_for_order( $other );
check( 'no ready unit is free', array( array( 'Made to Order' => '2-3 Weeks' ) ), $lines( local_cart( array( array( $held, 1 ) ) ) ) );
check( 'product page counts them out', 'Made to Order: 2-3 Weeks', $text( $held ) );
check( 'but not for the order that holds them', array( 'ready' => 2, 'made_to_order' => 5 ), Stock::get_free_quantities( $held, $other->get_id() ) );
check( 'five can still be ordered', array( true, false ), array( ( new Shopper() )->add( $held, 5 )['status'] < 300, ( new Shopper() )->add( $held, 6 )['status'] < 300 ) );
$line = current( $other->get_items() );
$line->update_meta_data( '_cwcc_ready_quantity', 0 );
$line->update_meta_data( '_cwcc_made_to_order_quantity', 2 );
$line->save();
check( 'it was promised made-to-order units', array( 'ready' => 2, 'made_to_order' => 3 ), Stock::get_free_quantities( $held ) );
check( 'so the ready ones are for sale', array( 'In Stock', array( array( 'Availability' => 'In Stock' ) ) ), array( $text( $held ), $lines( local_cart( array( array( $held, 2 ) ) ) ) ) );

// The product page script gets the ready units and the text beyond them, for the items that need it.
$scripts = static fn( WC_Product $product ): string => ( new Shopper() )->get( get_permalink( $product->get_parent_id() ?: $product->get_id() ) )['body'];
check( 'script data', true, str_contains( $scripts( $both ), '"' . $both->get_id() . '":{"ready":2,"text":"Made to Order: 2-3 Weeks\\nOnly 2 available to ship immediately"}' ) );
list( , $variations ) = variable_product();
set_buckets( $variations[1], 1, 1 );
check( 'script data of a variation', true, str_contains( $scripts( $variations[1] ), 'window.cwccProducts || {}, {"' . $variations[1]->get_id() . '":{"ready":1,' ) );
check( 'no script for other items', array( false, false, false ), array_map( static fn( $product ) => str_contains( $scripts( $product ), 'cwccProducts' ), array( $made, $ready, simple_product() ) ) );
