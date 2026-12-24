<?php
/** Adjustments over HTTP at the same moment as each other, checkouts and refunds. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

$key    = api_key( 'administrator' );
$prefix = 'race-' . wp_rand();
$ids    = 0;
$adjust = static function ( WC_Product $item, array $values ) use ( &$ids, $prefix ): array {
	return array( 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( $values + array( 'id' => $item->get_id(), 'request_id' => $prefix . '-' . ++$ids ) ) ) );
};
$item_of = static function ( bool $is_variation, int $ready, int $made ): WC_Product {
	if ( ! $is_variation ) {
		return bucket_product( $ready, $made );
	}
	$item = variable_product( array(), array( '1 m', '2 m' ) )[1][0];
	set_buckets( $item, $ready, $made );
	return reload_product( $item );
};
/** Adjustments that were applied. */
$applied = static fn( array $responses ): int => count( array_filter( $responses, static fn( array $response ): bool => false === ( $response['json']['adjustments'][0]['repeated'] ?? null ) ) );

// The same request, 20 times.
foreach ( array( false, true ) as $is_variation ) {
	$item      = $item_of( $is_variation, 5, 5 );
	$responses = Shopper::rest_together( $key, array_fill( 0, 20, $adjust( $item, array( 'stock_quantity' => 2, 'made_to_order_quantity' => -2 ) ) ) );
	$results   = array_map( static fn( array $response ): array => $response['json']['adjustments'][0] ?? array( $response['status'], $response['body'] ), $responses );
	check( '20 times: counts', array( 7, 3 ), buckets( $item ) );
	check( '20 times: applied once', 1, $applied( $responses ) );
	check( '20 times: the same answer', array( array( 7, 3 ) ), array_values( array_unique( array_map( static fn( array $result ): array => array( $result['stock_quantity'] ?? $result, $result['made_to_order_quantity'] ?? null ), $results ), SORT_REGULAR ) ) );
}

// Different ones, more than there are units for.
$item      = bucket_product( 5, 5 );
$responses = Shopper::rest_together( $key, array_map( static fn() => $adjust( $item, array( 'stock_quantity' => -1, 'made_to_order_quantity' => 1 ) ), range( 1, 12 ) ) );
check( 'units for 5 of 12', array( 5, array( 0, 10 ) ), array( $applied( $responses ), buckets( $item ) ) );

// The first use creates the table.
$GLOBALS['wpdb']->query( "DROP TABLE {$GLOBALS['wpdb']->prefix}cwcc_adjustments" );
$item      = bucket_product( 5, 5 );
$responses = Shopper::rest_together( $key, array_map( static fn() => $adjust( $item, array( 'stock_quantity' => 1 ) ), range( 1, 8 ) ) );
check( 'first use', array( 8, array( 13, 5 ) ), array( $applied( $responses ), buckets( $item ) ) );

// Checkouts.
foreach ( array( array( 'blocks', false ), array( 'blocks', true ), array( 'classic', false ), array( 'classic', true ) ) as list( $path, $is_variation ) ) {
	foreach ( array(
		'units are built'       => array( 'stock_quantity' => 1, 'made_to_order_quantity' => -1 ),
		'units leave the shelf' => array( 'stock_quantity' => -1 ),
		'units arrive'          => array( 'stock_quantity' => 1, 'made_to_order_quantity' => 1 ),
	) as $name => $values ) {
		$problems = array();
		$met      = 0;
		for ( $round = 0; $round < 4; $round++ ) {
			$item     = $item_of( $is_variation, 6, 3 );
			$shoppers = array();
			for ( $i = 0; $i < 5; $i++ ) {
				$shoppers[ $i ] = new Shopper();
				'classic' === $path ? $shoppers[ $i ]->classic_add( $item ) : $shoppers[ $i ]->add( $item );
			}
			$responses = Shopper::checkout_together( $shoppers, 'classic' === $path, $key, array_map( static fn() => $adjust( $item, $values ), range( 1, 4 ) ) );
			$changes   = $applied( array_slice( $responses, 5 ) );
			$sold      = array( 0, 0 );
			foreach ( array_filter( array_map( array( Shopper::class, 'order_from' ), array_slice( $responses, 0, 5 ) ) ) as $order ) {
				$line     = current( $order->get_items() );
				$sold[0] += (int) $line->get_meta( '_cwcc_ready_taken' );
				$sold[1] += (int) $line->get_meta( '_cwcc_made_to_order_taken' );
				// The promised unit can leave the shelf between the order and its payment. The order keeps its text then.
				if ( 1 !== (int) $line->get_meta( '_cwcc_ready_quantity' ) + (int) $line->get_meta( '_cwcc_made_to_order_quantity' ) ) {
					$problems[] = 'An order does not say what the shopper gets.';
				}
			}
			$expected = array( 6 + $changes * ( $values['stock_quantity'] ?? 0 ) - $sold[0], 3 + $changes * ( $values['made_to_order_quantity'] ?? 0 ) - $sold[1] );
			$actual   = buckets( $item );
			if ( $expected !== $actual || min( $actual ) < 0 ) {
				$problems[] = wp_json_encode( array( 'expected' => $expected, 'actual' => $actual, 'sold' => $sold, 'adjusted' => $changes ) );
			}
			$met += (int) ( array_sum( $sold ) > 0 && $changes > 0 );
		}
		check( "$path, " . ( $is_variation ? 'variation' : 'simple' ) . ", $name: counts add up", array(), $problems );
		check( "$path, " . ( $is_variation ? 'variation' : 'simple' ) . ", $name: both happened", true, $met > 0 );
	}
}

// Refunds.
$problems = array();
for ( $round = 0; $round < 8; $round++ ) {
	$item      = $item_of( (bool) ( $round % 2 ), 4, 4 );
	$order     = create_order( array( array( $item, 6 ) ) );
	$line      = current( reload_order( $order )->get_items() );
	$refund    = array( 'POST', "orders/{$order->get_id()}/refunds", array( 'amount' => '0.01', 'api_refund' => false, 'api_restock' => true, 'line_items' => array( array( 'id' => $line->get_id(), 'quantity' => 6, 'refund_total' => 0.01 ) ) ) );
	$requests  = array( $refund, $adjust( $item, array( 'stock_quantity' => -1, 'made_to_order_quantity' => 1 ) ), $adjust( $item, array( 'made_to_order_quantity' => 2 ) ) );
	$responses = Shopper::rest_together( $key, $requests );
	if ( 201 !== $responses[0]['status'] || 2 !== $applied( $responses ) || array( 3, 7 ) !== buckets( $item ) ) {
		$problems[] = wp_json_encode( array( $responses[0]['status'], $applied( $responses ), buckets( $item ) ) );
	}
}
check( 'refund at the same moment', array(), $problems );
