<?php
/**
 * Stock changes between what the shopper saw and Place order: checkout stops, says so, and works the second time.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$message = static fn( array $response ): string => html_entity_decode( wp_strip_all_tags( $response['json']['message'] ?? $response['json']['messages'] ?? '' ) );

foreach ( array( 'classic', 'blocks' ) as $path ) {
	$open  = static function ( WC_Product $product, int $quantity ) use ( $path ): Shopper {
		$shopper = new Shopper();
		if ( 'classic' === $path ) {
			$shopper->classic_add( $product, $quantity );
			$shopper->open_classic_checkout();
		} else {
			$shopper->add( $product, $quantity );
		}
		return $shopper;
	};
	$place = static fn( Shopper $shopper ): array => 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout();

	// One ready unit less than shown: with one unit made to order, the whole line is.
	$item    = bucket_product( 2, 5 );
	$shopper = $open( $item, 2 );
	set_buckets( $item, 1, 5 );
	$response = $place( $shopper );
	check( "$path: stopped", true, null === Shopper::order_from( $response ) );
	check( "$path: message has the new split", true, str_contains( $message( $response ), 'Simple item: Made to Order (2-3 Weeks)' ) );
	if ( 'blocks' === $path ) {
		check( 'blocks: 409 with the new cart', array( 409, array( 'Made to Order' => '2-3 Weeks', 'Note' => 'Only 1 available to ship immediately' ) ), array( $response['status'], array_column( $response['json']['data']['cart']['items'][0]['item_data'], 'value', 'key' ) ) );
	} else {
		check( 'classic: the review is refreshed', true, $response['json']['refresh'] );
	}
	check( "$path: nothing taken or held", array( array( 1, 5 ), 0 ), array( buckets( $item ), wc_get_held_stock_quantity( reload_product( $item ), 0 ) + 5 ) );
	check( "$path: others can still get the ready unit", array( 'ready' => 1, 'made_to_order' => 5 ), Stock::get_free_quantities( reload_product( $item ) ) );
	$order = Shopper::order_from( $place( $shopper ) );
	check( "$path: second try works", array( '0', '2' ), array( $order?->get_items() ? current( $order->get_items() )->get_meta( '_cwcc_ready_quantity' ) : null, $order ? current( $order->get_items() )->get_meta( '_cwcc_made_to_order_quantity' ) : null ) );
	check( "$path: counts", array( 1, 3 ), buckets( $item ) );

	// Too few can be made: a mix, named in the message.
	$item    = bucket_product( 3, 2 );
	$shopper = $open( $item, 3 );
	set_buckets( $item, 2, 2 );
	check( "$path: a mix", true, str_contains( $message( $place( $shopper ) ), 'Simple item: 1 In Stock, 2 Made to Order (2-3 Weeks)' ) );
	check( "$path: mix placed", '1 In Stock, 2 Made to Order', line_meta( Shopper::order_from( $place( $shopper ) ) )[0]['Availability'] );

	// The other item is what changed: both are named, because the order now waits for it.
	$first   = bucket_product( 5, 5, array( 'name' => 'Oak Side Table' ) );
	$second  = bucket_product( 1, 5 );
	$shopper = $open( $first, 1 );
	'classic' === $path ? $shopper->classic_add( $second, 1 ) : $shopper->add( $second, 1 );
	'classic' === $path && $shopper->open_classic_checkout();
	set_buckets( $second, 0, 5 );
	check( "$path: both named", true, str_contains( $message( $place( $shopper ) ), 'Oak Side Table: Made to Order (2-3 Weeks); Simple item: Made to Order (2-3 Weeks)' ) );
	check( "$path: both placed", array( array( 5, 4 ), array( 0, 4 ) ), array( Shopper::order_from( $place( $shopper ) ) ? buckets( $first ) : null, buckets( $second ) ) );

	// All ready units gone, and the message without a split.
	$item    = bucket_product( 1, 5 );
	$shopper = $open( $item, 1 );
	set_buckets( $item, 0, 5 );
	check( "$path: all gone", true, str_contains( $message( $place( $shopper ) ), 'Simple item: Made to Order (2-3 Weeks)' ) );
	check( "$path: placed", true, null !== Shopper::order_from( $place( $shopper ) ) );

	// More ready units than shown is good news and does not stop anyone.
	$item    = bucket_product( 0, 5 );
	$shopper = $open( $item, 2 );
	set_buckets( $item, 2, 5 );
	$order = Shopper::order_from( $place( $shopper ) );
	check( "$path: better than shown", 'In Stock', $order ? line_meta( $order )[0]['Availability'] : null );

	// The mode changed.
	$item    = simple_product();
	$shopper = $open( $item, 1 );
	Stock::set_availability( $item, 'made_to_order', null );
	$item->save();
	check( "$path: made to order now", true, null === Shopper::order_from( $place( $shopper ) ) );
	check( "$path: placed after that", true, null !== Shopper::order_from( $place( $shopper ) ) );

	// Not enough of both together. The Store API lowers the quantity by itself, the classic checkout refuses.
	$item    = bucket_product( 1, 2 );
	$shopper = $open( $item, 3 );
	set_buckets( $item, 1, 1 );
	$order = Shopper::order_from( $place( $shopper ) );
	check( "$path: too few in total", 'classic' === $path ? array( 0, array( 1, 1 ) ) : array( 2, array( 0, 0 ) ), array( $order ? $order->get_item_count() : 0, buckets( $item ) ) );
}

// A checkout that never showed the cart, as wallet buttons and other clients do. Nothing was said that could be wrong
// now, so the order goes through, with the truth on it.
$unseen = static function ( Shopper $shopper, WC_Product $item, int $quantity ): void {
	$shopper->get( '/robots.txt?add-to-cart=' . $item->get_id() . "&quantity=$quantity" ); // Other pages have the cart in their header.
};
foreach ( array( 'classic', 'blocks' ) as $path ) {
	/** Ready to order without having seen what is added from here on. */
	$start = static function () use ( $path ): Shopper {
		$shopper = new Shopper();
		if ( 'classic' === $path ) {
			$shopper->classic_add( simple_product( array( 'name' => 'Ceramic Mug' ) ) );
			$shopper->open_classic_checkout();
		} else {
			$shopper->cart();
		}
		return $shopper;
	};
	$open  = static function ( WC_Product $product, int $quantity ) use ( $path ): Shopper {
		$shopper = new Shopper();
		'classic' === $path ? $shopper->classic_add( $product, $quantity ) : $shopper->add( $product, $quantity );
		'classic' === $path && $shopper->open_classic_checkout();
		return $shopper;
	};
	$place = static fn( Shopper $shopper ): ?WC_Order => Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
	$told  = static function ( ?WC_Order $order ): ?array {
		$lines = $order ? line_meta( $order ) : array();
		$meta  = end( $lines );
		return $meta ? array( $meta['Availability'], $meta['Production Lead Time'] ?? '', (int) $meta['_cwcc_ready_quantity'], (int) $meta['_cwcc_made_to_order_quantity'], $order->get_meta( '_cwcc_has_made_to_order' ) ) : null;
	};

	foreach ( array( array( 0, 5, 2, array( 'Made to Order', '2-3 Weeks', 0, 2, 'yes' ) ), array( 3, 1, 4, array( '3 In Stock, 1 Made to Order', '2-3 Weeks', 3, 1, 'yes' ) ), array( 2, 5, 2, array( 'In Stock', '', 2, 0, 'no' ) ) ) as list( $ready, $made, $quantity, $expected ) ) {
		$item    = bucket_product( $ready, $made );
		$shopper = $start();
		$unseen( $shopper, $item, $quantity );
		check( "$path, nothing shown, $ready + $made", $expected, $told( $place( $shopper ) ) );
		check( "$path, nothing shown, $ready + $made: counts", array( $ready - $expected[2], $made - $expected[3] ), buckets( $item ) );
	}
	$item = simple_product();
	Stock::set_availability( $item, 'made_to_order', null );
	$item->save();
	$shopper = $start();
	$unseen( $shopper, $item, 1 );
	check( "$path, nothing shown, made to order only", array( 'Made to Order', '2-3 Weeks', 0, 1, 'yes' ), $told( $place( $shopper ) ) );

	// More units than were shown: the shopper has to hear it first.
	$item    = bucket_product( 0, 5 );
	$shopper = $open( $item, 1 );
	$unseen( $shopper, $item, 1 );
	check( "$path, one shown, two ordered", null, $told( $place( $shopper ) ) );
	check( "$path, one shown, two ordered, second try", array( 'Made to Order', '2-3 Weeks', 0, 2, 'yes' ), $told( $place( $shopper ) ) );

	// What was shown for an earlier order does not count for the next one.
	$item    = bucket_product( 1, 5 );
	$shopper = $open( $item, 1 );
	check( "$path, first order", 'In Stock', $told( $place( $shopper ) )[0] ?? null );
	if ( 'classic' === $path ) {
		$shopper->classic_add( simple_product() );
		$shopper->open_classic_checkout();
	} else {
		$shopper->cart();
	}
	$unseen( $shopper, $item, 1 );
	check( "$path, next order, nothing shown", 'Made to Order', $told( $place( $shopper ) )[0] ?? null );
}
