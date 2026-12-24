<?php
/** An order that takes units while the product form or a variation panel is being saved. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

/* Submit an item whose user saw 5 and 10, with an order of $sold units right after WooCommerce has loaded it. */
$submit = static function ( WC_Product $item, int $stock, int $quantity, array $sold ): array {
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
				'cwcc_availability'                    => array( 'buckets' ),
				'cwcc_original_availability'           => array( 'buckets' ),
				'cwcc_made_to_order_quantity'          => array( (string) $quantity ),
				'cwcc_original_made_to_order_quantity' => array( '10' ),
			)
		);
		add_action( $hook, static fn() => add_action( 'woocommerce_before_product_object_save', $watch, 1 ), 2 );
		WC_Meta_Box_Product_Data::save_variations( $item->get_parent_id(), get_post( $item->get_parent_id() ) );
	} else {
		$_POST = wp_slash(
			array(
				'product-type'                                 => 'simple',
				'_visible_in_pos'                              => 'yes',
				'_regular_price'                               => '12',
				'_stock'                                       => (string) $stock,
				'_original_stock'                              => '5',
				'cwcc_product_availability'                    => 'buckets',
				'cwcc_original_product_availability'           => 'buckets',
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
