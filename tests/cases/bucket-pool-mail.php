<?php
/**
 * WooCommerce's stock mail for a number that variations share: when an order takes it over a threshold, and only then.
 */

defined( 'ABSPATH' ) || exit;
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

list( $cable, $length ) = pool_product( 6, array( 'a' => 3, 'b' => null ), array( 'low_stock_amount' => 4 ) );
$seen = array();
foreach ( array( 'low_stock', 'no_stock' ) as $action ) {
	add_action( "woocommerce_$action", static function ( $product ) use ( &$seen, $action ): void { $seen[] = array( $action, $product->get_id() ); }, 1 );
}
$buy = static function ( string $name, int $quantity ) use ( &$seen, &$length ): array {
	$seen = array();
	create_order( array( array( $length[ $name ], $quantity ) ) );
	return $seen;
};
check( 'above the threshold', array(), $buy( 'b', 1 ) );
check( 'reaches it', array( array( 'low_stock', $cable->get_id() ) ), $buy( 'b', 1 ) );
check( 'not again', array(), $buy( 'b', 1 ) );
check( 'a length has its own threshold', array( array( 'low_stock', $length['a']->get_id() ) ), $buy( 'a', 1 ) );
check( 'empty shelf, and the pool serves it', array(), $buy( 'a', 2 ) );
check( 'last unit', array( array( 'no_stock', $cable->get_id() ) ), $buy( 'b', 3 ) );
check( 'below zero', array(), $buy( 'b', 1 ) );
$subjects = array_column( mails(), 'subject' );
check( 'mails', array( 1, 1 ), array( count( preg_grep( '/low in stock/i', $subjects ) ) - 1, count( preg_grep( '/out of stock/i', $subjects ) ) ) );

// Without units of its own a length has no mail about the last one that can be made. A raised line counts like an order.
list( $cable, $length ) = pool_product( 6, array( 'a' => 0, 'b' => null ), array( 'low_stock_amount' => 4 ) );
$order = create_order( array( array( $length['a'], 1 ) ) );
$item  = current( reload_order( $order )->get_items() );
$raise = static function ( int $quantity ) use ( &$seen, $item ): array {
	$seen = array();
	$item->set_quantity( $quantity );
	$item->save();
	wc_maybe_adjust_line_item_product_stock( $item );
	return $seen;
};
check( 'raised line', array( array( 'low_stock', $cable->get_id() ) ), $raise( 3 ) );
check( 'last unit of a length without its own', array( array( 'no_stock', $cable->get_id() ) ), $buy( 'a', 3 ) );
