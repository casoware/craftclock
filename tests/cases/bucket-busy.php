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
/** Run the actions that are planned for an order now. Returns how many there were. Each plans the next one, and the last one finds nothing to do. */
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
	check( "$why, paid: and once more", array( 1, array( 0, 0 ), array( 1, 2, 3 ), array( 'Stock not taken yet', 'Stock taken' ), 1, 0 ), array( $finish( $order ), buckets( $item ), $taken( $order ), $notes( $order ), $finish( $order ), $finish( $order ) ) );
	check( "$why, paid: the hold is over", '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->wc_reserved_stock WHERE order_id = %d", $order->get_id() ) ) );

	// A part refunded with restock.
	$line = current( reload_order( $order )->get_items() )->get_id();
	$while( $item, static fn() => wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'line_items' => array( $line => array( 'qty' => 1, 'refund_total' => 0 ) ), 'restock_items' => true ) ) );
	check( "$why, refunded: nothing returned", array( array( 0, 0 ), array( 1, 2, 3 ), 'Stock not returned yet' ), array( buckets( $item ), $taken( $order ), $notes( $order )[2] ) );
	check( "$why, refunded: returned once", array( 1, array( 0, 1 ), array( 1, 1, 2 ), 1 ), array( $finish( $order ), buckets( $item ), $taken( $order ), $finish( $order ) ) );

	// Cancelled.
	$while( $item, static fn() => reload_order( $order )->update_status( 'cancelled' ) );
	check( "$why, cancelled: nothing returned", array( array( 0, 1 ), array( 1, 1, 2 ), 'Stock not returned yet' ), array( buckets( $item ), $taken( $order ), $notes( $order )[4] ) );
	check( "$why, cancelled: returned once", array( 1, array( 1, 2 ), array( 0, 0, 0 ), 'Stock returned', 1 ), array( $finish( $order ), buckets( $item ), $taken( $order ), $notes( $order )[5], $finish( $order ) ) );
	wc_increase_stock_levels( $order->get_id() );
	check( "$why, cancelled: not a second time", array( 1, 2 ), buckets( $item ) );

	// Cancelled, and active again before the units were returned: it still has them.
	$order = create_order( array( array( $item, 3 ) ) );
	$while( $item, static fn() => $order->update_status( 'cancelled' ) );
	$while( $item, static fn() => reload_order( $order )->update_status( 'processing' ) );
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
check( 'edited: taken later', array( 1, array( 0, 3 ), array( 1, 2, 3 ), array( 'Stock taken', 'Stock not adjusted yet', 'Stock taken' ) ), array( $finish( $order ), buckets( $item ), $taken( $order ), $notes( $order ) ) );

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

// An ordinary item instead, and the order is paid before the line knows about it. Its units come and go as its own.
foreach ( array( 'kept then too' => true, 'free by then' => false ) as $when => $is_kept ) {
	$from  = bucket_product( 1, 2 );
	$plain = simple_product( array( 'name' => 'Patch Cable', 'manage_stock' => true, 'stock_quantity' => 5 ) );
	$order = create_order( array( array( $from, 2 ) ), 'pending' );
	$edit  = array( 'line_items' => array( array( 'id' => current( $order->get_items() )->get_id(), 'product_id' => $plain->get_id() ) ) );
	$while_kept( $from, static fn() => $rest( 'PUT', 'orders/' . $order->get_id(), $edit ) );
	$pay = static fn() => reload_order( $order )->payment_complete();
	$is_kept ? $while_kept( $from, $pay ) : $pay();
	$finish( $order );
	check( "ordinary item, $when: taken", array( array( 1, 2 ), 3 ), array( buckets( $from ), buckets( $plain )[0] ) );
	reload_order( $order )->update_status( 'cancelled' );
	check( "ordinary item, $when: returned", array( array( 1, 2 ), 5 ), array( buckets( $from ), buckets( $plain )[0] ) );
}

// What happens to an order before its units are taken. The result is the same as if they had been taken at once.
$paid = static function ( array $lines, WC_Product $kept, ?callable $while = null ) use ( $while_kept ): WC_Order {
	$order = create_order( $lines, 'pending' );
	wc_reserve_stock_for_order( $order );
	( $while ?? $while_kept )( $kept, static fn() => $order->payment_complete() );
	return reload_order( $order );
};
$refund = static function ( WC_Order $order, array $quantities ): void {
	$lines = array_map( static fn( int $quantity ): array => array( 'qty' => $quantity, 'refund_total' => 0 ), array_combine( array_slice( array_keys( $order->get_items() ), 0, count( $quantities ) ), $quantities ) );
	wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'line_items' => $lines, 'restock_items' => true ) );
};
register_post_status( 'wc-in-production', array( 'label' => 'In production', 'public' => true ) );
add_filter( 'wc_order_statuses', static fn( array $statuses ): array => $statuses + array( 'wc-in-production' => 'In production' ) );

$item  = bucket_product( 1, 2 );
$order = $paid( array( array( $item, 3 ) ), $item );
$order->update_status( 'in-production' );
check( 'custom status: nobody else can buy the units', array( 0, 1 ), array( array_sum( Stock::get_free_quantities( reload_product( $item ) ) ), (int) wc_get_held_stock_quantity( reload_product( $item ) ) ) );
$finish( $order );
check( 'custom status: taken, and the order says that it has to be made', array( array( 0, 0 ), 'yes', '1 In Stock, 2 Made to Order' ), array( buckets( $item ), reload_order( $order )->get_meta( '_cwcc_has_made_to_order' ), line_meta( reload_order( $order ) )[0]['Availability'] ?? null ) );

$item  = bucket_product( 1, 2 );
$order = $paid( array( array( $item, 3 ) ), $item );
reload_order( $order )->delete();
$finish( $order );
wc_get_order( $order->get_id() )->untrash();
check( 'trashed and restored: taken', array( 'processing', array( 0, 0 ) ), array( reload_order( $order )->get_status(), buckets( $item ) ) );

$item    = bucket_product( 1, 2 );
$order   = $paid( array( array( $item, 3 ) ), $item );
$process = proc_open( array( 'wp', 'eval', "add_filter( 'query', static fn( \$query ) => preg_match( '/^\\s*UPDATE .* m0/', \$query ) ? posix_kill( getmypid(), 9 ) : \$query ); do_action( '" . Order_Stock::FINISH_ACTION . "', {$order->get_id()} );" ), array( 2 => array( 'file', '/dev/null', 'a' ) ), $pipes );
proc_close( $process );
wp_cache_flush();
check( 'the scheduled action was killed: nothing taken yet', array( 1, 2 ), buckets( $item ) );
$finish( $order );
check( 'the scheduled action was killed: taken by the next one', array( 0, 0 ), buckets( $item ) );

$item  = bucket_product( 1, 2 );
$plain = simple_product( array( 'name' => 'Patch Cable', 'manage_stock' => true, 'stock_quantity' => 5 ) );
$order = $paid( array( array( $item, 3 ), array( $plain, 2 ) ), $item );
$refund( $order, array( 1, 1 ) );
$finish( $order );
check( 'refunded before: only the rest is taken', array( array( 0, 1 ), 4 ), array( buckets( $item ), buckets( $plain )[0] ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'refunded before, and cancelled', array( array( 1, 2 ), 5 ), array( buckets( $item ), buckets( $plain )[0] ) );
$order = $paid( array( array( $item, 3 ) ), $item );
$while_kept( $item, static fn() => $refund( $order, array( 3 ) ) );
$finish( $order );
check( 'all refunded before: nothing is taken', array( 1, 2 ), buckets( $item ) );

// Only the lines that something is due for.
$item  = bucket_product( 1, 1 );
$other_item = bucket_product( 1, 1 );
$order = $paid( array( array( $item, 2 ), array( $other_item, 2 ) ), $other_item, $while_failing );
$refund( $order, array( 2 ) );
$finish( $order );
check( 'the other line was taken and refunded: stays so', array( array( 1, 1 ), array( 0, 0 ) ), array( buckets( $item ), buckets( $other_item ) ) );
$late  = simple_product();
$item  = bucket_product( 1, 5 );
$order = create_order( array( array( $late, 2 ), array( $item, 1 ) ) );
set_buckets( $late, 3, 3 );
$line = array_keys( $order->get_items() )[1];
$while_kept( $item, static fn() => $rest( 'PUT', 'orders/' . $order->get_id(), array( 'line_items' => array( array( 'id' => $line, 'quantity' => 2 ) ) ) ) );
$finish( $order );
check( 'the other line was never counted: stays so', array( array( 3, 3 ), array( 0, 4 ) ), array( buckets( $late ), buckets( $item ) ) );

// An ordinary item put on the line meanwhile: nobody else can buy its unit.
$item  = bucket_product( 1, 2 );
$last  = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 1 ) );
$order = create_order( array( array( $item, 1 ) ) );
$put   = static fn( WC_Product $new ): array => $rest( 'PUT', 'orders/' . $order->get_id(), array( 'line_items' => array( array( 'id' => array_key_first( $order->get_items() ), 'product_id' => $new->get_id() ) ) ) );
$while_kept( $item, static fn() => $put( $last ) );
check( 'ordinary item due: held', 1, (int) wc_get_held_stock_quantity( reload_product( $last ) ) );
$finish( $order );
check( 'ordinary item due: taken', array( 0, 0, array( 1, 2 ) ), array( buckets( $last )[0], (int) wc_get_held_stock_quantity( reload_product( $last ) ), buckets( $item ) ) );

// Cancelled, and then another item is put on the line: other plugins never hear of a return without its counts.
$order = create_order( array( array( $item, 3 ) ) );
$while_kept(
	$item,
	static function () use ( $order, $put, $last ): void {
		reload_order( $order )->update_status( 'cancelled' );
		$put( $last );
	}
);
$heard  = array();
$listen = static function ( $line, $new, $old ) use ( &$heard ): void {
	$heard[] = array( $new, $old );
};
add_action( 'woocommerce_restore_order_item_stock', $listen, 10, 3 );
$finish( $order );
remove_action( 'woocommerce_restore_order_item_stock', $listen );
check( 'cancelled and replaced: returned', array( array( 1, 2 ), array() ), array( buckets( $item ), array_filter( $heard, static fn( array $counts ): bool => in_array( null, $counts, true ) ) ) );

// A copy of the order has the same values on its line. They are not about the copy.
$order = $paid( array( array( $item, 3 ) ), $item );
$copy  = create_order( array( array( $item, 1 ) ), 'pending' );
wc_update_order_item_meta( array_key_first( $copy->get_items() ), Order_Stock::DUE_META, wc_get_order_item_meta( array_key_first( $order->get_items() ), Order_Stock::DUE_META ) );
$finish( $order );
reload_order( $order )->update_status( 'cancelled' );
check( 'copied: holds nothing', array( 1, 2 ), array_values( Stock::get_free_quantities( reload_product( $item ) ) ) );
reload_order( $copy )->delete( true );
check( 'copied: takes nothing', array( 1, 2 ), buckets( $item ) );

// The scheduled action is gone. The next status does it, or it is planned again.
$forget = static fn( WC_Order $order ) => as_unschedule_all_actions( Order_Stock::FINISH_ACTION, array( $order->get_id() ) );
$order  = $paid( array( array( $item, 3 ) ), $item );
$forget( $order );
reload_order( $order )->update_status( 'completed' );
check( 'action gone, completed: taken', array( 0, 0 ), buckets( $item ) );
$while_kept( $item, static fn() => reload_order( $order )->update_status( 'cancelled' ) );
$forget( $order );
do_action( 'woocommerce_cleanup_sessions' );
check( 'action gone, planned again: returned', array( 1, array( 1, 2 ) ), array( $finish( $order ), buckets( $item ) ) );

// The order screen. The first line comes with a new quantity, which is not saved either.
$other_item = bucket_product( 5, 0 );
$item  = bucket_product( 1, 2 );
$order = create_order( array( array( $other_item, 1 ), array( $item, 2 ) ) );
$lines = array_keys( $order->get_items() );
$admin = Shopper::admin();
preg_match( '/"order_item_nonce":"([^"]+)"/', $admin->get( $order->get_edit_order_url() )['body'], $match );
$save  = static fn(): array => $admin->post(
	'/wp-admin/admin-ajax.php',
	array(
		'action'   => 'woocommerce_save_order_items',
		'order_id' => $order->get_id(),
		'security' => $match[1] ?? '',
		'items'    => http_build_query( array( 'order_item_id' => $lines, 'order_item_qty' => array_combine( $lines, array( '3', '0' ) ), 'line_total' => array_combine( $lines, array( '30', '0' ) ), 'line_subtotal' => array_combine( $lines, array( '30', '0' ) ) ) ),
	)
);
$response = $while_kept( $item, $save );
check( 'order screen: a message, and nothing is saved', array( 200, true, 2, array( 4, 0 ), array( 1, 0 ) ), array( $response['status'], str_contains( $response['json']['data']['error'] ?? '', 'being changed right now' ), count( reload_order( $order )->get_items() ), buckets( $other_item ), buckets( $item ) ) );
$save();
check( 'order screen: works later', array( 1, array( 2, 0 ), array( 1, 2 ) ), array( count( reload_order( $order )->get_items() ), buckets( $other_item ), buckets( $item ) ) );

// Deleted for good before the units are returned.
foreach ( array( 'the order' => static fn( WC_Order $order ) => $order->delete( true ), 'the post' => static fn( WC_Order $order ) => wp_delete_post( $order->get_id(), true ) ) as $what => $delete ) {
	if ( 'the post' === $what && 'shop_order' !== get_post_type( $order->get_id() ) ) {
		continue; // Orders have their own tables.
	}
	$item  = bucket_product( 1, 2 );
	$order = create_order( array( array( $item, 3 ) ) );
	$while_kept( $item, static fn() => $order->update_status( 'cancelled' ) );
	$while_kept( $item, static fn() => $delete( reload_order( $order ) ) );
	check( "$what deleted: refused", array( true, array( 0, 0 ) ), array( (bool) wc_get_order( $order->get_id() ), buckets( $item ) ) );
	$delete( reload_order( $order ) );
	check( "$what deleted: units returned first", array( false, array( 1, 2 ) ), array( (bool) wc_get_order( $order->get_id() ), buckets( $item ) ) );
}

// The database does not even store what is due: the next change of the status does it.
$store_nothing = static fn( $query ) => str_contains( $query, Order_Stock::DUE_META ) && ! preg_match( '/^\s*SELECT/i', $query ) ? '' : $query;
$item  = bucket_product( 1, 2 );
$order = create_order( array( array( $item, 3 ), array( $plain, 1 ) ), 'pending' );
add_filter( 'query', $store_nothing );
$while_kept( $item, static fn() => $order->payment_complete() );
remove_filter( 'query', $store_nothing );
check( 'not stored: nothing taken, and a note', array( array( 1, 2 ), 5, true ), array( buckets( $item ), buckets( $plain )[0], str_contains( implode( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) ), 'could not be stored for later' ) ) );
reload_order( $order )->update_status( 'completed' );
check( 'not stored: taken with the next status', array( array( 0, 0 ), 4 ), array( buckets( $item ), buckets( $plain )[0] ) );
add_filter( 'query', $store_nothing );
$while_kept( $item, static fn() => reload_order( $order )->update_status( 'cancelled' ) );
remove_filter( 'query', $store_nothing );
reload_order( $order )->update_status( 'failed' );
check( 'not stored: returned with the next status', array( array( 1, 2 ), 5 ), array( buckets( $item ), buckets( $plain )[0] ) );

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
