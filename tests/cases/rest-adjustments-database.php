<?php
/** Adjustments with a database that is strict, holds odd counts or fails, and next to other plugins that change stock. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

global $wpdb;
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
$ids    = 0;
$prefix = 'database-' . wp_rand();
$adjust = static function ( WC_Product|int $product, array $values, string $request_id = '' ) use ( &$ids, $prefix ): array {
	$request = new WP_REST_Request( 'POST', '/wc-casoware-craftclock/v1/adjustments' );
	$request->set_body_params( array( 'adjustments' => array( $values + array( 'id' => is_int( $product ) ? $product : $product->get_id(), 'request_id' => '' === $request_id ? $prefix . '-' . ++$ids : $request_id ) ) ) );
	$data = rest_do_request( $request )->get_data();
	return $data['adjustments'][0] ?? $data;
};
/** The two counts in a result, or the code of its error. */
$counts = static fn( array $result ): array|string => $result['error']['code'] ?? $result['code'] ?? array( $result['stock_quantity'], $result['made_to_order_quantity'] );
/** Write a count as another program could have. */
$store  = static function ( WC_Product $product, string $key, ?string $value ) use ( $wpdb ): void {
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $value ), array( 'post_id' => $product->get_id(), 'meta_key' => $key ) );
	clean_post_cache( $product->get_id() );
};
$stored = static fn( WC_Product $product ): float => (float) $wpdb->get_var( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = {$product->get_id()} AND meta_key = '_stock'" );
$adjust( bucket_product( 1, 1 ), array( 'stock_quantity' => 1 ) ); // Creates the table.

// WordPress turns strict modes off for its connection, but a server or a plugin can turn them on again.
$mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
foreach ( array( 'normal' => $mode, 'strict' => 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO' ) as $name => $sql_mode ) {
	$items = array();
	foreach ( array( 'a', 'b', 'c', 'empty', 'null', 'empty made', 'sale' ) as $key ) {
		$items[ $key ] = bucket_product( 5, 5 );
	}
	$plain = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
	$store( $items['empty'], '_stock', '' );
	$store( $items['null'], '_stock', null );
	$store( $items['empty made'], Stock::QUANTITY_META, '' );

	$wpdb->get_results( "ANALYZE TABLE $wpdb->postmeta" ); // Which rows the database looks at depends on what it knows about them.
	$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sql_mode ) );
	check( "$name: remove from the shelf", array( 4, 5 ), $counts( $adjust( $items['a'], array( 'stock_quantity' => -1 ) ) ) );
	check( "$name: remove units to make", array( 6, 3 ), $counts( $adjust( $items['b'], array( 'stock_quantity' => 1, 'made_to_order_quantity' => -2 ) ) ) );
	check( "$name: allow_negative", array( -1, 5 ), $counts( $adjust( $items['c'], array( 'stock_quantity' => -6, 'allow_negative' => true ) ) ) );
	check( "$name: item with one count", array( 3, null ), $counts( $adjust( $plain, array( 'stock_quantity' => -2 ) ) ) );
	check( "$name: too many", 'casoware_craftclock_not_enough', $counts( $adjust( $plain, array( 'stock_quantity' => -4 ) ) ) );
	check( "$name: empty count", array( 2, 4 ), $counts( $adjust( $items['empty'], array( 'stock_quantity' => 2, 'made_to_order_quantity' => -1 ) ) ) );
	check( "$name: NULL as count", array( 2, 4 ), $counts( $adjust( $items['null'], array( 'stock_quantity' => 2, 'made_to_order_quantity' => -1 ) ) ) );
	check( "$name: empty made-to-order count", array( 4, 2 ), $counts( $adjust( $items['empty made'], array( 'stock_quantity' => -1, 'made_to_order_quantity' => 2 ) ) ) );
	Stock::change_quantities( $items['sale']->get_id(), -1, -2 );
	check( "$name: units taken by an order", array( 4, 3 ), buckets( $items['sale'] ) );
	$store( $items['sale'], Stock::QUANTITY_META, '' );
	Stock::change_quantities( $items['sale']->get_id(), 0, 2 );
	check( "$name: units returned to an empty count", array( 4, 2 ), buckets( $items['sale'] ) );
	$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $mode ) );
}

// A store that sells parts of units.
remove_filter( 'woocommerce_stock_amount', 'intval' );
add_filter( 'woocommerce_stock_amount', 'floatval' );
foreach ( array( '4.5' => 3.5, '4.35' => 3.35, '1.1' => 0.1 ) as $from => $to ) {
	$item = bucket_product( 5, 5 );
	$store( $item, '_stock', $from );
	check( "$from less 1", array( $to, 5 ), $counts( $adjust( $item, array( 'stock_quantity' => -1 ) ) ) );
	check( "$from less 1, stored", $to, $stored( $item ) );
	$result = $adjust( $item, array( 'stock_quantity' => -4 ) );
	check( "$from less 5", array( 'casoware_craftclock_not_enough', $to ), array( $counts( $result ), $result['error']['data']['stock_quantity'] ?? null ) );
	check( "$from less 5, message", true, str_contains( $result['error']['message'] ?? '', "stock_quantity is $to and" ) );
}
remove_filter( 'woocommerce_stock_amount', 'floatval' );
add_filter( 'woocommerce_stock_amount', 'intval' );

// The counts are stored as plain numbers, also before WooCommerce saves the item.
$raw = static fn( int $id ): array => array_map( static fn( string $key ): ?string => $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s", $id, $key ) ), array( '_stock', Stock::QUANTITY_META ) );
foreach ( array(
	'5 and 5' => array( '5', '5', 2, -1, array( '7', '4' ) ),
	'to 10'   => array( '5.000000', '9', 5, 1, array( '10', '10' ) ),
	'to 0'    => array( '5', '5', -5, -5, array( '0', '0' ) ),
	'below 0' => array( '5', '5', -15, 95, array( '-10', '100' ) ),
	'parts'   => array( '4.50', '5.7', 6, 5, array( '10.5', '10' ) ),
	'empty'   => array( '', '', 20, 20, array( '20', '20' ) ),
) as $name => list( $ready, $made, $add_ready, $add_made, $expected ) ) {
	$item = bucket_product( 5, 5 );
	$store( $item, '_stock', $ready );
	$store( $item, Stock::QUANTITY_META, $made );
	$early = null;
	$look  = static function ( WC_Product $product ) use ( &$early, $raw ): void {
		$early = $raw( $product->get_id() );
	};
	add_action( 'woocommerce_product_before_set_stock', $look );
	$adjust( $item, array( 'stock_quantity' => $add_ready, 'made_to_order_quantity' => $add_made, 'allow_negative' => true ) );
	remove_action( 'woocommerce_product_before_set_stock', $look );
	check( "stored, $name", array( $expected, $expected ), array( $early, $raw( $item->get_id() ) ) );
}

// Another plugin changes the same item while it hears about the adjustment.
foreach ( array( 'woocommerce_product_before_set_stock', 'woocommerce_updated_product_stock', 'woocommerce_product_set_stock' ) as $hook ) {
	foreach ( array( 'increase' => 100, 'decrease' => 6 ) as $operation => $units ) {
		$item   = bucket_product( 5, 0 );
		$nested = static function () use ( &$nested, $hook, $item, $operation, $units ): void {
			remove_action( $hook, $nested );
			wc_update_product_stock( $item->get_id(), $units, $operation );
		};
		add_action( $hook, $nested );
		$adjust( $item, array( 'stock_quantity' => 1 ) );
		check( "$operation in $hook", 'increase' === $operation ? 106 : 0, buckets( $item )[0] );
		if ( 'woocommerce_updated_product_stock' !== $hook ) { // WooCommerce itself saves the status from before then.
			check( "$operation in $hook: status", 'increase' === $operation ? 'instock' : 'outofstock', reload_product( $item )->get_stock_status() );
		}
	}
}

// IDs that do not fit are not the ID of another item.
$item = bucket_product( 5, 5 );
foreach ( array( 2 ** 64 + 4096 * 20, 2 ** 63, '18446744073709551616' ) as $id ) {
	check( 'id ' . $id, 'casoware_craftclock_invalid', $counts( $adjust( 1, array( 'id' => $id, 'stock_quantity' => 1 ) ) ) );
}

// The database fails once. Whatever was lost, the client is told to send it again, and that works.
$wpdb->suppress_errors();
$fail = static function ( int $at, callable $call ): array {
	$count  = 0;
	$filter = static function ( $query ) use ( &$count, $at ) {
		return ++$count === $at ? 'SELECT broken FROM nowhere' : $query;
	};
	add_filter( 'query', $filter );
	try {
		return array( $call(), $count >= $at );
	} finally {
		remove_filter( 'query', $filter );
	}
};
$variable = variable_product()[0];
foreach ( array(
	'enough'        => array( array( 'stock_quantity' => -2, 'made_to_order_quantity' => 2 ), array( 3, 7 ), null ),
	'the last'      => array( array( 'stock_quantity' => -5, 'made_to_order_quantity' => -5 ), array( 0, 0 ), null ),
	'too many'      => array( array( 'stock_quantity' => -6 ), 'casoware_craftclock_not_enough', null ),
	'variable item' => array( array( 'stock_quantity' => 1 ), 'casoware_craftclock_invalid', $variable ),
) as $name => list( $values, $expected, $fixed ) ) {
	$problems = array();
	for ( $at = 1, $hit = true; $hit && $at < 200; $at++ ) {
		$item = $fixed ?? bucket_product( 5, 5 );
		wp_cache_flush();
		$id                   = $prefix . "-fail-$name-$at";
		$id                   = str_replace( ' ', '_', $id );
		list( $result, $hit ) = $fail( $at, static fn() => $adjust( $item, $values, $id ) );
		if ( ! in_array( $counts( $result ), array( $expected, 'casoware_craftclock_not_saved' ), true ) && ! ( 'casoware_craftclock_storage' === $counts( $result ) ) ) {
			$problems[] = array( $at, $counts( $result ) );
		}
		wp_cache_flush();
		$again = $adjust( $item, $values, $id );
		if ( $counts( $again ) !== $expected || ( is_array( $expected ) && buckets( $item ) !== $expected ) ) {
			$problems[] = array( $at, 'sent again', $counts( $again ), buckets( $item ) );
		}
	}
	check( "a query fails, $name", array(), $problems );
	check( "a query fails, $name: every query", true, $at > 10 && $at < 200 );
}

// Nobody changes the stock of others because their right to do so could not be read.
add_role( 'maker', 'Maker', array( 'read' => true, 'edit_products' => true, 'edit_published_products' => true ) );
wp_set_current_user( wp_insert_user( array( 'user_login' => 'maker-' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'maker' ) ) );
$item = bucket_product( 5, 5 );
wp_update_post( array( 'ID' => $item->get_id(), 'post_author' => 1 ) );
for ( $at = 1; $at < 30; $at++ ) {
	wp_cache_flush();
	$fail( $at, static fn() => $adjust( $item, array( 'stock_quantity' => 1 ) ) );
}
check( 'a query fails, item of somebody else', array( 5, 5 ), buckets( $item ) );
remove_role( 'maker' );
$wpdb->suppress_errors( false );

// WooCommerce is off.
$result = WP_CLI::runcommand(
	'eval ' . escapeshellarg( 'wp_set_current_user( 1 ); $request = new WP_REST_Request( "POST", "/wc-casoware-craftclock/v1/adjustments" ); $request->set_body_params( array( "adjustments" => array( array( "id" => 1, "stock_quantity" => 1, "request_id" => "off" ) ) ) ); echo wp_json_encode( rest_do_request( $request )->get_data() );' ),
	array( 'return' => 'all', 'exit_error' => false, 'command_args' => array( '--skip-plugins=woocommerce' ) )
);
check( 'WooCommerce is off', array( 'casoware_craftclock_invalid', 400 ), array( json_decode( $result->stdout, true )['code'] ?? $result, json_decode( $result->stdout, true )['data']['status'] ?? null ) );
