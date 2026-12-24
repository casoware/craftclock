<?php
/**
 * The rule for a whole cart: once an order contains a made-to-order unit, items that can be made to order are.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$split = static fn( array ...$lines ): array => array_map( 'array_values', Stock::allocate( array_map( static fn( array $line ): array => array( 'product' => $line[0], 'quantity' => $line[1] ), $lines ) ) );
$with  = static function ( string $mode ): WC_Product {
	$product = simple_product();
	Stock::set_availability( $product, $mode, null );
	$product->save();
	return $product;
};

$cable  = bucket_product( 2, 5 );
$shelf  = bucket_product( 4, 0 );
$plain  = simple_product();
$tagged = simple_product( array( 'tagged' => true ) );
$ready  = $with( 'ready' );
$made   = $with( 'made_to_order' );
check( 'one', array( array( 1, 0, '' ) ), $split( array( $cable, 1 ) ) );
check( 'as many as are ready', array( array( 2, 0, '' ), array( 1, 0, '' ), array( 1, 0, '' ) ), $split( array( $cable, 2 ), array( $plain, 1 ), array( $ready, 1 ) ) );
check( 'one more: all made to order', array( array( 0, 3, 'limited' ), array( 1, 0, '' ) ), $split( array( $cable, 3 ), array( $ready, 1 ) ) );
check( 'more than can be made', array( array( 1, 5, 'limited' ) ), $split( array( $cable, 6 ) ) );
check( 'next to a tagged item', array( array( 0, 1, 'switched' ), array( 0, 1, '' ) ), $split( array( $cable, 1 ), array( $tagged, 1 ) ) );
check( 'next to an item in the mode', array( array( 0, 1, '' ), array( 0, 2, 'switched' ) ), $split( array( $made, 1 ), array( $cable, 2 ) ) );
check( 'what cannot be made stays ready', array( array( 4, 0, '' ), array( 0, 1, 'switched' ), array( 1, 0, '' ), array( 0, 1, '' ) ), $split( array( $shelf, 4 ), array( $cable, 1 ), array( $ready, 1 ), array( $made, 1 ) ) );
$second = bucket_product( 3, 1 );
check( 'two items, both ready', array( array( 2, 0, '' ), array( 3, 0, '' ) ), $split( array( $cable, 2 ), array( $second, 3 ) ) );
check( 'two items, one short', array( array( 0, 3, 'limited' ), array( 1, 1, 'switched' ) ), $split( array( $cable, 3 ), array( $second, 2 ) ) );
check( 'two lines of one item', array( array( 0, 1, 'limited' ), array( 0, 2, 'limited' ) ), $split( array( $cable, 1 ), array( $cable, 2 ) ) );
$fixed = Stock::allocate( array( array( 'product' => $cable, 'quantity' => 1 ), array( 'product' => $second, 'quantity' => 1, 'split' => array( 'ready' => 0, 'made_to_order' => 1 ) ) ) );
check( 'a line that is decided keeps its split and counts', array( 1, 1 ), array_column( $fixed, 'made_to_order' ) );

// The notice says that ordering separately is faster, only where that is true and a mode is used.
$hint   = 'To get them sooner, please place a separate order for them.';
$notice = static function ( array $lines, string $page = 'cart' ) use ( $hint ): bool {
	local_cart( $lines );
	WC()->cart->calculate_totals();
	return str_contains( capture( static fn() => do_action( 'cart' === $page ? 'woocommerce_before_cart_totals' : 'woocommerce_review_order_before_payment' ) ), $hint );
};
check( 'hint: switched', array( true, true ), array( $notice( array( array( $cable, 1 ), array( $tagged, 1 ) ) ), $notice( array( array( $cable, 1 ), array( $tagged, 1 ) ), 'checkout' ) ) );
check( 'hint: plain item next to a mode', true, $notice( array( array( $made, 1 ), array( $plain, 1 ) ) ) );
check( 'no hint: nothing could ship sooner', false, $notice( array( array( $made, 1 ), array( $cable, 3 ) ) ) );
check( 'no hint: nothing made to order', false, $notice( array( array( $cable, 1 ), array( $plain, 1 ) ) ) );
check( 'no hint: no mode in the cart', false, $notice( array( array( $tagged, 1 ), array( $plain, 1 ) ) ) );
set_settings( array( 'mixed_text' => '' ) );
check( 'no hint: switched off', false, $notice( array( array( $cable, 1 ), array( $tagged, 1 ) ) ) );
reset_store();

// The same in a real cart on both checkouts, while it is edited.
foreach ( array( 'classic', 'blocks' ) as $path ) {
	$cable   = bucket_product( 2, 5 );
	$table   = simple_product( array( 'tagged' => true ) );
	$shopper = new Shopper();
	$add     = static fn( WC_Product $product, int $quantity ) => 'classic' === $path ? $shopper->classic_add( $product, $quantity ) : $shopper->add( $product, $quantity );
	$add( $cable, 1 );
	$add( $table, 1 );
	$cart  = $shopper->cart();
	$lines = static fn( array $cart ): array => array_map( static fn( array $item ): array => array_column( $item['item_data'], 'value', 'key' ), $cart['items'] );
	check( "$path: switched", array( 'Made to Order' => '2-3 Weeks', 'Note' => 'Made to order because this order contains other made-to-order items' ), $lines( $cart )[0] );
	check( "$path: hint in the blocks", array( true, true ), array( str_contains( $cart['extensions']['casoware-craftclock']['cart_text'], $hint ), str_contains( $cart['extensions']['casoware-craftclock']['checkout_text'], $hint ) ) );
	$shopper->remove( $cart['items'][1]['key'] );
	$cart = $shopper->cart();
	check( "$path: switched back", array( array( array( 'Availability' => 'In Stock' ) ), false ), array( $lines( $cart ), $cart['extensions']['casoware-craftclock']['has_made_to_order'] ) );
	$add( $table, 1 );
	$shopper->cart();
	$order = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
	check( "$path: order", array( 'Made to Order', array( 2, 4 ) ), array( line_meta( $order )[0]['Availability'], buckets( $cable ) ) );
	check( "$path: no hint on the order", false, str_contains( $shopper->get( $order->get_checkout_order_received_url() )['body'], $hint ) );

	// A shopper who only buys the cable still gets the ready ones, also while the other order is unpaid.
	$order->update_status( 'pending' );
	check( "$path: returned", array( 2, 5 ), buckets( $cable ) );
	wc_reserve_stock_for_order( $order );
	$next = new Shopper();
	'classic' === $path ? $next->classic_add( $cable, 2 ) : $next->add( $cable, 2 );
	$second = Shopper::order_from( 'classic' === $path ? $next->classic_checkout() : $next->checkout() );
	check( "$path: next shopper", array( 'In Stock', array( 0, 5 ) ), array( line_meta( $second )[0]['Availability'], buckets( $cable ) ) );
	$order->payment_complete();
	check( "$path: both as promised", array( 0, 4 ), buckets( $cable ) );
	reload_order( $order )->update_status( 'cancelled' );
	wc_create_refund( array( 'order_id' => $second->get_id(), 'restock_items' => true, 'line_items' => array( current( $second->get_items() )->get_id() => array( 'qty' => 1, 'refund_total' => 10 ) ) ) );
	check( "$path: cancelled and refunded", array( 1, 5 ), buckets( $cable ) );
}

// Without a checkout the same rule applies when stock is taken.
$cable = bucket_product( 2, 5 );
$order = create_order( array( array( $cable, 1 ), array( $tagged, 1 ) ) );
check( 'by hand', array( 'Made to Order', array( 2, 4 ) ), array( line_meta( $order )[0]['Availability'], buckets( $cable ) ) );
