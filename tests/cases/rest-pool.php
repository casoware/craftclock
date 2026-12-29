<?php
/**
 * REST and the number that the variations of a product share: read, write and adjust.
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/rest.php';

$key   = api_key();
$field = static fn( array $response ): array => array_intersect_key( $response['json']['casoware_craftclock'] ?? $response['json'], array( 'availability' => 0, 'made_to_order_quantity' => 0, 'pool' => 0, 'state' => 0, 'warning' => 0 ) );

list( $cable, $all ) = variable_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 7 ), array( 'a', 'b', 'c' ) );
$product = "products/{$cable->get_id()}";
$route   = static fn( int $index ): string => "$product/variations/{$all[ $index ]->get_id()}";
check( 'before', array( 'follow', null, null ), array_slice( array_values( $field( rest_api( $key, 'GET', $product ) ) ), 0, 3 ) );

$response = rest_api( $key, 'PUT', $product, array( 'casoware_craftclock' => array( 'availability' => 'buckets' ) ) );
$pool     = array( 'product_id' => $cable->get_id(), 'quantity' => 7 );
check( 'set', array( 200, 7, 'buckets', null, $pool ), array( $response['status'], $response['json']['stock_quantity'] ?? null, ...array_slice( array_values( $field( $response ) ), 0, 3 ) ) );
check( 'product with a pool', 'buckets', $response['json']['casoware_craftclock']['resolved_availability'] );
check( 'variation following a pool', 'buckets', rest_api( $key, 'GET', $route( 0 ) )['json']['casoware_craftclock']['resolved_availability'] );
check( 'variation without a count', array( 'availability' => 'follow', 'made_to_order_quantity' => null, 'pool' => $pool, 'state' => 'made_to_order', 'warning' => null ), $field( rest_api( $key, 'GET', $route( 0 ) ) ) );
$response = rest_api( $key, 'PUT', $route( 0 ), array( 'manage_stock' => true, 'stock_quantity' => 3 ) );
check( 'cut units', array( 3, 'ready_to_ship', $pool ), array( $response['json']['stock_quantity'], $field( $response )['state'], $field( $response )['pool'] ) );
$own      = array( 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 2 ) );
$response = rest_api( $key, 'PUT', $route( 1 ), $own );
check( 'two counts of its own: refused', array( 400, 'casoware_craftclock_invalid', '“buckets” is not available for a variation of a product with one shared made-to-order number. Set availability to “follow” to use that number.' ), array( $response['status'], $response['json']['code'] ?? '', $response['json']['message'] ?? '' ) );
check( 'and nothing of it is stored', array( 'follow', null, false ), array( ...array_slice( array_values( $field( rest_api( $key, 'GET', $route( 1 ) ) ) ), 0, 2 ), reload_product( $all[1] )->get_manage_stock() === true ) );
$batch = rest_api( $key, 'POST', "$product/variations/batch", array( 'update' => array( array( 'id' => $all[1]->get_id() ) + $own ), 'create' => array( array( 'regular_price' => '10' ) + $own ) ) )['json'];
check( 'nor by batch or for a new variation', array( 'casoware_craftclock_invalid', 'casoware_craftclock_invalid', 400, 3 ), array( $batch['update'][0]['error']['code'] ?? '', $batch['create'][0]['error']['code'] ?? '', rest_api( $key, 'POST', "$product/variations", array( 'regular_price' => '10' ) + $own )['status'], count( reload_product( $cable )->get_children() ) ) );
store_own_counts( reload_product( $all[1] ), 2 );
$response = rest_api( $key, 'GET', $route( 1 ) );
check( 'its own two counts, stored before', array( 'buckets', 2, null ), array_slice( array_values( $field( $response ) ), 0, 3 ) );
check( 'sent back unchanged', 200, rest_api( $key, 'PUT', $route( 1 ), array( 'casoware_craftclock' => $response['json']['casoware_craftclock'] ) )['status'] );
$response = rest_api( $key, 'PUT', $route( 1 ), array( 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 3 ) ) );
check( 'and with a new number', array( 200, 'buckets', 3 ), array( $response['status'], ...array_slice( array_values( $field( $response ) ), 0, 2 ) ) );
$response = rest_api( $key, 'PUT', $route( 2 ), array( 'casoware_craftclock' => array( 'availability' => 'ready' ) ) );
check( 'ready overrides the pool', 'ready', $response['json']['casoware_craftclock']['resolved_availability'] );
check( 'in stock only still uses the number', array( 'ready', null, $pool ), array_slice( array_values( $field( $response ) ), 0, 3 ) );
rest_api( $key, 'PUT', $route( 2 ), array( 'casoware_craftclock' => array( 'availability' => 'follow' ) ) );

// What a client reads can be sent back, and a new number is the stock quantity.
check( 'sent back', 200, rest_api( $key, 'PUT', $product, array_intersect_key( rest_api( $key, 'GET', $product )['json'], array( 'stock_quantity' => 0, 'casoware_craftclock' => 0 ) ) )['status'] );
check( 'no other quantity', 400, rest_api( $key, 'PUT', $product, array( 'casoware_craftclock' => array( 'made_to_order_quantity' => 7 ) ) )['status'] );
check( 'stock management stays on', 400, rest_api( $key, 'PUT', $product, array( 'manage_stock' => false ) )['status'] );
rest_api( $key, 'PUT', $product, array( 'stock_quantity' => 0 ) );
$status = static fn(): array => array_map( static fn( WC_Product $item ): string => reload_product( $item )->get_stock_status(), array( $cable, ...$all ) );
check( 'written as 0', array( 'instock', 'instock', 'instock', 'outofstock' ), $status() );
check( 'read as 0', array( 'product_id' => $cable->get_id(), 'quantity' => 0 ), $field( rest_api( $key, 'GET', $route( 2 ) ) )['pool'] );

// Adjustments.
$adjust = static fn( WC_Product $item, array $values, string $id = '' ): array => rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( array( 'id' => $item->get_id(), 'request_id' => $id ?: wp_generate_uuid4() ) + $values ) ) )['json']['adjustments'][0];
$once   = wp_generate_uuid4();
$result = $adjust( $cable, array( 'stock_quantity' => 5 ), $once );
check( 'the shared number', array( 5, null, 'instock', false, 'instock' ), array( $result['stock_quantity'], $result['made_to_order_quantity'], $result['stock_status'], $result['repeated'], $status()[3] ) );
check( 'repeated', array( true, 5 ), array( $adjust( $cable, array( 'stock_quantity' => 5 ), $once )['repeated'], reload_product( $cable )->get_stock_quantity() ) );
$result = $adjust( $all[0], array( 'stock_quantity' => -1 ) );
check( 'cut units of a variation', array( 2, null, 5 ), array( $result['stock_quantity'], $result['made_to_order_quantity'], reload_product( $cable )->get_stock_quantity() ) );
foreach ( array( 'without a count' => array( 2, 'stock_quantity' ), 'units that can be made' => array( 0, 'made_to_order_quantity' ), 'of the product' => array( null, 'made_to_order_quantity' ) ) as $name => list( $index, $count ) ) {
	$error = $adjust( null === $index ? $cable : $all[ $index ], array( $count => 1 ) )['error'] ?? array();
	check( "$name: says which product", array( 'casoware_craftclock_invalid', true ), array( $error['code'] ?? '', str_contains( $error['message'] ?? '', "product {$cable->get_id()}" ) ) );
}
check( 'not below 0', 'casoware_craftclock_not_enough', $adjust( $cable, array( 'stock_quantity' => -6 ) )['error']['code'] ?? '' );
check( 'below 0 when allowed', array( -1, array( 'instock', 'instock', 'instock', 'outofstock' ) ), array( $adjust( $cable, array( 'stock_quantity' => -6, 'allow_negative' => true ) )['stock_quantity'], $status() ) );

// The product can share a number whatever its variations are set to.
$switch = static fn( string $mode ): int => rest_api( $key, 'PUT', $product, array( 'casoware_craftclock' => array( 'availability' => $mode ) ) )['status'];
check( 'product to shared over a variation with two counts', array( 200, 200, 'buckets' ), array( $switch( 'follow' ), $switch( 'buckets' ), $field( rest_api( $key, 'GET', $route( 1 ) ) )['availability'] ) );

// A variation with two counts of its own can follow, and not go back.
$response = rest_api( $key, 'PUT', $route( 1 ), array( 'casoware_craftclock' => array( 'availability' => 'follow' ) ) );
check( 'follow is accepted', array( 200, 'follow' ), array( $response['status'], $field( $response )['availability'] ?? null ) );
check( 'and two counts are refused then', 400, rest_api( $key, 'PUT', $route( 1 ), $own )['status'] );
