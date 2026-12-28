<?php
/**
 * Customers who wait for variations that share one number of units that can be made: one question and one row, about the
 * product, and everybody is told once.
 */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

delete_metadata( 'post', 0, '_cwcc_waiting_question', '', true ); // Of the cases before.
$merchant = Shopper::admin();
$key      = api_key();
$nonce    = static function ( string $action ) use ( $merchant ): string {
	$_COOKIE[ LOGGED_IN_COOKIE ] = ( fn() => $this->cookies[ LOGGED_IN_COOKIE ] )->call( $merchant );
	wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
	$nonce = wp_create_nonce( $action );
	wp_set_current_user( 0 );
	return $nonce;
};
/** 3 people wait for the variation a, 2 for b, 4 for c, which has two counts of its own. */
$cable = static function ( int $pool, array $ready = array( 'a' => null, 'b' => 0 ) ): array {
	list( $parent, $all ) = pool_product( $pool, $ready + array( 'c' => null ), array( 'name' => 'Cable' ) );
	Stock::set_availability( $all['c'], 'buckets', 0 );
	$all['c']->save();
	foreach ( array( 'a' => 3, 'b' => 2, 'c' => 4 ) as $name => $people ) {
		set_waiting( $all[ $name ], $people );
	}
	told();
	return array( $parent, $all );
};
/** Rows of the list: names with people, what they offer, and the menu. */
$rows  = static function () use ( $merchant ): array {
	$page = $merchant->get( '/wp-admin/admin.php?page=casoware-craftclock&tab=restock' )['body'];
	preg_match_all( '#<tr>\s*<td><a [^>]*>([^<]*)</a></td>\s*<td[^>]*>([^<]*)</td>\s*<td[^>]*>([^<]*)</td>#', $page, $found, PREG_SET_ORDER );
	return array_map( static fn( $one ) => html_entity_decode( "{$one[1]}, {$one[2]}, {$one[3]}", ENT_QUOTES ), $found );
};
$menu  = static fn(): int => preg_match( '/>CraftClock <span class="awaiting-mod count-(\d+)"/', $merchant->get( '/wp-admin/index.php' )['body'], $match ) ? (int) $match[1] : 0;
$click = static fn( WC_Product $product, string $answer ) => $merchant->post( '/wp-admin/admin-post.php', array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => $nonce( 'cwcc_answer_waiting_customers' ), 'answer' => array( $product->get_id() => $answer ) ) );
/** Quick edit in the products list. */
$quick = static fn( WC_Product $product, int $stock, array $more = array() ) => $merchant->post( '/wp-admin/admin-ajax.php', $more + array( 'action' => 'inline-save', 'post_type' => 'product', 'post_ID' => $product->get_id(), 'post_title' => 'Cable', 'post_name' => "cable-{$product->get_id()}", '_status' => 'publish', 'mm' => '01', 'jj' => '01', 'aa' => '2026', 'hh' => '00', 'mn' => '00', 'ss' => '00', 'screen' => 'edit-product', 'post_view' => 'list', 'woocommerce_quick_edit' => 1, '_manage_stock' => 'yes', '_stock' => $stock, '_regular_price' => '10', '_inline_edit' => $nonce( 'inlineeditnonce' ), 'woocommerce_quick_edit_nonce' => $nonce( 'woocommerce_quick_edit_nonce' ) ) );
$panel = static fn( WC_Product $length, int $stock, array $more = array() ) => $merchant->post( '/wp-admin/admin-ajax.php', $more + array( 'action' => 'woocommerce_save_variations', 'security' => $nonce( 'save-variations' ), 'product_id' => $length->get_parent_id(), 'product-type' => 'variable', 'variable_post_id' => array( $length->get_id() ), 'variable_enabled' => array( 'on' ), 'variable_regular_price' => array( '10' ), 'variable_manage_stock' => array( 'on' ), 'variable_stock' => array( $stock ), 'variable_original_stock' => array( (int) reload_product( $length )->get_stock_quantity( 'edit' ) ), 'variable_backorders' => array( 'no' ), 'attribute_length' => array( $length->get_attribute( 'Length' ) ) ) );
$who   = static fn( string $why, WC_Product ...$items ): array => array_map( static fn( $one ) => $one->get_id() . ' ' . $why, $items );

// The number returns from 0.
list( $parent, $all ) = $cable( 0 );
$quick( $parent, 6 );
check( 'one row for the product', array( array( 'Cable, 5, Made to order: 6' ), 1, array() ), array( $rows(), $menu(), told() ) );
$click( $parent, 'no' );
check( 'not yet', array( array(), 0, array() ), array( $rows(), $menu(), told() ) );
$quick( $parent, 6 );
check( 'the same number: not asked', array(), $rows() );
$quick( $parent, 8 );
check( 'raised: asked again', array( array( 'Cable, 5, Made to order: 8' ), array() ), array( $rows(), told() ) );
$click( $parent, 'yes' );
check( 'yes: each length once', array( $who( 'action', $all['a'], $all['b'] ), array() ), array( told(), $rows() ) );
$click( $parent, 'yes' );
check( 'an old page', array(), told() );

// Sold out again.
list( $parent, $all ) = $cable( 0 );
$quick( $parent, 6 );
$quick( $parent, 0 );
check( 'sold out again: no row', array( array(), 0 ), array( $rows(), $menu() ) );
$quick( $parent, -3 );
check( 'below 0: nothing', array( array(), array() ), array( $rows(), told() ) );
$quick( $parent, 2 );
check( 'and back', array( 'Cable, 5, Made to order: 2' ), $rows() );
$click( $parent, 'no' );

// Units on the shelf for one length.
list( $parent, $all ) = $cable( 0 );
$panel( $all['b'], 2 );
check( 'units of one length: asked about it', array( array( 'Cable - b, 2, In stock: 2' ), array() ), array( $rows(), told() ) );
$quick( $parent, 5 );
check( 'and the others with the product: one row', array( 'Cable, 5, Made to order: 5' ), $rows() );
$quick( $parent, 0 );
check( 'the number is gone, its own units are not', array( 'Cable - b, 2, In stock: 2' ), $rows() );
$click( $all['b'], 'yes' );
check( 'told about its own', array( $who( 'action', $all['b'] ), array() ), array( told(), $rows() ) );
list( $parent, $all ) = $cable( 4, array( 'a' => 1, 'b' => null ) );
$panel( $all['a'], 3 );
check( 'more of one length while the product has units: that length', array( 'Cable - a, 3, In stock: 3' ), $rows() );
$click( $all['a'], 'no' );

// API: no answer, no, yes.
$field = static fn( array $response ) => $response['json']['casoware_craftclock']['waiting_customers'] ?? $response;
list( $parent, $all ) = $cable( 0 );
$put    = static fn( int $stock, ?bool $tell ) => rest_api( $key, 'PUT', "products/{$parent->get_id()}", array( 'stock_quantity' => $stock ) + ( null === $tell ? array() : array( 'casoware_craftclock' => array( 'tell_waiting_customers' => $tell ) ) ) );
check( 'number of people over REST', array( 5, 3 ), array( $field( $put( 0, null ) ), $field( rest_api( $key, 'GET', "products/{$parent->get_id()}/variations/{$all['a']->get_id()}" ) ) ) );
$put( 3, null );
check( 'API, no answer: one row', array( array( 'Cable, 5, Made to order: 3' ), array() ), array( $rows(), told() ) );
$put( 0, null );
$put( 3, false );
check( 'API, false', array( array(), array() ), array( $rows(), told() ) );
$put( 0, null );
$put( 3, true );
$told = told();
sort( $told );
check( 'API, true: each once', array( array(), $who( 'status', $all['a'], $all['b'] ) ), array( $rows(), $told ) );
list( $parent, $all ) = $cable( 0, array( 'a' => 2, 'b' => null ) );
$adjust = static fn( WC_Product $item, array $values ) => rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( $values + array( 'id' => $item->get_id(), 'request_id' => wp_generate_uuid4() ) ) ) )['json']['adjustments'][0];
$adjust( $parent, array( 'stock_quantity' => -1, 'allow_negative' => true, 'tell_waiting_customers' => true ) );
check( 'adjustment, yes without units: nobody', array( array(), array() ), array( $rows(), told() ) );
$result = $adjust( $parent, array( 'stock_quantity' => 4, 'tell_waiting_customers' => true ) );
$told   = told();
sort( $told );
check( 'adjustment, yes: also a length with units of its own', array( array( $all['a']->get_id() . ' action', $all['b']->get_id() . ' status' ), 0 ), array( $told, $result['waiting_customers'] ?? $result ) );

// An order returns the last units.
list( $parent, $all ) = $cable( 2, array( 'a' => null, 'b' => null ) );
$order = create_order( array( array( $all['a'], 2 ) ) );
check( 'sold', 0, (int) reload_product( $parent )->get_stock_quantity() );
$page = $merchant->get( "/wp-admin/admin.php?page=wc-orders&action=edit&id={$order->get_id()}" )['body'];
$ids  = "{$all['a']->get_id()},{$all['b']->get_id()}";
check( 'order screen: one item', true, str_contains( $page, '{"lines":{"' . current( $order->get_items() )->get_id() . '":[{"id":"' . $ids . '","name":"Cable","waiting":5}]}' ) );
$merchant->get( "/wp-admin/admin-ajax.php?action=woocommerce_mark_order_status&status=cancelled&order_id={$order->get_id()}&_wpnonce=" . $nonce( 'woocommerce-mark-order-status' ) );
check( 'cancelled: one row', array( array( 'Cable, 5, Made to order: 2' ), array() ), array( $rows(), told() ) );
$click( $parent, 'no' );

// The changeover changes no number and tells nobody, whatever the number is.
$raw = static function ( WC_Product ...$items ): array {
	wp_cache_flush();
	return array_map( static fn( $one ) => array( get_post_meta( $one->get_id(), '_stock', true ), get_post_meta( $one->get_id(), '_manage_stock', true ) ), $items );
};
$ways = array(
	'REST'      => static fn( WC_Product $item ) => rest_api( $key, 'PUT', "products/{$item->get_id()}", array( 'casoware_craftclock' => array( 'availability' => 'buckets' ) ) ),
	'bulk edit' => static fn( WC_Product $item ) => $merchant->get( '/wp-admin/edit.php?' . http_build_query( array( 'post_type' => 'product', 'action' => 'edit', 'action2' => '-1', 'bulk_edit' => 'Update', '_wpnonce' => $nonce( 'bulk-posts' ), 'post' => array( $item->get_id() ), '_status' => '-1', 'post_author' => '-1', 'comment_status' => '', 'woocommerce_bulk_edit' => 1, 'woocommerce_quick_edit_nonce' => $nonce( 'woocommerce_quick_edit_nonce' ), 'change_stock' => '', 'cwcc_bulk_edit_availability' => 'buckets' ) ) ),
	'editor'    => static fn( WC_Product $item ) => $merchant->post( '/wp-admin/post.php', array( 'action' => 'editpost', 'post_ID' => $item->get_id(), 'post_type' => 'product', 'post_title' => 'Cable', 'post_status' => 'publish', 'original_post_status' => 'publish', '_wpnonce' => $nonce( "update-post_{$item->get_id()}" ), 'woocommerce_meta_nonce' => $nonce( 'woocommerce_save_data' ), 'product-type' => 'variable', '_manage_stock' => 'yes', '_stock' => $item->get_stock_quantity(), '_original_stock' => $item->get_stock_quantity(), '_backorders' => 'no', '_stock_status' => $item->get_stock_status(), 'cwcc_product_availability' => 'buckets', 'cwcc_original_product_availability' => 'follow' ) ),
);
foreach ( $ways as $way => $switch ) {
	foreach ( array( 20, 0, -100 ) as $number ) {
		list( $parent, $lengths ) = variable_product( array( 'name' => 'Cable', 'manage_stock' => true, 'stock_quantity' => $number ), array( 'a', 'b', 'c' ) );
		$lengths[2]->set_manage_stock( true );
		$lengths[2]->set_stock_quantity( 0 );
		$lengths[2]->save();
		foreach ( $lengths as $one ) {
			reload_product( $one )->save(); // With the stock status of the product.
		}
		WC_Product_Variable::sync( $parent->get_id() );
		$items = array( $parent, ...$lengths );
		set_waiting( $lengths[0], 3 );
		set_waiting( $parent, 1 );
		$before   = $raw( ...$items );
		$statuses = static fn(): array => array_map( static fn( $one ) => reload_product( $one )->get_stock_status(), array( $parent, $lengths[0], $lengths[1] ) );
		$status   = $statuses();
		told();
		$switch( reload_product( $parent ) );
		check( "$way, $number: switched", 'buckets', Stock::get_own_mode( reload_product( $parent ) ) );
		check( "$way, $number: no number changes, and no 0 is written", $before, $raw( ...$items ) );
		check( "$way, $number: as before for shoppers", array( $status, $number > 0 ? 'instock' : 'outofstock' ), array( $statuses(), $status[1] ) );
		check( "$way, $number: nobody asked, nobody told", array( array(), array() ), array( $rows(), told() ) );
	}
}
