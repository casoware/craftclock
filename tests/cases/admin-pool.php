<?php
/**
 * The admin and the number that the variations of a product share: product form, table, products list, quick edit, import.
 */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Admin;
use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

/* Submit the product form as WooCommerce handles it. Returns the messages. */
$submit = static function ( WC_Product $product, array $rows, array $form = array() ): array {
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$product = reload_product( $product );
	$_POST   = wp_slash(
		$form + array(
			'product-type'                       => 'variable',
			'_visible_in_pos'                    => 'yes',
			'_manage_stock'                      => 'yes',
			'_stock'                             => (string) $product->get_stock_quantity(),
			'_original_stock'                    => (string) $product->get_stock_quantity(),
			'_backorders'                        => 'no',
			'_stock_status'                      => $product->get_stock_status(),
			'cwcc_product_availability'          => Stock::get_own_mode( $product ),
			'cwcc_original_product_availability' => Stock::get_own_mode( $product ),
			'cwcc_availability_changes'          => $rows ? wp_json_encode( $rows ) : '',
			'attribute_names'                    => array( 'Length' ),
			'attribute_values'                   => array( 'a | b | c' ),
			'attribute_variation'                => array( '1' ),
			'attribute_visibility'               => array( '1' ),
			'attribute_position'                 => array( '0' ),
		)
	);
	do_action( 'woocommerce_process_product_meta', $product->get_id(), get_post( $product->get_id() ) );
	$_POST = array();
	return WC_Admin_Meta_Boxes::$meta_box_errors;
};
$html   = static function ( callable $render, ...$args ): string {
	ob_start();
	$render( ...$args );
	return ob_get_clean();
};

list( $parent, $all ) = pool_product( 8, array( 'a' => null, 'b' => 2, 'c' => null ) );
$counts               = static fn(): array => pool( $parent, $all );
$edit                 = static fn( string $length, string $from, string $to ): array => array( $all[ $length ]->get_id() => array( 'stock' => array( $from, $to ) ) );

// The table: a number is a count of the variation's own, an empty field is none.
check( 'table: a number', array( array(), array( 8, 3, 2, null ) ), array( $submit( $parent, $edit( 'a', '', '3' ) ), $counts() ) );
check( 'table: no number', array( array(), array( 8, null, 2, null ) ), array( $submit( $parent, $edit( 'a', '3', '' ) ), $counts() ) );
check( 'in stock through the product then', 'instock', reload_product( $all['a'] )->get_stock_status() );
check( 'table: 0 is a count', array( array(), array( 8, 0, 2, null ) ), array( $submit( $parent, $edit( 'a', '', '0' ) ), $counts() ) );
check( 'table: out of date', array( 1, array( 8, 0, 2, null ) ), array( count( $submit( $parent, $edit( 'b', '5', '9' ) ) ), $counts() ) );
// Under the shared number no variation gets two counts of its own, and nothing of the refused choice is saved.
$own = static fn( string $length ): array => array( Stock::get_own_mode( reload_product( $all[ $length ] ) ), Stock::get_own_quantity( reload_product( $all[ $length ] ) ) );
$to  = static fn( string $length, array $more = array() ): array => array( $all[ $length ]->get_id() => $more + array( 'availability' => array( 'follow', 'buckets' ), 'quantity' => array( '0', '4' ) ) );
check( 'table: two counts refused', array( 1, array( 'follow', 0 ), array( 8, 0, 2, null ) ), array( count( $submit( $parent, $to( 'b', array( 'stock' => array( '2', '6' ) ) ) ) ), $own( 'b' ), $counts() ) );
// The variation's own form, as WooCommerce saves it: stock management is locked there, so it is not sent.
$panel = static function ( string $length, array $form ) use ( $parent, $all ): int {
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$_POST = wp_slash( $form + array( 'product-type' => 'variable', 'variable_post_id' => array( $all[ $length ]->get_id() ), 'variable_enabled' => array( 'on' ), 'variable_regular_price' => array( '10' ), 'attribute_length' => array( $length ), 'cwcc_availability' => array( 'buckets' ), 'cwcc_original_availability' => array( 'follow' ), 'cwcc_made_to_order_quantity' => array( '4' ), 'cwcc_original_made_to_order_quantity' => array( '0' ) ) );
	WC_Meta_Box_Product_Data::save_variations( $parent->get_id(), get_post( $parent->get_id() ) );
	$_POST = array();
	return count( WC_Admin_Meta_Boxes::$meta_box_errors );
};
$stock = static fn( string $from, string $to ): array => array( 'variable_stock' => array( $to ), 'variable_original_stock' => array( $from ) );
check( 'form: two counts refused', array( 1, array( 'follow', 0 ), array( 8, 0, 2, null ) ), array( $panel( 'b', $stock( '2', '6' ) ), $own( 'b' ), $counts() ) );
// With Update the variations are saved first: the choice that the product gets counts.
check( 'form: allowed when the product stops sharing', array( 0, array( 'buckets', 4 ) ), array( $panel( 'b', array( 'cwcc_product_choice' => 'follow' ) + $stock( '2', '2' ) ), $own( 'b' ) ) );
$submit( $parent, array( $all['b']->get_id() => array( 'availability' => array( 'buckets', 'follow' ) ) ) );
check( 'table: the same in one save', array( array(), array( 'buckets', 4 ) ), array( $submit( $parent, $to( 'c' ), array( 'cwcc_product_availability' => 'follow', 'cwcc_original_product_availability' => 'buckets' ) ), $own( 'c' ) ) );
check( 'form: refused when the product is about to share', array( 1, array( 'follow', 0 ), array( 8, 0, 2 ) ), array( $panel( 'a', array( 'cwcc_product_choice' => 'buckets' ) + $stock( '0', '6' ) ), $own( 'a' ), array_slice( $counts(), 0, 3 ) ) );
$submit( $parent, array(), array( 'cwcc_product_availability' => 'buckets' ) );
// One that is stored with two counts.
store_own_counts( $all['c'] = reload_product( $all['c'] ), 4 );
check( 'stored: untouched by a save', array( array(), array( 'buckets', 4 ) ), array( $submit( $parent, array() ), $own( 'c' ) ) );
check( 'stored: saved again with a new number', array( array(), array( 'buckets', 5 ) ), array( $submit( $parent, array( $all['c']->get_id() => array( 'availability' => array( 'buckets', 'buckets' ), 'quantity' => array( '4', '5' ) ) ) ), $own( 'c' ) ) );
$submit( $parent, array( $all['c']->get_id() => array( 'quantity' => array( '5', '4' ) ) ) );

// The product: a sale since the page was opened wins.
check( 'new number', array( array(), 12 ), array( $submit( $parent, array(), array( '_stock' => '12' ) ), $counts()[0] ) );
$errors = $submit( $parent, array(), array( '_stock' => '20', '_original_stock' => '15' ) );
check( 'number out of date', array( true, 12 ), array( str_contains( implode( ' ', $errors ), '12' ), $counts()[0] ) );
check( 'stock management and backorders stay', array( true, 'no' ), ( static function () use ( $submit, $parent ): array {
	$submit( $parent, array(), array( '_manage_stock' => '', '_backorders' => 'yes' ) );
	$product = reload_product( $parent );
	return array( $product->get_manage_stock(), $product->get_backorders() );
} )() );
check( 'the number is still there', 12, $counts()[0] );

// What the merchant sees.
$list = static fn(): string => wp_strip_all_tags( apply_filters( 'woocommerce_admin_stock_html', '<mark class="instock">In stock</mark> (12)', reload_product( $parent ) ) );
check( 'products list: own units and the number once', true, str_contains( $list(), '2 in stock · 16 can be made' ) );
$submit( $parent, array( $all['c']->get_id() => array( 'availability' => array( 'buckets', 'follow' ) ) ) );
check( 'and without the other counts', true, str_contains( $list(), '2 in stock · 12 can be made' ) );
$submit( $parent, array(), array( '_stock' => '0' ) );
$product = reload_product( $parent );
check( 'number used up: for sale, no warning', array( 'instock', '', '' ), array( $product->get_stock_status(), Admin::get_product_stock_warning( $product ), Admin::get_product_stock_warning( $product, true ) ) );
$filter = static fn( string $status ): bool => in_array( $parent->get_id(), wc_get_products( array( 'stock_status' => $status, 'return' => 'ids', 'limit' => -1, 'type' => 'variable' ) ), true );
check( 'filter: in stock while a variation is', array( true, false ), array( $filter( 'instock' ), $filter( 'outofstock' ) ) );
$submit( $parent, $edit( 'b', '2', '0' ) );
wp_cache_flush();
check( 'filter: sold out', array( false, true, 'outofstock' ), array( $filter( 'instock' ), $filter( 'outofstock' ), reload_product( $parent )->get_stock_status() ) );

// Import of the number.
require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
$file = wp_tempnam( 'stock' ) . '.csv';
file_put_contents( $file, "id,stock_quantity\n{$parent->get_id()},9\n" );
( new WC_Product_CSV_Importer( $file, array( 'parse' => true, 'update_existing' => true, 'mapping' => array( 'id' => 'id', 'stock_quantity' => 'stock_quantity' ) ) ) )->import();
check( 'import: every length for sale again', array( 9, 'instock', 'instock', 'instock' ), array( $counts()[0], ...array_map( static fn( $one ): string => reload_product( $one )->get_stock_status(), array_values( $all ) ) ) );

// Another choice and back: no number changes.
$submit( $parent, $edit( 'a', '0', '' ) );
$before = $counts();
$submit( $parent, array(), array( 'cwcc_product_availability' => 'follow' ) );
check( 'another choice', array( 'follow', $before, 'outofstock', 'instock' ), array( Stock::get_own_mode( reload_product( $parent ) ), $counts(), reload_product( $all['b'] )->get_stock_status(), reload_product( $all['a'] )->get_stock_status() ) );
$submit( $parent, array(), array( 'cwcc_product_availability' => 'buckets' ) );
check( 'and back', array( 'buckets', $before, 'instock' ), array( Stock::get_own_mode( reload_product( $parent ) ), $counts(), reload_product( $all['b'] )->get_stock_status() ) );

// As a simple product the number would be units on the shelf, so the choice ends.
$submit( $parent, array(), array( 'product-type' => 'simple', '_regular_price' => '10', 'cwcc_product_availability' => 'follow' ) );
$simple = wc_get_product( $parent->get_id() );
check( 'now simple', array( 'simple', 'follow', 9 ), array( $simple->get_type(), Stock::get_own_mode( $simple ), $simple->get_stock_quantity() ) );
