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
check( 'WooCommerce stock text', true, str_contains( $text, '5 in stock' ) );
check( 'no lead time shown on the product page', false, str_contains( $text, '2-3 Weeks' ) );

$shopper->classic_add( $plain );
check( 'no notice for a plain cart', false, str_contains( $shopper->get( '/classic-cart/' )['body'], 'cwcc-order-notice' ) );

$shopper->classic_add( $tagged );
foreach ( array( 'cart', 'checkout' ) as $name ) {
	$body = $shopper->get( "/classic-$name/" )['body'];
	check( "classic $name notice", true, str_contains( $body, 'cwcc-order-notice' ) && str_contains( $body, 'Made to Order: 2-3 Weeks' ) );
	check( "classic $name line", 1, preg_match( '#<dd class="variation-MadetoOrder"><p>2-3 Weeks</p>#', $body ) );
}
