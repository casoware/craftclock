<?php
/** Batch writes: one bad item does not stop or change the others. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

$key                  = api_key();
list( $parent, $all ) = variable_product();
list( $a, $b, $c )    = array_map( static fn( WC_Product $variation ): int => $variation->get_id(), $all );

$response = rest_api(
	$key,
	'POST',
	"products/{$parent->get_id()}/variations/batch",
	array(
		'update' => array(
			array( 'id' => $a, 'stock_quantity' => 4, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 10 ) ),
			array( 'id' => $b, 'stock_quantity' => 4, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => -2 ) ),
			array( 'id' => $c, 'casoware_craftclock' => array( 'availability' => 'made_to_order' ) ),
		),
		'create' => array(
			array( 'regular_price' => '10', 'stock_quantity' => 3, 'casoware_craftclock' => array( 'availability' => 'buckets' ) ),
			array( 'regular_price' => '10', 'casoware_craftclock' => array( 'availability' => 'nothing' ) ),
		),
	)
);
$items = $response['json']['update'];
check( 'status', 200, $response['status'] );
check( 'first', array( 'availability' => 'buckets', 'made_to_order_quantity' => 10, 'pool' => null, 'state' => 'ready_to_ship', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'buckets' ), $items[0]['casoware_craftclock'] );
check( 'second', array( $b, 'casoware_craftclock_invalid', 400 ), array( $items[1]['id'], $items[1]['error']['code'], $items[1]['error']['data']['status'] ) );
check( 'third', 'made_to_order', $items[2]['casoware_craftclock']['state'] );
$second = reload_product( $b );
check( 'second is unchanged', array( 'follow', 0, false, null ), array( Stock::get_own_mode( $second ), Stock::get_made_to_order_quantity( $second ), $second->get_manage_stock( 'edit' ), $second->get_stock_quantity( 'edit' ) ) );
check( 'created', array( 3, 'buckets' ), array( $response['json']['create'][0]['stock_quantity'], $response['json']['create'][0]['casoware_craftclock']['availability'] ) );
check( 'not created', 'casoware_craftclock_invalid', $response['json']['create'][1]['error']['code'] );
check( 'four variations', 4, count( reload_product( $parent )->get_children() ) );

$one      = simple_product();
$two      = simple_product();
$response = rest_api(
	$key,
	'POST',
	'products/batch',
	array(
		'update' => array(
			array( 'id' => $one->get_id(), 'casoware_craftclock' => array( 'availability' => 'later' ) ),
			array( 'id' => $two->get_id(), 'stock_quantity' => 0, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 1 ) ),
		),
	)
);
check( 'products: bad item', 'casoware_craftclock_invalid', $response['json']['update'][0]['error']['code'] );
check( 'products: good item', 'made_to_order', $response['json']['update'][1]['casoware_craftclock']['state'] );
