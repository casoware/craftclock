<?php
/**
 * Another plugin hides the rows of parts and says which row stands for them. That row then speaks for all of them, on pages
 * and in what is stored. Each line of an order keeps its own promise, and the counts are the same.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

require_once dirname( __DIR__ ) . '/rest.php';

$message = static fn( array $response ): string => html_entity_decode( wp_strip_all_tags( $response['json']['message'] ?? $response['json']['messages'] ?? '' ), ENT_QUOTES );
$hide    = static fn( string $how = 'yes' ) => $how ? update_option( 'cwcc_test_hidden_parts', $how ) : delete_option( 'cwcc_test_hidden_parts' );
/** Put items in a cart: each a list of an item, its quantity and its parts. A part is a list of an item and its quantity. */
$fill = static function ( array ...$mains ): Shopper {
	$shopper = new Shopper();
	foreach ( $mains as list( $main, $quantity, $parts ) ) {
		$before = array_column( $shopper->cart()['items'], 'key' );
		$key    = array_values( array_diff( array_column( $shopper->add( $main, $quantity )['json']['items'], 'key' ), $before ) )[0];
		foreach ( $parts as list( $part, $units ) ) {
			$shopper->store_api( 'POST', "cart/add-item?part_of=$key", array( 'id' => $part->get_id(), 'quantity' => $units ) );
		}
	}
	return $shopper;
};
/** Item data of each row, as "key: value". */
$cart  = static fn( Shopper $shopper ): array => array_map( static fn( array $item ): array => array_map( static fn( array $data ): string => html_entity_decode( "{$data['key']}: {$data['value']}" ), $item['item_data'] ), $shopper->cart()['items'] );
/** The availability texts on a page or in an email, in order. */
$texts = static function ( string $html ): array {
	$text = preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( preg_replace( '/<[^>]+>/', ' $0', $html ), true ) ) );
	preg_match_all( '/(Oak Side Table|Ceramic Mug|Walnut Top)(?! ?:| quantity)|(?:Availability|Made to Order|Production Lead Time|In Stock) ?: (?:\d In Stock, \d Made to Order|In Stock|Made to Order|2-3 Weeks|\d \(2-3 Weeks\)|\d)|Note ?: (?:Walnut Top: )?(?:Only \d available|Made to order because)/', $text, $match );
	return array_map( static fn( string $found ): string => str_replace( ' :', ':', $found ), $match[0] );
};
/** Just the table with the items. */
$table = static fn( string $html, string $class ): string => preg_match( '/<(table|tbody)[^>]*(?:class|id)="[^"]*' . $class . '.*?<\/\1>/s', $html, $match ) ? $match[0] : '';
/** What each line of an order says, and in brackets what it was promised itself if that is stored apart. */
$stored = static fn( WC_Order $order ): array => array_map(
	static function ( array $meta ): string {
		$own = array_key_exists( '_cwcc_own_availability', $meta ) ? ' [' . implode( ', ', array_filter( array( $meta['_cwcc_own_availability'], $meta['_cwcc_own_lead_time'] ?? '' ) ) ) . ']' : '';
		return implode( ', ', array_filter( array( $meta['Availability'] ?? '', $meta['Production Lead Time'] ?? '' ) ) ) . $own;
	},
	line_meta( reload_order( $order ) )
);
$is_made_text = 'Made to Order, 2-3 Weeks';
$text_keys    = array_flip( array( 'Availability', 'Production Lead Time', '_cwcc_own_availability', '_cwcc_own_lead_time' ) );
$pages = static fn( Shopper $shopper ): array => array(
	'cart'     => $texts( $table( $shopper->get( '/classic-cart/' )['body'], 'shop_table' ) ),
	'checkout' => $texts( $table( $shopper->get( '/classic-checkout/' )['body'], 'shop_table' ) ),
	'blocks'   => $cart( $shopper ),
);

$table_main  = simple_product( array( 'name' => 'Oak Side Table' ) );
$mug         = simple_product( array( 'name' => 'Ceramic Mug' ) );
$top         = bucket_product( 0, 5, array( 'name' => 'Walnut Top' ) );
$credentials = api_key();

// The main row is in stock, its part has to be made.
$placed = array();
foreach ( array( '', 'yes' ) as $how ) {
	$name = $how ? 'hidden' : 'function missing';
	$hide( $how );
	set_buckets( $top, 0, 5 );
	$expected = $how
		? array( 'Oak Side Table', 'Made to Order: 2-3 Weeks', 'Ceramic Mug', 'Availability: In Stock' )
		: array( 'Oak Side Table', 'Availability: In Stock', 'Walnut Top', 'Made to Order: 2-3 Weeks', 'Ceramic Mug', 'Availability: In Stock' );
	$fill_all = static fn(): Shopper => $fill( array( $table_main, 1, array( array( $top, 1 ) ) ), array( $mug, 1, array() ) );
	check(
		"$name: cart and checkouts",
		array( 'cart' => $expected, 'checkout' => $expected, 'blocks' => $how ? array( array( 'Made to Order: 2-3 Weeks' ), array(), array( 'Availability: In Stock' ) ) : array( array( 'Availability: In Stock' ), array( 'Made to Order: 2-3 Weeks' ), array( 'Availability: In Stock' ) ) ),
		$pages( $fill_all() )
	);

	$expected = $how
		? array( 'Oak Side Table', 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks', 'Ceramic Mug', 'Availability: In Stock' )
		: array( 'Oak Side Table', 'Availability: In Stock', 'Walnut Top', 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks', 'Ceramic Mug', 'Availability: In Stock' );
	// The mail to the store lists the part, without texts.
	$to_store = $how ? array( 'Oak Side Table', 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks', 'Walnut Top', 'Ceramic Mug', 'Availability: In Stock' ) : $expected;
	foreach ( array( 'classic', 'blocks' ) as $path ) {
		reset_mail();
		$shopper = $fill_all();
		$order   = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
		check( "$name, $path: order page", $expected, $texts( $table( $shopper->get( $order->get_checkout_order_received_url() )['body'], 'order-(?:confirmation-totals__table|details)' ) ) );
		$mails = array_map( static fn( string $mail ): array => $texts( strstr( strstr( $mail, 'Oak Side Table' ), 'Subtotal', true ) ), array_column( mails(), 'message', 'to' ) );
		ksort( $mails );
		check( "$name, $path: mail to the store and to the shopper", array( 'admin@example.com' => $to_store, 'shopper@example.com' => $expected ), $mails );
		check( "$name, $path: stored texts", $how ? array( "$is_made_text [In Stock]", " [$is_made_text]", 'In Stock' ) : array( 'In Stock', $is_made_text, 'In Stock' ), $stored( $order ) );
		$placed[ $path ][ $how ] = array( array_map( static fn( array $meta ): array => array_diff_key( $meta, $text_keys ), line_meta( $order ) ), $order->get_meta( '_cwcc_has_made_to_order' ), $order->get_meta( '_cwcc_made_to_order_label' ), buckets( $top ) );
	}
	check( "$name: counts", array( 0, 3 ), buckets( $top ) );
}
foreach ( $placed as $path => $results ) {
	check( "$path: all but the texts is stored the same with and without the function", $results[''], $results['yes'] );
}

// The same order in every place that needs the real lines, with and without the function.
$order->set_customer_id( 1 );
$order->save();
$admin = Shopper::admin();
$seen  = array();
foreach ( array( '', 'yes', 'shown' ) as $how ) {
	$hide( $how );
	$seen[ $how ] = array(
		'REST'         => wp_json_encode( Shopper::rest_together( $credentials, array( array( 'GET', "orders/{$order->get_id()}", null ) ) )[0]['json']['line_items'] ),
		'order screen' => preg_replace( '/\s+/', ' ', (string) strstr( (string) strstr( $admin->get( $order->get_edit_order_url() )['body'], 'id="order_line_items"' ), 'id="order_shipping_line_items"', true ) ),
	);
	$account[ $how ] = $texts( $table( $admin->get( "/my-account/view-order/{$order->get_id()}/" )['body'], 'order_details' ) );
}
check( 'REST: has the real lines', array( 'Made to Order', 'In Stock' ), array( str_contains( $seen['']['REST'], '"display_value":"Made to Order"' ) ? 'Made to Order' : '', str_contains( $seen['']['REST'], '"display_value":"In Stock"' ) ? 'In Stock' : '' ) );
check( 'order screen: has the part', true, str_contains( $seen['']['order screen'], 'Walnut Top' ) );
check( 'REST and order screen: unchanged', $seen[''], $seen['yes'] );
check( 'my account', $expected, $account['yes'] );
check( 'a part that a page shows all the same has no text', array( 'Oak Side Table', 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks', 'Walnut Top', 'Ceramic Mug', 'Availability: In Stock' ), $account['shown'] );

// What the function must not return: every row speaks for itself.
foreach ( array( 'null', 'text', 'mixed', 'foreign', 'keyless', 'other' ) as $how ) {
	$hide( $how );
	set_buckets( $top, 0, 5 );
	check( "returns $how: cart", array( array( 'Availability: In Stock' ), array( 'Made to Order: 2-3 Weeks' ) ), $cart( $fill( array( $table_main, 1, array( array( $top, 1 ) ) ) ) ) );
	check( "returns $how: order", $account[''], $texts( $table( $admin->get( "/my-account/view-order/{$order->get_id()}/" )['body'], 'order_details' ) ) );
}

// One part in two rows, with one unit on the shelf and one that can be made.
$hide();
set_buckets( $top, 1, 1 );
$shopper = $fill( array( $table_main, 1, array( array( $top, 1 ) ) ), array( $mug, 1, array( array( $top, 1 ) ) ) );
check( 'two rows: cart', array( array( 'Availability: In Stock' ), array(), array( 'Made to Order: 2-3 Weeks', 'Note: Walnut Top: Only 1 available to ship immediately' ), array() ), $cart( $shopper ) );
$order = Shopper::order_from( $shopper->checkout() );
check( 'two rows: order page', array( 'Oak Side Table', 'Availability: In Stock', 'Ceramic Mug', 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks' ), $texts( $table( $shopper->get( $order->get_checkout_order_received_url() )['body'], 'order-confirmation-totals__table' ) ) );
check( 'two rows: stored', array( 'In Stock', ' [In Stock]', "$is_made_text [In Stock]", " [$is_made_text]" ), $stored( $order ) );

// Some units of each: counted only as long as the row speaks for itself. Notes name the part, and the same reason comes once.
$main = bucket_product( 2, 5, array( 'name' => 'Oak Side Table' ) );
$leg  = simple_product( array( 'name' => 'Table Leg' ) );
$both = static function ( int $quantity, WC_Product $part, int $units ) use ( $fill, $cart, $texts, $table, $main, $top ): array {
	set_buckets( $main, 2, 5 );
	set_buckets( $top, 1, 5 );
	$shopper = $fill( array( $main, $quantity, array( array( $part, $units ) ) ) );
	$row     = $cart( $shopper )[0];
	$order   = Shopper::order_from( $shopper->checkout() );
	return array( $row, array_slice( $texts( $table( $shopper->get( $order->get_checkout_order_received_url() )['body'], 'order-confirmation-totals__table' ) ), 1 ) );
};
$made = array( 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks' );
check( 'the main row has some of each', array( array( 'In Stock: 1', 'Made to Order: 5 (2-3 Weeks)' ), array( 'Availability: 1 In Stock, 5 Made to Order', 'Production Lead Time: 2-3 Weeks' ) ), $both( 6, $leg, 1 ) );
check( 'and its part is made', array( array( 'Made to Order: 2-3 Weeks', 'Note: Only 2 available to ship immediately' ), $made ), $both( 6, $top, 1 ) );
check( 'the part has some of each', array( array( 'Made to Order: 2-3 Weeks', 'Note: Walnut Top: Only 1 available to ship immediately' ), $made ), $both( 1, $top, 6 ) );

// A row and its parts are one thing for the shopper. Ordering separately helps only if a whole row could ship sooner, and the
// reason for a switched row is given only if it is not the row's own part.
$separate = 'To get them sooner, please place a separate order for them.';
$switched = 'Made to order because this order contains other made-to-order items';
$told     = static function ( array ...$mains ) use ( $fill, $cart, $main, $top, $separate ): array {
	set_buckets( $main, 2, 5 );
	set_buckets( $top, 1, 5 );
	$shopper = $fill( ...$mains );
	$data    = $shopper->cart()['extensions']['casoware-craftclock'];
	$found   = array_map(
		static fn( string $text ): bool => str_contains( visible_text( $text ), $separate ),
		array( $data['cart_text'], $data['checkout_text'], $shopper->get( '/classic-cart/' )['body'], $shopper->get( '/classic-checkout/' )['body'] )
	);
	return array( array_values( array_filter( $cart( $shopper ) ) ), array_unique( $found ) );
};
$base = simple_product( array( 'name' => 'Marble Base' ) );
Stock::set_availability( $base, 'made_to_order', null );
$base->save();
$ready    = array( 'Availability: In Stock' );
$is_made  = array( 'Made to Order: 2-3 Weeks' );
$own_part = array( $main, 1, array( array( $base, 1 ) ) );
check( 'its own part is made', array( array( $is_made ), array( false ) ), $told( $own_part ) );
check( 'the same for a main row that never switches', array( array( $is_made ), array( false ) ), $told( array( $table_main, 1, array( array( $base, 1 ) ) ) ) );
check( 'and an item in stock', array( array( $is_made, $ready ), array( true ) ), $told( $own_part, array( $mug, 1, array() ) ) );
check( 'and another item that has to be made', array( array( array( ...$is_made, "Note: $switched" ), $is_made ), array( false ) ), $told( $own_part, array( $base, 1, array() ) ) );
check( 'all of it is ready, another item is made', array( array( array( ...$is_made, "Note: $switched" ), $is_made ), array( true ) ), $told( array( $main, 1, array( array( $top, 1 ) ) ), array( $base, 1, array() ) ) );
check( 'a ready row and its switched part', array( array( array( ...$is_made, "Note: Walnut Top: $switched" ), $is_made ), array( true ) ), $told( array( $table_main, 1, array( array( $top, 1 ) ) ), array( $base, 1, array() ) ) );
check( 'too few units together with the same item outside', array( array( array( ...$is_made, 'Note: Only 1 available to ship immediately' ), array( ...$is_made, "Note: $switched", 'Note: Walnut Top: Only 1 available to ship immediately' ) ), array( false ) ), $told( array( $top, 1, array() ), array( $main, 1, array( array( $top, 1 ) ) ) ) );
$hide( '' );
check( 'function missing: as before', array( array( array( ...$is_made, "Note: $switched" ), $is_made ), array( true ) ), $told( $own_part ) );
$hide();

set_settings( array( 'show_in_stock' => false ) );
set_buckets( $top, 1, 5 );
check( 'lines in stock are off', array( array(), array() ), $cart( $fill( array( $main, 1, array( array( $top, 1 ) ) ) ) ) );
reset_store();

// Checkout stops: the message names what the shopper sees, then the part.
foreach ( array( 'classic', 'blocks' ) as $path ) {
	$open  = static function ( array ...$mains ) use ( $fill, $top, $path ): Shopper {
		set_buckets( $top, 2, 5 );
		$shopper = $fill( ...$mains );
		'classic' === $path ? $shopper->open_classic_checkout() : $shopper->cart();
		return $shopper;
	};
	$place = static fn( Shopper $shopper ): array => 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout();
	foreach ( array( '' => 'Walnut Top', 'yes' => 'Oak Side Table (Walnut Top)' ) as $how => $named ) {
		$hide( $how );
		$shopper = $open( array( $table_main, 1, array( array( $top, 1 ) ) ) );
		set_buckets( $top, 0, 5 );
		check( "$path, $named: availability", true, str_contains( $message( $place( $shopper ) ), "Availability has changed. $named: Made to Order (2-3 Weeks). Please" ) );
		set_settings( array( 'lead_time' => '9 Months' ) );
		$shopper = 'classic' === $path ? $shopper : $shopper->open_tab();
		'classic' === $path ? $shopper->open_classic_checkout() : $shopper->cart();
		set_settings( array( 'lead_time' => '2-3 Weeks' ) );
		check( "$path, $named: lead time", true, str_contains( $message( $place( $shopper ) ), "The production lead time has changed. $named: Made to Order (2-3 Weeks). Please" ) );
		$order = Shopper::order_from( $place( $shopper ) );
		check( "$path, $named: then it is placed", $how ? array( "$is_made_text [In Stock]", " [$is_made_text]" ) : array( 'In Stock', $is_made_text ), $order ? $stored( $order ) : null );
	}
	$shopper = $open( array( $table_main, 1, array( array( $top, 1 ) ) ), array( $top, 1, array() ) );
	set_buckets( $top, 0, 5 );
	check( "$path: a part that is also in the cart by itself", true, str_contains( $message( $place( $shopper ) ), 'Availability has changed. Oak Side Table (Walnut Top), Walnut Top: Made to Order (2-3 Weeks). Please' ) );
}

// Too few units for an order that is paid later.
update_option( 'cwcc_test_no_payment', 'yes' );
foreach ( array( '' => 'Walnut Top', 'yes' => 'Oak Side Table (Walnut Top)' ) as $how => $named ) {
	$hide( $how );
	set_buckets( $top, 1, 0 );
	$shopper = $fill( array( $table_main, 1, array( array( $top, 1 ) ) ) );
	$shopper->classic_checkout();
	$order = wc_get_orders( array( 'limit' => 1, 'orderby' => 'id' ) )[0];
	$url   = $order->get_checkout_payment_url();
	set_buckets( $top, 0, 0 );
	$page = html_entity_decode( visible_text( $shopper->pay( $url )['body'] ), ENT_QUOTES );
	check( "$named: too few to pay", true, str_contains( $page, "There are not enough units of “{$named}” for this order. Available: 0." ) );
}
delete_option( 'cwcc_test_no_payment' );

// What is stored for the other combinations, for items on the tag and for items with counts.
$hide();
$tagged = simple_product( array( 'name' => 'Oak Side Table', 'tagged' => true ) );
$kinds  = array(
	'tag'    => array( 'stocked' => $leg, 'made' => $tagged ),
	'counts' => array( 'stocked' => bucket_product( 90, 0 ), 'made' => bucket_product( 0, 90 ) ),
);
foreach ( array( 'classic', 'blocks' ) as $path ) {
	foreach ( $kinds as $kind => $item ) {
		foreach ( array(
			'the part is made'    => array( 'stocked', 'made', array( "$is_made_text [In Stock]", " [$is_made_text]", 'In Stock' ) ),
			'the item is made'    => array( 'made', 'stocked', array( $is_made_text, ' [In Stock]', 'In Stock' ) ),
			'all of it is stocked' => array( 'stocked', 'stocked', array( 'In Stock', ' [In Stock]', 'In Stock' ) ),
		) as $case => list( $a, $b, $texts_of_lines ) ) {
			$shopper = $fill( array( $item[ $a ], 1, array( array( $item[ $b ], 1 ) ) ), array( $mug, 1, array() ) );
			check( "$path, $kind, $case: stored", $texts_of_lines, $stored( Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() ) ) );
		}
	}
}

// The store edits the part, while the order has its units and while it has none. The main line follows, its own promise stays.
$api  = static function ( WC_Order $order, array $data ) use ( $credentials ): void {
	check( 'REST accepts it', 200, rest_api( $credentials, 'PUT', "orders/{$order->get_id()}", $data )['status'] );
};
$edit = static fn( WC_Order $order, int $quantity ) => $api( $order, array( 'line_items' => array( array( 'id' => array_keys( reload_order( $order )->get_items() )[1], 'quantity' => $quantity ) ) ) );
$now  = static fn( WC_Order $order ): array => array( $stored( $order ), reload_order( $order )->get_meta( '_cwcc_has_made_to_order' ), buckets( $top ) );
foreach ( array( 'processing' => array( 'ready' => array( 1, 5 ), 'made' => array( 0, 4 ), 'text' => '2 In Stock, 1 Made to Order, 2-3 Weeks' ), 'pending' => array( 'ready' => array( 2, 5 ), 'made' => array( 2, 5 ), 'text' => $is_made_text ) ) as $status => $is ) {
	set_buckets( $top, 2, 5 );
	$order = Shopper::order_from( $fill( array( $table_main, 1, array( array( $top, 1 ) ) ) )->checkout() );
	$order->update_status( $status );
	$ready = array( array( 'In Stock', ' [In Stock]' ), 'no', $is['ready'] );
	$made  = array( array( "$is_made_text [In Stock]", " [{$is['text']}]" ), 'yes', $is['made'] );
	check( "$status: placed", $ready, $now( $order ) );
	$edit( $order, 3 );
	check( "$status: more of the part", $made, $now( $order ) );
	$edit( $order, 1 );
	check( "$status: fewer again", $ready, $now( $order ) );
	$edit( $order, 3 );
	$edit( $order, 0 );
	check( "$status: the part is deleted", array( array( 'In Stock' ), 'no', array( 2, 5 ) ), $now( $order ) );
}
set_buckets( $top, 2, 5 );
$order = Shopper::order_from( $fill( array( $table_main, 1, array( array( $top, 7 ) ) ) )->checkout() );
check( 'some of each: placed', array( array( "$is_made_text [In Stock]", ' [2 In Stock, 5 Made to Order, 2-3 Weeks]' ), 'yes', array( 0, 0 ) ), $now( $order ) );
$api( $order, array( 'status' => 'cancelled' ) );
check( 'some of each: cancelled', array( array( "$is_made_text [In Stock]", ' [2 In Stock, 5 Made to Order, 2-3 Weeks]' ), 'yes', array( 2, 5 ) ), $now( $order ) );

// Both lines in one request: the second is stored in another way since the first was saved.
foreach ( array( 'part first' => array( 1, 0 ), 'item first' => array( 0, 1 ) ) as $name => $sequence ) {
	$main = bucket_product( 5, 5, array( 'name' => 'Oak Side Table' ) );
	set_buckets( $top, 2, 5 );
	$order = Shopper::order_from( $fill( array( $main, 1, array( array( $top, 1 ) ) ) )->checkout() );
	$order->update_status( 'pending' );
	$ids = array_keys( $order->get_items() );
	$api( $order, array( 'line_items' => array_map( static fn( int $i ): array => array( 'id' => $ids[ $i ], 'quantity' => array( 2, 3 )[ $i ] ), $sequence ) ) );
	// Once a unit has to be made, all of what is decided after that is made to order.
	check( "$name: both lines", array( 'part first' === $name ? $is_made_text : "$is_made_text [In Stock]", " [$is_made_text]" ), $stored( $order ) );
}

// A part on the tag is deleted.
$order = Shopper::order_from( $fill( array( $table_main, 1, array( array( $tagged, 1 ) ) ) )->classic_checkout() );
$edit( $order, 0 );
check( 'a part on the tag is deleted', array( array( 'In Stock' ), 'no' ), array_slice( $now( $order ), 0, 2 ) );

// An order that was stored before the main line spoke for its parts: it shows the same, and a cancellation changes no text.
$hide( '' );
set_buckets( $top, 0, 5 );
$shopper = $fill( array( $table_main, 1, array( array( $top, 1 ) ) ) );
$order   = Shopper::order_from( $shopper->checkout() );
$hide();
$made_lines = array( 'Availability: Made to Order', 'Production Lead Time: 2-3 Weeks' );
check( 'older order: page', array( 'Oak Side Table', ...$made_lines ), $texts( $table( $shopper->get( $order->get_checkout_order_received_url() )['body'], 'order-confirmation-totals__table' ) ) );
$api( $order, array( 'status' => 'completed' ) );
check( 'older order: completed', array( array( 'In Stock', $is_made_text ), 'yes', array( 0, 4 ) ), $now( $order ) );
$api( $order, array( 'status' => 'cancelled' ) );
check( 'older order: cancelled', array( array( 'In Stock', $is_made_text ), 'yes', array( 0, 5 ) ), $now( $order ) );

// The main item is on the tag and was called in stock. It gets counts before the order is paid: the text for its part does not
// make its own unit one that has to be made.
update_option( 'cwcc_test_no_payment', 'yes' );
foreach ( array( 'older order' => array( '', '' ), 'older order, paid now' => array( '', 'yes' ), 'order' => array( 'yes', 'yes' ) ) as $name => list( $at_checkout, $at_payment ) ) {
	$main = simple_product( array( 'name' => 'Oak Side Table' ) );
	$hide( $at_checkout );
	set_buckets( $top, 0, 5 );
	$shopper = $fill( array( $main, 1, array( array( $top, 1 ) ) ) );
	$shopper->classic_checkout();
	$order = wc_get_orders( array( 'limit' => 1, 'orderby' => 'id' ) )[0];
	$hide( $at_payment );
	$main->set_manage_stock( true );
	$main->save();
	set_buckets( $main, 5, 5 );
	delete_option( 'cwcc_test_no_payment' );
	reset_mail();
	sleep( 1 ); // WooCommerce refuses to hold the same units twice in one second.
	$shopper->pay( $order->get_checkout_payment_url() );
	update_option( 'cwcc_test_no_payment', 'yes' );
	check( "$name: paid later", array( 'processing', $at_payment ? array( "$is_made_text [In Stock]", " [$is_made_text]" ) : array( 'In Stock', $is_made_text ), array( 4, 5 ), array( 0, 4 ) ), array( reload_order( $order )->get_status(), $stored( $order ), buckets( $main ), buckets( $top ) ) );
	if ( $at_payment ) {
		check( "$name: mail", array( array( 'Oak Side Table', ...$made_lines, 'Walnut Top' ), array( 'Oak Side Table', ...$made_lines ) ), array_map( static fn( string $mail ): array => $texts( strstr( strstr( $mail, 'Oak Side Table' ), 'Subtotal', true ) ), array_values( array_column( mails(), 'message', 'to' ) ) ) );
	}
	reload_order( $order )->update_status( 'cancelled' );
	check( "$name: cancelled", array( array( 5, 5 ), array( 0, 5 ) ), array( buckets( $main ), buckets( $top ) ) );
}

// The payment failed, and WooCommerce uses the lines again when the same cart is ordered once more. An attempt that stops leaves
// each line with its own text.
set_buckets( $top, 0, 5 );
$shopper = $fill( array( $table_main, 1, array( array( $top, 1 ) ) ) );
$shopper->cart();
$shopper->checkout();
$order = wc_get_orders( array( 'limit' => 1, 'orderby' => 'id' ) )[0];
check( 'block, payment failed', array( "$is_made_text [In Stock]", " [$is_made_text]" ), $stored( $order ) );
set_settings( array( 'lead_time' => '9 Months' ) );
$response = $shopper->checkout();
check( 'block, stopped', array( true, array( 'In Stock', 'Made to Order, 9 Months' ) ), array( str_contains( $message( $response ), 'The production lead time has changed' ), $stored( $order ) ) );
delete_option( 'cwcc_test_no_payment' );
$shopper->cart();
$again = Shopper::order_from( $shopper->checkout() );
check( 'block, placed', array( $order->get_id(), array( 'Made to Order, 9 Months [In Stock]', ' [Made to Order, 9 Months]' ), array( 0, 4 ) ), array( $again?->get_id(), $stored( $order ), buckets( $top ) ) );
$hide( '' );
