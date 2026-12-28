<?php
/** Every mode shows and saves only the numbers it uses. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Admin;
use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

$stored = static function ( WC_Product $product ): array {
	$product = reload_product( $product );
	return array( Stock::get_own_mode( $product ), $product->get_stock_quantity( 'edit' ), Stock::get_made_to_order_quantity( $product ) );
};
$submit = static function ( WC_Product $product, array $form ): int {
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST = wp_slash( $form + array( 'product-type' => $product->get_type(), '_visible_in_pos' => 'yes' ) );
	if ( $product->is_type( 'variation' ) ) {
		$_POST = wp_slash( $form + array( 'product-type' => 'variable', 'variable_post_id' => array( $product->get_id() ), 'variable_enabled' => array( 'on' ), 'variable_regular_price' => array( '10' ), 'attribute_length' => array( '1 m' ), 'variable_manage_stock' => array( 'on' ) ) );
		WC_Meta_Box_Product_Data::save_variations( $product->get_parent_id(), get_post( $product->get_parent_id() ) );
	} else {
		do_action( 'woocommerce_process_product_meta', $product->get_id(), get_post( $product->get_id() ) );
	}
	$_POST = array();
	return count( WC_Admin_Meta_Boxes::$meta_box_errors );
};
$item   = static function ( string $mode, WC_Product $product, ?int $stock = 2, int $quantity = 7 ): WC_Product {
	Stock::set_availability( $product, 'buckets', $quantity );
	Stock::set_availability( $product, $mode, null );
	$product->set_manage_stock( null !== $stock );
	$product->set_stock_quantity( $stock );
	$product->save();
	return reload_product( $product );
};
$form   = static fn( string $from, string $to, ?string $quantity ): array => array( '_manage_stock' => 'yes', '_stock' => '2', '_original_stock' => '2', 'cwcc_product_availability' => $to, 'cwcc_original_product_availability' => $from, 'cwcc_original_product_made_to_order_quantity' => '7' ) + ( null === $quantity ? array() : array( 'cwcc_product_made_to_order_quantity' => $quantity ) );
$panel  = static fn( string $from, string $to, ?string $quantity ): array => array( 'variable_stock' => array( '2' ), 'variable_original_stock' => array( '2' ), 'cwcc_availability' => array( $to ), 'cwcc_original_availability' => array( $from ), 'cwcc_original_made_to_order_quantity' => array( '7' ) ) + ( null === $quantity ? array() : array( 'cwcc_made_to_order_quantity' => array( $quantity ) ) );

// The made-to-order count of an item that does not use it is neither changed nor cleared, whether the form has it or not.
foreach ( array( 'ready', 'made_to_order', 'follow' ) as $mode ) {
	foreach ( array( 'absent' => null, 'empty' => '', 'changed' => '9' ) as $name => $quantity ) {
		foreach ( array( 'buckets', $mode ) as $from ) {
			$simple = $item( $from, simple_product() );
			check( "simple product, $from to $mode, $name", array( 0, array( $mode, 2, 7 ) ), array( $submit( $simple, $form( $from, $mode, $quantity ) ), $stored( $simple ) ) );
			$variation = $item( $from, variable_product( array(), array( '1 m' ) )[1][0] );
			check( "variation, $from to $mode, $name", array( 0, array( $mode, 2, 7 ) ), array( $submit( $variation, $panel( $from, $mode, $quantity ) ), $stored( $variation ) ) );
		}
	}
	$variation = $item( 'buckets', variable_product( array(), array( '1 m' ) )[1][0] );
	$parent    = wc_get_product( $variation->get_parent_id() );
	$rows      = array( $variation->get_id() => array( 'quantity' => array( '7', '9' ), 'availability' => array( 'buckets', $mode ), 'stock' => array( '2', '3' ) ) );
	$submit( $parent, array( 'cwcc_availability_changes' => wp_json_encode( $rows ), 'attribute_names' => array( 'Length' ), 'attribute_values' => array( '1 m' ), 'attribute_variation' => array( '1' ), 'attribute_visibility' => array( '1' ), 'attribute_position' => array( '0' ) ) );
	check( "table, buckets to $mode", array( $mode, 3, 7 ), $stored( $variation ) );
}
$simple = $item( 'ready', simple_product() );
check( 'the count is there again, and can change in the same save', array( 0, array( 'buckets', 2, 9 ) ), array( $submit( $simple, $form( 'ready', 'buckets', '9' ) ), $stored( $simple ) ) );
$simple = $item( 'buckets', simple_product() );
check( 'absent field in the mode that uses it', array( 0, array( 'buckets', 2, 7 ) ), array( $submit( $simple, $form( 'buckets', 'buckets', null ) ), $stored( $simple ) ) );

// A made-to-order item has no number in stock, so messages do not call it that.
$variation = $item( 'made_to_order', variable_product( array(), array( '1 m' ) )[1][0] );
$submit( wc_get_product( $variation->get_parent_id() ), array( 'cwcc_availability_changes' => wp_json_encode( array( $variation->get_id() => array( 'stock' => array( '4', '3' ) ) ) ), 'attribute_names' => array( 'Length' ), 'attribute_values' => array( '1 m' ), 'attribute_variation' => array( '1' ), 'attribute_visibility' => array( '1' ), 'attribute_position' => array( '0' ) ) );
check( 'message', array( true, false ), array( str_contains( WC_Admin_Meta_Boxes::$meta_box_errors[0], 'Can be made to order' ), str_contains( WC_Admin_Meta_Boxes::$meta_box_errors[0], 'in stock' ) ) );

// Products list.
$column = static fn( WC_Product $product, string $html = '<mark class="instock">In stock</mark> (2)' ): string => trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<br>', ' | ', Admin::add_badge_to_stock_html( $html, reload_product( $product ) ) ) ) ) );
$out    = '<mark class="outofstock">Out of stock</mark> (0)';
check( 'list: both counts', 'In stock | 2 in stock · 7 can be made', $column( $item( 'buckets', simple_product() ) ) );
check( 'list: only to be made', '0 in stock · 7 can be made', $column( $item( 'buckets', simple_product(), 0 ) ) );
check( 'list: sold out', 'Out of stock | 0 in stock · 0 can be made', $column( $item( 'buckets', simple_product(), 0, 0 ), $out ) );
check( 'list: in stock only', 'In stock (2)', $column( $item( 'ready', simple_product() ) ) );
check( 'list: made to order', 'Made to order', $column( $item( 'made_to_order', simple_product(), null ), '<mark class="instock">In stock</mark>' ) );
check( 'list: made to order, counted', 'Made to order · 2 can be made', $column( $item( 'made_to_order', simple_product() ) ) );
check( 'list: made to order, none left', 'Out of stock | Made to order · 0 can be made', $column( $item( 'made_to_order', simple_product(), 0 ), $out ) );
check( 'list: follows the tag', array( 'Made to order · 2 can be made', 'Made to order' ), array( $column( $item( 'follow', simple_product( array( 'tagged' => true ) ) ) ), $column( $item( 'follow', simple_product( array( 'tagged' => true ) ), null ), '<mark class="instock">In stock</mark>' ) ) );
check( 'list: follows the tag, sold out', 'Out of stock (0)', $column( $item( 'follow', simple_product( array( 'tagged' => true ) ), 0 ), $out ) );

$variable = static function ( string $mode, array $modes, ?int $stock ) use ( $item ): WC_Product {
	list( $parent, $all ) = variable_product( array(), array_map( static fn( int $i ): string => "$i m", range( 1, count( $modes ) ) ) );
	Stock::set_availability( $parent, $mode, null );
	$parent->save();
	foreach ( $all as $i => $variation ) {
		$item( $modes[ $i ], $variation, $stock );
	}
	return $parent;
};
$plain = '<mark class="instock">In stock</mark>';
check( 'list: all variations made to order', 'Made to order · 4 can be made', $column( $variable( 'follow', array( 'made_to_order', 'made_to_order' ), 2 ), $plain ) );
check( 'list: through the product, no limit', 'Made to order', $column( $variable( 'made_to_order', array( 'follow', 'follow' ), null ), $plain ) );
check( 'list: some made to order', 'In stock | Made to order: 1 of 2 variations', $column( $variable( 'follow', array( 'made_to_order', 'ready' ), 2 ), $plain ) );
check( 'list: none', 'In stock', $column( $variable( 'ready', array( 'follow', 'ready' ), 2 ), $plain ) );
check( 'list: both counts and others', 'In stock | 2 in stock · 7 can be made', $column( $variable( 'made_to_order', array( 'buckets', 'follow' ), 2 ), $plain ) );

// Variation rows.
$header = static fn( WC_Product $variation ): string => wp_strip_all_tags( capture( static fn() => Admin::render_variation_badge( get_post( $variation->get_id() ) ) ) );
check( 'row: made to order, counted', 'Made to order · 2 can be made', $header( $item( 'made_to_order', variable_product()[1][0] ) ) );
check( 'row: made to order, no limit', 'Made to order', $header( $item( 'made_to_order', variable_product()[1][0], null ) ) );
check( 'row: in stock only', 'In stock only', $header( $item( 'ready', variable_product()[1][0] ) ) );
$child = wc_get_product( $variable( 'made_to_order', array( 'follow' ), 2 )->get_children()[0] );
check( 'row: follows a made-to-order product', 'Follows product: made to order · 2 can be made', $header( $child ) );
