<?php
/** An item that sells from both counts keeps managing its stock: turning that off is an error, not an item without a limit. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

$key     = api_key();
$summary = static function ( int $id ): array {
	$product = reload_product( $id );
	return array( Stock::get_own_mode( $product ), $product->get_manage_stock( 'edit' ), $product->get_stock_quantity( 'edit' ), Stock::get_made_to_order_quantity( $product ), $product->get_regular_price() );
};
$refused = array( 400, 'casoware_craftclock_invalid' );
$buckets = array( 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 5 ) );

$simple               = simple_product();
list( $parent, $all ) = variable_product();
$routes               = array(
	'simple product' => array( $simple->get_id(), "products/{$simple->get_id()}", 'products/batch' ),
	'variation'      => array( $all[0]->get_id(), "products/{$parent->get_id()}/variations/{$all[0]->get_id()}", "products/{$parent->get_id()}/variations/batch" ),
);
foreach ( $routes as $name => list( $id, $route, $batch ) ) {
	$before = $summary( $id );
	foreach ( array( false, 'variation' === $name ? 'parent' : 'false' ) as $value ) {
		$response = rest_api( $key, 'PUT', $route, array( 'manage_stock' => $value, 'regular_price' => '99' ) + $buckets );
		check( "$name: same request, " . wp_json_encode( $value ), array( $refused, $before ), array( array( $response['status'], $response['json']['code'] ?? '' ), $summary( $id ) ) );
	}

	rest_api( $key, 'PUT', $route, array( 'stock_quantity' => 2 ) + $buckets );
	$stored = array( 'buckets', true, 2, 5, '10' );
	foreach ( array( false, 'variation' === $name ? 'parent' : 'false' ) as $value ) {
		$response = rest_api( $key, 'PUT', $route, array( 'manage_stock' => $value, 'regular_price' => '99' ) );
		check( "$name: later request, " . wp_json_encode( $value ), array( $refused, $stored ), array( array( $response['status'], $response['json']['code'] ?? '' ), $summary( $id ) ) );
	}
	check( "$name: message", true, str_contains( $response['json']['message'] ?? '', 'manage_stock' ) );

	$response = rest_api( $key, 'POST', $batch, array( 'update' => array( array( 'id' => $id, 'manage_stock' => false ) ) ) );
	check( "$name: batch", array( 200, 'casoware_craftclock_invalid', $stored ), array( $response['status'], $response['json']['update'][0]['error']['code'] ?? '', $summary( $id ) ) );

	check( "$name: true is fine", array( 200, $stored ), array( rest_api( $key, 'PUT', $route, array( 'manage_stock' => true ) )['status'], $summary( $id ) ) );
	$response = rest_api( $key, 'PUT', $route, array( 'manage_stock' => false, 'casoware_craftclock' => array( 'availability' => 'follow' ) ) );
	check( "$name: together with another availability", array( 200, 'follow', false ), array( $response['status'], ...array_slice( $summary( $id ), 0, 2 ) ) );
	check( "$name: other items", 200, rest_api( $key, 'PUT', $route, array( 'manage_stock' => false ) )['status'] );
}

$response = rest_api( $key, 'POST', 'products', array( 'name' => 'Oak Side Table', 'manage_stock' => false ) + $buckets );
check( 'new product', $refused, array( $response['status'], $response['json']['code'] ?? '' ) );
// WooCommerce fills in false when a new item leaves it out. That is not a request to turn it off.
$response = rest_api( $key, 'POST', "products/{$parent->get_id()}/variations/batch", array( 'create' => array( array( 'regular_price' => '10', 'stock_quantity' => 3 ) + $buckets ) ) );
check( 'new variation without it', array( true, 3 ), array( $response['json']['create'][0]['manage_stock'] ?? null, $response['json']['create'][0]['stock_quantity'] ?? null ) );

// With stock management off for the whole store, every item is read as not managing its stock. Sending that back is not
// a request to turn it off for the item.
$simple               = bucket_product( 2, 3 );
list( $parent, $all ) = variable_product( array(), array( '1 m' ), array( 'manage_stock' => true, 'stock_quantity' => 2 ) );
set_buckets( $all[0], 2, 3 );
update_option( 'woocommerce_manage_stock', 'no' );
try {
	$items = array( $simple->get_id() => "products/{$simple->get_id()}", $all[0]->get_id() => "products/{$parent->get_id()}/variations/{$all[0]->get_id()}" );
	foreach ( $items as $id => $route ) {
		$read = rest_api( $key, 'GET', $route )['json'];
		check( "store-wide off: $route is read as", array( false, 'buckets', 3 ), array( $read['manage_stock'], $read['casoware_craftclock']['availability'], $read['casoware_craftclock']['made_to_order_quantity'] ) );
		$response = rest_api( $key, 'PUT', $route, array( 'regular_price' => '12' ) + $read );
		check( "store-wide off: $route sent back", array( 200, '12' ), array( $response['status'], $response['json']['regular_price'] ?? $response['json']['message'] ) );
	}
} finally {
	update_option( 'woocommerce_manage_stock', 'yes' );
}
foreach ( array_keys( $items ) as $id ) {
	check( 'on again: still counted', array( 'buckets', true, 2, 3, '12' ), $summary( $id ) );
}
