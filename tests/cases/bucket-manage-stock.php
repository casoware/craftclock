<?php
/**
 * "Manage stock" cannot be turned off for an item with two counts: nothing would be counted, and nothing would limit
 * what is sold.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

require_once dirname( __DIR__ ) . '/rest.php';

$key   = api_key( 'administrator' );
$admin = Shopper::admin();
/** Value of a nonce on an admin page: a form field or a script variable. */
$nonce = static function ( string $page, string $name ) use ( $admin ): string {
	return preg_match( '/' . $name . '"(?: value=|:)"(\w+)"/', $admin->get( $page )['body'], $match ) ? $match[1] : '';
};
$list = '/wp-admin/edit.php?post_type=product';
$edit = static fn( WC_Product $item ): string => '/wp-admin/post.php?action=edit&post=' . ( $item->get_parent_id() ?: $item->get_id() );
$form = static function ( WC_Product $item, callable $save ): void {
	require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
	require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-product-data.php';
	$save();
	$_POST = array();
};

$routes = array(
	'object'         => static function ( WC_Product $item ): void {
		$item->set_manage_stock( false );
		$item->save();
	},
	'REST'           => static function ( WC_Product $item ) use ( $key ): void {
		$route = $item->get_parent_id() ? "products/{$item->get_parent_id()}/variations/{$item->get_id()}" : "products/{$item->get_id()}";
		rest_api( $key, 'PUT', $route, array( 'manage_stock' => false ) ); // Refused or not: the item stays limited.
	},
	'quick edit'     => static function ( WC_Product $item ) use ( $admin, $nonce, $list ): void {
		$fields = array( 'action' => 'inline-save', 'post_type' => 'product', 'post_ID' => $item->get_id(), 'post_title' => 'Quick', 'post_name' => 'quick', '_status' => 'publish', 'mm' => '01', 'jj' => '01', 'aa' => '2026', 'hh' => '00', 'mn' => '00', 'ss' => '00', 'screen' => 'edit-product', 'post_view' => 'list', 'woocommerce_quick_edit' => 1, '_stock_status' => 'instock', '_regular_price' => '10', '_inline_edit' => $nonce( $list, '_inline_edit' ), 'woocommerce_quick_edit_nonce' => $nonce( $list, 'woocommerce_quick_edit_nonce' ) );
		$admin->post( '/wp-admin/admin-ajax.php', $fields );
		check( 'quick edit was saved', 'Quick', reload_product( $item )->get_name() );
	},
	'bulk edit'      => static function ( WC_Product $item ) use ( $admin, $nonce, $list ): void {
		$fields = array( 'post_type' => 'product', 'action' => 'edit', 'bulk_edit' => 'Update', 'post' => array( $item->get_id() ), '_status' => -1, 'woocommerce_bulk_edit' => 1, '_manage_stock' => 'no', 'change_stock' => '', 'change_weight' => 1, '_weight' => '7', '_wpnonce' => $nonce( $list, '_wpnonce' ), 'woocommerce_quick_edit_nonce' => $nonce( $list, 'woocommerce_quick_edit_nonce' ) );
		$admin->get( '/wp-admin/edit.php?' . http_build_query( $fields ) );
		check( 'bulk edit was saved', '7', reload_product( $item )->get_weight() );
	},
	'product form'   => static fn( WC_Product $item ) => $form(
		$item,
		static function () use ( $item ): void {
			$_POST = array( 'product-type' => 'simple', '_regular_price' => '10', '_stock_status' => 'instock', '_sku' => '', '_tax_status' => 'taxable', '_tax_class' => '', '_weight' => '', '_length' => '', '_width' => '', '_height' => '', '_shipping_class' => '' );
			WC_Meta_Box_Product_Data::save( $item->get_id(), get_post( $item->get_id() ) );
		}
	),
	'variation form' => static fn( WC_Product $item ) => $form(
		$item,
		static function () use ( $item ): void {
			$id    = $item->get_id();
			$_POST = array( 'variable_post_id' => array( $id ), 'variable_regular_price' => array( '10' ), 'variable_enabled' => array( 'yes' ), 'variation_menu_order' => array( 0 ), 'variable_stock_status' => array( 'instock' ), 'attribute_length' => array( '1 m' ), 'variable_sku' => array( '' ), 'variable_shipping_class' => array( '' ), 'variable_description' => array( '' ) );
			WC_Meta_Box_Product_Data::save_variations( $item->get_parent_id(), get_post( $item->get_parent_id() ) );
		}
	),
	'bulk toggle'    => static function ( WC_Product $item ) use ( $admin, $nonce, $edit ): void {
		$response = $admin->post( '/wp-admin/admin-ajax.php', array( 'action' => 'woocommerce_bulk_edit_variations', 'security' => $nonce( $edit( $item ), 'bulk_edit_variations_nonce' ), 'product_id' => $item->get_parent_id(), 'product_type' => 'variable', 'bulk_action' => 'toggle_manage_stock' ) );
		check( 'bulk toggle ran', '', $response['body'] );
	},
);
$variation_of = static function ( int $ready, int $made, array $parent = array() ): WC_Product {
	list( , list( $item ) ) = variable_product( $parent, array( '1 m' ), array( 'manage_stock' => true, 'stock_quantity' => $ready ) );
	set_buckets( $item, $ready, $made );
	return reload_product( $item );
};
$props  = static fn( WC_Product $item ): array => array( $item->get_manage_stock( 'edit' ), $item->get_stock_quantity( 'edit' ), Stock::get_made_to_order_quantity( $item ), $item->get_backorders( 'edit' ), $item->get_stock_status( 'edit' ) );
$status = static fn( WC_Product $item, int $quantity ): int => ( new Shopper() )->add( $item, $quantity )['status'];

foreach ( $routes as $name => $turn_off ) {
	$kinds = array( 'simple' => static fn( ...$counts ) => bucket_product( ...$counts ), 'variation' => $variation_of, 'variation, parent counts too' => static fn( $ready, $made ) => $variation_of( $ready, $made, array( 'manage_stock' => true, 'stock_quantity' => 50 ) ) );
	if ( in_array( $name, array( 'quick edit', 'bulk edit', 'product form' ), true ) ) {
		$kinds = array_slice( $kinds, 0, 1 );
	} elseif ( in_array( $name, array( 'variation form', 'bulk toggle' ), true ) ) {
		$kinds = array_slice( $kinds, 1 );
	}
	foreach ( $kinds as $kind => $create ) {
		foreach ( array( array( 2, 3, 'instock' ), array( 0, 3, 'instock' ), array( 0, 0, 'outofstock' ) ) as list( $ready, $made, $stock_status ) ) {
			$item = $create( $ready, $made );
			$item->set_low_stock_amount( 1 );
			$item->save();
			$turn_off( reload_product( $item ) );
			$item = reload_product( $item );
			check( "$name, $kind, $ready + $made: still counted", array( true, $ready, $made, 'no', $stock_status ), $props( $item ) );
			if ( 2 === $ready ) {
				check( "$name, $kind: limited", array( 201, 400 ), array( $status( $item, 5 ), $status( $item, 6 ) ) );
			}
		}
	}
}

// Turning it off with an object from before a sale does not bring the sold units back.
$item  = bucket_product( 3, 3 );
$stale = reload_product( $item );
create_order( array( array( $item, 2 ) ) );
$stale->set_manage_stock( false );
$stale->save();
check( 'sold units stay sold', array( 1, 3 ), buckets( $item ) );
check( 'the object knows', 1, $stale->get_stock_quantity() );
$item  = bucket_product( 3, 3, array( 'low_stock_amount' => 2 ) );
$stale = reload_product( $item );
// A sale while the object is being saved, after the plugin has looked.
$sell = static function () use ( &$sell, $item ): void {
	remove_action( 'woocommerce_before_product_object_save', $sell, 99 );
	wc_update_product_stock( $item->get_id(), 1, 'decrease' );
};
add_action( 'woocommerce_before_product_object_save', $sell, 99 );
$stale->set_manage_stock( false );
$stale->save();
check( 'sale during the save', array( 2, 3 ), buckets( $item ) );
check( 'low stock amount is kept', 2, reload_product( $item )->get_low_stock_amount() );

// New items, and items that leave the mode together with stock management.
$new = new WC_Product_Simple();
$new->set_regular_price( '10' );
$new->update_meta_data( Stock::MODE_META, 'buckets' );
$new->update_meta_data( Stock::QUANTITY_META, 2 );
$new->save();
check( 'new item without stock management', array( true, 0, 2, 'no', 'instock' ), $props( reload_product( $new ) ) );
$item = bucket_product( 2, 3 );
Stock::set_availability( $item, 'follow', null );
$item->set_manage_stock( false );
$item->save();
check( 'without the mode it can be turned off', false, reload_product( $item )->get_manage_stock() );

/** The state of an item that was changed while the plugin was off, or in the database. */
$break = static function ( WC_Product $item ): WC_Product {
	update_post_meta( $item->get_id(), '_manage_stock', 'no' );
	update_post_meta( $item->get_id(), '_stock', '' );
	update_post_meta( $item->get_id(), '_stock_status', 'instock' );
	return reload_product( $item );
};
foreach ( array( 'simple' => bucket_product( ... ), 'variation' => $variation_of, 'variation, parent counts too' => static fn( $ready, $made ) => $variation_of( $ready, $made, array( 'manage_stock' => true, 'stock_quantity' => 50 ) ) ) as $kind => $create ) {
	$item = $create( 2, 3 );
	$cart = array( new Shopper(), new Shopper() );
	$cart[0]->add( $item, 1 );
	$cart[1]->add( $item, 1 );
	$cart[1]->open_classic_checkout();
	$late = create_order( array( array( $item, 1 ) ), 'pending' );
	$item = $break( $item );
	check( "$kind, broken: out of stock", array( false, 'out_of_stock' ), array( $item->is_in_stock(), Stock::get_state( $item ) ) );
	check( "$kind, broken: not sold", true, $status( $item, 1 ) >= 400 );
	check( "$kind, broken: not sold from a cart", array( null, null ), array( Shopper::order_from( $cart[0]->checkout() ), Shopper::order_from( $cart[1]->classic_checkout() ) ) );
	$cart[0]->get( $late->get_checkout_payment_url() );
	try {
		$cart[0]->pay( $late->get_checkout_payment_url() );
	} catch ( RuntimeException ) {
		// No payment form at all.
	}
	check( "$kind, broken: not paid", 'pending', reload_order( $late )->get_status() );
	reload_order( $late )->payment_complete(); // The gateway says so anyway.
	check( "$kind, broken: paid units are counted", array( 0, 2 ), buckets( $item ) );
	$item = $break( $item );
	Stock::repair();
	check( "$kind, repaired: no units are invented", array( true, 0, 2, 'no', 'instock' ), $props( reload_product( $item ) ) );
	check( "$kind, repaired: limited", array( 201, 400 ), array( $status( $item, 2 ), $status( $item, 3 ) ) );
}

// Stock management is off for the whole store. Nothing is counted, so nothing is sold, and the counts survive saves.
$item  = bucket_product( 2, 3 );
$plain = simple_product();
update_option( 'woocommerce_manage_stock', 'no' );
try {
	check( 'store-wide off: not sold', array( true, 201 ), array( $status( $item, 1 ) >= 400, $status( $plain, 1 ) ) );
	$routes['bulk edit']( $item );
	$routes['product form']( $item );
} finally {
	update_option( 'woocommerce_manage_stock', 'yes' );
}
check( 'store-wide off: counts are kept', array( true, 2, 3, 'no', 'instock' ), $props( reload_product( $item ) ) );
check( 'on again: sold', array( 201, 400 ), array( $status( $item, 5 ), $status( $item, 6 ) ) );
