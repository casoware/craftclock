<?php
/** Products list, stock report, order screen, export and duplication. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );

$stock_html = static fn( WC_Product $product, string $html ): string => apply_filters( 'woocommerce_admin_stock_html', $html, $product );

$bucket = simple_product();
Stock::set_availability( $bucket, 'buckets', 5 );
$bucket->set_stock_quantity( 2 );
$bucket->save();
$bucket = reload_product( $bucket );
$badge  = static fn( string $mode, string $text, string $title = '' ): string => "<br><span class=\"cwcc-badge cwcc-badge-$mode\"" . ( $title ? " title=\"$title\"" : '' ) . '>' . ( str_contains( $text, ' · ' ) ? '<span>' . str_replace( ' · ', ' ·</span> <span>', $text ) . '</span>' : $text ) . '</span>';
check( 'both counts', '<mark>In stock</mark>' . $badge( 'buckets', '2 in stock · 5 can be made', 'In stock first, then made to order' ), $stock_html( $bucket, '<mark>In stock</mark> (2)' ) );
check( 'no mode', '<mark>In stock</mark> (2)', $stock_html( simple_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 2 ) ), '<mark>In stock</mark> (2)' ) );

$made = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 2 ) );
Stock::set_availability( $made, 'made_to_order', null );
$made->save();
check( 'made to order only', substr( $badge( 'made_to_order', 'Made to order · 2 can be made' ), 4 ), $stock_html( $made, '<mark>In stock</mark> (2)' ) );

list( $parent, $all ) = variable_product( array( 'manage_stock' => true, 'stock_quantity' => 0, 'backorders' => 'yes' ) );
check( 'variable product without a mode', '<mark>In stock</mark> (0)', $stock_html( $parent, '<mark>In stock</mark> (0)' ) );
foreach ( array( 0 => 3, 1 => 4 ) as $i => $quantity ) {
	Stock::set_availability( $all[ $i ], 'buckets', $quantity );
	$all[ $i ]->set_stock_quantity( 1 );
	$all[ $i ]->save();
}
$parent = reload_product( $parent );
check( 'variable product', '<mark>In stock</mark>' . $badge( 'buckets', '2 in stock · 7 can be made', 'In stock first, then made to order: 2 of 3 variations' ) . $badge( 'warning', 'Product stock is used up', Casoware\CraftClock\Admin::get_product_stock_warning( $parent ) ), $stock_html( $parent, '<mark>In stock</mark> (0)' ) );

// Collapsed variation rows.
$header = static fn( WC_Product $variation ): string => wp_strip_all_tags( capture( static fn() => do_action( 'woocommerce_variation_header', get_post( $variation->get_id() ), 0 ) ) );
check( 'variation with both counts', '1 in stock · 3 can be made', $header( $all[0] ) );
check( 'variation that follows', 'Follows product: in stock', $header( $all[2] ) );
Stock::set_availability( $parent, 'made_to_order', null );
$parent->save();
check( 'variation that follows a made-to-order product', 'Follows product: made to order', $header( $all[2] ) );

// Order screen. Only lines with a split show one, and never the raw keys.
$order = create_order( array( array( simple_product( array( 'name' => 'Patch Cable' ) ), 5 ) ), 'pending' );
$item  = current( $order->get_items() );
$lines = static fn(): string => capture( static fn() => do_action( 'woocommerce_after_order_itemmeta', $item->get_id(), $item, $item->get_product() ) );
check( 'no split', '', $lines() );
$item->update_meta_data( '_cwcc_ready_quantity', 2 );
$item->update_meta_data( '_cwcc_made_to_order_quantity', 3 );
$item->save();
check( 'split', 'In stock: 2 Made to order: 3', trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '</div>', ' ', $lines() ) ) ) ) );
$hidden = apply_filters( 'woocommerce_hidden_order_itemmeta', array( '_qty' ) );
check( 'raw keys are hidden', array(), array_diff( array( '_qty', '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', '_cwcc_ready_taken', '_cwcc_made_to_order_taken' ), $hidden ) );

// Duplicating keeps both values.
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
$copy     = ( new WC_Admin_Duplicate_Product() )->product_duplicate( $parent );
$children = array_map( 'wc_get_product', wc_get_product( $copy->get_id() )->get_children() );
$values   = array_map( static fn( WC_Product $child ): string => Stock::get_own_mode( $child ) . ' ' . Stock::get_made_to_order_quantity( $child ), $children );
sort( $values );
check( 'duplicate', array( 'buckets 3', 'buckets 4', 'follow 0' ), $values );

// CSV export with custom meta, and import.
require_once WC_ABSPATH . 'includes/export/class-wc-product-csv-exporter.php';
require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
$exporter = new class() extends WC_Product_CSV_Exporter {
	public function rows( WC_Product $product ): array {
		return $this->generate_row_data( $product );
	}
};
$exporter->enable_meta_export( true );
$row = $exporter->rows( $bucket );
check( 'export', array( 'buckets', '5' ), array( $row[ 'meta:' . Stock::MODE_META ] ?? null, (string) ( $row[ 'meta:' . Stock::QUANTITY_META ] ?? null ) ) );

$file = wp_tempnam( 'products.csv' );
rename( $file, "$file.csv" );
file_put_contents( "$file.csv", "Type,Name,In stock?,Stock,Regular price,Meta: _cwcc_availability,Meta: _cwcc_made_to_order_quantity\nsimple,Imported,1,2,10,buckets,6\n" );
$importer = new WC_Product_CSV_Importer(
	"$file.csv",
	array(
		'parse'   => true,
		'mapping' => array(
			'Type'                                => 'type',
			'Name'                                => 'name',
			'In stock?'                           => 'stock_status',
			'Stock'                               => 'stock_quantity',
			'Regular price'                       => 'regular_price',
			'Meta: _cwcc_availability'            => 'meta:_cwcc_availability',
			'Meta: _cwcc_made_to_order_quantity' => 'meta:_cwcc_made_to_order_quantity',
		),
	)
);
$result   = $importer->import();
unlink( "$file.csv" );
$imported = reload_product( (int) ( $result['imported'][0] ?? 0 ) );
check( 'import', array( true, 2, 6 ), array( Stock::is_bucket( $imported ), $imported->get_stock_quantity(), Stock::get_made_to_order_quantity( $imported ) ) );
