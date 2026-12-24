<?php
/**
 * Stock mail: low stock follows the ready units, out of stock waits until both counts are used up.
 */

defined( 'ABSPATH' ) || exit;

$sent = static function ( WC_Product $item, int $quantity ): array {
	reset_mail();
	create_order( array( array( $item, $quantity ) ) );
	return array_values( preg_filter( '/^.*Product (low in stock|out of stock|backorder).*$/', '$1', array_column( mails(), 'subject' ) ) );
};
$item = bucket_product( 4, 2 );
check( 'three left', array(), $sent( $item, 1 ) );
check( 'one left', array( 'low in stock' ), $sent( $item, 2 ) );
check( 'last ready unit', array( 'low in stock' ), $sent( $item, 1 ) );
check( 'made-to-order unit', array(), $sent( $item, 1 ) );
check( 'last unit of both', array( 'out of stock' ), $sent( $item, 1 ) );
check( 'nothing mentions backorders', array(), preg_grep( '/backorder/i', array_column( mails(), 'message' ) ) );

// Other code that announces "no stock" for an item that can still be made.
reset_mail();
WC()->mailer();
do_action( 'woocommerce_no_stock', bucket_product( 0, 1 ) );
do_action( 'woocommerce_no_stock', bucket_product( 0, 0 ) );
check( 'out of stock only when nothing can be made', 1, count( mails() ) );
