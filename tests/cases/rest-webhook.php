<?php
/** The product.updated webhook carries the field, for REST writes and for orders that take stock. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$admin = get_user_by( 'login', 'admin' )->ID;
wp_set_current_user( $admin );
list( $parent, $all ) = variable_product();
$id                   = $all[0]->get_id();

// Deliver at once and keep the request instead of sending it.
$payloads = array();
add_filter( 'woocommerce_webhook_deliver_async', '__return_false' );
add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) use ( &$payloads ) {
		if ( 'https://hooks.example.com/products' !== $url ) {
			return $response;
		}
		$payloads[] = json_decode( $args['body'], true );
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
$deliver = static function () use ( &$payloads, $admin ): array {
	global $wc_queued_webhooks;
	wc_webhook_execute_queue();
	$wc_queued_webhooks = array();
	$sent               = $payloads;
	$payloads           = array();
	return $sent;
};
$listen  = static function () use ( $admin, $deliver ): WC_Webhook {
	$deliver();
	$webhook = new WC_Webhook(); // A webhook sends each product once in a request, so every part uses a new one.
	$webhook->set_name( 'Products' );
	$webhook->set_status( 'active' );
	$webhook->set_topic( 'product.updated' );
	$webhook->set_delivery_url( 'https://hooks.example.com/products' );
	$webhook->set_user_id( $admin );
	$webhook->save();
	$webhook->enqueue();
	return $webhook;
};

$webhook = $listen();
$request = new WP_REST_Request( 'PUT', "/wc/v3/products/{$parent->get_id()}/variations/$id" );
$request->set_body_params( array( 'stock_quantity' => 1, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 5 ) ) );
rest_do_request( $request );
$sent = array_column( $deliver(), null, 'id' );
$webhook->delete( true );
check( 'REST write', array( 'availability' => 'buckets', 'made_to_order_quantity' => 5, 'pool' => null, 'state' => 'ready_to_ship', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => 'buckets' ), $sent[ $id ]['casoware_craftclock'] ?? null );
check( 'variation and parent', array( 'variation', $parent->get_id(), 1 ), array( $sent[ $id ]['type'] ?? null, $sent[ $id ]['parent_id'] ?? null, $sent[ $id ]['stock_quantity'] ?? null ) );

$webhook = $listen();
create_order( array( array( reload_product( $id ), 3 ) ) );
$sent = array_column( $deliver(), null, 'id' );
$webhook->delete( true );
check( 'order for more than is in stock is made to order', array( 1, 2, 'ready_to_ship' ), array( $sent[ $id ]['stock_quantity'] ?? null, $sent[ $id ]['casoware_craftclock']['made_to_order_quantity'] ?? null, $sent[ $id ]['casoware_craftclock']['state'] ?? null ) );
