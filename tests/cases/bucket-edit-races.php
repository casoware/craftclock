<?php
/**
 * Two people, or two systems, change the same order at the same moment.
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/rest.php';

$key   = api_key( 'administrator' );
$line  = static fn( WC_Order $order ): WC_Order_Item_Product => current( reload_order( $order )->get_items() );
$taken = static fn( WC_Order $order ): array => array( (int) $line( $order )->get_meta( '_cwcc_ready_taken' ), (int) $line( $order )->get_meta( '_cwcc_made_to_order_taken' ), (int) $line( $order )->get_meta( '_reduced_stock' ) );
$refund = static fn( WC_Order $order, int $quantity ): array => array( 'POST', "orders/{$order->get_id()}/refunds", array( 'amount' => '0.01', 'api_refund' => false, 'api_restock' => true, 'line_items' => array( array( 'id' => $line( $order )->get_id(), 'quantity' => $quantity, 'refund_total' => 0.01 ) ) ) );
$status = static fn( WC_Order $order, string $status ): array => array( 'PUT', "orders/{$order->get_id()}", array( 'status' => $status ) );
$edit   = static fn( WC_Order $order, int $quantity ): array => array( 'PUT', "orders/{$order->get_id()}", array( 'line_items' => array( array( 'id' => $line( $order )->get_id(), 'quantity' => $quantity ) ) ) );
/** Send requests together, several times because not every time they meet. Lists what went wrong. */
$repeat = static function ( string $name, callable $prepare, callable $requests, callable $wrong ) use ( $key ): void {
	$problems = array();
	for ( $i = 0; $i < 8; $i++ ) {
		list( $item, $order ) = $prepare();
		$responses            = Shopper::rest_together( $key, $requests( $order ) );
		foreach ( $responses as $response ) {
			if ( $response['status'] >= 300 ) {
				$problems[] = $response['status'] . ' ' . substr( $response['body'], 0, 200 );
			}
		}
		$problem = $wrong( $item, $order );
		if ( $problem ) {
			$problems[] = $problem;
		}
	}
	check( $name, array(), $problems );
};
$order_of = static fn( int $ready, int $made, int $quantity, string $status = 'processing' ): callable => static function () use ( $ready, $made, $quantity, $status ): array {
	$item = bucket_product( $ready, $made );
	return array( $item, create_order( array( array( $item, $quantity ) ), $status ) );
};
/** What differs from the expected counts and taken units, as text. */
$differs = static fn( array $counts, array $units ): callable => static function ( WC_Product $item, WC_Order $order ) use ( $counts, $units, $taken ): string {
	$actual = array( buckets( $item ), $taken( $order ) );
	return $actual === array( $counts, $units ) ? '' : wp_json_encode( $actual );
};

$repeat( 'two refunds of one line', $order_of( 2, 4, 6 ), static fn( $order ) => array( $refund( $order, 2 ), $refund( $order, 2 ) ), $differs( array( 0, 4 ), array( 2, 0, 2 ) ) );
$repeat( 'two refunds of more than there is', $order_of( 2, 4, 6 ), static fn( $order ) => array( $refund( $order, 5 ), $refund( $order, 5 ) ), $differs( array( 2, 4 ), array( 0, 0, 0 ) ) );
$repeat( 'refund and cancel', $order_of( 2, 4, 6 ), static fn( $order ) => array( $refund( $order, 3 ), $status( $order, 'cancelled' ) ), $differs( array( 2, 4 ), array( 0, 0, 0 ) ) );
$repeat( 'cancelled twice', $order_of( 2, 4, 6 ), static fn( $order ) => array( $status( $order, 'cancelled' ), $status( $order, 'cancelled' ) ), $differs( array( 2, 4 ), array( 0, 0, 0 ) ) );

/** The line has a quantity that one of the requests set, and what it promises and took fits that. */
$fits = static fn( int $total ): callable => static function ( WC_Product $item, WC_Order $order ) use ( $total, $taken, $line ): string {
	$quantity = $line( $order )->get_quantity();
	$promise  = (int) $line( $order )->get_meta( '_cwcc_ready_quantity' ) + (int) $line( $order )->get_meta( '_cwcc_made_to_order_quantity' );
	$counts   = buckets( $item );
	return array( $quantity, $quantity, $total - $quantity ) === array( $promise, $taken( $order )[2], array_sum( $counts ) ) && array_sum( array_slice( $taken( $order ), 0, 2 ) ) === $quantity && min( $counts ) >= 0
		? '' : wp_json_encode( array( 'quantity' => $quantity, 'promise' => $promise, 'taken' => $taken( $order ), 'counts' => $counts ) );
};
$repeat( 'two edits of one line', $order_of( 4, 6, 5 ), static fn( $order ) => array( $edit( $order, 3 ), $edit( $order, 7 ) ), $fits( 10 ) );
$repeat( 'the same edit twice', $order_of( 4, 6, 5 ), static fn( $order ) => array( $edit( $order, 8 ), $edit( $order, 8 ) ), $fits( 10 ) );
$repeat( 'paid while edited', $order_of( 4, 6, 1, 'pending' ), static fn( $order ) => array( $status( $order, 'processing' ), $edit( $order, 6 ) ), $fits( 10 ) );
$repeat( 'paid twice', $order_of( 4, 6, 5, 'pending' ), static fn( $order ) => array( $status( $order, 'processing' ), $status( $order, 'processing' ) ), $fits( 10 ) );
