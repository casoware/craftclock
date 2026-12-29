<?php
/**
 * Another plugin hides the rows of parts from the shopper and lists them in emails to the store. A listed part has no text of
 * its own there: the row of the main item speaks for it, as for the shopper. Both emails about an order are sent in one request.
 */

defined( 'ABSPATH' ) || exit;

$table = simple_product( array( 'name' => 'Oak Side Table' ) );
$top   = bucket_product( 0, 9, array( 'name' => 'Walnut Top' ) );
$made_table = simple_product( array( 'name' => 'Oak Side Table' ) );
Casoware\CraftClock\Stock::set_availability( $made_table, 'made_to_order', null );
$made_table->save();
$stocked_top = simple_product( array( 'name' => 'Walnut Top' ) );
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
	// The main item, its part, and what is stored on the two lines.
	foreach ( array(
		'the part is made'                     => array( $table, $top, array( 'In Stock', 'Made to Order' ) ),
		'the item is made, its part in stock'  => array( $made_table, $stocked_top, array( 'Made to Order', 'In Stock' ) ),
	) as $case => list( $main, $part, $stored ) ) {
		$shopper = new Shopper();
		$key     = $shopper->add( $main )['json']['items'][0]['key'];
		$shopper->store_api( 'POST', "cart/add-item?part_of=$key", array( 'id' => $part->get_id(), 'quantity' => 1 ) );
		reset_mail();
		$order = Shopper::order_from( $shopper->checkout() );

		$mails = array_map( $parts, array_column( mails(), 'message', 'to' ) );
		check( "$type, $case: stored", $stored, array_column( line_meta( $order ), 'Availability' ) );
		check( "$type, $case: to the store", array( 'Oak Side Table', ...$made, 'Walnut Top' ), $mails['admin@example.com'] ?? null );
		check( "$type, $case: to the shopper", array( 'Oak Side Table', ...$made ), $mails['shopper@example.com'] ?? null );
		check( "$type, $case: is it", 'plain' === $type, ! str_contains( mails()[0]['message'], '<td' ) );
	}
}

foreach ( array( 'new_order', 'customer_processing_order' ) as $mail ) {
	delete_option( "woocommerce_{$mail}_settings" );
}
