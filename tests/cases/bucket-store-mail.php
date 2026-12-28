<?php
/**
 * Another plugin hides the rows of parts from the shopper and lists them in emails to the store. There every line has its own
 * text, so that the store makes the right part. Both emails about an order are sent in one request, in either order.
 */

defined( 'ABSPATH' ) || exit;

$table = simple_product( array( 'name' => 'Oak Side Table' ) );
$top   = bucket_product( 0, 9, array( 'name' => 'Walnut Top' ) );
update_option( 'cwcc_test_hidden_parts', 'yes' );

$parts = static function ( string $mail ): array {
	preg_match_all( '/Oak Side Table|Walnut Top|Availability ?: (?:In Stock|Made to Order)|Lead Time ?: 2-3 Weeks/', preg_replace( '/\s+/', ' ', wp_strip_all_tags( $mail ) ), $match );
	return $match[0];
};
$made = array( 'Availability: Made to Order', 'Lead Time: 2-3 Weeks' );
foreach ( array( 'html', 'plain' ) as $type ) {
	foreach ( array( 'new_order', 'customer_processing_order' ) as $mail ) {
		update_option( "woocommerce_{$mail}_settings", array( 'enabled' => 'yes', 'recipient' => 'admin@example.com', 'email_type' => $type ) );
	}
	$shopper = new Shopper();
	$key     = $shopper->add( $table )['json']['items'][0]['key'];
	$shopper->store_api( 'POST', "cart/add-item?part_of=$key", array( 'id' => $top->get_id(), 'quantity' => 1 ) );
	reset_mail();
	Shopper::order_from( $shopper->checkout() );

	$mails = array_map( $parts, array_column( mails(), 'message', 'to' ) );
	check( "$type: to the store", array( 'Oak Side Table', 'Availability: In Stock', 'Walnut Top', ...$made ), $mails['admin@example.com'] ?? null );
	check( "$type: to the shopper", array( 'Oak Side Table', ...$made ), $mails['shopper@example.com'] ?? null );
	check( "$type: is it", 'plain' === $type, ! str_contains( mails()[0]['message'], '<td' ) );
}

foreach ( array( 'new_order', 'customer_processing_order' ) as $mail ) {
	delete_option( "woocommerce_{$mail}_settings" );
}
