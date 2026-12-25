<?php
/**
 * The lead time changes between what the shopper saw and Place order: checkout stops once with the new one. An order
 * that is paid later keeps the lead time it quoted, except on the lines whose promise changed.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Settings;
use Casoware\CraftClock\Stock;

$message = static fn( array $response ): string => html_entity_decode( wp_strip_all_tags( $response['json']['message'] ?? $response['json']['messages'] ?? '' ), ENT_QUOTES );
$always  = static function ( string $name ): WC_Product {
	$item = simple_product( array( 'name' => $name ) );
	Stock::set_availability( $item, 'made_to_order', null );
	$item->save();
	return $item;
};
$told    = static fn( WC_Order $order ): array => array_map( static fn( array $meta ): array => array( $meta['Availability'] ?? '', $meta['Production Lead Time'] ?? '' ), line_meta( reload_order( $order ) ) );
$old     = "2–3 Weeks & \"a bit\", O'Hare";

foreach ( array( 'blocks', 'classic' ) as $path ) {
	$open  = static function ( WC_Product ...$items ) use ( $path ): Shopper {
		$shopper = new Shopper();
		foreach ( $items as $item ) {
			$shopper->add( $item );
		}
		'classic' === $path ? $shopper->open_classic_checkout() : $shopper->cart();
		return $shopper;
	};
	$place = static fn( Shopper $shopper, array $data = array() ): array => 'classic' === $path ? $shopper->classic_checkout( $data ) : $shopper->checkout( $data );

	set_settings( array( 'lead_time' => $old ) );
	$order = Shopper::order_from( $place( $open( bucket_product( 0, 3 ) ) ) );
	check( "$path: the same lead time stops nobody", array( array( 'Made to Order', $old ) ), $order ? $told( $order ) : null );
	// Browsers send these back in another form than they were printed in.
	foreach ( array( '< 3 weeks', '4 &amp; 5 weeks', '&#60; 3', "&copy; 2\u{00a0}weeks ⏳" ) as $text ) {
		set_settings( Settings::sanitize_settings( array( 'lead_time' => $text ) + Settings::get_all() ) );
		check( "$path: $text stops nobody", true, null !== Shopper::order_from( $place( $open( bucket_product( 0, 3 ) ) ) ) );
	}

	$item    = bucket_product( 0, 3 );
	$tagged  = simple_product( array( 'name' => 'Ceramic Mug', 'tagged' => true ) );
	$shopper = $open( $item, $tagged, simple_product( array( 'name' => 'Patch Cable' ) ) );
	set_settings( array( 'lead_time' => '9 Months' ) );
	$response = $place( $shopper );
	check( "$path: stopped", array( null, array( 0, 3 ) ), array( Shopper::order_from( $response ), buckets( $item ) ) );
	check( "$path: message", true, str_contains( $message( $response ), 'The production lead time has changed. Simple item: Made to Order (9 Months); Ceramic Mug: Made to Order (9 Months). Please check your order and place it again.' ) );
	$order = Shopper::order_from( $place( $shopper ) );
	check( "$path: the second time works", array( array( 'Made to Order', '9 Months' ), array( 'Made to Order', '9 Months' ), array( 'In Stock', '' ) ), $order ? $told( $order ) : null );

	// Nothing has to be made, so nobody waits longer.
	set_settings( array( 'lead_time' => '2-3 Weeks' ) );
	$shopper = $open( bucket_product( 3, 3 ) );
	set_settings( array( 'lead_time' => '9 Months' ) );
	check( "$path: ready items go on", true, null !== Shopper::order_from( $place( $shopper ) ) );

	// A wallet button or a direct call does not say what was shown.
	set_settings( array( 'lead_time' => '2-3 Weeks' ) );
	$shopper = $open( bucket_product( 0, 3 ) );
	set_settings( array( 'lead_time' => '9 Months' ) );
	check( "$path: says nothing", true, null !== Shopper::order_from( $place( $shopper, 'classic' === $path ? array( 'cwcc_made_to_order_units' => null, 'cwcc_lead_time' => null ) : array( 'extensions' => array() ) ) ) );
	reset_store();
}

// Paid later. The hold is over and one item has to be made by now.
$place_later = static function () use ( $always ): array {
	$ready   = bucket_product( 1, 0, array( 'name' => 'Oak Side Table' ) );
	$shopper = new Shopper();
	$shopper->add( $ready );
	$shopper->add( $always( 'Patch Cable' ) );
	$order = Shopper::order_from( $shopper->checkout() );
	$order->update_status( 'pending' );
	wc_release_stock_for_order( $order );
	return array( $ready, $shopper, $order );
};
list( $ready, $shopper, $order ) = $place_later();
set_settings( array( 'lead_time' => '9 Months' ) );
$shopper->pay( $order->get_checkout_payment_url() );
check( 'paid later: keeps the quoted lead time', array( 'processing', array( array( 'In Stock', '' ), array( 'Made to Order', '2-3 Weeks' ) ) ), array( reload_order( $order )->get_status(), $told( $order ) ) );
reset_store();

list( $ready, $shopper, $order ) = $place_later();
set_buckets( $ready, 0, 1 );
set_settings( array( 'lead_time' => '9 Months' ) );
$page = visible_text( $shopper->pay( $order->get_checkout_payment_url() )['body'] );
check( 'paid later: stopped, and only the changed line is named', array( 'pending', true ), array( reload_order( $order )->get_status(), str_contains( $page, 'Availability has changed. Oak Side Table: Made to Order (9 Months). Please' ) ) );
check( 'paid later: the other line keeps its lead time', array( array( 'Made to Order', '9 Months' ), array( 'Made to Order', '2-3 Weeks' ) ), $told( $order ) );
$shopper->pay( $order->get_checkout_payment_url() );
check( 'paid later: the order names both', true, str_contains( capture( static fn() => Casoware\CraftClock\Plugin::render_order_notice( reload_order( $order ) ) ), '9 Months, 2-3 Weeks' ) );
check( 'paid later: the second time works', array( 'processing', array( 0, 0 ), array( array( 'Made to Order', '9 Months' ), array( 'Made to Order', '2-3 Weeks' ) ) ), array( reload_order( $order )->get_status(), buckets( $ready ), $told( $order ) ) );
reset_store();

// A second item is made to order along with the first, and is named too.
$also    = bucket_product( 5, 5, array( 'name' => 'Ceramic Mug' ) );
$ready   = bucket_product( 1, 0, array( 'name' => 'Oak Side Table' ) );
$shopper = new Shopper();
$shopper->add( $also );
$shopper->add( $ready );
$order = Shopper::order_from( $shopper->checkout() );
$order->update_status( 'pending' );
wc_release_stock_for_order( $order );
set_buckets( $ready, 0, 1 );
$page = visible_text( $shopper->pay( $order->get_checkout_payment_url() )['body'] );
check( 'paid later: every changed line is named', true, str_contains( $page, 'Ceramic Mug: Made to Order (2-3 Weeks); Oak Side Table: Made to Order (2-3 Weeks)' ) );
