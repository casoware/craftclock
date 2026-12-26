<?php
/**
 * Orders that take stock without a fresh checkout: made by hand, over REST, paid after the hold ran out, or after a failed payment.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$keys  = array( '_cwcc_ready_quantity', '_cwcc_made_to_order_quantity', '_cwcc_ready_taken', '_cwcc_made_to_order_taken' );
$split = static fn( WC_Order $order ): array => array_map( static fn( string $key ): int => (int) ( line_meta( $order )[0][ $key ] ?? -1 ), $keys );
$notes = static fn( WC_Order $order ): string => implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) );

/** An unpaid order as the checkout leaves it: stock held, split promised. */
$unpaid = static function ( WC_Product $product, int $quantity ): WC_Order {
	$order = create_order( array( array( $product, $quantity ) ), 'pending' );
	do_action( 'woocommerce_checkout_order_created', $order );
	return reload_order( $order );
};
$expire = static function ( WC_Order $order ): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->wc_reserved_stock} SET expires = NOW() - INTERVAL 1 MINUTE WHERE order_id = %d", $order->get_id() ) );
};
local_cart( array() );

// By hand.
$item  = bucket_product( 1, 5 );
$order = create_order( array( array( $item, 3 ) ), 'pending' );
check( 'by hand: nothing promised yet', array( -1, -1, -1, -1 ), $split( $order ) );
$order->update_status( 'processing' );
$order = reload_order( $order );
check( 'by hand: recorded with the stock', array( 0, 3, 0, 3 ), $split( $order ) );
check( 'by hand: text and flag', array( 'Made to Order', '2-3 Weeks', 'yes' ), array( line_meta( $order )[0]['Availability'], line_meta( $order )[0]['Production Lead Time'], $order->get_meta( '_cwcc_has_made_to_order' ) ) );
check( 'by hand: counts', array( 1, 2 ), buckets( $item ) );
check( 'by hand: mail has the split', true, str_contains( implode( array_column( mails(), 'message' ) ), 'Production Lead Time' ) );

// Over REST, paid at once, next to an item in another mode.
wp_set_current_user( 1 );
$item = bucket_product( 1, 5 );
$made = simple_product();
Stock::set_availability( $made, 'made_to_order', null );
$made->save();
$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
$request->set_body_params( array( 'set_paid' => true, 'line_items' => array( array( 'product_id' => $item->get_id(), 'quantity' => 2 ), array( 'product_id' => $made->get_id(), 'quantity' => 1 ) ) ) );
$response = rest_do_request( $request );
check( 'REST: created', 201, $response->get_status() );
$order = reload_order( $response->get_data()['id'] );
check( 'REST: recorded', array( 0, 2, 0, 2 ), $split( $order ) );
check( 'REST: the other line', array( 'Made to Order', '1' ), array( line_meta( $order )[1]['Availability'] ?? '', (string) ( line_meta( $order )[1]['_cwcc_made_to_order_quantity'] ?? '' ) ) );
wp_set_current_user( 0 );

// Paid in time, while others wait.
$item   = bucket_product( 2, 3 );
$first  = $unpaid( $item, 2 );
$second = $unpaid( $item, 3 );
check( 'promises', array( array( 2, 0 ), array( 0, 3 ) ), array( array_slice( $split( $first ), 0, 2 ), array_slice( $split( $second ), 0, 2 ) ) );
check( 'everything is spoken for', false, ( new Shopper() )->add( $item )['status'] < 300 );
$by_hand = create_order( array( array( $item, 1 ) ) );
check( 'an order by hand does not take held units', array( array( 1, 3 ), array( 0, 1, 1, 0 ) ), array( buckets( $item ), $split( $by_hand ) ) );
check( 'and says it is one too many', true, str_contains( $notes( $by_hand ), 'more than there are' ) );
$by_hand->update_status( 'cancelled' );
$second->payment_complete();
$first->payment_complete();
check( 'both get what they were promised', array( array( 2, 0, 2, 0 ), array( 0, 3, 0, 3 ), array( 0, 0 ) ), array( $split( reload_order( $first ) ), $split( reload_order( $second ) ), buckets( $item ) ) );

// Promised units that a cancelled order freed: nobody loses a unit.
$item  = bucket_product( 2, 3 );
$first = $unpaid( $item, 2 );
$third = $unpaid( $item, 3 );
$first->update_status( 'cancelled' );
$last = $unpaid( $item, 2 );
$last->payment_complete();
$third->payment_complete();
check( 'after a cancelled hold', array( array( 0, 0 ), 5 ), array( buckets( $item ), $split( reload_order( $last ) )[2] + $split( reload_order( $last ) )[3] + $split( reload_order( $third ) )[2] + $split( reload_order( $third ) )[3] ) );

// Paid after the hold ran out: another shopper has the ready unit now.
$item = bucket_product( 1, 5 );
$late = $unpaid( $item, 1 );
$expire( $late );
$next = $unpaid( $item, 1 );
check( 'the next shopper gets the ready unit', array( 1, 0 ), array_slice( $split( $next ), 0, 2 ) );
$late->payment_complete();
$late = reload_order( $late );
check( 'late payment takes a made-to-order unit', array( array( 1, 0, 0, 1 ), array( 1, 4 ) ), array( $split( $late ), buckets( $item ) ) );
check( 'and the order says so', true, str_contains( $notes( $late ), 'promised as ready to ship' ) );
$next->payment_complete();
check( 'the next shopper keeps it', array( array( 1, 0, 1, 0 ), array( 0, 4 ) ), array( $split( reload_order( $next ) ), buckets( $item ) ) );
$late->update_status( 'cancelled' );
check( 'cancelled: back to where it came from', array( 0, 5 ), buckets( $item ) );

// Nothing left at all.
$item = bucket_product( 1, 0 );
$late = $unpaid( $item, 1 );
$expire( $late );
create_order( array( array( $item, 1 ) ) );
reset_mail();
$late->payment_complete();
check( 'paid order without units goes below zero, as in WooCommerce', array( -1, 0 ), buckets( $item ) );
check( 'with a note', true, str_contains( $notes( $late ), 'Units are missing: this order needs 1 more than there are.' ) );
check( 'and no backorder mail', array(), preg_grep( '/backorder/i', array_merge( array_column( mails(), 'subject' ), array_column( mails(), 'message' ) ) ) );
reload_order( $late )->update_status( 'cancelled' );
check( 'cancelled: zero again', array( 0, 0 ), buckets( $item ) );

// Failed, then paid from the pay page.
$pay = static function ( WC_Order $order ): void {
	wc_clear_notices();
	do_action( 'woocommerce_before_pay_action', $order );
	if ( 0 === wc_notice_count( 'error' ) ) {
		$order->payment_complete();
	}
};
$item   = bucket_product( 1, 1 );
$failed = $unpaid( $item, 1 );
$failed->update_status( 'failed' );
$pay( $failed );
check( 'failed, then paid', array( array( 1, 0, 1, 0 ), array( 0, 1 ) ), array( $split( reload_order( $failed ) ), buckets( $item ) ) );

$item   = bucket_product( 1, 1 );
$failed = $unpaid( $item, 1 );
$failed->update_status( 'failed' );
$other = $unpaid( $item, 1 );
$pay( $failed );
check( 'ready unit gone: payment stops', array( true, false ), array( str_contains( wc_get_notices( 'error' )[0]['notice'] ?? '', 'Made to Order (2-3 Weeks)' ), $failed->is_paid() ) );
check( 'the order shows the new split', 'Made to Order', line_meta( reload_order( $failed ) )[0]['Availability'] );
$failed = reload_order( $failed );
$pay( $failed );
check( 'paying again works', array( array( 0, 1, 0, 1 ), array( 1, 0 ) ), array( $split( reload_order( $failed ) ), buckets( $item ) ) );

$item   = bucket_product( 1, 0 );
$failed = $unpaid( $item, 1 );
$failed->update_status( 'failed' );
$other = $unpaid( $item, 1 );
$pay( $failed );
check( 'sold out since: cannot be paid', array( 1, false, array( 1, 0 ) ), array( wc_notice_count( 'error' ), $failed->is_paid(), buckets( $item ) ) );
wc_clear_notices();

// The store raised the quantity while the order held stock for the old one.
$item  = bucket_product( 1, 1 );
$order = $unpaid( $item, 1 );
$other = $unpaid( $item, 1 );
$line  = current( $order->get_items() );
$line->set_quantity( 2 );
$line->save();
$pay( $order );
check( 'more units than held: cannot be paid', array( 1, false ), array( wc_notice_count( 'error' ), $order->is_paid() ) );
wc_clear_notices();

// The hold says who may have the units, not that they still exist: the store corrects the counts of an item, or changes
// its availability, while the order waits for its payment. Over HTTP, on the pay page and as the Checkout block does it.
$placed = static function ( WC_Product $item, int $quantity ): array {
	$shopper = new Shopper();
	$shopper->add( $item, $quantity );
	$order = Shopper::order_from( $shopper->checkout() );
	$order->update_status( 'pending' );
	wc_reserve_stock_for_order( $order );
	return array( $shopper, $order );
};
$change = static function ( WC_Product $item, string $mode, int $stock ): void {
	$item = reload_product( $item );
	Stock::set_availability( $item, $mode, null );
	$item->set_stock_quantity( $stock );
	$item->save();
};
$plain  = static fn(): WC_Product => simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
$made   = 'Availability has changed. Simple item: Made to Order (2-3 Weeks).';
$short  = static fn( int $left ): string => "There are not enough units of “Simple item” for this order. Available: $left.";
foreach ( array( 'page', 'blocks' ) as $path ) {
	$pay_online = static function ( Shopper $shopper, WC_Order $order ) use ( $path ): string {
		$address  = SHOPPER_ADDRESS + array( 'email' => 'shopper@example.com' );
		$response = 'page' === $path
			? $shopper->pay( $order->get_checkout_payment_url() )
			: $shopper->store_api( 'POST', "checkout/{$order->get_id()}?key={$order->get_order_key()}&billing_email=shopper@example.com", array( 'billing_address' => $address, 'shipping_address' => $address, 'payment_method' => 'cod' ) );
		return html_entity_decode( $response['json']['message'] ?? visible_text( $response['body'] ) );
	};
	// Item, quantity, what the store does, message or '', line after it, counts after the payment.
	foreach ( array(
		'nothing changed'              => array( bucket_product( 1, 1 ), 1, static fn() => null, '', 'In Stock', array( 0, 1 ) ),
		'more than before'             => array( bucket_product( 1, 1 ), 1, static fn( $item ) => set_buckets( $item, 3, 3 ), '', 'In Stock', array( 2, 3 ) ),
		'ready unit gone'              => array( bucket_product( 1, 1 ), 1, static fn( $item ) => set_buckets( $item, 0, 1 ), $made, 'Made to Order', array( 0, 0 ) ),
		'made-to-order units gone'     => array( bucket_product( 0, 2 ), 2, static fn( $item ) => set_buckets( $item, 2, 0 ), 'Availability has changed. Simple item: In Stock.', 'In Stock', array( 0, 0 ) ),
		'all gone'                     => array( bucket_product( 1, 0 ), 1, static fn( $item ) => set_buckets( $item, 0, 0 ), $short( 0 ), 'In Stock', null ),
		'too few'                      => array( bucket_product( 0, 2 ), 2, static fn( $item ) => set_buckets( $item, 0, 1 ), $short( 1 ), 'Made to Order', null ),
		'one count, too few'           => array( bucket_product( 0, 1 ), 1, static fn( $item ) => $change( $item, 'ready', 0 ), $short( 0 ), 'Made to Order', null ),
		'one count, enough'            => array( bucket_product( 0, 1 ), 1, static fn( $item ) => $change( $item, 'ready', 5 ), '', 'Made to Order', array( 4, 1 ) ),
		'always made now'              => array( bucket_product( 1, 1 ), 1, static fn( $item ) => $change( $item, 'made_to_order', 5 ), $made, 'Made to Order', array( 4, 1 ) ),
		'without a mode, now made'     => array( $plain(), 1, static fn( $item ) => $change( $item, 'made_to_order', 5 ), $made, 'Made to Order', array( 4, 0 ) ),
		'without a mode, no units now' => array( $plain(), 1, static fn( $item ) => set_buckets( $item, 0, 5 ), $made, 'Made to Order', array( 0, 4 ) ),
		'without a mode, too few now'  => array( $plain(), 2, static fn( $item ) => set_buckets( $item, 1, 4 ), $made, 'Made to Order', array( 1, 2 ) ),
	) as $name => list( $item, $quantity, $edit, $message, $text, $left ) ) {
		list( $shopper, $order ) = $placed( $item, $quantity );
		$edit( $item );
		$counts = buckets( $item );
		$said   = $pay_online( $shopper, $order );
		if ( '' !== $message ) {
			check( "$path, $name: stopped", array( true, 'pending', $counts ), array( str_contains( $said, $message ), reload_order( $order )->get_status(), buckets( $item ) ) );
			$pay_online( $shopper, $order );
		}
		check( "$path, $name: line", $text, line_meta( reload_order( $order ) )[0]['Availability'] );
		check( "$path, $name: counts", array( $left ? 'processing' : 'pending', $left ?? $counts ), array( reload_order( $order )->get_status(), buckets( $item ) ) );
	}

	// Two orders hold two units, and one is left: one of them gets it.
	$item   = bucket_product( 2, 0 );
	$orders = array( $placed( $item, 1 ), $placed( $item, 1 ) );
	set_buckets( $item, 1, 0 );
	foreach ( $orders as list( $shopper, $order ) ) {
		$pay_online( $shopper, $order );
	}
	check( "$path: the last unit goes to one of two orders", array( 'pending', 'processing', array( 0, 0 ) ), array( reload_order( $orders[0][1] )->get_status(), reload_order( $orders[1][1] )->get_status(), buckets( $item ) ) );
}

// The text on a line is a promise, also without the split: orders from before the item had a mode, or before the plugin
// had modes. Next to an item that has to be made, too. And a payment that is received already takes what was promised first.
$told = static function ( array $texts, WC_Product ...$items ): WC_Order {
	$order = create_order( array_map( static fn( $item ): array => array( $item, 2 ), $items ), 'pending' );
	foreach ( array_values( $order->get_items() ) as $key => $line ) {
		$line->update_meta_data( 'Availability', $texts[ $key ] );
		'In Stock' === $texts[ $key ] || $line->update_meta_data( 'Production Lead Time', '2-3 Weeks' );
		$line->save();
	}
	wc_reserve_stock_for_order( $order );
	return reload_order( $order );
};
foreach ( array(
	'in stock'      => array( 'In Stock', array( 3, 4 ), array( 2, 0 ), '' ),
	'in stock, one' => array( 'In Stock', array( 1, 4 ), array( 1, 1 ), '1 unit was promised as ready to ship but has to be made to order.' ),
	'made to order' => array( 'Made to Order', array( 3, 4 ), array( 0, 2 ), '' ),
	'made, one'     => array( 'Made to Order', array( 3, 1 ), array( 1, 1 ), '1 unit was promised as made to order but comes from stock.' ),
) as $name => list( $text, $counts, $taken, $note ) ) {
	$item  = bucket_product( ...$counts );
	$also  = bucket_product( 0, 5 );
	$order = $told( array( $text, 'Made to Order' ), $item, $also );
	check( "text only, $name: held as promised", array( $counts[0] - $taken[0], $counts[1] - $taken[1] ), array_values( Stock::get_free_quantities( reload_product( $item ) ) ) );
	$order->payment_complete();
	check( "text only, $name: taken", array( $text, array( $counts[0] - $taken[0], $counts[1] - $taken[1] ) ), array( line_meta( reload_order( $order ) )[0]['Availability'], buckets( $item ) ) );
	check( "text only, $name: note", '' !== $note, str_contains( $notes( $order ), '' === $note ? 'promised as' : $note ) );
}
$item  = bucket_product( 3, 4 );
$order = $told( array( 'In Stock', 'Made to Order' ), $item, bucket_product( 0, 5 ) );
$pay( $order );
check( 'text only, on the pay page: the promise stands', array( true, 'In Stock', array( 1, 4 ) ), array( $order->is_paid(), line_meta( reload_order( $order ) )[0]['Availability'], buckets( $item ) ) );

// The browser that placed an order with the Checkout block still has it in its session. WooCommerce updates such an order
// from the cart with every page that has the block on it, the pay page included. Looking at a page changes no promise.
$latest = static fn(): WC_Order => reload_order( (int) wc_get_orders( array( 'limit' => 1, 'orderby' => 'ID', 'return' => 'ids' ) )[0] );
$unpaid_online = static function ( WC_Product $item ) use ( $latest ): array {
	update_option( 'cwcc_test_no_payment', 1 );
	$shopper = new Shopper();
	$shopper->add( $item );
	$shopper->checkout();
	delete_option( 'cwcc_test_no_payment' );
	return array( $shopper, $latest() );
};
$add_tag = static function ( WC_Product $item ): void {
	$item = reload_product( $item );
	$item->set_tag_ids( array( get_term_by( 'slug', 'made-to-order', 'product_tag' )->term_id ) );
	$item->save();
};
foreach ( array(
	'tag added'   => array( $plain(), $add_tag, 'In Stock', '' ),
	'units gone'  => array( bucket_product( 1, 5 ), static fn( $item ) => set_buckets( $item, 0, 5 ), 'Made to Order', $made ),
) as $name => list( $item, $edit, $text, $message ) ) {
	list( $shopper, $order ) = $unpaid_online( $item );
	$promise = array_intersect_key( line_meta( $order )[0], array_flip( array( 'Availability', 'Production Lead Time', ...$keys ) ) );
	$edit( $item );
	$shopper->get( $order->get_checkout_payment_url() );
	$shopper->get( '/checkout/' );
	check( "looked at, $name: the promise is the same", $promise, array_intersect_key( line_meta( reload_order( $order ) )[0], array_flip( array( 'Availability', 'Production Lead Time', ...$keys ) ) ) );
	$said = visible_text( $shopper->pay( $order->get_checkout_payment_url() )['body'] );
	if ( '' !== $message ) {
		check( "looked at, $name: stopped", array( true, 'pending' ), array( str_contains( $said, $message ), reload_order( $order )->get_status() ) );
		$shopper->pay( $order->get_checkout_payment_url() );
	}
	check( "looked at, $name: paid", array( 'processing', $text ), array( reload_order( $order )->get_status(), line_meta( reload_order( $order ) )[0]['Availability'] ) );
}

// Back to the checkout after a failed payment: a new attempt, so a new promise, compared with what the page showed.
$item                    = bucket_product( 1, 5 );
list( $shopper, $order ) = $unpaid_online( $item );
set_buckets( $item, 0, 5 );
$response = $shopper->checkout();
check( 'another attempt: stopped', array( 409, true ), array( $response['status'], str_contains( $response['json']['message'], 'Simple item: Made to Order' ) ) );
check( 'another attempt: the same order with a new promise', array( $order->get_id(), 'Made to Order', array( 0, 4 ) ), array( Shopper::order_from( $shopper->checkout() )?->get_id(), line_meta( reload_order( $order ) )[0]['Availability'], buckets( $item ) ) );
$item                    = bucket_product( 1, 5 );
list( $shopper, $order ) = $unpaid_online( $item );
wc_release_stock_for_order( $order );
$shopper->add( $item );
$response = $shopper->checkout();
check( 'another attempt with another cart', array( 'Made to Order', array( 1, 3 ) ), array( line_meta( Shopper::order_from( $response ) )[0]['Availability'], buckets( $item ) ) );

// The counts are corrected between the hold and the confirmation of a new order.
foreach ( array( array( 1, 0 ), array( 0, 2 ) ) as list( $ready, $to_make ) ) {
	$item  = bucket_product( $ready, $to_make );
	$order = create_order( array( array( $item, $ready + $to_make ) ), 'pending' );
	add_action( 'woocommerce_checkout_order_created', $correct = static fn() => set_buckets( $item, 0, $to_make ? 1 : 0 ) );
	try {
		do_action( 'woocommerce_checkout_order_created', $order );
		$said = '';
	} catch ( Exception $error ) {
		$said = html_entity_decode( $error->getMessage() );
	}
	remove_action( 'woocommerce_checkout_order_created', $correct );
	check( "corrected after the hold, $ready + $to_make: refused", $short( $to_make ? 1 : 0 ), $said );
}

// Holds count in the statuses WooCommerce counts, and not in the trash.
$item  = bucket_product( 2, 5 );
$order = create_order( array( array( $item, 2 ) ), 'pending' );
wc_reserve_stock_for_order( $order );
check( 'held', array( 'ready' => 0, 'made_to_order' => 5 ), Stock::get_free_quantities( reload_product( $item ) ) );
add_filter( 'woocommerce_reserved_stock_order_statuses', $failed_only = static fn(): array => array( 'failed' ) );
check( 'status left out by a filter', array( 'ready' => 2, 'made_to_order' => 5 ), Stock::get_free_quantities( reload_product( $item ) ) );
remove_filter( 'woocommerce_reserved_stock_order_statuses', $failed_only );
$id = $order->get_id();
$order->delete( false );
check( 'trashed', array( 'trash', array( 'ready' => 2, 'made_to_order' => 5 ) ), array( reload_order( $id )->get_status(), Stock::get_free_quantities( reload_product( $item ) ) ) );
check( 'as WooCommerce counts it', -5, wc_get_held_stock_quantity( reload_product( $item ) ) );

// A hold reads past other checkouts by locking what it reads. Everything after it reads without locks.
$item    = bucket_product( 1, 5 );
$order   = create_order( array( array( $item, 2 ) ), 'pending' );
$locking = static fn( string $sql ): int => substr_count( $sql, 'LOCK IN SHARE MODE' );
$holds   = array();
add_filter( 'query', $watch = static function ( $sql ) use ( &$holds, $locking ) {
	if ( str_contains( $sql, 'INSERT INTO' ) && str_contains( $sql, 'wc_reserved_stock' ) ) {
		$holds[] = $locking( $sql );
	}
	return $sql;
} );
wc_reserve_stock_for_order( $order );
remove_filter( 'query', $watch );
check( 'the hold locks both counts and the other holds', array( 3 ), $holds );
$reads = array();
add_filter( 'query', $watch = static function ( $sql ) use ( &$reads, $locking ) {
	if ( str_contains( $sql, 'wc_reserved_stock' ) ) {
		$reads[] = $locking( $sql );
	}
	return $sql;
} );
check( 'held', 2 - 5, (int) wc_get_held_stock_quantity( reload_product( $item ) ) ); // Less the units that can be made.
wc_get_held_stock_quantity( reload_product( $item ), $order->get_id() );
remove_filter( 'query', $watch );
check( 'reads after it lock nothing', array( 0, 0 ), $reads );

// The payment was left, and the shopper orders again with another cart or another way of shipping. WooCommerce makes a new
// order then, and the old one still has its hold. It is the shopper's own unit, and the page says so.
global $wpdb;
$zone = new WC_Shipping_Zone( (int) $wpdb->get_var( "SELECT zone_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods LIMIT 1" ) );
if ( count( $zone->get_shipping_methods( true ) ) < 2 ) {
	$zone->add_shipping_method( 'free_shipping' );
	WC_Cache_Helper::get_transient_version( 'shipping', true );
}
$rates = array_values( array_map( static fn( $method ): string => $method->id . ':' . $method->get_instance_id(), $zone->get_shipping_methods( true ) ) );
$holds = static fn( WC_Product $item, WC_Order ...$orders ): array => array_map( static fn( $order ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$wpdb->wc_reserved_stock} WHERE product_id = %d AND order_id = %d AND expires > NOW()", $item->get_id(), $order->get_id() ) ), $orders );
$short = static fn( string $name, int $left ): string => "There are not enough units of “{$name}” for this order. Available: {$left}.";
update_option( 'cwcc_test_left_payment', 1 );
foreach ( array( 'classic', 'blocks' ) as $path ) {
	$place = static fn( Shopper $shopper, string $payment = 'cod', string $rate = '' ): array => 'classic' === $path
		? $shopper->classic_checkout( array( 'payment_method' => $payment ) + ( $rate ? array( 'shipping_method' => array( $rate ) ) : array() ) )
		: $shopper->checkout( array( 'payment_method' => $payment ) );
	$leave = static function ( WC_Product $item, int $quantity = 1 ) use ( $place, $latest ): array {
		$shopper = new Shopper();
		$shopper->add( $item, $quantity );
		$place( $shopper, 'elsewhere' );
		return array( $shopper, $latest() );
	};
	foreach ( array( 'cart' => array( 1, 5, $made ), 'shipping' => array( 1, 0, $short( 'Simple item', 0 ) ) ) as $what => list( $ready, $to_make, $message ) ) {
		$item                    = bucket_product( $ready, $to_make );
		list( $shopper, $older ) = $leave( $item );
		check( "$path, another $what: the first order waits with its unit", array( 'pending', 'In Stock', array( 1 ) ), array( $older->get_status(), line_meta( $older )[0]['Availability'], $holds( $item, $older ) ) );
		'cart' === $what ? $shopper->add( simple_product( array( 'name' => 'Patch Cable' ) ) ) : $shopper->store_api( 'POST', 'cart/select-shipping-rate', array( 'package_id' => 0, 'rate_id' => $rates[1] ) );
		$newer = Shopper::order_from( $place( $shopper, 'cod', 'cart' === $what ? '' : $rates[1] ) );
		check( "$path, another $what: a new order with the unit", array( true, 'In Stock', array( 0, $to_make ), array( 0 ) ), $newer ? array( $newer->get_id() !== $older->get_id(), line_meta( $newer )[0]['Availability'], buckets( $item ), $holds( $item, $older ) ) : null );
		$said = html_entity_decode( visible_text( ( new Shopper() )->pay( $older->get_checkout_payment_url() )['body'] ) );
		check( "$path, another $what: the first one cannot be paid as it was", array( true, 'pending', array( 0, $to_make ) ), array( str_contains( $said, $message ) || str_contains( $said, 'out of stock' ), reload_order( $older )->get_status(), buckets( $item ) ) );
	}

	// Only their own unit: somebody else holds the other one.
	$item                  = bucket_product( 2, 5 );
	list( , $others )      = $leave( $item );
	list( $shopper, $own ) = $leave( $item );
	$shopper->add( simple_product( array( 'name' => 'Patch Cable' ) ) );
	$newer = Shopper::order_from( $place( $shopper, 'elsewhere' ) ) ?? $latest();
	check( "$path: the hold of another shopper stays", array( array( 1, 0, 1 ), 'In Stock' ), array( $holds( $item, $others, $own, $newer ), line_meta( $newer )[0]['Availability'] ) );
	( new Shopper() )->pay( $others->get_checkout_payment_url() );
	check( "$path: and it is paid as promised", array( 'processing', 'In Stock' ), array( reload_order( $others )->get_status(), line_meta( reload_order( $others ) )[0]['Availability'] ) );

	// Without items that the plugin manages, WooCommerce decides.
	$item                    = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 1 ) );
	list( $shopper, $older ) = $leave( $item );
	$shopper->add( simple_product( array( 'name' => 'Patch Cable' ) ) );
	check( "$path, ordinary items: as in WooCommerce", array( null, array( 1 ) ), array( Shopper::order_from( $place( $shopper ) ), $holds( $item, $older ) ) );
}
delete_option( 'cwcc_test_left_payment' );

// A database that does not give locks: orders with nothing but ordinary items do not need any.
$no_locks = static fn( $query ) => str_starts_with( $query, "SELECT GET_LOCK( 'cwcc_" ) ? 'SELECT NULL' : $query;
$answer   = static function ( callable $do ): string {
	try {
		$do();
	} catch ( Exception $error ) {
		return $error->getMessage();
	} finally {
		$notices = implode( ' ', array_column( wc_get_notices( 'error' ), 'notice' ) );
		wc_clear_notices();
	}
	return $notices;
};
foreach ( array( 'ordinary' => array( $plain(), '' ), 'not counted' => array( simple_product(), '' ), 'two counts' => array( bucket_product( 1, 5 ), 'being changed right now' ) ) as $name => list( $item, $message ) ) {
	foreach ( array( 'the pay page' => 'woocommerce_before_pay_action', 'the Store API' => 'woocommerce_store_api_checkout_order_processed', 'the classic checkout' => 'woocommerce_checkout_order_created' ) as $where => $action ) {
		$order = $unpaid( $item, 1 );
		wc_release_stock_for_order( $order );
		add_filter( 'query', $no_locks );
		$said = $answer( static fn() => do_action( $action, reload_order( $order ) ) );
		remove_filter( 'query', $no_locks );
		wc_release_stock_for_order( $order );
		check( "no locks, $name, $where", $message, $message && str_contains( $said, $message ) ? $message : $said );
	}
}
