<?php
/** The field in REST responses, and nowhere else. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

$key                  = api_key( 'shop_manager', 'read' );
list( $parent, $all ) = variable_product( array( 'tagged' => true ) );
Stock::set_availability( $all[0], 'buckets', 5 );
$all[0]->set_stock_quantity( 2 );
$all[0]->save();
Stock::set_availability( $all[1], 'buckets', 5 );
$all[1]->save();

$response = rest_api( $key, 'GET', "products/{$parent->get_id()}/variations?per_page=100" );
$items    = array_column( $response['json'], null, 'id' );
$first    = $items[ $all[0]->get_id() ];
check( 'list', 200, $response['status'] );
check( 'ready', array( 'availability' => 'buckets', 'made_to_order_quantity' => 5, 'pool' => null, 'state' => 'ready_to_ship', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'buckets' ), $first['casoware_craftclock'] );
check( 'ready stock', array( true, 2, 'instock' ), array( $first['manage_stock'], $first['stock_quantity'], $first['stock_status'] ) );

$second = $items[ $all[1]->get_id() ];
check( 'made to order', array( 'availability' => 'buckets', 'made_to_order_quantity' => 5, 'pool' => null, 'state' => 'made_to_order', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'buckets' ), $second['casoware_craftclock'] );
check( 'made to order stock', array( 0, 'instock' ), array( $second['stock_quantity'], $second['stock_status'] ) );
check( 'follows the tag', array( 'availability' => 'follow', 'made_to_order_quantity' => null, 'pool' => null, 'state' => 'made_to_order', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'made_to_order' ), $items[ $all[2]->get_id() ]['casoware_craftclock'] );

$product = simple_product();
check( 'simple product', array( 'availability' => 'follow', 'made_to_order_quantity' => null, 'pool' => null, 'state' => 'ready_to_ship', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'ready' ), rest_api( $key, 'GET', "products/{$product->get_id()}" )['json']['casoware_craftclock'] );
check( 'variation through /products', 'buckets', rest_api( $key, 'GET', "products/{$all[0]->get_id()}" )['json']['casoware_craftclock']['availability'] );
$fields = static fn( string $names ): array => array_diff_key( rest_api( $key, 'GET', "products/{$product->get_id()}?_fields=$names" )['json'], array( '_links' => '' ) );
check( '_fields without id', array( 'casoware_craftclock' => array( 'state' => 'ready_to_ship' ) ), $fields( 'casoware_craftclock.state' ) );
check( '_fields without the field', array( 'id' => $product->get_id() ), $fields( 'id' ) );

$schema = rest_api( $key, 'OPTIONS', 'products' )['json']['schema']['properties']['casoware_craftclock'];
check( 'schema', array( 'follow', 'ready', 'made_to_order', 'buckets' ), $schema['properties']['availability']['enum'] );
check( 'schema: quantity', array( 'integer', 'null' ), $schema['properties']['made_to_order_quantity']['type'] );

check( 'resolved modes', array( 'ready', 'made_to_order', 'buckets' ), $schema['properties']['resolved_availability']['enum'] );
check( 'resolved mode is read only', true, $schema['properties']['resolved_availability']['readonly'] );

$read_mode = static fn( WC_Product $item ): array => rest_api( $key, 'GET', "products/{$item->get_id()}" )['json']['casoware_craftclock'];
foreach ( array( 'ready' => false, 'made_to_order' => true ) as $mode => $tagged ) {
	$empty = simple_product( array( 'tagged' => $tagged, 'manage_stock' => true, 'stock_quantity' => 0 ) );
	$field = $read_mode( $empty );
	check( "sold out, $mode", array( 'follow', $mode, 'out_of_stock' ), array( $field['availability'], $field['resolved_availability'], $field['state'] ) );
}

Stock::set_availability( $parent, 'ready', null );
$parent->save();
check( 'parent overrides the tag', 'ready', $read_mode( $all[2] )['resolved_availability'] );
check( 'variation overrides the parent', 'buckets', $read_mode( $all[0] )['resolved_availability'] );

// A quantity that means nothing for the item is not shown, also when one is kept from before.
foreach ( array( 'follow' => 'ready_to_ship', 'ready' => 'ready_to_ship', 'made_to_order' => 'made_to_order' ) as $mode => $state ) {
	$product = bucket_product( 2, 5 );
	Stock::set_availability( $product, $mode, null );
	$product->save();
	$read = rest_api( $key, 'GET', "products/{$product->get_id()}" )['json'];
	check( "$mode: no quantity", array( 'availability' => $mode, 'made_to_order_quantity' => null, 'pool' => null, 'state' => $state, 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'follow' === $mode ? 'ready' : $mode ), $read['casoware_craftclock'] );
	check( "$mode: WooCommerce's count", 2, $read['stock_quantity'] );
}

$public = json_decode( wp_remote_retrieve_body( wp_remote_get( home_url( "/wp-json/wp/v2/product/{$product->get_id()}" ) ) ), true );
check( 'public WordPress route', array( $product->get_id(), false ), array( $public['id'], array_key_exists( 'casoware_craftclock', $public ) ) );
