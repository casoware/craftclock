<?php
/** An item that was on backorder does not stay so once it sells from stock first and is then made to order. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
$key = api_key();

/* Stock status as saved: on the item, and in the lookup table that lists and filters use. */
$status = static function ( int $id ): string {
	global $wpdb;
	$meta   = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = '_stock_status'", $id ) );
	$lookup = $wpdb->get_var( $wpdb->prepare( "SELECT stock_status FROM $wpdb->wc_product_meta_lookup WHERE product_id = %d", $id ) );
	return $meta === $lookup ? (string) $meta : "$meta, lookup $lookup";
};

/* Submit a form through WooCommerce's own handlers, then do what WooCommerce leaves for the end of the request. */
$submit = static function ( WC_Product $product, array $form, bool $variations_only = false ): void {
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST = wp_slash( $form + array( 'product-type' => $product->get_type(), '_visible_in_pos' => 'yes' ) );
	if ( $variations_only ) {
		WC_Meta_Box_Product_Data::save_variations( $product->get_id(), get_post( $product->get_id() ) );
	} else {
		do_action( 'woocommerce_process_product_meta', $product->get_id(), get_post( $product->get_id() ) );
	}
	$_POST = array();
	WC_Post_Data::do_deferred_product_sync();
	check( 'no message', array(), WC_Admin_Meta_Boxes::$meta_box_errors );
};

$attributes = array( 'attribute_names' => array( 'Length' ), 'attribute_values' => array( '1 m' ), 'attribute_variation' => array( '1' ), 'attribute_visibility' => array( '1' ), 'attribute_position' => array( '0' ) );
$before     = array(
	'backorders'        => array( 'manage_stock' => true, 'stock_quantity' => 0, 'backorders' => 'yes' ),
	'with a notice'     => array( 'manage_stock' => true, 'stock_quantity' => -3, 'backorders' => 'notify' ),
	'status by hand'    => array( 'stock_status' => 'onbackorder' ),
	'product backorder' => null, // Stock and backorders on the variable product.
);
$counts     = array(
	array( 0, 5, 'instock' ),
	array( 2, 0, 'instock' ),
	array( 0, 0, 'outofstock' ),
);

foreach ( $before as $name => $props ) {
	foreach ( $counts as list( $stock, $quantity, $expected ) ) {
		$field = array( 'manage_stock' => true, 'stock_quantity' => $stock, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => $quantity ) );
		$old   = null === ( $props['manage_stock'] ?? null ) ? '' : (string) $props['stock_quantity'];

		$variation_paths = array(
			'panel' => static fn( WC_Product $parent, int $id ) => $submit(
				$parent,
				array(
					'variable_post_id'                     => array( $id ),
					'variable_enabled'                     => array( 'yes' ),
					'variable_regular_price'               => array( '10' ),
					'attribute_length'                     => array( '1 m' ),
					'variable_manage_stock'                => array( 'on' ),
					'variable_stock'                       => array( (string) $stock ),
					'variable_original_stock'              => array( $old ),
					'variable_backorders'                  => array( $props['backorders'] ?? 'no' ),
					'variable_stock_status'                => array( 'onbackorder' ),
					'cwcc_availability'                    => array( 'buckets' ),
					'cwcc_original_availability'           => array( 'follow' ),
					'cwcc_made_to_order_quantity'          => array( (string) $quantity ),
					'cwcc_original_made_to_order_quantity' => array( '0' ),
				),
				true
			),
			'table' => static fn( WC_Product $parent, int $id ) => $submit(
				$parent,
				$attributes + ( null === $props ? array( '_manage_stock' => 'yes', '_stock' => '0', '_original_stock' => '0', '_backorders' => 'yes' ) : array() ) + array(
					'cwcc_availability_changes' => wp_json_encode( array( $id => array( 'availability' => array( 'follow', 'buckets' ), 'stock' => array( $old, (string) $stock ), 'quantity' => array( '0', (string) $quantity ) ) ) ),
				)
			),
			'REST'  => static fn( WC_Product $parent, int $id ) => check( 'accepted', 200, rest_api( $key, 'PUT', "products/{$parent->get_id()}/variations/$id", $field )['status'] ),
		);
		foreach ( $variation_paths as $path => $switch ) {
			list( $parent, $all ) = variable_product( null === $props ? $before['backorders'] : array(), array( '1 m' ), $props ?? array() );
			$id                   = $all[0]->get_id();
			WC_Post_Data::do_deferred_product_sync();
			$start = array( $status( $id ), $status( $parent->get_id() ) );
			$switch( $parent, $id );
			$product = reload_product( $id );
			// A variable product that tracks stock itself has the status of its own stock, not of its variations.
			check(
				"variation, $name, $path, $stock and $quantity",
				array( array( 'onbackorder', 'onbackorder' ), $expected, null === $props ? 'onbackorder' : $expected, 'no', array( $stock, $quantity ) ),
				array( $start, $status( $id ), $status( $parent->get_id() ), $product->get_backorders( 'edit' ), array( $product->get_stock_quantity( 'edit' ), (int) $product->get_meta( '_cwcc_made_to_order_quantity' ) ) )
			);
		}

		if ( null === $props ) {
			continue;
		}
		$simple_paths = array(
			'editor' => static fn( WC_Product $product ) => $submit(
				$product,
				array(
					'_manage_stock'                                => 'yes',
					'_stock'                                       => (string) $stock,
					'_original_stock'                              => $old,
					'_backorders'                                  => $props['backorders'] ?? 'no',
					'_stock_status'                                => 'onbackorder',
					'cwcc_product_availability'                    => 'buckets',
					'cwcc_original_product_availability'           => 'follow',
					'cwcc_product_made_to_order_quantity'          => (string) $quantity,
					'cwcc_original_product_made_to_order_quantity' => '0',
				)
			),
			'REST'   => static fn( WC_Product $product ) => check( 'accepted', 200, rest_api( $key, 'PUT', "products/{$product->get_id()}", $field )['status'] ),
		);
		foreach ( $simple_paths as $path => $switch ) {
			$product = simple_product( $props );
			$start   = $status( $product->get_id() );
			$switch( $product );
			$product = reload_product( $product );
			check( "simple product, $name, $path, $stock and $quantity", array( 'onbackorder', $expected, 'no' ), array( $start, $status( $product->get_id() ), $product->get_backorders( 'edit' ) ) );
		}
	}
}

// Only the mode and the quantity, as a client that does not touch the stock would send them.
foreach ( array( 5 => 'instock', 0 => 'outofstock' ) as $quantity => $expected ) {
	list( $parent, $all ) = variable_product( array(), array( '1 m' ), $before['backorders'] );
	$id                   = $all[0]->get_id();
	$response             = rest_api( $key, 'POST', "products/{$parent->get_id()}/variations/batch", array( 'update' => array( array( 'id' => $id, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => $quantity ) ) ) ) );
	wp_cache_flush();
	check( "batch without a stock quantity, $quantity", array( $expected, $expected, $expected ), array( $response['json']['update'][0]['stock_status'] ?? null, $status( $id ), $status( $parent->get_id() ) ) );
}
