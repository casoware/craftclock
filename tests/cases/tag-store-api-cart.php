<?php
/**
 * A store that only uses the tag: what the Cart and Checkout blocks receive.
 */

defined( 'ABSPATH' ) || exit;

$tagged              = simple_product( array( 'tagged' => true ) );
$plain               = simple_product();
list( , $of_tagged ) = variable_product( array( 'tagged' => true ) );

$notice = array();
foreach ( array( 'cart', 'checkout' ) as $area ) {
	$notice += array(
		"{$area}_enabled"            => true,
		"{$area}_title"              => 'Made to Order: 2-3 Weeks',
		"{$area}_text"               => 'Please be advised that your order contains items made to order. Quoted shipping times begin after production of your order is completed. All items on the order will ship together.',
		"{$area}_background_color"   => '#eef5e4',
		"{$area}_accent_color"       => '#7bb861',
		"{$area}_text_color"         => '#000000',
		"{$area}_accent_width"       => 5,
		"{$area}_border_radius"      => 0,
		"{$area}_padding_vertical"   => 14,
		"{$area}_padding_horizontal" => 18,
		"{$area}_margin_top"         => 12,
		"{$area}_margin_bottom"      => 0,
		"{$area}_font_size"          => 0.95,
		"{$area}_line_height"        => 1.45,
	);
}

$shopper = new Shopper();
$shopper->add( $plain );
check( 'plain cart has no made-to-order items', false, $shopper->cart()['extensions']['casoware-craftclock']['has_made_to_order'] );

$shopper->add( $tagged );
$shopper->add( $of_tagged[1] );
$cart = $shopper->cart();
check(
	'line text',
	array(
		array( array( 'key' => 'Availability', 'value' => 'In Stock' ) ),
		array( array( 'key' => 'Made to Order', 'value' => '2-3 Weeks' ) ),
		array( array( 'key' => 'Made to Order', 'value' => '2-3 Weeks' ) ),
	),
	array_column( $cart['items'], 'item_data' )
);
check( 'notice data', array( 'has_made_to_order' => true ) + $notice, $cart['extensions']['casoware-craftclock'] );

$variation_only = new Shopper();
$variation_only->add( $of_tagged[0] );
check( 'a variation of a tagged product counts', true, $variation_only->cart()['extensions']['casoware-craftclock']['has_made_to_order'] );
