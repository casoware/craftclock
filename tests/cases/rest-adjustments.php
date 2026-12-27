<?php
/** Relative stock changes over REST: rules, errors, repeats, and what WooCommerce hears about them. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

global $wpdb;
const ADJUSTMENTS = '/wc-casoware-craftclock/v1/adjustments';
$table  = $wpdb->prefix . 'cwcc_adjustments';
$key    = api_key();
$ids    = 0;
$prefix = 'case:' . wp_rand();
$new_id = static function () use ( &$ids, $prefix ): string {
	return $prefix . '-' . ++$ids;
};
/** Send adjustments; the response. */
$send = static fn( array $adjustments, ?string $credentials = null ): array => rest_api( $credentials ?? $key, 'POST', ADJUSTMENTS, array( 'adjustments' => $adjustments ) );
/** Send one for a product; its result. */
$adjust = static function ( WC_Product|int $product, array $values ) use ( $send, $new_id ): array {
	$response = $send( array( $values + array( 'id' => is_int( $product ) ? $product : $product->get_id(), 'request_id' => $new_id() ) ) );
	return $response['json']['adjustments'][0] ?? array( 'response' => $response );
};
$error = static fn( array $result ): array => array( $result['error']['code'] ?? null, $result['error']['data']['status'] ?? null );
$invalid = array( 'casoware_craftclock_invalid', 400 );

$wpdb->query( "DROP TABLE IF EXISTS $table" ); // As after an update of the plugin, which does not activate it.

// Who may.
$item = bucket_product( 4, 10 );
$one  = array( array( 'id' => $item->get_id(), 'stock_quantity' => 1, 'request_id' => 'who' ) );
foreach ( array(
	'read-only key' => array( api_key( 'shop_manager', 'read' ), 401, 'woocommerce_rest_authentication_error' ),
	'customer'      => array( api_key( 'customer' ), 403, 'woocommerce_rest_cannot_edit' ),
	'no login'      => array( '', 401, 'woocommerce_rest_cannot_edit' ),
) as $name => list( $credentials, $status, $code ) ) {
	$response = $send( $one, $credentials );
	check( $name, array( $status, $code ), array( $response['status'], $response['json']['code'] ?? null ) );
}
check( 'nobody of them changed anything', array( 4, 10 ), buckets( $item ) );

// Someone who edits only their own products.
add_role( 'maker', 'Maker', array( 'read' => true, 'edit_products' => true, 'edit_published_products' => true ) );
$maker = api_key( 'maker' );
$own   = bucket_product( 1, 1 );
wp_update_post( array( 'ID' => $own->get_id(), 'post_author' => $wpdb->get_var( "SELECT user_id FROM {$wpdb->prefix}woocommerce_api_keys ORDER BY key_id DESC LIMIT 1" ) ) );
$results = $send( array( $one[0], array( 'id' => $own->get_id() ) + $one[0] ), $maker )['json']['adjustments'];
check( 'each item has its own check', array( array( 'woocommerce_rest_cannot_edit', 403 ), 2 ), array( $error( $results[0] ), $results[1]['stock_quantity'] ?? null ) );
check( 'as for the product itself', 403, rest_api( $maker, 'PUT', "products/{$item->get_id()}", array( 'stock_quantity' => 5 ) )['status'] );
remove_role( 'maker' );

// Both counts.
$id     = $new_id();
$result = $adjust( $item, array( 'stock_quantity' => 3, 'made_to_order_quantity' => -3, 'request_id' => $id ) );
check( 'result', array( 'id' => $item->get_id(), 'request_id' => $id, 'stock_quantity' => 7, 'made_to_order_quantity' => 7, 'state' => 'ready_to_ship', 'stock_status' => 'instock', 'waiting_customers' => null, 'repeated' => false ), $result );
check( 'counts', array( 7, 7 ), buckets( $item ) );
$read = rest_api( $key, 'GET', "products/{$item->get_id()}" )['json'];
check( 'read back', array( 7, 7 ), array( $read['stock_quantity'], $read['casoware_craftclock']['made_to_order_quantity'] ) );
check( 'lookup table', '7', (string) (int) $wpdb->get_var( "SELECT stock_quantity FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = {$item->get_id()}" ) );

// All or nothing.
$result = $adjust( $item, array( 'stock_quantity' => -8, 'made_to_order_quantity' => 1 ) );
check( 'too few on the shelf', array( 'casoware_craftclock_not_enough', 400 ), $error( $result ) );
check( 'error has the counts', array( 7, 7, true ), array( $result['error']['data']['stock_quantity'], $result['error']['data']['made_to_order_quantity'], (bool) preg_match( '/stock_quantity is 7 and made_to_order_quantity is 7/', $result['error']['message'] ) ) );
$result = $adjust( $item, array( 'stock_quantity' => 1, 'made_to_order_quantity' => -8 ) );
check( 'too few can be made', 'casoware_craftclock_not_enough', $error( $result )[0] );
$result = $adjust( $item, array( 'stock_quantity' => -1, 'made_to_order_quantity' => -8, 'allow_negative' => true ) );
check( 'allow_negative is not for made-to-order units', 'casoware_craftclock_not_enough', $error( $result )[0] );
check( 'nothing changed', array( 7, 7 ), buckets( $item ) );
check( 'exactly all', array( 0, 0, 'out_of_stock', 'outofstock' ), array_slice( array_values( $adjust( $item, array( 'stock_quantity' => -7, 'made_to_order_quantity' => -7 ) ) ), 2, 4 ) );
check( 'only units to make', array( 0, 2, 'made_to_order', 'instock' ), array_slice( array_values( $adjust( $item, array( 'made_to_order_quantity' => 2 ) ) ), 2, 4 ) );
$result = $adjust( $item, array( 'stock_quantity' => -2, 'allow_negative' => true ) );
check( 'allow_negative', array( -2, 2 ), array( $result['stock_quantity'], $result['made_to_order_quantity'] ) );
$result = $adjust( $item, array( 'stock_quantity' => 1 ) );
check( 'units can be added below 0', -1, $result['stock_quantity'] ?? $result );

// Which items.
$plain = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
check( 'item with one count', array( 3, null, 'ready_to_ship', 'instock' ), array_slice( array_values( $adjust( $plain, array( 'stock_quantity' => -2 ) ) ), 2, 4 ) );
$result = $adjust( $plain, array( 'stock_quantity' => -4 ) );
check( 'item with one count, error', array( 'casoware_craftclock_not_enough', 3, null ), array( $error( $result )[0], $result['error']['data']['stock_quantity'], $result['error']['data']['made_to_order_quantity'] ) );
check( 'item with one count, made to order', $invalid, $error( $adjust( $plain, array( 'made_to_order_quantity' => 1 ) ) ) );
check( 'item without a count', $invalid, $error( $adjust( simple_product(), array( 'stock_quantity' => 1 ) ) ) );
list( $parent, $all ) = variable_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
check( 'variation that uses the stock of its product', $invalid, $error( $adjust( $all[0], array( 'stock_quantity' => 1 ) ) ) );
check( 'which says where the number is', true, str_contains( $adjust( $all[0], array( 'stock_quantity' => 1 ) )['error']['message'], "product {$parent->get_id()}" ) );
check( 'variable product', array( 6, null ), array_slice( array_values( $adjust( $parent, array( 'stock_quantity' => 1 ) ) ), 2, 2 ) );
check( 'their stock', 6, reload_product( $parent )->get_stock_quantity() );
check( 'no such product', array( 'casoware_craftclock_not_found', 404 ), $error( $adjust( 99999999, array( 'stock_quantity' => 1 ) ) ) );
list( , $all ) = variable_product( array(), array( '1 m', '2 m' ) );
set_buckets( $all[0], 1, 1 );
check( 'variation', array( 3, 0, 'ready_to_ship', 'instock' ), array_slice( array_values( $adjust( $all[0], array( 'stock_quantity' => 2, 'made_to_order_quantity' => -1 ) ) ), 2, 4 ) );

// Values.
$item = bucket_product( 4, 4 );
foreach ( array(
	'nothing to do'        => array(),
	'zeros'                => array( 'stock_quantity' => 0, 'made_to_order_quantity' => 0 ),
	'fraction'             => array( 'stock_quantity' => 1.5 ),
	'text'                 => array( 'stock_quantity' => 'two' ),
	'null'                 => array( 'stock_quantity' => null ),
	'list'                 => array( 'stock_quantity' => array( 1 ) ),
	'too large'            => array( 'stock_quantity' => 10 ** 15 ),
	'unknown field'        => array( 'stock_quantity' => 1, 'quantity' => 1 ),
	'allow_negative'       => array( 'stock_quantity' => 1, 'allow_negative' => 'perhaps' ),
	'request_id empty'     => array( 'stock_quantity' => 1, 'request_id' => '' ),
	'request_id null'      => array( 'stock_quantity' => 1, 'request_id' => null ),
	'request_id with a space' => array( 'stock_quantity' => 1, 'request_id' => 'a b' ),
	'request_id with a line break' => array( 'stock_quantity' => 1, 'request_id' => "a\n" ),
	'request_id too long'  => array( 'stock_quantity' => 1, 'request_id' => str_repeat( 'a', 101 ) ),
	'request_id as number' => array( 'stock_quantity' => 1, 'request_id' => 7 ),
	'id as text'           => array( 'stock_quantity' => 1, 'id' => 'mug' ),
	'id 0'                 => array( 'stock_quantity' => 1, 'id' => 0 ),
) as $name => $values ) {
	check( "invalid: $name", $invalid, $error( $adjust( $item, $values ) ) );
}
check( 'longest request_id', 5, $adjust( $item, array( 'stock_quantity' => 1, 'request_id' => str_pad( $new_id(), 100, '-_.:' ) ) )['stock_quantity'] ?? null );
check( 'nothing else changed', array( 5, 4 ), buckets( $item ) );

// The whole request.
foreach ( array(
	'no adjustments' => array(),
	'not a list'     => array( 'adjustments' => 'all' ),
	'empty list'     => array( 'adjustments' => array() ),
	'not objects'    => array( 'adjustments' => array( 5 ) ),
	'too many'       => array( 'adjustments' => array_fill( 0, 101, array( 'id' => $item->get_id(), 'stock_quantity' => 1, 'request_id' => 'many' ) ) ),
) as $name => $body ) {
	check( "malformed: $name", 400, rest_api( $key, 'POST', ADJUSTMENTS, $body )['status'] );
}
$plain    = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
$response = $send(
	array(
		array( 'id' => $item->get_id(), 'stock_quantity' => -5, 'request_id' => $new_id() ),
		array( 'id' => $item->get_id(), 'stock_quantity' => -1, 'request_id' => $new_id() ),
		array( 'id' => $plain->get_id(), 'stock_quantity' => 1, 'request_id' => $new_id() ),
		array( 'id' => $item->get_id(), 'stock_quantity' => 2, 'request_id' => $new_id() ),
	)
);
check( 'each on its own, in order', array( 200, array( 0, null, 6, 2 ) ), array( $response['status'], array_map( static fn( array $result ): ?int => $result['stock_quantity'] ?? null, $response['json']['adjustments'] ) ) );
check( 'the error names its item', $item->get_id(), $response['json']['adjustments'][1]['id'] );

// Repeats.
$values = array( 'stock_quantity' => 2, 'made_to_order_quantity' => -1, 'request_id' => $new_id() );
$first  = $adjust( $item, $values );
$adjust( $item, array( 'stock_quantity' => 10 ) );
check( 'repeat has the first answer', array_merge( $first, array( 'repeated' => true ) ), $adjust( $item, $values ) );
check( 'as text and with the default', true, $adjust( $item, array( 'stock_quantity' => '2', 'allow_negative' => false ) + $values )['repeated'] ?? null );
check( 'other content', array( 'casoware_craftclock_request_id_used', 409 ), $error( $adjust( $item, array( 'stock_quantity' => 3 ) + $values ) ) );
check( 'other item', array( 'casoware_craftclock_request_id_used', 409 ), $error( $adjust( $plain, array( 'stock_quantity' => 2, 'request_id' => $values['request_id'] ) ) ) );
check( 'case matters', false, $adjust( $item, array( 'request_id' => strtoupper( $values['request_id'] ) ) + $values )['repeated'] ?? null );
check( 'changed three times in all', array( 16, 2 ), buckets( $item ) );
check( 'twice in one request', array( false, true ), array_column( $send( array_fill( 0, 2, array( 'id' => $item->get_id(), 'stock_quantity' => 1, 'request_id' => $new_id() ) ) )['json']['adjustments'], 'repeated' ) );
check( 'twice in one request, counts', array( 17, 2 ), buckets( $item ) );

// A refused one does not use up its ID.
$values = array( 'stock_quantity' => -20, 'request_id' => $new_id() );
check( 'refused', 'casoware_craftclock_not_enough', $error( $adjust( $item, $values ) )[0] );
$adjust( $item, array( 'stock_quantity' => 3 ) );
check( 'accepted later', array( 0, false ), array_values( array_intersect_key( $adjust( $item, $values ), array( 'stock_quantity' => 1, 'repeated' => 1 ) ) ) );

// A product written back as a whole neither loses nor restores what was applied.
$item   = bucket_product( 5, 5 );
$values = array( 'stock_quantity' => -1, 'made_to_order_quantity' => 1, 'request_id' => $new_id() );
$before = rest_api( $key, 'GET', "products/{$item->get_id()}" )['json'];
$object = reload_product( $item );
$object->get_meta_data();
$adjust( $item, $values );
$object->set_name( 'Oak Side Table, large' );
$object->save();
check( 'an object from before is saved', array( 4, 6 ), buckets( $item ) );
rest_api( $key, 'PUT', "products/{$item->get_id()}", $before );
check( 'absolute values are written', array( 5, 5 ), buckets( $item ) );
check( 'the ID stays used', array( true, array( 5, 5 ) ), array( $adjust( $item, $values )['repeated'], buckets( $item ) ) );
wp_delete_post( $item->get_id(), true );
check( 'also without the product', true, $adjust( $item, $values )['repeated'] ?? null );

// 30 days.
$item   = bucket_product( 5, 5 );
$values = array( 'stock_quantity' => 1, 'request_id' => $new_id() );
$adjust( $item, $values );
$age = static fn( int $days ) => $wpdb->query( $wpdb->prepare( "UPDATE $table SET created = UTC_TIMESTAMP() - INTERVAL %d DAY WHERE request_id = %s", $days, $values['request_id'] ) );
$age( 29 );
check( 'after 29 days', true, $adjust( $item, $values )['repeated'] );
$age( 31 );
$adjust( $item, array( 'stock_quantity' => 1 ) );
check( 'removed after 31 days', '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE request_id = %s", $values['request_id'] ) ) );
check( 'network: goes with its site', true, in_array( $table, apply_filters( 'wpmu_drop_tables', array(), 1 ), true ) );

// A process that ends in the middle. The change and the record are one statement, so there is no moment between them.
wp_cache_flush();
$crash = static function ( int $product, array $values, string $when ): void {
	$request = wp_json_encode( array( 'adjustments' => array( array( 'id' => $product ) + $values ) ) );
	$hook    = 'before' === $when
		? 'add_filter( "query", static function ( $query ) { if ( str_contains( $query, "record.applied = 1" ) ) { exit( 0 ); } return $query; } );'
		: 'add_action( "woocommerce_before_product_object_save", static function () { exit( 0 ); } );';
	WP_CLI::runcommand(
		'eval ' . escapeshellarg( "wp_set_current_user( 1 ); $hook " . '$request = new WP_REST_Request( "POST", "' . ADJUSTMENTS . '" ); $request->set_header( "Content-Type", "application/json" ); $request->set_body( ' . var_export( $request, true ) . ' ); echo wp_json_encode( rest_do_request( $request )->get_data() );' ),
		array( 'return' => 'all', 'exit_error' => false )
	);
};
$item = bucket_product( 5, 5 );
foreach ( array( 'before' => array( array( 5, 5 ), false ), 'after' => array( array( 6, 4 ), true ) ) as $when => list( $counts, $repeated ) ) {
	$item   = bucket_product( 5, 5 );
	$values = array( 'stock_quantity' => 1, 'made_to_order_quantity' => -1, 'request_id' => $new_id() );
	$crash( $item->get_id(), $values, $when );
	check( "ended $when the change", $counts, buckets( $item ) );
	$result = $adjust( $item, $values );
	check( "ended $when the change, sent again", array( 6, 4, $repeated ), array( $result['stock_quantity'] ?? $result, $result['made_to_order_quantity'] ?? null, $result['repeated'] ?? null ) );
	check( "ended $when the change, counts", array( 6, 4 ), buckets( $item ) );
}
// The first call never told WooCommerce that the item is sold out. The repeat does.
$item   = bucket_product( 1, 0 );
$values = array( 'stock_quantity' => -1, 'request_id' => $new_id() );
$crash( $item->get_id(), $values, 'after' );
check( 'status is made up for', array( 'instock', 'outofstock', 'outofstock' ), array( reload_product( $item )->get_stock_status(), $adjust( $item, $values )['stock_status'], reload_product( $item )->get_stock_status() ) );

// What others hear is what they hear about a stock change by WooCommerce.
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
$heard  = array();
$listen = static function () use ( &$heard ): void {
	$heard[] = current_action();
};
foreach ( array( 'product', 'variation' ) as $type ) {
	foreach ( array( "woocommerce_{$type}_before_set_stock", "woocommerce_{$type}_set_stock", "woocommerce_{$type}_set_stock_status" ) as $hook ) {
		add_action( $hook, $listen );
	}
}
foreach ( array( 'woocommerce_updated_product_stock', 'woocommerce_update_product', 'woocommerce_update_product_variation' ) as $hook ) {
	add_action( $hook, $listen );
}
$local = static function ( WC_Product $product, array $values ) use ( $new_id, &$heard ): array {
	$request = new WP_REST_Request( 'POST', ADJUSTMENTS );
	$request->set_body_params( array( 'adjustments' => array( $values + array( 'id' => $product->get_id(), 'request_id' => $new_id() ) ) ) );
	$heard = array();
	rest_do_request( $request );
	return $heard;
};
foreach ( array( 'simple', 'variation' ) as $type ) {
	foreach ( array( 'some' => -1, 'the last' => -2 ) as $name => $change ) {
		$product = static function () use ( $type ): WC_Product {
			$item = 'simple' === $type ? simple_product( array( 'manage_stock' => true ) ) : variable_product()[1][0];
			set_buckets( $item, 2, 0 );
			return reload_product( $item );
		};
		$item    = $product();
		$heard   = array();
		wc_update_product_stock( $item, -$change, 'decrease' );
		$expected = $heard;
		check( "$type, $name: same actions", $expected, $local( $product(), array( 'stock_quantity' => $change ) ) );
		check( "$type, $name: one update", 1, count( preg_grep( '/^woocommerce_update_product/', $heard ) ) );
	}
}
check( 'only units to make: one update', array( 'woocommerce_update_product' ), array_values( array_filter( $local( bucket_product( 2, 2 ), array( 'made_to_order_quantity' => 1 ) ) ) ) );
$item   = bucket_product( 2, 2 );
$values = array( 'stock_quantity' => 1, 'request_id' => $new_id() );
$local( $item, $values );
check( 'a repeat is silent', array(), $local( $item, $values ) );
check( 'a refusal is silent', array(), $local( $item, array( 'stock_quantity' => -9 ) ) );

// Another plugin that fails does not hide that the units are counted.
$fail = static fn() => throw new RuntimeException( 'Something else' );
add_action( 'woocommerce_product_set_stock', $fail );
$values = array( 'stock_quantity' => 1, 'request_id' => $new_id() );
$local( $item, $values );
remove_action( 'woocommerce_product_set_stock', $fail );
check( 'another plugin fails', array( 4, true ), array( buckets( $item )[0], $adjust( $item, $values )['repeated'] ?? null ) );

// Mail.
$mail = static function ( WC_Product $item, array $values ) use ( $local ): array {
	reset_mail();
	$local( $item, $values );
	return array_values( preg_filter( '/^.*Product (low in stock|out of stock|backorder).*$/', '$1', array_column( mails(), 'subject' ) ) );
};
WC()->mailer();
$item = bucket_product( 4, 2 );
check( 'mail: three left', array(), $mail( $item, array( 'stock_quantity' => -1 ) ) );
check( 'mail: one left', array( 'low in stock' ), $mail( $item, array( 'stock_quantity' => -2 ) ) );
check( 'mail: only units to make are left', array( 'low in stock' ), $mail( $item, array( 'stock_quantity' => -1 ) ) );
check( 'mail: one unit to make less', array(), $mail( $item, array( 'made_to_order_quantity' => -1 ) ) );
check( 'mail: nothing left', array( 'out of stock' ), $mail( $item, array( 'made_to_order_quantity' => -1 ) ) );
check( 'mail: more units', array(), $mail( $item, array( 'stock_quantity' => 1 ) ) );
check( 'mail: item with one count', array( 'out of stock' ), $mail( simple_product( array( 'manage_stock' => true, 'stock_quantity' => 1 ) ), array( 'stock_quantity' => -1 ) ) );
