<?php
/** Single writes: validation, what changes, and one save for everything. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

$key              = api_key();
list( $parent, $all ) = variable_product();
$route            = "products/{$parent->get_id()}/variations/{$all[0]->get_id()}";
$summary          = static function ( WC_Product $product ): array {
	$product = reload_product( $product );
	return array( Stock::get_own_mode( $product ), Stock::get_made_to_order_quantity( $product ), $product->get_manage_stock( 'edit' ), $product->get_stock_quantity( 'edit' ), $product->get_backorders( 'edit' ) );
};

// Stock quantity and buckets together, on a variation that did not manage stock.
$response = rest_api( $key, 'PUT', $route, array( 'stock_quantity' => 4, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 10 ) ) );
check( 'buckets', 200, $response['status'] );
check( 'response', array( 'availability' => 'buckets', 'made_to_order_quantity' => 10, 'pool' => null, 'state' => 'ready_to_ship', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'buckets' ), $response['json']['casoware_craftclock'] ?? $response['json'] );
check( 'stored', array( 'buckets', 10, true, 4, 'no' ), $summary( $all[0] ) );

rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => array( 'made_to_order_quantity' => 3 ) ) );
check( 'only the quantity', array( 'buckets', 3, true, 4, 'no' ), $summary( $all[0] ) );
rest_api( $key, 'PUT', $route, array( 'stock_quantity' => 0 ) );
check( 'without the field', array( 'buckets', 3, true, 0, 'no' ), $summary( $all[0] ) );
rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => (object) array() ) );
check( 'empty object', array( 'buckets', 3, true, 0, 'no' ), $summary( $all[0] ) );

// A client may send back what it read.
$read     = rest_api( $key, 'GET', $route )['json'];
$response = rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => $read['casoware_craftclock'] ) );
check( 'round trip', array( 200, $read['casoware_craftclock'] ), array( $response['status'], $response['json']['casoware_craftclock'] ) );

$response = rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => array( 'made_to_order_quantity' => null ) ) );
check( 'null leaves it alone', array( 200, 3 ), array( $response['status'], $response['json']['casoware_craftclock']['made_to_order_quantity'] ?? null ) );

$invalid = array(
	'unknown mode'        => array( 'availability' => 'sometimes', 'made_to_order_quantity' => 9 ),
	'null mode'           => array( 'availability' => null ),
	'negative quantity'   => array( 'made_to_order_quantity' => -1 ),
	'fraction'            => array( 'made_to_order_quantity' => 1.5 ),
	'text quantity'       => array( 'made_to_order_quantity' => 'many' ),
	'boolean quantity'    => array( 'made_to_order_quantity' => true ),
	'unknown field'       => array( 'made_to_order_qty' => 9 ),
	'not an object'       => 'buckets',
	'list'                => array( 'buckets' ),
	'null'                => null,
);
foreach ( $invalid as $name => $value ) {
	$response = rest_api( $key, 'PUT', $route, array( 'stock_quantity' => 99, 'casoware_craftclock' => $value ) );
	check( $name, array( 400, 'casoware_craftclock_invalid' ), array( $response['status'], $response['json']['code'] ?? '' ) );
}
check( 'unchanged by invalid requests', array( 'buckets', 3, true, 0, 'no' ), $summary( $all[0] ) );

foreach ( array( array( 'made_to_order_quantity' => 5 ), array( 'made_to_order_quantity' => 5, 'availability' => 'buckets' ) ) as $value ) {
	$response = rest_api( $key, 'PUT', "products/{$parent->get_id()}", array( 'casoware_craftclock' => $value ) );
	check( 'variable product: ' . count( $value ), array( 400, 'casoware_craftclock_invalid' ), array( $response['status'], $response['json']['code'] ?? '' ) );
}
$response = rest_api( $key, 'PUT', "products/{$parent->get_id()}", array( 'casoware_craftclock' => array( 'availability' => 'made_to_order' ) ) );
check( 'variable product mode', 'made_to_order', $response['json']['casoware_craftclock']['availability'] ?? null );
check( 'variation follows it', 'made_to_order', rest_api( $key, 'GET', "products/{$parent->get_id()}/variations/{$all[1]->get_id()}" )['json']['casoware_craftclock']['state'] );

rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => array( 'availability' => 'follow' ) ) );
check( 'follow removes the mode', array( 'follow', false ), array( $summary( $all[0] )[0], metadata_exists( 'post', $all[0]->get_id(), Stock::MODE_META ) ) );

// The variation now follows the product and still has zero units of its own.
$response = rest_api( $key, 'PUT', $route, array( 'casoware_craftclock' => array( 'resolved_availability' => 'ready' ) ) );
$field    = $response['json']['casoware_craftclock'];
check( 'sold out, ignores a write to the resolved setting', array( 'follow', 'made_to_order', 'out_of_stock' ), array( $field['availability'], $field['resolved_availability'], $field['state'] ) );
$response = rest_api( $key, 'PUT', $route, array( 'stock_quantity' => 1 ) );
$field    = $response['json']['casoware_craftclock'];
check( 'restocked, still follows the product', array( 'follow', 'made_to_order', 'made_to_order' ), array( $field['availability'], $field['resolved_availability'], $field['state'] ) );

// The quantity belongs to items that sell from both counts, and to no others.
foreach ( array( 'follow', 'ready', 'made_to_order' ) as $mode ) {
	$product  = bucket_product( 2, 3 );
	$route_of = "products/{$product->get_id()}";
	$both     = rest_api( $key, 'GET', $route_of )['json'];

	// Read, one value changed, and everything sent back.
	$response = rest_api( $key, 'PUT', $route_of, array( 'casoware_craftclock' => array( 'availability' => $mode ) + $both['casoware_craftclock'] ) + $both );
	check( "$mode: from both counts", array( 200, $mode, null, 2 ), array( $response['status'], $response['json']['casoware_craftclock']['availability'] ?? null, $response['json']['casoware_craftclock']['made_to_order_quantity'] ?? null, $response['json']['stock_quantity'] ?? null ) );

	foreach ( array( 0, 3, 4 ) as $quantity ) {
		foreach ( array( array(), array( 'availability' => $mode ) ) as $with ) {
			$response = rest_api( $key, 'PUT', $route_of, array( 'regular_price' => '99', 'casoware_craftclock' => $with + array( 'made_to_order_quantity' => $quantity ) ) );
			check( "$mode: a quantity of $quantity" . ( $with ? ' with the mode' : '' ), array( 400, 'casoware_craftclock_invalid', true ), array( $response['status'], $response['json']['code'] ?? '', str_contains( $response['json']['message'] ?? '', 'buckets' ) ) );
		}
	}
	check( "$mode: nothing written", array( $mode, 3, true, 2, 'no', '10' ), array( ...$summary( $product ), reload_product( $product )->get_regular_price() ) );

	$read     = rest_api( $key, 'GET', $route_of )['json'];
	$response = rest_api( $key, 'PUT', $route_of, $read );
	check( "$mode: sent back as read", array( 200, $read['casoware_craftclock'] ), array( $response['status'], $response['json']['casoware_craftclock'] ?? null ) );

	// The quantity from before is still there, with a null from the read too.
	$response = rest_api( $key, 'PUT', $route_of, array( 'casoware_craftclock' => 'ready' === $mode ? array( 'availability' => 'buckets' ) : array( 'availability' => 'buckets' ) + $read['casoware_craftclock'] ) );
	check( "$mode: back to both counts", array( 200, 'buckets', 3 ), array( $response['status'], $response['json']['casoware_craftclock']['availability'] ?? null, $response['json']['casoware_craftclock']['made_to_order_quantity'] ?? null ) );
}

// A product keeps its values when it becomes another type. Sent back as read they are fine, set anew they are not.
foreach ( array( 'variable', 'grouped', 'external' ) as $type ) {
	foreach ( array( 'buckets' => 3, 'follow' => null ) as $mode => $quantity ) {
		$product = bucket_product( 2, 3 );
		Stock::set_availability( $product, $mode, null );
		$product->save();
		$route_of = "products/{$product->get_id()}";
		check( "$mode, now $type", 200, rest_api( $key, 'PUT', $route_of, array( 'type' => $type ) )['status'] );
		if ( 'variable' === $type ) {
			list( $mode, $quantity ) = array( 'follow', null ); // Its number counted units on the shelf, and does not become one of units that can be made.
		}
		$response = rest_api( $key, 'PUT', $route_of, rest_api( $key, 'GET', $route_of )['json'] );
		check( "$mode, now $type, sent back", array( 200, $mode, $quantity ), array( $response['status'], $response['json']['casoware_craftclock']['availability'] ?? null, $response['json']['casoware_craftclock']['made_to_order_quantity'] ?? null ) );
		check( "$mode, now $type, another quantity", 400, rest_api( $key, 'PUT', $route_of, array( 'casoware_craftclock' => array( 'made_to_order_quantity' => 4 ) ) )['status'] );
		check( "$mode, now $type, set to follow", array( 'availability' => 'follow', 'made_to_order_quantity' => null ), array_slice( rest_api( $key, 'PUT', $route_of, array( 'casoware_craftclock' => array( 'availability' => 'follow' ) ) )['json']['casoware_craftclock'] ?? array(), 0, 2 ) );
		check( "$mode, now $type, buckets anew", 'variable' === $type ? 200 : 400, rest_api( $key, 'PUT', $route_of, array( 'casoware_craftclock' => array( 'availability' => 'buckets' ) ) )['status'] );
	}
}

// Creation.
$response = rest_api(
	$key,
	'POST',
	'products',
	array(
		'name'                => 'Oak Side Table',
		'regular_price'       => '240',
		'stock_quantity'      => 1,
		'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 6 ),
	)
);
check( 'create', array( 201, 1, true, 6 ), array( $response['status'], $response['json']['stock_quantity'], $response['json']['manage_stock'], $response['json']['casoware_craftclock']['made_to_order_quantity'] ) );
$response = rest_api(
	$key,
	'POST',
	"products/{$parent->get_id()}/variations",
	array(
		'regular_price'       => '10',
		'stock_quantity'      => 2,
		'casoware_craftclock' => array( 'availability' => 'buckets' ),
	)
);
check( 'create variation', array( 201, 2, 'buckets' ), array( $response['status'], $response['json']['stock_quantity'], $response['json']['casoware_craftclock']['availability'] ) );

// One save for one write.
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
$saves = 0;
$count = static function () use ( &$saves ): void {
	++$saves;
};
add_action( 'woocommerce_update_product_variation', $count );
add_action( 'woocommerce_after_product_object_save', $count );
$request = new WP_REST_Request( 'PUT', "/wc/v3/products/{$parent->get_id()}/variations/{$all[2]->get_id()}" );
$request->set_body_params( array( 'stock_quantity' => 7, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 1 ) ) );
check( 'internal request', 200, rest_do_request( $request )->get_status() );
check( 'saved once', 2, $saves ); // One of each action.
check( 'all values in it', array( 'buckets', 1, true, 7, 'no' ), $summary( $all[2] ) );
