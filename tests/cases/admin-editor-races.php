<?php
/** An order that takes units while the product form or a variation panel is being saved. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

/* Submit an item whose user saw 5 and 10, with an order of $sold units right after WooCommerce has loaded it. */
$submit = static function ( WC_Product $item, int $stock, int $quantity, array $sold, array $modes = array( 'buckets', 'buckets' ), string $type = 'simple' ): array {
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$is_variation = $item->is_type( 'variation' );
	$hook         = $is_variation ? 'woocommerce_admin_process_variation_object' : 'woocommerce_admin_process_product_object';
	$sale         = static fn() => Stock::locked( array( $item->get_id() ), static fn() => Stock::change_quantities( $item->get_id(), -$sold[0], -$sold[1] ) );
	$locked       = array();
	$watch        = static function ( WC_Product $product ) use ( &$locked, $item ): void {
		global $wpdb;
		if ( $product->get_id() === $item->get_id() && $product->get_changes() ) {
			$locked[] = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK( %s )', 'cwcc_' . md5( DB_NAME . $wpdb->prefix . $item->get_id() ) ) );
		}
	};
	add_action( $hook, $sale, 1 );
	if ( $is_variation ) {
		$_POST = wp_slash(
			array(
				'product-type'                         => 'variable',
				'variable_post_id'                     => array( $item->get_id() ),
				'variable_enabled'                     => array( 'on' ),
				'variable_regular_price'               => array( '12' ),
				'attribute_length'                     => array( '1 m' ),
				'variable_stock'                       => array( (string) $stock ),
				'variable_original_stock'              => array( '5' ),
				'variable_manage_stock'                => array( 'on' ),
				'cwcc_availability'                    => array( $modes[1] ),
				'cwcc_original_availability'           => array( $modes[0] ),
				'cwcc_made_to_order_quantity'          => array( (string) $quantity ),
				'cwcc_original_made_to_order_quantity' => array( '10' ),
			)
		);
		add_action( $hook, static fn() => add_action( 'woocommerce_before_product_object_save', $watch, 1 ), 2 );
		WC_Meta_Box_Product_Data::save_variations( $item->get_parent_id(), get_post( $item->get_parent_id() ) );
	} else {
		$_POST = wp_slash(
			array(
				'product-type'                                 => $type,
				'_manage_stock'                                => 'yes',
				'_visible_in_pos'                              => 'yes',
				'_regular_price'                               => '12',
				'_stock'                                       => (string) $stock,
				'_original_stock'                              => '5',
				'cwcc_product_availability'                    => $modes[1],
				'cwcc_original_product_availability'           => $modes[0],
				'cwcc_product_made_to_order_quantity'          => (string) $quantity,
				'cwcc_original_product_made_to_order_quantity' => '10',
			)
		);
		add_action( $hook, static fn() => add_action( 'woocommerce_before_product_object_save', $watch, 1 ), 2 );
		do_action( 'woocommerce_process_product_meta', $item->get_id(), get_post( $item->get_id() ) );
	}
	$_POST = array();
	remove_action( $hook, $sale, 1 );
	remove_action( 'woocommerce_before_product_object_save', $watch, 1 );
	$product = reload_product( $item );
	return array( $product->get_stock_quantity( 'edit' ), Stock::get_made_to_order_quantity( $product ), count( WC_Admin_Meta_Boxes::$meta_box_errors ), $product->get_regular_price(), $locked[0] ?? false );
};

foreach ( array( 'simple product', 'variation' ) as $type ) {
	foreach ( array(
		// Submitted counts, units sold meanwhile, stored in the end, messages.
		'nothing changed'         => array( 5, 10, array( 1, 2 ), array( 4, 8 ), 0 ),
		'quantity changed'        => array( 5, 20, array( 0, 2 ), array( 5, 8 ), 1 ),
		'stock changed'           => array( 9, 10, array( 1, 0 ), array( 4, 10 ), 1 ),
		'both changed'            => array( 9, 20, array( 1, 2 ), array( 4, 8 ), 2 ),
		'other count sold'        => array( 9, 10, array( 0, 2 ), array( 9, 8 ), 0 ),
		'changed without a sale'  => array( 9, 20, array( 0, 0 ), array( 9, 20 ), 0 ),
	) as $name => list( $stock, $quantity, $sold, $stored, $messages ) ) {
		$item = 'variation' === $type ? variable_product( array(), array( '1 m' ) )[1][0] : simple_product();
		Stock::set_availability( $item, 'buckets', 10 );
		$item->set_stock_quantity( 5 );
		$item->save();
		$result = $submit( reload_product( $item ), $stock, $quantity, $sold );
		check( "$type, $name", array( ...$stored, $messages, '12' ), array_slice( $result, 0, 4 ) );
		if ( 'changed without a sale' === $name ) {
			check( "$type: saved while orders wait", true, $result[4] );
		}
	}
}

// The same when the item gets or loses its two counts with this save.
foreach ( array( 'simple product', 'variation' ) as $type ) {
	foreach ( array( array( 'buckets', 'ready' ), array( 'buckets', 'follow' ), array( 'buckets', 'made_to_order' ), array( 'ready', 'buckets' ) ) as $modes ) {
		foreach ( array( 'number changed' => array( 9, 1 ), 'number not changed' => array( 5, 0 ) ) as $name => list( $stock, $messages ) ) {
			$item = 'variation' === $type ? variable_product( array(), array( '1 m' ) )[1][0] : simple_product();
			Stock::set_availability( $item, $modes[0], 10 );
			$item->set_manage_stock( true );
			$item->set_stock_quantity( 5 );
			$item->save();
			$result = $submit( reload_product( $item ), $stock, 10, array( 1, 2 ), $modes );
			check( "$type, $modes[0] to $modes[1], $name: the sale stays", array( 4, 8, $messages, $modes[1] ), array( ...array_slice( $result, 0, 3 ), Stock::get_own_mode( reload_product( $item ) ) ) );
		}
	}
}
foreach ( array( 'variable', 'grouped' ) as $type ) {
	$item = bucket_product( 5, 10 );
	check( "simple product to $type: the sale stays", array( 4, 8, 1 ), array_slice( $submit( $item, 9, 10, array( 1, 2 ), array( 'buckets', 'ready' ), $type ), 0, 3 ) );
}

// Quick edit from a list that was loaded before a sale, and bulk edit with a sale right after WooCommerce has loaded the item.
$admin  = Shopper::admin();
$list   = $admin->get( '/wp-admin/edit.php?post_type=product' )['body'];
$nonce  = static fn( string $name ): string => preg_match( '/name="' . $name . '" value="(\w+)"/', $list, $match ) ? $match[1] : '';
$fields = array( 'action' => 'inline-save', 'post_type' => 'product', 'post_title' => 'Quick', 'post_name' => 'quick', '_status' => 'publish', 'mm' => '01', 'jj' => '01', 'aa' => '2026', 'hh' => '00', 'mn' => '00', 'ss' => '00', 'screen' => 'edit-product', 'post_view' => 'list', 'woocommerce_quick_edit' => 1, '_manage_stock' => 'yes', '_regular_price' => '12', '_inline_edit' => $nonce( '_inline_edit' ), 'woocommerce_quick_edit_nonce' => $nonce( 'woocommerce_quick_edit_nonce' ) );
foreach ( array( 'number changed' => array( 9, 4, 1 ), 'number not changed' => array( 5, 4, 0 ), 'without a sale' => array( 9, 9, 0 ) ) as $name => list( $stock, $stored, $messages ) ) {
	$item = bucket_product( 'without a sale' === $name ? 5 : 4, 10 );
	delete_option( 'woocommerce_meta_box_errors' );
	$admin->post( '/wp-admin/admin-ajax.php', $fields + array( 'post_ID' => $item->get_id(), '_stock' => $stock, 'cwcc_seen_stock' => 5 ) );
	wp_cache_flush();
	check( "quick edit, $name", array( 'Quick', array( $stored, 10 ), $messages ), array( reload_product( $item )->get_name(), buckets( $item ), count( (array) get_option( 'woocommerce_meta_box_errors', array() ) ) ) );
}
$item = bucket_product( 5, 10 );
include_once WC_ABSPATH . 'includes/admin/class-wc-admin-post-types.php';
$sell = static function ( $sql ) use ( &$sell, $item ): string {
	remove_filter( 'woocommerce_update_product_stock_query', $sell, 1 );
	Stock::locked( array( $item->get_id() ), static fn() => Stock::change_quantities( $item->get_id(), -1, -2 ) );
	return $sql;
};
add_filter( 'woocommerce_update_product_stock_query', $sell, 1 );
$_REQUEST = $_GET = array( 'woocommerce_bulk_edit' => 1, 'change_stock' => '', 'change_weight' => 1, '_weight' => '7', 'woocommerce_quick_edit_nonce' => wp_create_nonce( 'woocommerce_quick_edit_nonce' ) );
do_action( 'woocommerce_product_bulk_and_quick_edit', $item->get_id(), get_post( $item->get_id() ) );
$_REQUEST = $_GET = array();
check( 'bulk edit of something else: the sale stays', array( '7', array( 4, 8 ) ), array( reload_product( $item )->get_weight(), buckets( $item ) ) );
