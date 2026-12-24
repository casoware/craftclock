<?php
/**
 * A store that only uses the tag: the line under each cart item, on the classic path.
 */

defined( 'ABSPATH' ) || exit;

$tagged              = simple_product( array( 'tagged' => true ) );
$plain               = simple_product();
list( , $of_tagged ) = variable_product( array( 'tagged' => true ) );
list( , $of_plain )  = variable_product();
$made                = array( array( 'key' => 'Made to Order', 'value' => '2-3 Weeks' ) );
$in_stock            = array( array( 'key' => 'Availability', 'value' => 'In Stock' ) );

$lines = static function () use ( $tagged, $plain, $of_tagged, $of_plain ): array {
	$cart = local_cart( array( array( $tagged, 1 ), array( $plain, 1 ), array( $of_tagged[1], 1 ), array( $of_plain[1], 1 ) ) );
	return array_values( array_map( static fn( array $item ): array => apply_filters( 'woocommerce_get_item_data', array(), $item ), $cart->get_cart() ) );
};

check( 'tagged, plain, variation of tagged, variation of plain', array( $made, $in_stock, $made, $in_stock ), $lines() );

set_settings( array( 'show_in_stock' => false ) );
check( 'in-stock lines off', array( $made, array(), $made, array() ), $lines() );

set_settings( array( 'show_in_stock' => true, 'lead_time' => '' ) );
$no_time = array( array( 'key' => 'Availability', 'value' => 'Made to Order' ) );
check( 'no lead time', array( $no_time, $in_stock, $no_time, $in_stock ), $lines() );
