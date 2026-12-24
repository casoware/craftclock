<?php
/**
 * The store changes the quantity of a line while the order holds no stock: the split is decided again and shown.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Order_Stock;
use Casoware\CraftClock\Stock;

require_once dirname( __DIR__ ) . '/rest.php';
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

$key    = api_key( 'administrator' );
$line   = static fn( WC_Order $order ): WC_Order_Item_Product => current( reload_order( $order )->get_items() );
$screen = static function ( WC_Order $order, int $quantity ) use ( $line ): void {
	$id = $line( $order )->get_id();
	wc_save_order_items( $order->get_id(), array( 'order_item_id' => array( $id ), 'order_item_qty' => array( $id => (string) $quantity ), 'line_total' => array( $id => 10 * $quantity ), 'line_subtotal' => array( $id => 10 * $quantity ) ) );
};
$rest   = static function ( WC_Order $order, int $quantity ) use ( $line, $key ): void {
	$response = rest_api( $key, 'PUT', 'orders/' . $order->get_id(), array( 'line_items' => array( array( 'id' => $line( $order )->get_id(), 'quantity' => $quantity ) ) ) );
	check( 'REST accepts the edit', 200, $response['status'] );
};
/** Text, lead time, split and the order's flag. */
$told = static function ( WC_Order $order ): array {
	$meta = line_meta( $order = reload_order( $order ) )[0];
	return array( $meta['Availability'] ?? '', $meta['Production Lead Time'] ?? '', (int) $meta['_cwcc_ready_quantity'], (int) $meta['_cwcc_made_to_order_quantity'], $order->get_meta( '_cwcc_has_made_to_order' ) );
};
$taken = static fn( WC_Order $order ): array => array( (int) $line( $order )->get_meta( '_cwcc_ready_taken' ), (int) $line( $order )->get_meta( '_cwcc_made_to_order_taken' ), (int) $line( $order )->get_meta( '_reduced_stock' ) );
$place = static function ( WC_Product $item, int $quantity ): array {
	$shopper = new Shopper();
	$shopper->add( $item, $quantity );
	$shopper->cart();
	return array( $shopper, Shopper::order_from( $shopper->checkout() ) );
};
/** Pay on the pay page as a shopper does. */
$pay = static function ( Shopper $shopper, WC_Order $order ): array {
	$url = reload_order( $order )->get_checkout_payment_url();
	return $shopper->pay( $url );
};

foreach ( array( 'order screen' => $screen, 'REST' => $rest ) as $where => $edit ) {
	foreach ( array( 'pending', 'failed', 'cancelled' ) as $status ) {
		$item                   = bucket_product( 1, 5 );
		list( , $order )        = $place( $item, 1 );
		$order->update_status( $status );
		check( "$where, $status: told", array( 'In Stock', '', 1, 0, 'no' ), $told( $order ) );
		$edit( $order, 4 );
		check( "$where, $status, raised", array( 'Made to Order', '2-3 Weeks', 0, 4, 'yes' ), $told( $order ) );
		check( "$where, $status, raised: nothing taken", array( array( 1, 5 ), array( 0, 0, 0 ) ), array( buckets( $item ), $taken( $order ) ) );
		reset_mail();
		reload_order( $order )->update_status( 'processing' );
		check( "$where, $status, raised, then processing", array( array( 'Made to Order', '2-3 Weeks', 0, 4, 'yes' ), array( 0, 4, 4 ), array( 1, 1 ) ), array( $told( $order ), $taken( $order ), buckets( $item ) ) );
		$mail = visible_text( implode( array_column( mails(), 'message' ) ) );
		check( "$where, $status: mail", array( false, true ), array( str_contains( $mail, 'Availability: In Stock' ), str_contains( $mail, 'Availability: Made to Order' ) ) );
	}

	// Fewer: nothing has to be made any more.
	$item  = bucket_product( 1, 5 );
	$order = create_order( array( array( $item, 6 ) ) );
	$order->update_status( 'pending' );
	check( "$where: a mix", array( '1 In Stock, 5 Made to Order', '2-3 Weeks', 1, 5, 'yes' ), $told( $order ) );
	$edit( $order, 1 );
	check( "$where, lowered", array( 'In Stock', '', 1, 0, 'no' ), $told( $order ) );
	reload_order( $order )->update_status( 'processing' );
	check( "$where, lowered, then processing", array( array( 1, 0, 1 ), array( 0, 5 ) ), array( $taken( $order ), buckets( $item ) ) );

	// Saved without another quantity: the order keeps what the shopper was told, although it would be decided differently now.
	$item            = bucket_product( 1, 5 );
	list( , $order ) = $place( $item, 1 );
	$order->update_status( 'pending' );
	set_buckets( $item, 0, 5 );
	set_settings( array( 'in_stock_value' => 'On the Shelf' ) );
	$edit( $order, 1 );
	check( "$where, same quantity", array( 'In Stock', '', 1, 0, 'no' ), $told( $order ) );
	reset_store();
}

// Other lines keep what was told about them.
$item  = bucket_product( 1, 5 );
$other = bucket_product( 1, 5 );
$order = create_order( array( array( $item, 1 ), array( $other, 1 ) ) );
$order->update_status( 'pending' );
$screen( $order, 3 );
check( 'only the edited line changes', array( 'Made to Order', 'In Stock' ), array_column( line_meta( reload_order( $order ) ), 'Availability' ) );

// Two lines of one item do not both count on its ready unit.
$item  = bucket_product( 2, 5 );
$order = create_order( array( array( $item, 1 ), array( $item, 1 ) ) );
$order->update_status( 'pending' );
$screen( $order, 2 );
check( 'the other line keeps its unit', array( 'Made to Order', 'In Stock' ), array_column( line_meta( reload_order( $order ) ), 'Availability' ) );

// The customer sees and pays the new split.
$item                  = bucket_product( 1, 5 );
list( $shopper, $order ) = $place( $item, 1 );
$order->update_status( 'pending' );
$rest( $order, 4 );
$page = visible_text( $shopper->get( reload_order( $order )->get_checkout_payment_url() )['body'] );
check( 'pay page', array( true, false ), array( str_contains( $page, 'Made to Order' ), str_contains( $page, 'Availability: In Stock' ) ) );
$pay( $shopper, $order );
check( 'paid', array( 'processing', array( 0, 4, 4 ), array( 1, 1 ) ), array( reload_order( $order )->get_status(), $taken( $order ), buckets( $item ) ) );
check( 'confirmation page', true, str_contains( visible_text( $shopper->get( reload_order( $order )->get_checkout_order_received_url() )['body'] ), 'Made to Order' ) );

// Quantity changed where the plugin did not run. Until it is decided again nothing is claimed about the line.
$behind = static function ( WC_Order $order, int $quantity ) use ( $line ): void {
	without_plugin( '$i = new WC_Order_Item_Product( ' . $line( $order )->get_id() . ' ); $i->set_quantity( ' . $quantity . ' ); $i->set_subtotal( 40 ); $i->set_total( 40 ); $i->save();' );
};
$item                    = bucket_product( 1, 5 );
list( $shopper, $order ) = $place( $item, 1 );
$order->update_status( 'pending' );
$behind( $order, 4 );
$page = visible_text( $shopper->get( reload_order( $order )->get_checkout_payment_url() )['body'] );
check( 'edited behind our back: not used or shown', array( null, false ), array( Order_Stock::get_promise( $line( $order ) ), str_contains( $page, 'In Stock' ) ) );
$response = $pay( $shopper, $order );
check( 'the first payment stops with the new split', array( 'pending', true ), array( reload_order( $order )->get_status(), str_contains( visible_text( $response['body'] ), 'Simple item: Made to Order (2-3 Weeks)' ) ) );
check( 'which the order has', array( 'Made to Order', '2-3 Weeks', 0, 4, 'yes' ), $told( $order ) );
$pay( $shopper, $order );
check( 'the second one works', array( 'processing', array( 0, 4, 4 ) ), array( reload_order( $order )->get_status(), $taken( $order ) ) );

$item            = bucket_product( 1, 5 );
list( , $order ) = $place( $item, 1 );
$order->update_status( 'pending' );
$behind( $order, 4 );
reload_order( $order )->payment_complete();
check( 'or it is decided when stock is taken', array( array( 'Made to Order', '2-3 Weeks', 0, 4, 'yes' ), array( 0, 4, 4 ) ), array( $told( $order ), $taken( $order ) ) );

// All units refunded with restock, then the line is edited.
foreach ( array( 'order screen' => $screen, 'REST' => $rest ) as $where => $edit ) {
	foreach ( array( 1, 3, 6 ) as $quantity ) {
		$item            = bucket_product( 2, 3 );
		list( , $order ) = $place( $item, 5 );
		wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 0, 'restock_items' => true, 'line_items' => array( $line( $order )->get_id() => array( 'qty' => 5, 'refund_total' => 0 ) ) ) );
		check( "$where: all returned", array( array( 2, 3 ), array( 0, 0, 0 ) ), array( buckets( $item ), $taken( $order ) ) );
		$edit( $order, $quantity );
		$now = $told( $order );
		check( "$where: refunded, then $quantity", array( $quantity, 1 === $quantity ? 'In Stock' : 'Made to Order' ), array( $now[2] + $now[3], 6 === $quantity ? substr( $now[0], -13 ) : $now[0] ) );
		check( "$where: refunded, then $quantity: total", 6 === $quantity ? 4 : 5, array_sum( buckets( $item ) ) );
	}
}
