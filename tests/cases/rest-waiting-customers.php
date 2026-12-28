<?php
/** REST: how many customers wait, and an API client's answer, for products, variations and adjustments. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Adjustments;

$key     = api_key( 'administrator' );
$product = static function ( int $waiting = 12, int $stock = 0 ): WC_Product {
	$product = simple_product( array( 'manage_stock' => true, 'stock_quantity' => $stock ) );
	set_waiting( $product, $waiting );
	return $product;
};
$put     = static function ( WC_Product $item, array $data ) use ( $key ): array {
	$route = $item->is_type( 'variation' ) ? "products/{$item->get_parent_id()}/variations/{$item->get_id()}" : "products/{$item->get_id()}";
	return rest_api( $key, 'PUT', $route, $data );
};
$field   = static fn( array $response ): mixed => $response['json']['casoware_craftclock'] ?? $response;
$tell    = static fn( mixed $answer ): array => array( 'casoware_craftclock' => array( 'tell_waiting_customers' => $answer ) );

// Without a plugin that counts.
$item = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
$read = $field( rest_api( $key, 'GET', "products/{$item->get_id()}" ) );
check( 'no integration: null', array( true, null ), array( array_key_exists( 'waiting_customers', $read ), $read['waiting_customers'] ?? null ) );
check( 'no integration: an answer does no harm', 200, $put( $item, $tell( true ) )['status'] );

// Products and variations.
list( , $all ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
$new_variation = static function () {
	$one = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) )[1][0];
	set_waiting( $one, 12 );
	return $one;
};
$listed = static fn( WC_Product $item ): array => array_map( static fn( $row ) => array_diff_key( $row, array( 'since' => 0 ) ), get_post_meta( reload_product( $item )->get_id(), '_cwcc_waiting_question' ) );
told();
foreach ( array( 'product' => $product, 'variation' => $new_variation ) as $type => $create ) {
	$item = $create();
	$id   = $item->get_id();
	$done = $put( $item, array( 'stock_quantity' => 3 ) );
	check( "$type, left out: held back and on the list", array( array(), 12, array( array( 'api' => true ) ) ), array( told(), $field( $done )['waiting_customers'], $listed( $item ) ) );
	$put( $item, array( 'stock_quantity' => 5 ) );
	check( "$type, left out: more units tell nobody", array(), told() );
	$done = $put( $item, array( 'stock_quantity' => 6 ) + $tell( true ) );
	check( "$type, true: told without a new stock status, not on the list any more", array( array( "$id action" ), 0, false, array() ), array( told(), $field( $done )['waiting_customers'], array_key_exists( 'tell_waiting_customers', $field( $done ) ), $listed( $item ) ) );

	$item = $create();
	$id   = $item->get_id();
	$done = $put( $item, array( 'stock_quantity' => 3 ) + $tell( false ) );
	check( "$type, false: nobody told, the count to ask with, not on the list", array( array(), 12, 'instock', array() ), array( told(), $field( $done )['waiting_customers'], $done['json']['stock_status'], $listed( $item ) ) );
	$done = $put( $item, $tell( true ) );
	check( "$type, then true alone: told", array( array( "$id action" ), 0 ), array( told(), $field( $done )['waiting_customers'] ) );
	$put( $item, $tell( true ) );
	check( "$type, true again: nobody waits", array(), told() );

	$item = $create();
	$put( $item, array( 'stock_quantity' => 3 ) + $tell( true ) );
	check( "$type, true: told once", array( $item->get_id() . ' status' ), told() );
	$item = $create();
	$put( $item, $tell( true ) );
	check( "$type, true while sold out: nobody told", array(), told() );
}
$item = $product();
check( 'an answer has to be boolean', array( 400, array(), 0 ), array( $put( $item, array( 'stock_quantity' => 3 ) + $tell( 'maybe' ) )['status'], told(), (int) reload_product( $item )->get_stock_quantity() ) );
$read = rest_api( $key, 'GET', "products/{$item->get_id()}" )['json'];
$done = $put( $item, array( 'casoware_craftclock' => $read['casoware_craftclock'] ) );
check( 'a client may send back what it read', array( 200, 12 ), array( $done['status'], $field( $done )['waiting_customers'] ) );
$done = rest_api( $key, 'POST', 'products', array( 'name' => 'New', 'regular_price' => '5', 'casoware_craftclock' => array( 'tell_waiting_customers' => true ) ) );
check( 'a new product', array( 201, 0, array() ), array( $done['status'], $field( $done )['waiting_customers'], told() ) );

// A yes for a variable product is for the variations with its stock, not for those with their own.
list( $parent, $own ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
foreach ( $own as $one ) {
	set_waiting( $one, 2 );
	$put( $one, array( 'stock_quantity' => 3 ) + $tell( false ) );
}
$put( $parent, $tell( true ) );
check( 'yes for the product: variations with their own stock are not told', array(), told() );
list( $parent, $all ) = variable_product( array(), array( '1 m', '2 m', '3 m' ) );
$all[2]->set_manage_stock( true );
$all[2]->set_stock_quantity( 4 );
$all[2]->save();
array_map( static fn( $one ) => set_waiting( $one, 2 ), $all );
$put( $parent, array( 'manage_stock' => true, 'stock_quantity' => 5 ) + $tell( true ) );
check( 'but those with its stock are, also when that begins now', array( "{$all[0]->get_id()} action", "{$all[1]->get_id()} action" ), told() );

// Batch: one answer for each item, none for the last.
$items = array( $product(), $product(), $product() );
rest_api( $key, 'POST', 'products/batch', array( 'update' => array( array( 'id' => $items[0]->get_id(), 'stock_quantity' => 1 ) + $tell( true ), array( 'id' => $items[1]->get_id(), 'stock_quantity' => 1 ) + $tell( false ), array( 'id' => $items[2]->get_id(), 'stock_quantity' => 1 ) ) ) );
check( 'batch', array( array( $items[0]->get_id() . ' status' ), array( 0, 0, 1 ) ), array( told(), array_map( static fn( $item ): int => count( $listed( $item ) ), $items ) ) );

// Orders by an API client.
$item = $product( 0, 2 );
$made = create_order( array( array( $item, 2 ) ) );
set_waiting( $item, 3 );
rest_api( $key, 'PUT', "orders/{$made->get_id()}", array( 'status' => 'cancelled' ) );
check( 'cancelled order: held back, on the list with the order', array( array(), array( array( 'order' => (string) $made->get_id() ) ) ), array( told(), $listed( $item ) ) );

/* ---- Adjustments ---- */
$prefix = 'wait-' . wp_rand();
$count  = 0;
$adjust = static function ( WC_Product $item, array $values ) use ( $key, $prefix, &$count ): array {
	$done = rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( $values + array( 'id' => $item->get_id(), 'request_id' => $prefix . '-' . ++$count ) ) ) );
	return $done['json']['adjustments'][0] ?? $done;
};
$stored = static fn( string $id ): array => (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( "SELECT * FROM {$GLOBALS['wpdb']->prefix}cwcc_adjustments WHERE request_id = %s", $id ), ARRAY_A );
$new    = static function (): WC_Product {
	$item = bucket_product( 0, 0 );
	set_waiting( $item, 12 );
	return $item;
};

$item = $new();
$done = $adjust( $item, array( 'stock_quantity' => 2, 'request_id' => "$prefix-out" ) );
check( 'adjustment, left out: held back and on the list', array( array(), 12, array( array( 'api' => true ) ) ), array( told(), $done['waiting_customers'] ?? $done, $listed( $item ) ) );
check( 'left out: stored as before', $item->get_id() . ' 2 0 0', $stored( "$prefix-out" )['content'] ?? $stored( "$prefix-out" ) );
$item = $new();
$no   = array( 'made_to_order_quantity' => 4, 'request_id' => "$prefix-no", 'tell_waiting_customers' => false );
$done = $adjust( $item, $no );
check( 'adjustment, false', array( array(), 12, 'made_to_order', false ), array( told(), $done['waiting_customers'] ?? $done, $done['state'] ?? null, $done['repeated'] ?? null ) );
$again = $adjust( $item, $no );
check( 'repeat of a no', array( array(), 12, true ), array( told(), $again['waiting_customers'] ?? $again, $again['repeated'] ?? null ) );
check( 'the answer belongs to the request', array( true, array(), array( 0, 4 ) ), array( isset( $adjust( $item, array( 'tell_waiting_customers' => true ) + $no )['error'] ), told(), buckets( $item ) ) );
check( 'leaving it out does too', true, isset( $adjust( $item, array_diff_key( $no, array( 'tell_waiting_customers' => 1 ) ) )['error'] ) );
$yes  = array( 'stock_quantity' => 1, 'request_id' => "$prefix-yes", 'tell_waiting_customers' => true );
$done = $adjust( $item, $yes );
check( 'adjustment, true: told without a new stock status', array( array( $item->get_id() . ' action' ), 0 ), array( told(), $done['waiting_customers'] ?? $done ) );
set_waiting( $item, 7 );
$again = $adjust( $item, $yes );
check( 'a repeat never tells again', array( array(), 0, true, array( 1, 4 ) ), array( told(), $again['waiting_customers'] ?? $again, $again['repeated'] ?? null, buckets( $item ) ) );
Shopper::rest_together( $key, array_fill( 0, 10, array( 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( array( 'id' => $item->get_id(), 'stock_quantity' => 1, 'request_id' => "$prefix-race", 'tell_waiting_customers' => true ) ) ) ) ) );
check( 'ten times at once: told once', array( array( $item->get_id() . ' action' ), array( 2, 4 ) ), array( told(), buckets( $item ) ) );
// The request ended after telling had started, and its answer was not stored. As many are told as there are units, so some still wait.
$item  = $new();
$lost  = array( 'stock_quantity' => 1, 'request_id' => "$prefix-lost", 'tell_waiting_customers' => true );
$table = $GLOBALS['wpdb']->prefix . 'cwcc_adjustments';
$adjust( $item, $lost );
$GLOBALS['wpdb']->update( $table, array( 'result' => null ), array( 'request_id' => "$prefix-lost" ) );
set_waiting( $item, 3 );
$first = told();
$again = $adjust( $item, $lost );
check( 'repeat without a stored answer: nobody told again, a person is asked', array( 1, array(), array( 1, 0 ), array( true, 3 ), array( array( 'api' => true ) ) ), array( count( $first ), told(), buckets( $item ), array( $again['repeated'] ?? null, $again['waiting_customers'] ?? $again ), $listed( $item ) ) );
// It ended before telling started.
$GLOBALS['wpdb']->update( $table, array( 'result' => null, 'applied' => 1 ), array( 'request_id' => "$prefix-lost" ) );
$adjust( $item, $lost );
wp_cache_flush();
check( 'ended before telling started: told by the repeat', array( array( $item->get_id() . ' action' ), array() ), array( told(), get_post_meta( $item->get_id(), '_cwcc_waiting_question' ) ) );
$item = $new();
$adjust( $item, array( 'stock_quantity' => 2, 'tell_waiting_customers' => true ) );
check( 'adjustment, true: told once with the stock status', array( $item->get_id() . ' status' ), told() );
$done = $adjust( $new(), array( 'stock_quantity' => 1, 'tell_waiting_customers' => 'x' ) );
check( 'not boolean', array( true, array() ), array( isset( $done['error'] ), told() ) );

// Stored by an earlier version: without the field.
$old = $stored( "$prefix-out" );
if ( isset( $old['result'] ) ) {
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'cwcc_adjustments', array( 'result' => wp_json_encode( array_diff_key( json_decode( $old['result'], true ), array( 'waiting_customers' => 1 ) ) ) ), array( 'request_id' => "$prefix-out" ) );
	$again = rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( array( 'id' => (int) strtok( $old['content'], ' ' ), 'stock_quantity' => 2, 'request_id' => "$prefix-out" ) ) ) )['json']['adjustments'][0];
	check( 'result of an earlier version', array( true, null, 2 ), array( $again['repeated'], $again['waiting_customers'], $again['stock_quantity'] ) );
}

// Signed in without a WooCommerce API key, for example with a phone app: held back and asked in the admin.
$user = get_user_by( 'login', 'admin' )->ID;
$app  = 'admin:' . WP_Application_Passwords::create_new_application_password( $user, array( 'name' => 'Phone ' . wp_rand() ) )[0];
foreach ( array( 'no answer' => null, 'true' => true, 'false' => false ) as $name => $value ) {
	$item = $product();
	told();
	$change = array( 'id' => $item->get_id(), 'stock_quantity' => 3, 'request_id' => 'app-' . wp_rand() ) + ( null === $value ? array() : array( 'tell_waiting_customers' => $value ) );
	rest_api( $app, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( $change ) ) );
	check( "phone app, adjustment, $name", array( array( 3, 0 ), null === $value ? array( array() ) : array(), $value ? 1 : 0 ), array( buckets( $item ), $listed( $item ), count( told() ) ) );
}

// Other cases look at the whole list.
delete_post_meta_by_key( '_cwcc_waiting_question' );
