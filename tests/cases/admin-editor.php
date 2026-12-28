<?php
/** Saving availability in the product editor: only what the user changed, never over a sale. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Admin;
use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

$summary = static function ( WC_Product $product ): array {
	$product = reload_product( $product );
	return array( Stock::get_own_mode( $product ), $product->get_stock_quantity( 'edit' ), Stock::get_made_to_order_quantity( $product ) );
};
$saved   = array();
$note    = static function ( int $id ) use ( &$saved ): void {
	$saved[] = $id;
};
add_action( 'woocommerce_update_product_variation', $note );

/* Submit the product form as WooCommerce handles it, after its own nonce and capability check. Returns the messages. */
$submit = static function ( WC_Product $product, mixed $rows, array $form = array() ) use ( &$saved ): array {
	$saved                                = array();
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$form += array( 'product-type' => $product->get_type(), '_visible_in_pos' => 'yes', 'cwcc_availability_changes' => is_string( $rows ) ? $rows : wp_json_encode( $rows ) );
	if ( $product->is_type( 'variable' ) ) {
		$form += array(
			'attribute_names'      => array( 'Length' ),
			'attribute_values'     => array( '1 m | 2 m | 3 m' ),
			'attribute_variation'  => array( '1' ),
			'attribute_visibility' => array( '1' ),
			'attribute_position'   => array( '0' ),
		);
	}
	$_POST = wp_slash( $form );
	do_action( 'woocommerce_process_product_meta', $product->get_id(), get_post( $product->get_id() ) );
	$_POST = array();
	return WC_Admin_Meta_Boxes::$meta_box_errors;
};

list( $parent, $all )  = variable_product( array(), array( '1 m', '2 m', '3 m' ), array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
list( $a, $b, $c )     = $all;
list( $ida, $idb, $idc ) = array( $a->get_id(), $b->get_id(), $c->get_id() );

// Only changed rows are written.
$errors = $submit( $parent, array( $ida => array( 'availability' => array( 'follow', 'buckets' ), 'quantity' => array( '0', '10' ) ) ) );
check( 'no message', array(), $errors );
check( 'one variation saved', array( $ida ), $saved );
check( 'changed row', array( 'buckets', 5, 10 ), $summary( $a ) );
check( 'other rows', array( array( 'follow', 5, 0 ), array( 'follow', 5, 0 ) ), array( $summary( $b ), $summary( $c ) ) );
check( 'nothing changed, nothing saved', array( array(), array() ), array( $submit( $parent, '' ), $saved ) );

// A sale while the tab is open: 5 ready and 10 made to order were shown, 2 and 8 are left.
$sold = reload_product( $a );
$sold->set_stock_quantity( 2 );
Stock::set_availability( $sold, null, 8 );
$sold->save();
check( 'another row', array(), $submit( $parent, array( $idb => array( 'stock' => array( '5', '6' ) ) ) ) );
check( 'sale survives', array( array( 'buckets', 2, 8 ), array( 'follow', 6, 0 ) ), array( $summary( $a ), $summary( $b ) ) );
$errors = $submit( $parent, array( $ida => array( 'stock' => array( '5', '7' ), 'quantity' => array( '10', '20' ) ) ) );
check( 'stale numbers are refused', array( 2, array( 'buckets', 2, 8 ), array() ), array( count( $errors ), $summary( $a ), $saved ) );
check( 'message names the current value', true, str_contains( $errors[0], '1 m' ) && str_contains( $errors[0], '2' ) );
check( 'the field that did not change is saved', array( 1, array( 'buckets', 2, 9 ) ), array( count( $submit( $parent, array( $ida => array( 'stock' => array( '5', '7' ), 'quantity' => array( '8', '9' ) ) ) ) ), $summary( $a ) ) );

// Invalid input.
foreach ( array( array( 'quantity' => array( '9', '-1' ) ), array( 'quantity' => array( '9', '1.5' ) ), array( 'stock' => array( '2', 'x' ) ), array( 'availability' => array( 'buckets', 'never' ) ) ) as $change ) {
	check( 'invalid ' . wp_json_encode( $change ), array( 1, array( 'buckets', 2, 9 ) ), array( count( $submit( $parent, array( $ida => $change ) ) ), $summary( $a ) ) );
}
foreach ( array( '{', '[1]', '"x"', '{"' . $ida . '":{"quantity":"5"}}', '{"' . $ida . '":{"quantity":[["9"],["5"]]}}' ) as $json ) {
	check( "malformed $json", array( array(), array() ), array( $submit( $parent, $json ), $saved ) );
}

// Empty is 0, on an item that has a quantity.
check( 'table: empty quantity', array( array(), array( 'buckets', 2, 0 ) ), array( $submit( $parent, array( $ida => array( 'quantity' => array( '9', '' ) ) ) ), $summary( $a ) ) );

// Only this product's own variations.
list( , $others ) = variable_product();
$submit( $parent, array( $others[0]->get_id() => array( 'availability' => array( 'follow', 'buckets' ) ) ) );
check( 'variation of another product', array( 'follow', null, 0 ), $summary( $others[0] ) );

// Mode of a variable product, in the Inventory tab.
$inventory = static fn( string $from, string $to, string $quantity_from = '0', string $quantity_to = '0' ): array => array(
	'cwcc_product_availability'                    => $to,
	'cwcc_original_product_availability'           => $from,
	'cwcc_product_made_to_order_quantity'          => $quantity_to,
	'cwcc_original_product_made_to_order_quantity' => $quantity_from,
);
check( 'product mode', array( array(), 'made_to_order', array() ), array( $submit( $parent, '', $inventory( 'follow', 'made_to_order' ) ), $summary( $parent )[0], $saved ) );
check( 'one number for all variations', array( array(), 'buckets' ), array( $submit( $parent, '', $inventory( 'made_to_order', 'buckets' ) ), Stock::get_own_mode( reload_product( $parent ) ) ) );
check( 'and back', array( array(), 'made_to_order' ), array( $submit( $parent, '', $inventory( 'buckets', 'made_to_order' ) ), $summary( $parent )[0] ) );
check( 'stale mode is refused', array( 1, 'made_to_order' ), array( count( $submit( $parent, '', $inventory( 'follow', 'ready' ) ) ), $summary( $parent )[0] ) );

// Simple product, with WooCommerce's fields in the same form. Both counts need managed stock, also if the form leaves it out.
$simple = simple_product();
$submit( $simple, '', $inventory( 'follow', 'buckets', '0', '4' ) + array( '_manage_stock' => 'yes', '_stock' => '3', '_original_stock' => '0', '_backorders' => 'yes' ) );
check( 'simple product', array( array( 'buckets', 3, 4 ), 'no' ), array( $summary( $simple ), reload_product( $simple )->get_backorders( 'edit' ) ) );
$submit( $simple, '', $inventory( 'buckets', 'buckets', '4', '4' ) + array( '_stock' => '3', '_original_stock' => '3' ) );
check( 'stays managed', array( array( 'buckets', 3, 4 ), true ), array( $summary( $simple ), reload_product( $simple )->get_manage_stock( 'edit' ) ) );
Stock::set_availability( $simple = reload_product( $simple ), null, 2 );
$simple->save();
$submit( $simple, '', $inventory( 'buckets', 'buckets', '4', '4' ) + array( '_stock' => '3', '_original_stock' => '3' ) );
check( 'untouched quantity keeps a sale', array( 'buckets', 3, 2 ), $summary( $simple ) );
check( 'stale quantity is refused', array( 1, array( 'buckets', 3, 2 ) ), array( count( $submit( $simple, '', $inventory( 'buckets', 'buckets', '4', '9' ) + array( '_stock' => '3', '_original_stock' => '3' ) ) ), $summary( $simple ) ) );
foreach ( array( '-1', '2.5', 'x' ) as $value ) {
	check( "invalid quantity '$value'", array( 1, array( 'buckets', 3, 2 ) ), array( count( $submit( $simple, '', $inventory( 'buckets', 'buckets', '2', $value ) + array( '_stock' => '3', '_original_stock' => '3' ) ) ), $summary( $simple ) ) );
}

check( 'empty quantity', array( array(), array( 'buckets', 3, 0 ) ), array( $submit( $simple, '', $inventory( 'buckets', 'buckets', '2', '' ) + array( '_stock' => '3', '_original_stock' => '3' ) ), $summary( $simple ) ) );

// Variation panels, which WooCommerce saves on its own.
$panel = static function ( array $form ) use ( $parent, $idb, &$saved ): array {
	$saved                                = array();
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST                                = wp_slash( $form + array( 'variable_post_id' => array( 4 => $idb ), 'variable_enabled' => array( 4 => 'on' ), 'variable_regular_price' => array( 4 => '10' ) ) );
	WC_Meta_Box_Product_Data::save_variations( $parent->get_id(), get_post( $parent->get_id() ) );
	$_POST = array();
	return WC_Admin_Meta_Boxes::$meta_box_errors;
};
$fields = static fn( string $from, string $to, string $quantity_from, string $quantity_to ): array => array(
	'cwcc_availability'                   => array( 4 => $to ),
	'cwcc_original_availability'          => array( 4 => $from ),
	'cwcc_made_to_order_quantity'          => array( 4 => $quantity_to ),
	'cwcc_original_made_to_order_quantity' => array( 4 => $quantity_from ),
);
check( 'panel: buckets without "Manage stock?"', array( array(), array( 'buckets', 6, 3 ), true ), array( $panel( $fields( 'follow', 'buckets', '0', '3' ) ), $summary( $b ), reload_product( $b )->get_manage_stock( 'edit' ) ) );
Stock::set_availability( $b = reload_product( $b ), null, 1 );
$b->save();
check( 'panel: untouched quantity keeps a sale', array( array(), array( 'buckets', 6, 1 ) ), array( $panel( $fields( 'buckets', 'buckets', '3', '3' ) ), $summary( $b ) ) );
check( 'panel: stale quantity is refused', array( 1, array( 'buckets', 6, 1 ) ), array( count( $panel( $fields( 'buckets', 'buckets', '3', '9' ) ) ), $summary( $b ) ) );
check( 'panel: nothing changed, one save', array( array( $idb ), array( 'buckets', 6, 1 ) ), array( ( static function () use ( $panel, $fields, &$saved ) {
	$saved = array();
	$panel( $fields( 'buckets', 'buckets', '1', '1' ) );
	return $saved;
} )(), $summary( $b ) ) );
check( 'panel: empty quantity', array( array(), array( 'buckets', 6, 0 ) ), array( $panel( $fields( 'buckets', 'buckets', '1', '' ) ), $summary( $b ) ) );
$panel( $fields( 'buckets', 'buckets', '0', '1' ) );
check( 'panel without the fields', array( array(), array( 'buckets', 6, 1 ) ), array( $panel( array( 'variable_manage_stock' => array( 4 => 'on' ) ) ), $summary( $b ) ) );

// The table.
$_POST = $_REQUEST = array( 'security' => wp_create_nonce( 'cwcc_availability_table' ), 'product_id' => $parent->get_id() );
add_filter( 'wp_die_handler', static fn() => static fn( $message ) => print( "[died $message]" ) );
$html = capture( array( Admin::class, 'send_variations_table' ) );
check( 'three rows', 3, substr_count( $html, 'class="cwcc-row"' ) );
check( 'no input names, so nothing counts against max_input_vars', 0, substr_count( $html, ' name=' ) );
wp_set_current_user( 0 );
$_POST['security'] = $_REQUEST['security'] = wp_create_nonce( 'cwcc_availability_table' );
check( 'needs permission', true, str_starts_with( capture( array( Admin::class, 'send_variations_table' ) ), '[died -1]' ) );
$_POST = $_REQUEST = array();
