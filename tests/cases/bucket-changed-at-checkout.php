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

	// The product tag decides now, or it is new: no mode, but what the page showed is wrong all the same.
	foreach ( array( 'ready' => true, 'buckets' => true, 'follow' => false ) as $mode => $is_tagged ) {
		$item = simple_product( array( 'tagged' => $is_tagged, 'manage_stock' => true, 'stock_quantity' => 5 ) );
		Stock::set_availability( $item, $mode, null );
		$item->save();
		$shopper = $open( $item, 1 );
		$item    = reload_product( $item );
		Stock::set_availability( $item, 'follow', null );
		$item->set_tag_ids( array( get_term_by( 'slug', 'made-to-order', 'product_tag' )->term_id ) );
		$item->save();
		$response = $place( $shopper );
		check( "$path, $mode, then the tag decides: stopped", array( true, 5 ), array( null === Shopper::order_from( $response ) && str_contains( $message( $response ), 'Simple item: Made to Order (2-3 Weeks)' ), buckets( $item )[0] ) );
		if ( 'classic' === $path ) {
			preg_match( '/"update_order_review_nonce":"(\w+)"/', $shopper->open_classic_checkout(), $match );
			$notice = $shopper->post( '/?wc-ajax=update_order_review', array( 'security' => $match[1] ) )['json']['fragments']['.cwcc-checkout-notice'] ?? '';
			check( "classic, $mode, then the tag decides: the notice comes with the new review", true, str_contains( $notice, 'cwcc-order-notice' ) );
		}
		$order = Shopper::order_from( $place( $shopper ) );
		check( "$path, $mode, then the tag decides: placed", array( 'Made to Order', '2-3 Weeks' ), $order ? array( line_meta( $order )[0]['Availability'], line_meta( $order )[0]['Production Lead Time'] ) : null );
	}

	// Not enough of both together. The Store API lowers the quantity by itself, the classic checkout refuses.
	$item    = bucket_product( 1, 2 );
	$shopper = $open( $item, 3 );
	set_buckets( $item, 1, 1 );
	$order = Shopper::order_from( $place( $shopper ) );
	check( "$path: too few in total", 'classic' === $path ? array( 0, array( 1, 1 ) ) : array( 2, array( 0, 0 ) ), array( $order ? $order->get_item_count() : 0, buckets( $item ) ) );
}

// Tab A shows the checkout. The last ready unit sells, and another tab shows any other page, which has the cart in its
// header. What tab A shows is what counts.
foreach ( array( 'classic', 'blocks' ) as $path ) {
	foreach ( array( '/', '/cart/', '/checkout/', '/classic-checkout/', '/?wc-ajax=get_refreshed_fragments' ) as $page ) {
		$item  = bucket_product( 1, 5 );
		$first = new Shopper();
		$first->add( $item );
		'classic' === $path && $first->open_classic_checkout();
		$second = $first->open_tab();
		set_buckets( $item, 0, 5 );
		$second->get( $page );
		$second->cart();
		$response = 'classic' === $path ? $first->classic_checkout() : $first->checkout();
		check( "$path, other tab at $page: stopped", true, null === Shopper::order_from( $response ) && str_contains( $message( $response ), 'Simple item: Made to Order (2-3 Weeks)' ) );
		check( "$path, other tab at $page: second try", 'Made to Order', line_meta( Shopper::order_from( 'classic' === $path ? $first->classic_checkout() : $first->checkout() ) )[0]['Availability'] );
	}

	// The other way round: the tab with the news places the order, whatever the older one shows.
	$item  = bucket_product( 1, 5 );
	$first = new Shopper();
	$first->add( $item );
	set_buckets( $item, 0, 5 );
	$second = $first->open_tab();
	'classic' === $path ? $second->open_classic_checkout() : $second->cart();
	check( "$path, the other tab knows", true, null !== Shopper::order_from( 'classic' === $path ? $second->classic_checkout() : $second->checkout() ) );

	// An item that was added in another tab is not on this page, so the shopper hears that it has to be made.
	$plain = simple_product( array( 'name' => 'Ceramic Mug' ) );
	$item  = bucket_product( 0, 5 );
	$first = new Shopper();
	$first->add( $plain );
	'classic' === $path && $first->open_classic_checkout();
	$first->open_tab()->add( $item );
	check( "$path, added in another tab", true, str_contains( $message( 'classic' === $path ? $first->classic_checkout() : $first->checkout() ), 'Simple item: Made to Order (2-3 Weeks)' ) );

	// Tagged items without a mode are shown as made to order too.
	$item  = simple_product( array( 'tagged' => true ) );
	$first = new Shopper();
	$first->add( $item, 2 );
	'classic' === $path && $first->open_classic_checkout();
	Stock::set_availability( $item, 'made_to_order', null );
	$item->save();
	check( "$path, tagged item gets a mode", true, null !== Shopper::order_from( 'classic' === $path ? $first->classic_checkout() : $first->checkout() ) );
}

// WooCommerce reloads the order review of the classic checkout: what is sent changes with what is shown.
$item    = bucket_product( 1, 5 );
$shopper = new Shopper();
$shopper->classic_add( $item );
$page  = $shopper->open_classic_checkout();
$field = static fn( string $html ): ?string => preg_match( '/<input type="hidden" name="cwcc_made_to_order_units" value="([^"]*)"/', $html, $match ) ? $match[1] : null;
check( 'classic: all ready', '', $field( $page ) );
set_buckets( $item, 0, 5 );
preg_match( '/"update_order_review_nonce":"(\w+)"/', $page, $match );
$review = $shopper->post( '/?wc-ajax=update_order_review', array( 'security' => $match[1] ?? '' ) )['json']['fragments']['.woocommerce-checkout-review-order-table'] ?? '';
check( 'classic: the new review has the new split', array( $item->get_id() . ':1', true ), array( $field( $review ), str_contains( $review, '2-3 Weeks' ) ) );

// A checkout that says nothing about what it showed: wallet buttons, other clients, and pages from before the plugin
// was updated. The order goes through with the truth on it. What a client claims never changes the split.
foreach ( array( 'classic', 'blocks' ) as $path ) {
	$place = static function ( WC_Product $item, int $quantity, mixed $claim ) use ( $path ): array {
		$shopper = new Shopper();
		$shopper->add( $item, $quantity );
		return 'classic' === $path
			? $shopper->classic_checkout( array( 'cwcc_made_to_order_units' => $claim ) )
			: $shopper->checkout( array( 'extensions' => null === $claim ? array() : array( 'casoware-craftclock' => array( 'made_to_order_units' => $claim ) ) ) );
	};
	$told  = static function ( ?WC_Order $order ): ?array {
		$meta = $order ? line_meta( $order )[0] : null;
		return $meta ? array( $meta['Availability'], $meta['Production Lead Time'] ?? '', (int) $meta['_cwcc_ready_quantity'], (int) $meta['_cwcc_made_to_order_quantity'], $order->get_meta( '_cwcc_has_made_to_order' ) ) : null;
	};

	foreach ( array( array( 0, 5, 2, array( 'Made to Order', '2-3 Weeks', 0, 2, 'yes' ) ), array( 3, 1, 4, array( '3 In Stock, 1 Made to Order', '2-3 Weeks', 3, 1, 'yes' ) ), array( 2, 5, 2, array( 'In Stock', '', 2, 0, 'no' ) ) ) as list( $ready, $made, $quantity, $expected ) ) {
		$item = bucket_product( $ready, $made );
		check( "$path, nothing sent, $ready + $made", $expected, $told( Shopper::order_from( $place( $item, $quantity, null ) ) ) );
		check( "$path, nothing sent, $ready + $made: counts", array( $ready - $expected[2], $made - $expected[3] ), buckets( $item ) );
	}
	$item = simple_product();
	Stock::set_availability( $item, 'made_to_order', null );
	$item->save();
	check( "$path, nothing sent, made to order only", array( 'Made to Order', '2-3 Weeks', 0, 1, 'yes' ), $told( Shopper::order_from( $place( $item, 1, null ) ) ) );

	$item = bucket_product( 2, 5 );
	check( "$path, claims more than there is", array( 'In Stock', '', 1, 0, 'no' ), $told( Shopper::order_from( $place( $item, 1, $item->get_id() . ':999' ) ) ) );
	$item = bucket_product( 0, 5 );
	foreach ( array( '', 'nonsense', $item->get_id() . ':0', '0:7,' . $item->get_id(), $item->get_id() . ':-3' ) as $claim ) {
		check( "$path, claims “{$claim}”", null, Shopper::order_from( $place( $item, 1, $claim ) ) );
	}
	check( "$path, no claim took anything", array( 0, 5 ), buckets( $item ) );

	// The page of an earlier order does not count for the next one.
	$item    = bucket_product( 1, 5 );
	$shopper = new Shopper();
	$shopper->add( $item );
	check( "$path, first order", 'In Stock', $told( Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() ) )[0] ?? null );
	$shopper->add( $item );
	check( "$path, next order", 'Made to Order', $told( Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() ) )[0] ?? null );
}
