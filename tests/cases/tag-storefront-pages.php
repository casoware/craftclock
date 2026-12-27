<?php
/**
 * A store that only uses the tag: product page and classic cart and checkout pages.
 */

defined( 'ABSPATH' ) || exit;

$tagged = simple_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 5 ) );
$plain  = simple_product();

$shopper = new Shopper();
$page    = $shopper->get( get_permalink( $tagged->get_id() ) );
check( 'product page loads', 200, $page['status'] );
$text = visible_text( $page['body'] );
check( 'made to order, not in stock', array( true, false ), array( str_contains( $text, 'Made to Order: 2-3 Weeks' ), str_contains( $text, '5 in stock' ) ) );

// The tag changes no other status, and the number of the whole product is not "in stock" for its variations.
$stock = static fn( WC_Product $product ): string => trim( wp_strip_all_tags( wc_get_stock_html( reload_product( $product ) ) ) );
check( 'sold out', 'Out of stock', $stock( simple_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 0 ) ) ) );
check( 'on backorder', 'Available on backorder', $stock( simple_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 0, 'backorders' => 'notify' ) ) ) );
list( , $variations ) = variable_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 20 ), array( 'Short', 'Long' ) );
check( 'variation counted by its product', array( 'Made to Order: 2-3 Weeks', 20 ), array( $stock( $variations[0] ), reload_product( $variations[0] )->get_max_purchase_quantity() ) );
$grouped = new WC_Product_Grouped();
$grouped->set_name( 'Group' );
$grouped->set_status( 'publish' );
$grouped->set_children( array( $tagged->get_id(), $plain->get_id() ) );
$grouped->save();
check( 'grouped product', 1, substr_count( visible_text( $shopper->get( get_permalink( $grouped->get_id() ) )['body'] ), 'Made to Order: 2-3 Weeks' ) );

$shopper->classic_add( $plain );
check( 'no notice for a plain cart', false, str_contains( $shopper->get( '/classic-cart/' )['body'], 'cwcc-order-notice' ) );

$shopper->classic_add( $tagged );
foreach ( array( 'cart', 'checkout' ) as $name ) {
	$body = $shopper->get( "/classic-$name/" )['body'];
	check( "classic $name notice", true, str_contains( $body, 'cwcc-order-notice' ) && str_contains( $body, 'Made to Order: 2-3 Weeks' ) );
	check( "classic $name line", 1, preg_match( '#<dd class="variation-MadetoOrder"><p>2-3 Weeks</p>#', $body ) );
}
