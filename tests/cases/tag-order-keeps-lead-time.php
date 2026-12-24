<?php
/**
 * An order keeps the lead time it was placed with.
 */

defined( 'ABSPATH' ) || exit;

$shopper = new Shopper();
$shopper->classic_add( simple_product( array( 'tagged' => true ) ) );
$response = $shopper->classic_checkout();
$order    = Shopper::order_from( $response );
check( 'order placed', true, null !== $order );
check( 'mail quotes the lead time', true, str_contains( implode( array_column( mails(), 'message' ) ), 'Made to Order: 2-3 Weeks' ) );

set_settings( array( 'lead_time' => '6 Weeks' ) );
$order = reload_order( $order );
check( 'line meta', '2-3 Weeks', line_meta( $order )[0]['Production Lead Time'] );

$views = array(
	'order received page' => $shopper->get( $response['json']['redirect'] )['body'],
	'order details'       => capture( static fn() => do_action( 'woocommerce_order_details_after_order_table', $order ) ),
	'admin summary'       => capture( static fn() => do_action( 'woocommerce_admin_order_data_after_order_details', $order ) ),
);

reset_mail();
WC()->mailer()->emails['WC_Email_Customer_Processing_Order']->trigger( $order->get_id() );
$views['mail sent again'] = implode( array_column( mails(), 'message' ) );

foreach ( $views as $view => $html ) {
	check( "$view: old lead time", true, str_contains( $html, 'Made to Order: 2-3 Weeks' ) );
	check( "$view: not the new one", false, str_contains( $html, '6 Weeks' ) );
}
