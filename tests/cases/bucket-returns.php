<?php
/**
 * Units go back to the count they came from: cancel, fail, refund, edit, delete, re-activate.
 */

defined( 'ABSPATH' ) || exit;

require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

/** An order for 2 ready and 3 made-to-order units, placed when there were no more, and 0 + 2 units left now. */
$place = static function (): array {
	$item    = bucket_product( 2, 3 );
	$shopper = new Shopper();
	$shopper->add( $item, 5 );
	$order = Shopper::order_from( $shopper->checkout() );
	set_buckets( $item, 0, 2 );
	return array( $item, $order );
};
$line   = static fn( WC_Order $order ): WC_Order_Item_Product => current( reload_order( $order )->get_items() );
$taken  = static fn( WC_Order $order ): array => array( (int) $line( $order )->get_meta( '_cwcc_ready_taken' ), (int) $line( $order )->get_meta( '_cwcc_made_to_order_taken' ), (int) $line( $order )->get_meta( '_reduced_stock' ) );
$refund = static function ( WC_Order $order, int $quantity, bool $restock = true ) use ( $line ): void {
	$result = wc_create_refund(
		array(
			'order_id'      => $order->get_id(),
			'amount'        => $quantity,
			'restock_items' => $restock,
			'line_items'    => array( $line( $order )->get_id() => array( 'qty' => $quantity, 'refund_total' => $quantity ) ),
		)
	);
	check( 'refund created', false, is_wp_error( $result ) );
};
$notes  = static fn( WC_Order $order ): string => implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );
// Quantity edits on the order screen.
$edit = static function ( WC_Order $order, int $quantity ) use ( $line ): void {
	$id = $line( $order )->get_id();
	wc_save_order_items(
		$order->get_id(),
		array(
			'order_item_id'  => array( $id ),
			'order_item_qty' => array( $id => (string) $quantity ),
			'line_total'     => array( $id => (string) ( 10 * $quantity ) ),
			'line_subtotal'  => array( $id => (string) ( 10 * $quantity ) ),
		)
	);
};

foreach ( array( 'cancelled', 'failed', 'pending' ) as $status ) {
	list( $item, $order ) = $place();
	check( "$status: before", array( array( 0, 2 ), array( 2, 3, 5 ) ), array( buckets( $item ), $taken( $order ) ) );
	$order->update_status( $status );
	check( "$status: units return", array( array( 2, 5 ), array( 0, 0, 0 ) ), array( buckets( $item ), $taken( $order ) ) );
	$order->update_status( 'cancelled' );
	check( "$status, then cancelled: only once", array( 2, 5 ), buckets( $item ) );
	reload_order( $order )->update_status( 'processing' );
	check( "$status, then processing: taken again", array( array( 0, 2 ), array( 2, 3, 5 ) ), array( buckets( $item ), $taken( $order ) ) );
	reload_order( $order )->update_status( 'completed' );
	check( "$status, then completed: only once", array( 0, 2 ), buckets( $item ) );
}

// Sold out and back.
$item  = bucket_product( 1, 1 );
$order = create_order( array( array( $item, 2 ) ) );
check( 'sold out', 'outofstock', reload_product( $item )->get_stock_status() );
$order->update_status( 'cancelled' );
check( 'for sale again', array( array( 1, 1 ), 'instock' ), array( buckets( $item ), reload_product( $item )->get_stock_status() ) );

// Refunds with restock: made-to-order units first.
list( $item, $order ) = $place();
$refund( $order, 2 );
check( 'partial refund', array( array( 0, 4 ), array( 2, 1, 3 ) ), array( buckets( $item ), $taken( $order ) ) );
$refund( $order, 2 );
check( 'second partial refund', array( array( 1, 5 ), array( 1, 0, 1 ) ), array( buckets( $item ), $taken( $order ) ) );
check( 'refund note names both counts', true, str_contains( html_entity_decode( $notes( $order ) ), 'ready to ship 0→1, made to order 4→5' ) );
$order = reload_order( $order );
$order->update_status( 'cancelled' );
check( 'cancelled after refunds: no double return', array( 2, 5 ), buckets( $item ) );
reload_order( $order )->update_status( 'processing' );
check( 're-activated: only what was not refunded', array( array( 1, 5 ), array( 1, 0, 1 ) ), array( buckets( $item ), $taken( $order ) ) );

list( $item, $order ) = $place();
$refund( $order, 5 );
check( 'full refund', array( 2, 5 ), buckets( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'full refund, then cancelled', array( 2, 5 ), buckets( $item ) );
reload_order( $order )->update_status( 'processing' );
check( 'full refund, re-activated: all units go out', array( array( 0, 2 ), array( 2, 3, 5 ) ), array( buckets( $item ), $taken( $order ) ) );
$edit( $order, 5 );
check( 'and saved without a change', array( 0, 2 ), buckets( $item ) );

// Two requests that loaded the order before either of them changed it.
list( $item, $order ) = $place();
$both = array( reload_order( $order ), reload_order( $order ) );
array_map( static fn( WC_Order $order ) => $order->get_items(), $both );
wc_increase_stock_levels( $both[0] );
wc_increase_stock_levels( $both[1] );
check( 'returned by two requests', array( array( 2, 5 ), array( 0, 0, 0 ) ), array( buckets( $item ), $taken( $order ) ) );
$both = array( reload_order( $order ), reload_order( $order ) );
array_map( static fn( WC_Order $order ) => $order->get_items(), $both );
wc_reduce_stock_levels( $both[0] );
wc_reduce_stock_levels( $both[1] );
check( 'taken by two requests', array( array( 0, 2 ), array( 2, 3, 5 ) ), array( buckets( $item ), $taken( $order ) ) );

list( $item, $order ) = $place();
$refund( $order, 2, false );
check( 'refund without restock', array( array( 0, 2 ), array( 2, 3, 5 ) ), array( buckets( $item ), $taken( $order ) ) );

set_settings( array( 'restock_made_to_order_to' => 'ready' ) );
list( $item, $order ) = $place();
$refund( $order, 4 );
check( 'setting: refunded units go on the shelf', array( array( 4, 2 ), array( 1, 0, 1 ) ), array( buckets( $item ), $taken( $order ) ) );
list( $item, $order ) = $place();
$order->update_status( 'cancelled' );
check( 'setting: a cancelled order still returns to origin', array( 2, 5 ), buckets( $item ) );
reset_store();

list( $item, $order ) = $place();
$edit( $order, 6 );
check( 'one more', array( array( 0, 1 ), array( 2, 4, 6 ) ), array( buckets( $item ), $taken( $order ) ) );
check( 'one more is promised too', array( '2', '4', '2 In Stock, 4 Made to Order' ), array_map( static fn( $key ) => (string) $line( $order )->get_meta( $key ), array( '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', 'Availability' ) ) );
$edit( $order, 6 );
check( 'saved without a change', array( 0, 1 ), buckets( $item ) );
$edit( $order, 1 );
check( 'five fewer', array( array( 1, 5 ), array( 1, 0, 1 ) ), array( buckets( $item ), $taken( $order ) ) );
check( 'only a ready one is left', array( '1', '0', 'In Stock', '' ), array_map( static fn( $key ) => (string) $line( $order )->get_meta( $key ), array( '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', 'Availability', 'Production Lead Time' ) ) );
check( 'edit note names both counts', true, str_contains( html_entity_decode( $notes( $order ) ), 'ready to ship 0→1, made to order 1→5' ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'edited, then cancelled', array( 2, 5 ), buckets( $item ) );

list( $item, $order ) = $place();
$refund( $order, 1 );
$edit( $order, 5 );
check( 'saved after a refund: nothing moves', array( 0, 3 ), buckets( $item ) );

list( $item, $order ) = $place();
$edit( $order, 0 );
check( 'line removed with quantity 0', array( 2, 5 ), buckets( $item ) );

list( $item, $order ) = $place();
check( 'line deleted', false, wc_maybe_adjust_line_item_product_stock( $line( $order ), 0 ) );
check( 'line deleted: units return', array( 2, 5 ), buckets( $item ) );
$order = reload_order( $order );
$order->remove_item( $line( $order )->get_id() );
$order->save();
$order->update_status( 'cancelled' );
check( 'line deleted, then cancelled', array( 2, 5 ), buckets( $item ) );

// An item added to a paid order.
$extra = bucket_product( 1, 3 );
$order = create_order( array( array( simple_product(), 1 ) ) );
$id    = $order->add_product( $extra, 2 );
$order->save();
wc_maybe_adjust_line_item_product_stock( $order->get_item( $id ) );
check( 'added item', array( array( 0, 2 ), 'yes', '1 In Stock, 1 Made to Order' ), array( buckets( $extra ), reload_order( $order )->get_meta( '_cwcc_has_made_to_order' ), $order->get_item( $id )->get_meta( 'Availability' ) ) );
$order = reload_order( $order );
$order->update_status( 'cancelled' );
check( 'added item, cancelled', array( 1, 3 ), buckets( $extra ) );

// The same over REST, and changed there.
wp_set_current_user( 1 );
$extra = bucket_product( 1, 3 );
$order = create_order( array( array( simple_product(), 1 ) ) );
$rest  = static function ( array $line ) use ( $order ): array {
	$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
	$request->set_body_params( array( 'line_items' => array( $line ) ) );
	$lines = rest_do_request( $request )->get_data()['line_items'];
	return end( $lines );
};
$added = $rest( array( 'product_id' => $extra->get_id(), 'quantity' => 2 ) );
$text  = static fn(): string => (string) reload_order( $order )->get_item( $added['id'] )->get_meta( 'Availability' );
check( 'REST: added item', array( array( 0, 2 ), 'yes', '1 In Stock, 1 Made to Order' ), array( buckets( $extra ), reload_order( $order )->get_meta( '_cwcc_has_made_to_order' ), $text() ) );
$rest( array( 'id' => $added['id'], 'quantity' => 1 ) );
check( 'REST: one fewer', array( array( 0, 3 ), 'In Stock' ), array( buckets( $extra ), $text() ) );
$rest( array( 'id' => $added['id'], 'quantity' => 0 ) );
check( 'REST: removed', array( 1, 3 ), buckets( $extra ) );
wp_set_current_user( 0 );

// The mode changes while the order is open: units still return to where they came from.
list( $item, $order ) = $place();
$item = reload_product( $item );
Casoware\CraftClock\Stock::set_availability( $item, 'follow', null );
$item->save();
$order->update_status( 'cancelled' );
check( 'mode changed, then cancelled', array( 2, 5 ), buckets( $item ) );

// Units taken before the item used buckets all came from the ready count.
$item  = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
$order = create_order( array( array( $item, 3 ) ) );
set_buckets( $item, 2, 4 );
$edit( $order, 4 );
check( 'older order, one more', array( 1, 4 ), buckets( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'older order, cancelled', array( 5, 4 ), buckets( $item ) );

// Other plugins can still keep WooCommerce from touching stock.
$item = bucket_product( 2, 5 );
add_filter( 'woocommerce_can_reduce_order_stock', '__return_false', 50 );
create_order( array( array( $item, 3 ) ) );
remove_filter( 'woocommerce_can_reduce_order_stock', '__return_false', 50 );
check( 'reduction switched off by a filter', array( 2, 5 ), buckets( $item ) );

// Another plugin returns the stock of an order while WooCommerce is at its ordinary line.
$plain = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
foreach ( array( 'woocommerce_reduce_order_item_stock' => 'taken', 'woocommerce_restock_refunded_item' => 'refunded' ) as $hook => $name ) {
	$item   = bucket_product( 1, 3 );
	$order  = create_order( array( array( $item, 3 ), array( $plain, 2 ) ), 'taken' === $name ? 'pending' : 'processing' );
	$return = static function ( $subject ) use ( $order, $plain, $hook, &$return ): void {
		if ( ( is_object( $subject ) ? $subject->get_product_id() : $subject ) === $plain->get_id() ) {
			remove_action( $hook, $return );
			wc_increase_stock_levels( $order->get_id() );
		}
	};
	add_action( $hook, $return );
	if ( 'taken' === $name ) {
		$order->update_status( 'processing' );
	} else {
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'restock_items' => true, 'line_items' => array_map( static fn(): array => array( 'qty' => 1, 'refund_total' => 0 ), $order->get_items() ) ) );
	}
	check( "returned while the other line is $name", array( array( 1, 3 ), 5 ), array( buckets( $item ), reload_product( $plain )->get_stock_quantity() ) );
}

// Other plugins listen to WooCommerce's stock actions. They get the same from these lines as from ordinary ones: a
// product that has the new count, and notes that belong to stock.
$told = array();
add_action( 'woocommerce_reduce_order_item_stock', static function ( $item, $change ) use ( &$told ): void {
	$told['reduce'][] = array( $change['from'], $change['to'], $change['product']->get_stock_quantity(), $change['product']->get_stock_status(), $change['product']->get_meta( '_cwcc_made_to_order_quantity' ) );
}, 10, 2 );
add_action( 'woocommerce_restore_order_item_stock', static function ( $item, $new, $old ) use ( &$told ): void {
	$told['restore'][] = array( $old, $new, $item->get_product()->get_stock_quantity(), $item->get_product()->get_stock_status(), $item->get_product()->get_meta( '_cwcc_made_to_order_quantity' ) );
}, 10, 3 );
add_action( 'woocommerce_restock_refunded_item', static function ( $id, $old, $new, $order, $product ) use ( &$told ): void {
	$told['refund'][] = array( $old, $new, $product->get_stock_quantity(), $product->get_stock_status(), $product->get_meta( '_cwcc_made_to_order_quantity' ) );
}, 10, 5 );
add_filter( 'woocommerce_refund_restock_note', static function ( $note, $old, $new, $order, $product ) use ( &$told ): string {
	$told['note'][] = array( $old, $new, $product->get_stock_quantity() );
	return "$note Checked.";
}, 10, 5 );
$ours   = bucket_product( 3, 1 );
$theirs = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 3 ) );
$order  = create_order( array( array( $ours, 4 ), array( $theirs, 3 ) ) );
$lines  = array_map( static fn(): array => array( 'qty' => 2, 'refund_total' => 0 ), $order->get_items() );
wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'restock_items' => true, 'line_items' => $lines ) );
$notes = wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'internal' ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'actions: taken', array( array( 3, 0, 0, 'outofstock', '0' ), array( 3, 0, 0, 'outofstock', '' ) ), $told['reduce'] );
check( 'actions: refunded', array( array( 0, 1, 1, 'instock', '1' ), array( 0, 2, 2, 'instock', '' ) ), $told['refund'] );
check( 'filter: note of a refund', array( array( 0, 1, 1 ), array( 0, 2, 2 ) ), $told['note'] );
check( 'actions: cancelled', array( array( 1, 3, 3, 'instock', '1' ), array( 2, 3, 3, 'instock', '' ) ), $told['restore'] );
check( 'both notes went through the filter', 2, count( array_filter( $notes, static fn( $note ): bool => str_ends_with( $note->content, 'Checked.' ) ) ) );
$groups = array();
foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
	if ( preg_match( '/^(Stock (taken|returned|levels reduced|levels increased):|Item #)/', $note->content, $match ) ) {
		$groups[ $match[1] ] = get_comment_meta( $note->id, 'note_group', true );
	}
}
ksort( $groups );
check( 'notes are in the group of stock notes', array( 'Item #' => 'product_stock', 'Stock levels increased:' => 'product_stock', 'Stock levels reduced:' => 'product_stock', 'Stock returned:' => 'product_stock', 'Stock taken:' => 'product_stock' ), $groups );
