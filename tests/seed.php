<?php
/**
 * Store settings and catalog. Run once by setup.sh.
 */

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/helpers.php';

$options = array(
	'woocommerce_coming_soon'                  => 'no',
	'woocommerce_allow_tracking'               => 'no',
	'woocommerce_show_marketplace_suggestions' => 'no',
	'woocommerce_store_address'                => '100 Example Street',
	'woocommerce_store_city'                   => 'Springfield',
	'woocommerce_store_postcode'               => '62701',
	'woocommerce_default_country'              => 'US:IL',
	'woocommerce_currency'                     => 'USD',
	'woocommerce_manage_stock'                 => 'yes',
	'woocommerce_hold_stock_minutes'           => '60',
	'woocommerce_cod_settings'                 => array(
		'enabled' => 'yes',
		'title'   => 'Cash on delivery',
	),
);
foreach ( $options as $name => $value ) {
	update_option( $name, $value );
}

WP_CLI::runcommand( 'wc hpos enable' );

$zone = new WC_Shipping_Zone();
$zone->set_zone_name( 'United States' );
$zone->add_location( 'US', 'country' );
$zone->save();
$instance = $zone->add_shipping_method( 'flat_rate' );
update_option( "woocommerce_flat_rate_{$instance}_settings", array( 'title' => 'Flat rate', 'cost' => '12.00' ) );

// WooCommerce's own Cart and Checkout pages use the blocks. These two use the shortcodes.
foreach ( array( 'cart', 'checkout' ) as $page ) {
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => "classic-$page",
			'post_title'   => "Classic $page",
			'post_content' => "<!-- wp:shortcode -->[woocommerce_$page]<!-- /wp:shortcode -->",
		)
	);
}

wp_insert_term( 'Made to order', 'product_tag', array( 'slug' => 'made-to-order' ) );

simple_product( array( 'name' => 'Oak Side Table', 'slug' => 'oak-side-table', 'regular_price' => '240', 'tagged' => true ) );
simple_product( array( 'name' => 'Ceramic Mug', 'slug' => 'ceramic-mug', 'regular_price' => '18' ) );
variable_product( array( 'name' => 'Patch Cable', 'slug' => 'patch-cable' ) );

reset_store();
