<?php
/**
 * Another plugin hides the rows of parts and says which row stands for them. That row then speaks for all of them. Only the
 * display changes: each line of an order keeps its own promise, and the counts are the same.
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
		$placed[ $path ][ $how ] = array( line_meta( $order ), $order->get_meta( '_cwcc_has_made_to_order' ), $order->get_meta( '_cwcc_made_to_order_label' ), buckets( $top ) );
	}
	check( "$name: counts", array( 0, 3 ), buckets( $top ) );
}
foreach ( $placed as $path => $results ) {
	check( "$path: the same is stored with and without the function", $results[''], $results['yes'] );
	check( "$path: the main line keeps its own text", array( 'In Stock', 'Made to Order' ), array_column( array_slice( $results['yes'][0], 0, 2 ), 'Availability' ) );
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
check( 'two rows: stored', array( 'In Stock', 'In Stock', 'In Stock', 'Made to Order' ), array_column( line_meta( $order ), 'Availability' ) );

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
		check( "$path, $named: then it is placed", array( 'In Stock', 'Made to Order' ), $order ? array_column( line_meta( $order ), 'Availability' ) : null );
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
$hide( '' );
