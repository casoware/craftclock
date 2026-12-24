<?php
/**
 * The plugin is switched off for a while and on again.
 */

defined( 'ABSPATH' ) || exit;

$line  = static fn( WC_Order $order ): WC_Order_Item_Product => current( reload_order( $order )->get_items() );
/** An order for 2 ready and 3 made-to-order units; nothing is left. */
$place = static function (): array {
	$item = bucket_product( 2, 3 );
	return array( $item, create_order( array( array( $item, 5 ) ) ) );
};
$status = static fn( WC_Order $order, string $status ) => without_plugin( 'wc_get_order( ' . $order->get_id() . " )->update_status( '$status' );" );
$refund = static fn( WC_Order $order, int $quantity ): string => 'wc_create_refund( array( "order_id" => ' . $order->get_id() . ', "amount" => 0, "restock_items" => true, "line_items" => array( ' . $line( $order )->get_id() . ' => array( "qty" => ' . $quantity . ', "refund_total" => 0 ) ) ) );';
$edit   = static fn( WC_Order $order, int $quantity ): string => 'require_once WC_ABSPATH . "includes/admin/wc-admin-functions.php"; $id = ' . $line( $order )->get_id() . '; wc_save_order_items( ' . $order->get_id() . ', array( "order_item_id" => array( $id ), "order_item_qty" => array( $id => "' . $quantity . '" ), "line_total" => array( $id => 50 ), "line_subtotal" => array( $id => 50 ) ) );';

// Cancelled while off: all units went to WooCommerce's stock. From there on every unit is counted once.
list( $item, $order ) = $place();
$status( $order, 'cancelled' );
check( 'cancelled while off', array( 5, 0 ), buckets( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'still cancelled', array( 5, 0 ), buckets( $item ) );
reload_order( $order )->update_status( 'processing' );
check( 'on, processing', array( 0, array( 5, 0, 5 ) ), array( array_sum( buckets( $item ) ), array( (int) $line( $order )->get_meta( '_cwcc_ready_taken' ), (int) $line( $order )->get_meta( '_cwcc_made_to_order_taken' ), (int) $line( $order )->get_meta( '_reduced_stock' ) ) ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'cancelled again', array( 5, 0 ), buckets( $item ) );

// Cancelled and taken again while off.
list( $item, $order ) = $place();
$status( $order, 'cancelled' );
$status( $order, 'processing' );
reload_order( $order )->update_status( 'cancelled' );
check( 'off: cancelled and processing, on: cancelled', 5, array_sum( buckets( $item ) ) );

// Refunded while off: made-to-order units count as returned first, as always.
list( $item, $order ) = $place();
without_plugin( $refund( $order, 2 ) );
check( 'off: two refunded', array( 2, 0 ), buckets( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'on: the other three return to where they came from', array( 4, 1 ), buckets( $item ) );

list( $item, $order ) = $place();
without_plugin( $refund( $order, 4 ) );
wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'restock_items' => true, 'line_items' => array( $line( $order )->get_id() => array( 'qty' => 1, 'refund_total' => 0 ) ) ) );
check( 'off: four refunded, on: the last one', array( 5, 0 ), buckets( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'and cancelled', array( 5, 0 ), buckets( $item ) );

// Quantity edited while off.
foreach ( array( 3 => array( 4, 1 ), 7 => array( 2, 3 ) ) as $quantity => $counts ) {
	list( $item, $order ) = $place();
	without_plugin( $edit( $order, $quantity ) );
	check( "off: edited to $quantity", array( 5 - $quantity, 0 ), buckets( $item ) );
	check( "and nothing claimed about $quantity", '', trim( wp_strip_all_tags( wc_display_item_meta( $line( $order ), array( 'echo' => false ) ) ) ) );
	reload_order( $order )->update_status( 'cancelled' );
	check( "off: edited to $quantity, on: cancelled", $counts, buckets( $item ) );

	list( $item, $order ) = $place();
	without_plugin( $edit( $order, $quantity ) );
	require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
	wc_maybe_adjust_line_item_product_stock( $line( $order ) );
	$meta = line_meta( reload_order( $order ) )[0];
	check( "off: edited to $quantity, on: saved", $quantity, (int) $meta['_cwcc_ready_quantity'] + (int) $meta['_cwcc_made_to_order_quantity'] );
	check( "off: edited to $quantity, on: saved, counts", array( 5 - $quantity, 0 ), buckets( $item ) );
}

// Placed and paid while off, cancelled when on.
$item  = bucket_product( 2, 3 );
$order = (int) without_plugin( '$o = wc_create_order(); $o->add_product( wc_get_product( ' . $item->get_id() . ' ), 2 ); $o->calculate_totals(); $o->update_status( "processing" ); echo $o->get_id();' );
check( 'off: placed', array( 0, 3 ), buckets( $item ) );
reload_order( $order )->update_status( 'cancelled' );
check( 'on: cancelled', array( 2, 3 ), buckets( $item ) );

// Items saved while off have the status WooCommerce gives them. Switching the plugin on puts that right.
$status = static fn( WC_Product $product ): string => reload_product( $product )->get_stock_status();
$both   = array( 'made' => bucket_product( 0, 5 ), 'empty' => bucket_product( 0, 0 ), 'ready' => bucket_product( 2, 5 ), 'other' => simple_product( array( 'manage_stock' => true, 'stock_quantity' => 0 ) ) );
list( $parent, list( $variation ) ) = variable_product( array(), array( '1 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
set_buckets( $variation, 0, 2 );
$backorders = bucket_product( 0, 0 );
$ids        = array( ...array_map( static fn( $product ) => $product->get_id(), array_values( $both ) ), $variation->get_id() );
$break      = static fn() => without_plugin( 'foreach ( ' . wp_json_encode( $ids ) . ' as $id ) { $p = wc_get_product( $id ); $p->set_name( "Saved while off" ); $p->set_backorders( "no" ); $p->save(); } $p = wc_get_product( ' . $backorders->get_id() . ' ); $p->set_backorders( "yes" ); $p->save();' );
/** Visitors until everything is repaired. */
$visit      = static function (): void {
	for ( $i = 0; $i < 10; $i++ ) {
		( new Shopper() )->get( '/' );
		wp_cache_flush();
		if ( 'yes' === get_option( 'cwcc_supported' ) ) {
			return;
		}
	}
};
$break();
check( 'off: out of stock', array( 'outofstock', 'outofstock', 'outofstock' ), array( $status( $both['made'] ), $status( $variation ), $status( $parent ) ) );
$saved = array();
add_action( 'woocommerce_update_product', $count = static function ( $id ) use ( &$saved ): void { $saved[] = $id; } );
add_action( 'woocommerce_update_product_variation', $count );
wp_cache_flush();
repair_all();
sort( $saved );
$want = array( $both['made']->get_id(), $variation->get_id(), $backorders->get_id() );
sort( $want );
check( 'only wrong ones are saved', $want, array_values( array_intersect( $saved, array( ...$ids, $backorders->get_id() ) ) ) );
WC_Post_Data::do_deferred_product_sync();
check( 'status again', array( 'instock', 'outofstock', 'instock', 'outofstock', 'instock', 'instock' ), array( ...array_values( array_map( $status, $both ) ), $status( $variation ), $status( $parent ) ) );
check( 'backorders off again', array( 'no', 'outofstock' ), array( reload_product( $backorders )->get_backorders(), $status( $backorders ) ) );
$saved = array();
repair_all();
check( 'nothing left to repair', array(), $saved );

// The same through a real deactivation and activation.
$break();
WP_CLI::runcommand( 'plugin deactivate casoware-craftclock --quiet' );
WP_CLI::runcommand( 'plugin activate casoware-craftclock --quiet' );
$visit();
check( 'the first requests after activation do it', array( 'instock', 'instock', 'instock' ), array( $status( $both['made'] ), $status( $variation ), $status( $parent ) ) );

// And when WooCommerce is new enough again after it was too old. Its own version number does not tell: it stays at the
// newest version that ever ran.
$break();
$visit();
check( 'nothing changed: nothing repaired', 'outofstock', $status( $both['made'] ) );
update_option( 'cwcc_supported', 'no' );
$visit();
check( 'supported again', array( 'yes', 'instock', 'instock', 'instock' ), array( get_option( 'cwcc_supported' ), $status( $both['made'] ), $status( $variation ), $status( $parent ) ) );
check( 'loaded with every page', 'yes', wp_load_alloptions()['cwcc_supported'] ?? null );
check( 'products keep their type', array( 'simple', 'variation', 'variable' ), array( reload_product( $both['made'] )->get_type(), reload_product( $variation )->get_type(), reload_product( $parent )->get_type() ) );
