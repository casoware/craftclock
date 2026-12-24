<?php
/**
 * Items are repaired after the plugin was off, a part with every request. Requests that fail or are killed on the way.
 */
defined( 'ABSPATH' ) || exit;

global $wpdb;
$status  = static fn( WC_Product $item ): string => reload_product( $item )->get_stock_status();
$asked   = static fn( WC_Product $item ): array => get_post_meta( $item->get_id(), '_cwcc_waiting_question' );
$visit   = static function (): int {
	try {
		return (int) ( new Shopper() )->get( '/' )['status'];
	} catch ( RuntimeException ) {
		return 0; // Killed.
	}
};
/** Items that became available while the plugin was off: 5 units to make, still sold out. Three customers wait for each. */
$broken  = static function ( int $count ) use ( $wpdb ): array {
	$items = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$items[ $i ] = bucket_product( 0, 5 );
		set_waiting( $items[ $i ], 3 );
		$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'outofstock' ), array( 'post_id' => $items[ $i ]->get_id(), 'meta_key' => '_stock_status' ) );
	}
	wp_cache_flush();
	return $items;
};
/** Code for web requests. Always in a new file, because PHP keeps the compiled code of a file for some seconds. */
$add_code = static function ( string $code = '' ): void {
	array_map( 'unlink', glob( WPMU_PLUGIN_DIR . '/craftclock-repair-*.php' ) );
	if ( '' !== $code ) {
		file_put_contents( WPMU_PLUGIN_DIR . '/craftclock-repair-' . wp_generate_uuid4() . '.php', "<?php\nif ( ! defined( 'WP_CLI' ) ) { $code }" );
	}
};
$saves   = WP_CONTENT_DIR . '/uploads/repair.log';
$on_save = static function ( string $when, string $code ) use ( $add_code ): void {
	$add_code( "add_action( 'woocommerce_{$when}_product_object_save', function ( \$item ) { \$id = \$item->get_id(); \$log = WP_CONTENT_DIR . '/uploads/repair.log'; $code }, 999 );" );
};
$start   = static function ( string $option = '' ) use ( $saves ): void {
	delete_option( 'cwcc_repair' );
	update_option( 'cwcc_supported', $option );
	@unlink( $saves );
	told();
};
/** Requests of visitors until everything is repaired, or too many. */
$finish  = static function () use ( $visit ): int {
	for ( $i = 1; $i <= 12; $i++ ) {
		$visit();
		wp_cache_flush();
		if ( 'yes' === get_option( 'cwcc_supported' ) ) {
			return $i;
		}
	}
	return 99;
};

/* ---- Killed once, before an item is saved, and after it was saved but before the question is stored ---- */
foreach ( array( 'before', 'after' ) as $when ) {
	foreach ( array( '', 'no' ) as $option ) {
		$items = $broken( 3 );
		$on_save( $when, "if ( \$id === {$items[1]->get_id()} && ! is_file( \$log ) ) { touch( \$log ); posix_kill( getmypid(), 9 ); }" );
		$start( $option );
		$visit() && $visit(); // A slow request ends before the second item. Then the next one is killed.
		wp_cache_flush();
		check( "killed $when saving, '$option': not done", array( true, $option ), array( is_file( $saves ), get_option( 'cwcc_supported' ) ) );
		$finish();
		check( "killed $when saving, '$option': all repaired, all asked, nobody told", array( 'yes', false, array( 'instock', 'instock', 'instock' ), array( array( '0' ), array( '0' ), array( '0' ) ), array() ), array( get_option( 'cwcc_supported' ), get_option( 'cwcc_repair' ), array_map( $status, $items ), array_map( $asked, $items ), told() ) );
	}
}

/* ---- An item that fails every time ---- */
foreach ( array( 'killed' => 'posix_kill( getmypid(), 9 );', 'exception' => 'throw new Exception( "Broken" );' ) as $how => $code ) {
	foreach ( array( 'before' => array( 'outofstock', array() ), 'after' => array( 'instock', array( '0' ) ) ) as $when => $want ) {
		$items = $broken( 3 );
		$on_save( $when, "if ( \$id === {$items[1]->get_id()} ) { file_put_contents( \$log, '.', FILE_APPEND ); $code }" );
		$start();
		$needed = $finish();
		check( "always $how $when saving: tried three times, the others are repaired", array( true, 3, array( 'instock', $want[0], 'instock' ), array( array( '0' ), $want[1], array( '0' ) ), array() ), array( $needed < 7, filesize( $saves ), array_map( $status, $items ), array_map( $asked, $items ), told() ) );
	}
}
$items = $broken( 1 );
$on_save( 'before', "if ( \$id === {$items[0]->get_id()} ) { throw new Exception( 'Broken' ); }" );
$start();
check( 'exception: the page of the visitor works', 200, $visit() );
$add_code();
$finish();

/* ---- Many items: a part with every request, and no item twice ---- */
$items = $broken( 8 );
// Half a second for each request, and 0.2 seconds or more for an item: one to three items, however busy the machine is.
$on_save( 'before', 'static $request = null; $request ??= uniqid(); file_put_contents( $log, "$request $id\n", FILE_APPEND ); usleep( 200000 );' );
$start();
$visit();
wp_cache_flush();
$done = count( array_keys( array_map( $status, $items ), 'instock', true ) );
check( 'one request does a part', array( true, '' ), array( $done >= 1 && $done <= 3, get_option( 'cwcc_supported' ) ) );
$send = Closure::bind( static fn( array $requests ): array => self::send( $requests ), null, Shopper::class );
for ( $i = 0; $i < 12 && 'yes' !== get_option( 'cwcc_supported' ); $i++ ) {
	$send( array_fill( 0, 6, array( new Shopper(), 'GET', '/', '', array() ) ) );
	wp_cache_flush();
}
$log = array_map( static fn( string $line ): array => explode( ' ', $line ), file( $saves, FILE_IGNORE_NEW_LINES ) );
check( 'visitors at the same time: every item once', array( 'yes', array_map( static fn( $item ) => (string) $item->get_id(), $items ) ), array( get_option( 'cwcc_supported' ), array_column( $log, 1 ) ) );
check( 'and every request a part', true, max( array_count_values( array_column( $log, 0 ) ) ) <= 3 );
check( 'all asked', array_fill( 0, 8, array( '0' ) ), array_map( $asked, $items ) );
$add_code();

/* ---- The database needs longer than the time for a part ---- */
$items = $broken( 3 );
$add_code( "add_filter( 'query', function ( \$query ) { if ( str_contains( \$query, 'mode.post_id >' ) ) { usleep( 600000 ); } return \$query; } );" );
$start();
$visit();
wp_cache_flush();
check( 'slow database: still one item with every request', array( 'instock', 'outofstock', 'outofstock' ), array_map( $status, $items ) );
$finish();
check( 'slow database: finished', array( 'yes', array( 'instock', 'instock', 'instock' ) ), array( get_option( 'cwcc_supported' ), array_map( $status, $items ) ) );
$add_code();

/* ---- A variation and its product ---- */
list( $parent, $all ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
set_buckets( $all[0], 0, 5 );
set_waiting( $parent, 2 );
$wpdb->query( "UPDATE $wpdb->postmeta SET meta_value = 'outofstock' WHERE meta_key = '_stock_status' AND post_id IN ({$parent->get_id()}, {$all[0]->get_id()})" );
$start();
$finish();
check( 'the product of a variation: asked, nobody told', array( 'instock', 'instock', array( '0' ), array() ), array( $status( $all[0] ), $status( $parent ), $asked( $parent ), told() ) );

/* ---- Not sold before it is repaired ---- */
$add_code( "add_action( 'init', function () { remove_action( 'wp_loaded', array( 'Casoware\\CraftClock\\Stock', 'repair_when_supported' ) ); } );" );
foreach ( array( 'backorders' => array( '_backorders', 'yes', 'onbackorder' ), 'no stock management' => array( '_manage_stock', 'no', 'instock' ) ) as $name => list( $key, $value, $stock_status ) ) {
	$item = bucket_product( 1, 1 );
	foreach ( array( $key => $value, '_stock_status' => $stock_status ) as $meta => $new ) {
		$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $new ), array( 'post_id' => $item->get_id(), 'meta_key' => $meta ) );
	}
	wp_cache_flush();
	$start();
	foreach ( array( 1, 5 ) as $quantity ) {
		$shopper = new Shopper();
		$shopper->store_api( 'GET', 'cart' );
		check( "$name: $quantity not sold before the repair", true, $shopper->add( $item, $quantity )['status'] >= 400 );
	}
	$items[ $name ] = $item;
}
$add_code();
$start();
$finish();
foreach ( array( 'backorders', 'no stock management' ) as $name ) {
	foreach ( array( 2 => true, 3 => false ) as $quantity => $is_sold ) {
		$shopper = new Shopper();
		$shopper->store_api( 'GET', 'cart' );
		check( "$name: $quantity after it", $is_sold, $shopper->add( $items[ $name ], $quantity )['status'] < 400 );
	}
}
$wpdb->query( "DELETE FROM $wpdb->postmeta WHERE meta_key = '_cwcc_waiting_question'" );
