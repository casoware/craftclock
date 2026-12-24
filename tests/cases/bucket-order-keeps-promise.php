<?php
/**
 * An order keeps what the shopper was told, whatever changes later.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

// WooCommerce 11.3 prints the country in addresses from the second mail of a request on: the filter it adds for the store
// address is never removed. Get that over with, so that all mails below are alike.
WC()->mailer()->get_store_address();

foreach ( array( 'classic', 'blocks' ) as $path ) {
	reset_store();
	$item    = bucket_product( 1, 2 );
	$shopper = new Shopper();
	'classic' === $path ? $shopper->classic_add( $item, 3 ) : $shopper->add( $item, 3 );
	$order = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
	$views = static function () use ( $order, $shopper ): array {
		reset_mail();
		$fresh = reload_order( $order );
		$views = array(
			'lines'   => array_diff_key( line_meta( $fresh )[0], array( '_reduced_stock' => 0, '_cwcc_ready_taken' => 0, '_cwcc_made_to_order_taken' => 0 ) ),
			'notice'  => capture( static fn() => do_action( 'woocommerce_order_details_after_order_table', $fresh ) ),
			'summary' => capture( static fn() => do_action( 'woocommerce_admin_order_data_after_order_details', $fresh ) ),
			'page'    => preg_replace( '/\s+/', ' ', visible_text( $shopper->get( $fresh->get_checkout_order_received_url() )['body'] ) ),
		);
		WC()->mailer()->emails['WC_Email_Customer_Processing_Order']->trigger( $fresh->get_id() );
		$views['mail'] = visible_text( implode( array_column( mails(), 'message' ) ) );
		return $views;
	};

	$before = $views();
	check( "$path: views show the promise", array( true, true, true, true ), array( str_contains( $before['notice'], 'Made to Order: 2-3 Weeks' ), str_contains( $before['summary'], 'Made to Order: 2-3 Weeks' ), str_contains( $before['page'], '1 In Stock, 2 Made to Order' ), str_contains( $before['mail'], '1 In Stock, 2 Made to Order' ) ) );

	set_settings( array( 'lead_time' => '9 Months', 'made_to_order_label' => 'Crafted', 'in_stock_value' => 'On the Shelf' ) );
	set_buckets( $item, 40, 0 );
	$item = reload_product( $item );
	Stock::set_availability( $item, 'ready', null );
	$item->save();
	foreach ( $views() as $view => $content ) {
		check( "$path: $view", $before[ $view ], $content );
	}

	$order = reload_order( $order );
	$order->update_status( 'cancelled' );
	$order->update_status( 'processing' );
	check( "$path: lines after cancel and re-activate", $before['lines'], $views()['lines'] );
}

// An order with a tagged item only: unchanged behavior, the label is read from the settings.
reset_store();
$shopper = new Shopper();
$shopper->add( simple_product( array( 'tagged' => true ) ) );
$order = Shopper::order_from( $shopper->checkout() );
check( 'no extra order data for the tag', '', $order->get_meta( '_cwcc_made_to_order_label' ) );
