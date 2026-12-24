<?php
/**
 * WooCommerce older than the plugin needs for availability per item: only the product tag counts, as in 1.0.0. Items
 * that have such a setting sell like any other item.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Order_Stock;
use Casoware\CraftClock\Stock;

/** An item with a setting from when WooCommerce was newer. */
$stored = static function ( string $mode, array $props = array(), int $made = 0 ): WC_Product {
	$item = simple_product( $props );
	$item->update_meta_data( Stock::MODE_META, $mode );
	$item->update_meta_data( Stock::QUANTITY_META, $made );
	$item->save();
	return reload_product( $item );
};
$count = static fn( WC_Product $item ): array => buckets( $item );
$place = static function ( Shopper $shopper, string $path ): ?WC_Order {
	return Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
};
$text = static function ( WC_Order $order ): array {
	$meta = line_meta( $order )[0];
	return array( $meta['Availability'] ?? '', $meta['Production Lead Time'] ?? '', $order->get_meta( '_cwcc_has_made_to_order' ), $meta['_cwcc_ready_quantity'] ?? null, $meta['_cwcc_ready_taken'] ?? null );
};

check( 'not supported', false, Stock::is_supported() );
( new Shopper() )->get( '/' );
check( 'and remembered, to repair items later', 'no', get_option( 'cwcc_supported' ) );
$counted = array( 'manage_stock' => true, 'stock_quantity' => 2 );

// The tag decides, whatever the setting says.
foreach ( array( 'ready', 'made_to_order', 'buckets' ) as $mode ) {
	foreach ( array( false, true ) as $tagged ) {
		foreach ( array( 'classic', 'blocks' ) as $path ) {
			$name = "$path, $mode" . ( $tagged ? ', tagged' : '' );
			$item = $stored( $mode, $counted + array( 'tagged' => $tagged ), 5 );
			check( "$name: loaded as WooCommerce does", array( WC_Product_Simple::class, '' ), array( get_class( $item ), Stock::get_mode( $item ) ) );
			$shopper = new Shopper();
			'classic' === $path ? $shopper->classic_add( $item, 2 ) : $shopper->add( $item, 2 );
			$order = $place( $shopper, $path );
			check( "$name: as in 1.0.0", $tagged ? array( 'Made to Order', '2-3 Weeks', 'yes', null, null ) : array( 'In Stock', '', 'no', null, null ), $order ? $text( $order ) : null );
			check( "$name: only the shelf counts", array( 0, 5 ), $count( $item ) );
			check( "$name: nothing more is sold", 400, ( new Shopper() )->add( $item, 1 )['status'] );
			$order?->update_status( 'cancelled' );
			check( "$name: cancelled", array( 2, 5 ), $count( $item ) );
		}
	}
}

// Settings do not limit or change what a store does to the item.
$item = $stored( 'buckets', $counted, 5 );
$item->set_manage_stock( false );
$item->save();
check( 'stock management can be turned off', array( false, true ), array( reload_product( $item )->get_manage_stock(), reload_product( $item )->is_in_stock() ) );
$item = $stored( 'buckets', $counted, 5 );
$item->set_stock_quantity( 0 );
$item->set_backorders( 'notify' );
$item->save();
check( 'and backorders on', array( 'notify', 'onbackorder' ), array( reload_product( $item )->get_backorders(), reload_product( $item )->get_stock_status() ) );
$page = visible_text( ( new Shopper() )->get( get_permalink( $stored( 'made_to_order' )->get_id() ) )['body'] );
check( 'no text on the product page', false, str_contains( $page, '2-3 Weeks' ) );
check( 'nothing to repair', 'outofstock', ( static function () use ( $stored ): string {
	$item = $stored( 'buckets', array( 'manage_stock' => true, 'stock_quantity' => 0 ), 5 );
	Stock::repair();
	return reload_product( $item )->get_stock_status();
} )() );

$item = $stored( 'buckets', array( 'manage_stock' => true, 'stock_quantity' => 0 ), 5 );
update_post_meta( $item->get_id(), '_stock_status', 'instock' ); // As the plugin left it with a newer WooCommerce.
check( 'nothing on the shelf is out of stock', array( false, 400 ), array( reload_product( $item )->is_in_stock(), ( new Shopper() )->add( $item, 1 )['status'] ) );

/** An order that was placed and took 2 ready and 3 made-to-order units when WooCommerce was newer. */
$placed = static function ( string $status = 'processing' ) use ( $stored ): array {
	$item  = $stored( 'buckets', array( 'manage_stock' => true, 'stock_quantity' => 5 ), 1 );
	$order = create_order( array( array( $item, 5 ) ), $status );
	$line  = current( $order->get_items() );
	$metas = array( 'Availability' => '2 In Stock, 3 Made to Order', 'Production Lead Time' => '2-3 Weeks', '_cwcc_ready_quantity' => 2, '_cwcc_made_to_order_quantity' => 3 );
	$metas = 'processing' === $status ? $metas + array( '_cwcc_ready_taken' => 2, '_cwcc_made_to_order_taken' => 3 ) : $metas;
	foreach ( $metas as $key => $value ) {
		$line->update_meta_data( $key, $value );
	}
	$line->save();
	$order->update_meta_data( '_cwcc_has_made_to_order', 'yes' );
	$order->save();
	return array( $item, reload_order( $order ) );
};
list( $item, $order ) = $placed();
check( 'before', array( 0, 1 ), $count( $item ) );
$order->update_status( 'cancelled' );
check( 'cancelled: units return to the count they came from', array( 2, 4 ), $count( $item ) );
check( 'the order keeps its text', array( '2 In Stock, 3 Made to Order', '2-3 Weeks', 'yes' ), array_slice( $text( reload_order( $order ) ), 0, 3 ) );

list( $item, $order ) = $placed();
wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'restock_items' => true, 'line_items' => array( current( $order->get_items() )->get_id() => array( 'qty' => 4, 'refund_total' => 0 ) ) ) );
check( 'refunded', array( 1, 4 ), $count( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'refunded, then cancelled', array( 2, 4 ), $count( $item ) );

list( $item, $order ) = $placed();
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
$line = current( $order->get_items() );
wc_save_order_items( $order->get_id(), array( 'order_item_id' => array( $line->get_id() ), 'order_item_qty' => array( $line->get_id() => '1' ), 'line_total' => array( $line->get_id() => 10 ), 'line_subtotal' => array( $line->get_id() => 10 ) ) );
check( 'lowered to 1', array( array( 1, 4 ), 'In Stock' ), array( $count( $item ), $text( reload_order( $order ) )[0] ) );

// Unpaid: WooCommerce takes the units, and all of them from the shelf.
list( $item, $order ) = $placed( 'pending' );
$page = visible_text( ( new Shopper() )->get( $order->get_checkout_payment_url() )['body'] );
check( 'pay page shows what was told', true, str_contains( $page, '2 In Stock, 3 Made to Order' ) );
$order->payment_complete();
check( 'paid', array( array( 0, 1 ), '2 In Stock, 3 Made to Order' ), array( $count( $item ), $text( reload_order( $order ) )[0] ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'paid, then cancelled', array( 5, 1 ), $count( $item ) );

// The REST API takes back what it gave, and refuses changes that would do nothing.
require_once dirname( __DIR__ ) . '/rest.php';
$key = api_key();
foreach ( array( 'ready', 'made_to_order', 'buckets', 'follow' ) as $mode ) {
	$item     = $stored( $mode, $counted, 5 );
	$route    = "products/{$item->get_id()}";
	$response = rest_api( $key, 'PUT', $route, array( 'regular_price' => '12' ) + rest_api( $key, 'GET', $route )['json'] );
	check( "REST, $mode: sent back as read", array( 200, '12', $mode, 'buckets' === $mode ? 5 : null ), array( $response['status'], $response['json']['regular_price'] ?? $response['json']['message'], $response['json']['casoware_craftclock']['availability'] ?? null, $response['json']['casoware_craftclock']['made_to_order_quantity'] ?? null ) );
	check( "REST, $mode: stored", array( 2, 5 ), $count( $item ) );
	foreach ( array( array( 'availability' => 'ready' === $mode ? 'follow' : 'ready' ), array( 'made_to_order_quantity' => 6 ), array( 'availability' => $mode === 'follow' ? '' : $mode, 'made_to_order_quantity' => 4 ) ) as $change ) {
		$response = rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => $change ) );
		check( "REST, $mode: " . wp_json_encode( $change ), array( 400, 'casoware_craftclock_invalid' ), array( $response['status'], $response['json']['code'] ?? '' ) );
	}
}
$response = rest_api( $key, 'PUT', $route, array( 'manage_stock' => false, 'casoware_craftclock' => array( 'availability' => 'follow' ) ) );
check( 'REST: other values are written', array( 200, false ), array( $response['status'], reload_product( $item )->get_manage_stock() ) );
