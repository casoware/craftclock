<?php
/**
 * The store puts another item on an order line: the units go back to the item they came from, the new item gives its own,
 * and the line says what is true for the new one.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Order_Stock;
use Casoware\CraftClock\Stock;

require_once dirname( __DIR__ ) . '/rest.php';
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

$key  = api_key( 'administrator' );
$line = static fn( WC_Order $order ): WC_Order_Item_Product => current( reload_order( $order )->get_items() );
$data = static fn( WC_Product $item ): array => $item->is_type( 'variation' ) ? array( 'product_id' => $item->get_parent_id(), 'variation_id' => $item->get_id() ) : array( 'product_id' => $item->get_id(), 'variation_id' => 0 );
$body = static fn( WC_Order $order, WC_Product $item, int $quantity ): array => array( 'line_items' => array( $data( $item ) + array( 'id' => $line( $order )->get_id(), 'quantity' => $quantity ) ) );
$rest = static function ( WC_Order $order, WC_Product $item, int $quantity = 1 ) use ( $key, $body ): void {
	check( 'REST accepts the edit', 200, rest_api( $key, 'PUT', 'orders/' . $order->get_id(), $body( $order, $item, $quantity ) )['status'] );
};
$php  = static function ( WC_Order $order, WC_Product $item, int $quantity = 1 ) use ( $line ): void {
	$edited = $line( $order );
	$edited->set_product( reload_product( $item ) );
	$edited->set_quantity( $quantity );
	$edited->save();
};
/** Text, lead time, units taken from each count, and the order's flag. */
$told  = static function ( WC_Order $order ): array {
	$meta = line_meta( $order = reload_order( $order ) )[0];
	return array( $meta['Availability'] ?? '', $meta['Production Lead Time'] ?? '', (int) ( $meta['_cwcc_ready_taken'] ?? 0 ), (int) ( $meta['_cwcc_made_to_order_taken'] ?? 0 ), (int) ( $meta['_reduced_stock'] ?? 0 ), $order->get_meta( '_cwcc_has_made_to_order' ) );
};
$stock = static fn( WC_Product ...$items ): array => array_map( 'buckets', $items );
$make  = static function ( bool $variations ): array {
	if ( ! $variations ) {
		return array( bucket_product( 1, 0 ), bucket_product( 0, 3 ) );
	}
	list( , $items ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
	set_buckets( $items[0], 1, 0 );
	set_buckets( $items[1], 0, 3 );
	return array_map( 'reload_product', $items );
};

foreach ( array( 'REST' => $rest, 'PHP' => $php ) as $where => $edit ) {
	foreach ( array( 'items' => false, 'variations' => true ) as $kind => $variations ) {
		list( $ready, $made ) = $make( $variations );
		$order                = create_order( array( array( $ready, 1 ) ) );
		check( "$where, $kind: placed", array( array( 'In Stock', '', 1, 0, 1, '' ), array( array( 0, 0 ), array( 0, 3 ) ) ), array( $told( $order ), $stock( $ready, $made ) ) );
		$edit( $order, $made );
		check( "$where, $kind: changed", array( array( 'Made to Order', '2-3 Weeks', 0, 1, 1, 'yes' ), array( array( 1, 0 ), array( 0, 2 ) ) ), array( $told( $order ), $stock( $ready, $made ) ) );
		$edit( $order, $made );
		check( "$where, $kind: the same again", array( array( 1, 0 ), array( 0, 2 ) ), $stock( $ready, $made ) );
		$edit( $order, $ready );
		check( "$where, $kind: back", array( array( 'In Stock', '', 1, 0, 1, 'no' ), array( array( 0, 0 ), array( 0, 3 ) ) ), array( $told( $order ), $stock( $ready, $made ) ) );
		$edit( $order, $made, 2 );
		check( "$where, $kind: with another quantity", array( array( 'Made to Order', '2-3 Weeks', 0, 2, 2, 'yes' ), array( array( 1, 0 ), array( 0, 1 ) ) ), array( $told( $order ), $stock( $ready, $made ) ) );
		reload_order( $order )->update_status( 'cancelled' );
		check( "$where, $kind: cancelled", array( array( 1, 0 ), array( 0, 3 ) ), $stock( $ready, $made ) );
	}

	// An item that WooCommerce counts by itself, in both directions.
	$item  = bucket_product( 1, 2 );
	$other = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
	$order = create_order( array( array( $other, 2 ) ) );
	$edit( $order, $item, 2 );
	check( "$where: from another item", array( array( 'Made to Order', '2-3 Weeks', 0, 2, 2, 'yes' ), array( 5, 0 ), array( 1, 0 ) ), array( $told( $order ), ...$stock( $other, $item ) ) );
	$edit( $order, $other, 2 );
	check( "$where: to another item", array( array( 'In Stock', '', 0, 0, 2, 'no' ), array( 3, 0 ), array( 1, 2 ) ), array( $told( $order ), ...$stock( $other, $item ) ) );
	reload_order( $order )->update_status( 'cancelled' );
	check( "$where: and cancelled", array( array( 5, 0 ), array( 1, 2 ) ), $stock( $other, $item ) );

	// Nothing taken yet: what the unpaid order says is about its new item.
	list( $ready, $made ) = $make( false );
	$shopper              = new Shopper();
	$shopper->add( $ready );
	$order = Shopper::order_from( $shopper->checkout() );
	$order->update_status( 'pending' );
	$edit( $order, $made );
	check( "$where: unpaid", array( array( 'Made to Order', '2-3 Weeks', 0, 0, 0, 'yes' ), array( array( 1, 0 ), array( 0, 3 ) ) ), array( $told( $order ), $stock( $ready, $made ) ) );
}

// Edited while the plugin was off. The units are still the ones of the old item.
foreach ( array( 'cancelled', 'deleted', 'refunded' ) as $end ) {
	list( $ready, $made ) = $make( false );
	$order                = create_order( array( array( $ready, 1 ) ) );
	without_plugin( '$i = new WC_Order_Item_Product( ' . $line( $order )->get_id() . ' ); $i->set_product( wc_get_product( ' . $made->get_id() . ' ) ); $i->save();' );
	check( "$end: nothing is claimed about the new item", false, str_contains( visible_text( wc_display_item_meta( $line( $order ), array( 'echo' => false ) ) ), 'In Stock' ) );
	if ( 'cancelled' === $end ) {
		reload_order( $order )->update_status( 'cancelled' );
	} elseif ( 'deleted' === $end ) {
		wc_maybe_adjust_line_item_product_stock( $line( $order ), 0 );
	} else {
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'line_items' => array( $line( $order )->get_id() => array( 'qty' => 1, 'refund_total' => 0 ) ), 'restock_items' => true ) );
	}
	check( "$end: returned to the item they came from", array( array( 1, 0 ), array( 0, 3 ) ), $stock( $ready, $made ) );
}

// Several requests at once, and a cancellation among them.
for ( $round = 1; $round <= 4; $round++ ) {
	list( $ready, $made ) = $make( false );
	$other                = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
	$order                = create_order( array( array( $other, 1 ) ) );
	$route                = 'orders/' . $order->get_id();
	$requests             = array( array( 'PUT', $route, $body( $order, $made, 2 ) ), array( 'PUT', $route, $body( $order, $ready, 1 ) ), array( 'PUT', $route, $body( $order, $made, 2 ) ) );
	$responses            = Shopper::rest_together( $key, $round % 2 ? $requests : array( ...$requests, array( 'PUT', $route, array( 'status' => 'cancelled' ) ) ) );
	check( "together, round $round: accepted", array( 200 ), array_values( array_unique( array_column( $responses, 'status' ) ) ) );
	reload_order( $order )->update_status( 'cancelled' );
	check( "together, round $round: every unit is back where it came from", array( array( 5, 0 ), array( 1, 0 ), array( 0, 3 ) ), $stock( $other, $ready, $made ) );
}

// The way two of them meet: one has read the line while the units of its first item were being returned. When it goes on,
// another one has written a new item, and writes the quantity while this one changes the units.
list( $ready, $made ) = $make( false );
$order                = create_order( array( array( $made, 2 ) ) );
$late                 = $line( $order );
$late->delete_meta_data( '_reduced_stock' );
$late->update_meta_data( '_cwcc_product_id', $ready->get_id() );
$write = static fn( string $key, int $value ) => $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'woocommerce_order_itemmeta', array( 'meta_value' => $value ), array( 'order_item_id' => $late->get_id(), 'meta_key' => $key ) );
$write( '_product_id', $ready->get_id() );
$next = static fn() => $write( '_qty', 1 );
add_action( 'woocommerce_update_product', $next );
Order_Stock::follow_edit( $late );
remove_action( 'woocommerce_update_product', $next );
wc_maybe_adjust_line_item_product_stock( $line( $order ) );
check( 'read half way: units', array( array( 0, 0 ), array( 0, 3 ) ), $stock( $ready, $made ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'read half way: every unit is back where it came from', array( array( 1, 0 ), array( 0, 3 ) ), $stock( $ready, $made ) );

// The order's warning goes with its only made-to-order line.
$ready = bucket_product( 2, 0 );
$made  = bucket_product( 0, 3 );
foreach ( array( 'REST', 'order screen' ) as $where ) {
	$order = create_order( array( array( $ready, 1 ), array( $made, 1 ) ) );
	$id    = array_values( $order->get_items() )[1]->get_id();
	check( "$where: flagged", 'yes', $order->get_meta( '_cwcc_has_made_to_order' ) );
	if ( 'REST' === $where ) {
		rest_api( $key, 'PUT', 'orders/' . $order->get_id(), array( 'line_items' => array( array( 'id' => $id, 'product_id' => null ) ) ) );
	} else {
		wc_save_order_items( $order->get_id(), array( 'order_item_id' => array( $id ), 'order_item_qty' => array( $id => '0' ) ) );
	}
	check( "$where: line deleted", array( 1, 'no' ), array( count( reload_order( $order )->get_items() ), reload_order( $order )->get_meta( '_cwcc_has_made_to_order' ) ) );
}

// An item that is always made, with WooCommerce's own count: the promise follows the quantity.
$item = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
Stock::set_availability( $item, 'made_to_order', null );
$item->save();
$order = create_order( array( array( $item, 1 ) ) );
$rest( $order, $item, 2 );
check( 'always made: raised', array( 'Made to Order', '2', 3, true ), array( line_meta( reload_order( $order ) )[0]['Availability'], line_meta( reload_order( $order ) )[0]['_cwcc_made_to_order_quantity'], reload_product( $item )->get_stock_quantity(), str_contains( visible_text( wc_display_item_meta( $line( $order ), array( 'echo' => false ) ) ), 'Made to Order' ) ) );

// A payment has read the order before another request put an item with one count on the line.
foreach ( array( 'follow', 'made_to_order' ) as $mode ) {
	list( $ready, $made ) = $make( false );
	$other                = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
	Stock::set_availability( $other, $mode, null );
	$other->save();
	$order = create_order( array( array( $made, 2 ) ), 'pending' );
	$early = reload_order( $order );
	$early->get_items();
	$rest( $order, $other, 2 );
	wc_reduce_stock_levels( $early );
	check( "$mode, read before the change: the new item is taken", array( 2, array( 3, 0 ), array( 0, 3 ) ), array( (int) $line( $order )->get_meta( '_reduced_stock' ), ...$stock( $other, $made ) ) );
}

// WooCommerce takes or returns the units of an ordinary item while another request puts one with two counts on the line.
$requests = static fn( WC_Order $order, int $item_id ): array => array(
	'cancelled' => array( 'PUT', "orders/{$order->get_id()}", array( 'status' => 'cancelled' ) ),
	'refunded'  => array( 'POST', "orders/{$order->get_id()}/refunds", array( 'amount' => '1', 'line_items' => array( array( 'id' => $item_id, 'quantity' => 1, 'refund_total' => 1 ) ), 'api_refund' => false, 'api_restock' => true ) ),
	'paid'      => array( 'PUT', "orders/{$order->get_id()}", array( 'status' => 'processing' ) ),
);
// Units left of the ordinary item and of the new one, which has 4.
$expected = array(
	'cancelled' => array( 5, 4 ),
	'refunded'  => array( 5, 3 ),
	'paid'      => array( 5, 2 ),
);
$units = static fn( WC_Product ...$items ): array => array_map( 'array_sum', $stock( ...$items ) );
foreach ( $expected as $name => $counts ) {
	foreach ( array( 'stock', '_product_id', '_qty' ) as $pause ) {
		$other = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
		$item  = bucket_product( 1, 3 );
		$order = create_order( array( array( $other, 1 ) ), 'paid' === $name ? 'pending' : 'processing' );
		$first = array( $requests( $order, $line( $order )->get_id() )[ $name ], array( 'PUT', "orders/{$order->get_id()}", $body( $order, $item, 2 ) ) );
		$first = 'stock' === $pause ? $first : array_reverse( $first ); // Who stops, and who comes in between.
		$first[0][] = array( "X-Test-Pause: $pause" );
		$first[1][] = array( 'X-Test-Wait: 1' );
		check( "$name, pause at $pause: accepted", true, max( array_column( Shopper::rest_together( $key, $first ), 'status' ) ) < 300 );
		check( "$name, pause at $pause: units", $counts, $units( $other, $item ) );
		reload_order( $order )->update_status( 'cancelled' );
		check( "$name, pause at $pause: every unit is back where it came from", array( array( 5, 0 ), array( 1, 3 ) ), $stock( $other, $item ) );
	}
}

// Nobody put another item on a line whose product was deleted for good. It keeps all it says, and no units go anywhere.
$keys  = array( 'Availability', 'Production Lead Time', '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', '_cwcc_ready_taken', '_cwcc_made_to_order_taken', '_reduced_stock', '_cwcc_product_id' );
$kept  = static fn( WC_Order $order ): array => array( ...array_intersect_key( line_meta( reload_order( $order ) )[0], array_flip( $keys ) ), 'flag' => reload_order( $order )->get_meta( '_cwcc_has_made_to_order' ) );
$shown = static fn( WC_Order $order ): array => array_values( array_intersect_key( wp_list_pluck( $line( $order )->get_formatted_meta_data(), 'value', 'key' ), array_flip( $keys ) ) );
$split = array( '1 In Stock, 2 Made to Order', '2-3 Weeks' );
foreach ( array( 'item' => false, 'product of a variation' => true ) as $kind => $variations ) {
	$place  = static function ( string $status = 'processing', int $quantity = 3 ) use ( $variations, $make ): array {
		$item = $make( $variations )[0];
		set_buckets( $item, 1, 2 );
		$item = reload_product( $item );
		return array( create_order( array( array( $item, $quantity ) ), $status ), $item );
	};
	$delete = static fn( WC_Product $item ) => wc_get_product( $item->get_parent_id() ?: $item->get_id() )->delete( true );

	list( $order, $item ) = $place();
	$before               = $kept( $order );
	$delete( $item );
	check( "$kind deleted: the line has no product", false, $line( $order )->get_product() );
	check( "$kind deleted: still shown", $split, $shown( $order ) );
	reset_mail();
	foreach ( array( 'on-hold', 'completed' ) as $status ) {
		reload_order( $order )->update_status( $status );
		check( "$kind deleted, $status: kept", $before, $kept( $order ) );
	}
	check( "$kind deleted: the mail says it", true, str_contains( visible_text( implode( ' ', array_column( mails(), 'message' ) ) ), '1 In Stock, 2 Made to Order' ) );
	wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 1, 'restock_items' => true, 'line_items' => array( $line( $order )->get_id() => array( 'qty' => 1, 'refund_total' => 1 ) ) ) );
	check( "$kind deleted, one unit refunded: kept", $before, $kept( $order ) );
	reload_order( $order )->update_status( 'cancelled' );
	reload_order( $order )->update_status( 'processing' );
	check( "$kind deleted, cancelled and active again: kept", array( $before, '' ), array( $kept( $order ), $line( $order )->get_meta( '_cwcc_units_due' ) ) );

	// Another quantity: the promise follows, as for every other line.
	foreach ( array( 'processing', 'pending' ) as $status ) {
		foreach ( array( 2 => '1 In Stock, 1 Made to Order', 4 => '1 In Stock, 3 Made to Order' ) as $quantity => $text ) {
			list( $order, $item ) = $place();
			reload_order( $order )->update_status( $status );
			$delete( $item );
			$edited = $line( $order );
			$edited->set_quantity( $quantity );
			$edited->save();
			check( "$kind deleted, $status, now $quantity units", array( $text, '2-3 Weeks' ), $shown( $order ) );
		}
	}
	list( $order, $item ) = $place( 'processing', 1 );
	$delete( $item );
	$edited = $line( $order );
	$edited->set_quantity( 2 );
	$edited->save();
	check( "$kind deleted, a unit more of what was in stock", array( 'In Stock' ), $shown( $order ) );

	// Something was still due for it.
	list( $order, $item ) = $place( 'pending' );
	$edited               = $line( $order );
	$edited->update_meta_data( '_cwcc_units_due', $edited->get_id() . ':3:0' );
	$edited->save();
	$delete( $item );
	do_action( Order_Stock::FINISH_ACTION, $order->get_id() );
	check( "$kind deleted: nothing is due", '-', $line( $order )->get_meta( '_cwcc_units_due' ) );

	// Now somebody does put another item on the line.
	foreach ( array( 'processing' => 2, 'pending' => 4 ) as $status => $left ) {
		list( $order, $item ) = $place();
		reload_order( $order )->update_status( $status );
		$delete( $item );
		$new = bucket_product( 0, 4 );
		$rest( $order, $new, 2 );
		check( "$kind deleted, $status, another item instead", array( array( 'Made to Order', '2-3 Weeks' ), array( 0, $left ) ), array( $shown( $order ), buckets( $new ) ) );
		reload_order( $order )->update_status( 'cancelled' );
		check( "$kind deleted, $status, another item instead, cancelled", array( 0, 4 ), buckets( $new ) );
	}
}
