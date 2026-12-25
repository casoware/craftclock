<?php
/**
 * An item that somebody else keeps for too long, or a database that does not save: no unit is taken or returned twice or
 * lost, WooCommerce does not step in, the order says what is missing, and it is done later.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Order_Stock;
use Casoware\CraftClock\Stock;

require_once dirname( __DIR__ ) . '/rest.php';

global $wpdb;
$key   = api_key( 'administrator' );
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$name  = static fn( int $id ): string => 'cwcc_' . md5( DB_NAME . $wpdb->prefix . $id );
/** Run something while another connection keeps an item. */
$while_kept = static function ( WC_Product $item, callable $callback ) use ( $other, $name ): mixed {
	$other->query( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name( $item->get_id() ) ) );
	update_option( 'cwcc_test_no_waiting', 1 );
	$impatient = static fn( $query ) => preg_replace( '/^(SELECT GET_LOCK\(.*), 10 \)$/', '$1, 0 )', $query );
	add_filter( 'query', $impatient );
	try {
		return $callback();
	} finally {
		remove_filter( 'query', $impatient );
		delete_option( 'cwcc_test_no_waiting' );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name( $item->get_id() ) ) );
	}
};
/** Run something while the database does not change the made-to-order count. */
$while_failing = static function ( WC_Product $item, callable $callback ): mixed {
	$fail = static fn( $query ) => preg_match( '/^\s*UPDATE/i', $query ) && str_contains( $query, Stock::QUANTITY_META ) ? '' : $query;
	add_filter( 'query', $fail );
	try {
		return $callback();
	} finally {
		remove_filter( 'query', $fail );
	}
};
$notes = static fn( WC_Order $order ): array => array_reverse( array_values( array_filter( array_map( static fn( $note ): string => strtok( $note->content, ':' ), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ), static fn( string $text ): bool => str_starts_with( $text, 'Stock' ) && ! str_starts_with( $text, 'Stock hold' ) ) ) );
$taken = static function ( WC_Order $order ): array {
	$meta = line_meta( reload_order( $order ) )[0] + array( '_cwcc_ready_taken' => 0, '_cwcc_made_to_order_taken' => 0, '_reduced_stock' => 0 );
	return array( (int) $meta['_cwcc_ready_taken'], (int) $meta['_cwcc_made_to_order_taken'], (int) $meta['_reduced_stock'] );
};
/** Run the actions that are planned for an order now. Returns how many there were. */
$finish = static function ( WC_Order $order ): int {
	$actions = array_filter( as_get_scheduled_actions( array( 'hook' => Order_Stock::FINISH_ACTION, 'status' => 'pending', 'per_page' => -1 ) ), static fn( $action ): bool => $action->get_args()[0] === $order->get_id() );
	foreach ( array_keys( $actions ) as $id ) {
		ActionScheduler::runner()->process_action( $id );
	}
	return count( $actions );
};
$place = static function ( WC_Product $item, int $quantity ): WC_Order {
	$shopper = new Shopper();
	$shopper->add( $item, $quantity );
	$order = Shopper::order_from( $shopper->checkout( array( 'payment_method' => 'bacs' ) ) );
	return $order;
};
$rest = static fn( string $method, string $route, array $data = array() ): array => rest_api( $key, $method, $route, $data );

foreach ( array( 'kept' => $while_kept, 'not saved' => $while_failing ) as $why => $while ) {
	// Paid.
	$item    = bucket_product( 1, 2 );
	$shopper = new Shopper();
	$shopper->add( $item, 3 );
	$order = create_order( array( array( $item, 3 ) ), 'pending' );
	wc_reserve_stock_for_order( $order );
	$while( $item, static fn() => $order->payment_complete() );
	check( "$why, paid: nothing taken", array( 'processing', array( 1, 2 ), array( 0, 0, 0 ), array( 'Stock not taken yet' ) ), array( reload_order( $order )->get_status(), buckets( $item ), $taken( $order ), $notes( $order ) ) );
	check( "$why, paid: nobody else can buy the units", array( 'ready' => 0, 'made_to_order' => 0 ), Stock::get_free_quantities( reload_product( $item ) ) );
	$while( $item, static fn() => $finish( $order ) );
	check( "$why, paid: tried again without success", array( array( 1, 2 ), array( 'Stock not taken yet' ) ), array( buckets( $item ), $notes( $order ) ) );
	check( "$why, paid: and once more", array( 1, array( 0, 0 ), array( 1, 2, 3 ), array( 'Stock not taken yet', 'Stock taken' ), 0 ), array( $finish( $order ), buckets( $item ), $taken( $order ), $notes( $order ), $finish( $order ) ) );
	check( "$why, paid: the hold is over", '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->wc_reserved_stock WHERE order_id = %d", $order->get_id() ) ) );

	// A part refunded with restock.
	$line = current( reload_order( $order )->get_items() )->get_id();
	$while( $item, static fn() => wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'line_items' => array( $line => array( 'qty' => 1, 'refund_total' => 0 ) ), 'restock_items' => true ) ) );
	check( "$why, refunded: nothing returned", array( array( 0, 0 ), array( 1, 2, 3 ), 'Stock not returned yet' ), array( buckets( $item ), $taken( $order ), $notes( $order )[2] ) );
	check( "$why, refunded: returned once", array( 1, array( 0, 1 ), array( 1, 1, 2 ), 0 ), array( $finish( $order ), buckets( $item ), $taken( $order ), $finish( $order ) ) );

	// Cancelled.
	$while( $item, static fn() => reload_order( $order )->update_status( 'cancelled' ) );
	check( "$why, cancelled: nothing returned", array( array( 0, 1 ), array( 1, 1, 2 ), 'Stock not returned yet' ), array( buckets( $item ), $taken( $order ), $notes( $order )[4] ) );
	check( "$why, cancelled: returned once", array( 1, array( 1, 2 ), array( 0, 0, 0 ), 'Stock returned', 0 ), array( $finish( $order ), buckets( $item ), $taken( $order ), $notes( $order )[5], $finish( $order ) ) );
	wc_increase_stock_levels( $order->get_id() );
	check( "$why, cancelled: not a second time", array( 1, 2 ), buckets( $item ) );

	// Cancelled, and active again before the units were returned: it still has them.
	$order = create_order( array( array( $item, 3 ) ) );
	$while( $item, static fn() => $order->update_status( 'cancelled' ) );
	reload_order( $order )->update_status( 'processing' );
	$finish( $order );
	check( "$why, active again", array( array( 0, 0 ), array( 1, 2, 3 ) ), array( buckets( $item ), $taken( $order ) ) );
	reload_order( $order )->update_status( 'cancelled' );
	check( "$why, and cancelled", array( 1, 2 ), buckets( $item ) );
}

// Paid, with lines that WooCommerce counts by itself. One of them has a mode, so its stock is locked too.
$made  = simple_product( array( 'name' => 'Oak Side Table', 'manage_stock' => true, 'stock_quantity' => 1 ) );
Stock::set_availability( $made, 'made_to_order', null );
$made->save();
$plain = simple_product( array( 'name' => 'Patch Cable', 'manage_stock' => true, 'stock_quantity' => 1 ) );
foreach ( array( 'made to order only' => $made, 'two counts' => bucket_product( 0, 1 ) ) as $what => $item ) {
	$order = create_order( array( array( $item, 1 ), array( $plain, 1 ) ), 'pending' );
	wc_reserve_stock_for_order( $order );
	$while_kept( $item, static fn() => $order->payment_complete() );
	$finish( $order );
	check( "$what and another line: both are taken", array( 0, 0 ), array( array_sum( buckets( $item ) ), buckets( $plain )[0] ) );
	$order->update_status( 'cancelled' );
	check( "$what and another line: both are returned", array( 1, 1 ), array( array_sum( buckets( $item ) ), buckets( $plain )[0] ) );
}

// Edited. The line shows nothing until its units are taken.
$item  = bucket_product( 1, 5 );
$order = create_order( array( array( $item, 1 ) ) );
$line  = current( $order->get_items() )->get_id();
$edit  = array( 'line_items' => array( array( 'id' => $line, 'quantity' => 3 ) ) );
check( 'edited', array( 200, array( 0, 5 ), array( 1, 0, 1 ) ), array( $while_kept( $item, static fn() => $rest( 'PUT', 'orders/' . $order->get_id(), $edit ) )['status'], buckets( $item ), $taken( $order ) ) );
check( 'edited: taken later', array( 1, array( 0, 3 ), array( 1, 2, 3 ), array( 'Stock taken', 'Stock not adjusted yet', 'Stock adjusted' ) ), array( $finish( $order ), buckets( $item ), $taken( $order ), $notes( $order ) ) );

// Another item on the line: the units stay with the old one until both can be changed.
$new  = bucket_product( 0, 3 );
$edit = array( 'line_items' => array( array( 'id' => $line, 'product_id' => $new->get_id(), 'quantity' => 3 ) ) );
check( 'another item', array( 200, array( 0, 3 ), array( 0, 3 ), array( 1, 2, 3 ) ), array( $while_kept( $new, static fn() => $rest( 'PUT', 'orders/' . $order->get_id(), $edit ) )['status'], buckets( $item ), buckets( $new ), $taken( $order ) ) );
check( 'another item: changed later', array( array( 1, 5 ), array( 0, 0 ), array( 0, 3, 3 ) ), array( $finish( $order ) ? buckets( $item ) : null, buckets( $new ), $taken( $order ) ) );

// A deleted line cannot say later what it had, so it is not deleted.
$delete   = array( 'line_items' => array( array( 'id' => $line, 'product_id' => null ) ) );
$response = $while_kept( $new, static fn() => $rest( 'PUT', 'orders/' . $order->get_id(), $delete ) );
check( 'deleted: refused', array( 503, 'casoware_craftclock_busy', 1, array( 0, 0 ) ), array( $response['status'], $response['json']['code'] ?? null, count( reload_order( $order )->get_items() ), buckets( $new ) ) );
check( 'deleted: works later', array( 200, 0, array( 0, 3 ) ), array( $rest( 'PUT', 'orders/' . $order->get_id(), $delete )['status'], count( reload_order( $order )->get_items() ), buckets( $new ) ) );

// Checkout: the shopper is asked to try again, and can.
$item = bucket_product( 0, 1 );
foreach ( array( 'blocks' => 'checkout', 'classic' => 'classic_checkout' ) as $where => $checkout ) {
	$shopper = new Shopper();
	$shopper->add( $item );
	'checkout' === $checkout ? $shopper->cart() : $shopper->open_classic_checkout();
	$response = $while_kept( $item, static fn() => $shopper->$checkout() );
	check( "$where: not placed", array( null, true, array( 0, 1 ) ), array( Shopper::order_from( $response ), str_contains( $response['body'], 'being changed right now' ), buckets( $item ) ) );
	$order = Shopper::order_from( $shopper->$checkout() );
	check( "$where: placed", array( array( 0, 1, 1 ), array( 0, 0 ) ), array( $order ? $taken( $order ) : null, buckets( $item ) ) );
	$order?->update_status( 'cancelled' );
}

// Adjustments over REST: nothing was changed, and the same request works later.
$change = array( 'adjustments' => array( array( 'id' => $item->get_id(), 'request_id' => 'busy-' . wp_rand(), 'made_to_order_quantity' => 1 ) ) );
$adjust = static fn(): array => $rest( 'POST', '/wc-casoware-craftclock/v1/adjustments', $change )['json']['adjustments'][0];
check( 'adjustment', array( 'casoware_craftclock_not_saved', array( 0, 1 ) ), array( $while_kept( $item, $adjust )['error']['code'] ?? null, buckets( $item ) ) );
check( 'adjustment: works later', array( 2, false ), array( $adjust()['made_to_order_quantity'] ?? null, $adjust()['repeated'] === false ) );
