#!/usr/bin/env bash
# Install the demo store. Runs inside the "setup" container.
set -euo pipefail
cd /var/www/html

wp core install --url=http://demo.example.com --title='Demo Store' \
	--admin_user=demo --admin_password=demo --admin_email=admin@example.com --skip-email
wp option update blogdescription ''
wp rewrite structure '/%postname%/'
wp plugin install woocommerce --version=11.4.1 --activate
wp transient delete _wc_activation_redirect # Otherwise the next install command ends in a redirect.
wp plugin install /dist/casoware-craftclock.zip --activate

# Save outgoing mail as HTML files instead of sending it.
mkdir -p wp-content/mu-plugins wp-content/uploads/demo-mail
cat > wp-content/mu-plugins/demo-mail.php <<'PHP'
<?php
add_filter( 'pre_wp_mail', static function ( $sent, $mail ) {
	$to = implode( ',', (array) $mail['to'] );
	file_put_contents( WP_CONTENT_DIR . "/uploads/demo-mail/$to.html", $mail['message'] );
	return true;
}, 10, 2 );
PHP

# Stand in for a plugin that keeps customers who wait for an item. capture.mjs turns it on for the pictures that need it.
cat > wp-content/mu-plugins/demo-waiting-customers.php <<'PHP'
<?php
is_file( WP_CONTENT_DIR . '/uploads/demo-waiting' ) && add_filter( 'cwcc_waiting_customers', static function ( $count, $id ) {
	return $count + ( array( 'CABLE-3m' => 14, 'CABLE-5m' => 3 )[ get_post_meta( $id, '_sku', true ) ] ?? 0 );
}, 10, 2 );
PHP

wp option update woocommerce_coming_soon no
wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
wp option update woocommerce_show_marketplace_suggestions no
wp option update woocommerce_allow_tracking no
wp option update woocommerce_store_address '100 Example Street'
wp option update woocommerce_store_city Springfield
wp option update woocommerce_store_postcode 62701
wp option update woocommerce_default_country US:IL
wp option update woocommerce_currency USD

wc() { wp wc "$@" --user=demo; }
wc payment_gateway update cod --enabled=true
zone="$(wc shipping_zone create --name='United States' --porcelain)"
wp eval "\$z = new WC_Shipping_Zone( $zone ); \$z->add_location( 'US', 'country' ); \$z->save();"
wc shipping_zone_method create "$zone" --method_id=flat_rate --settings='{"cost":"12.00"}'

tag="$(wc product_tag create --name='Made to order' --slug=made-to-order --porcelain)"
wc product create --name='Oak Side Table' --slug=oak-side-table --regular_price=240 --tags="[{\"id\":$tag}]"
wc product create --name='Ceramic Mug' --slug=ceramic-mug --regular_price=18
wc product create --name='Linen Tea Towel' --slug=linen-tea-towel --regular_price=14

# Items with their own availability. The counts are what the pictures show: stock first, then made to order.
cat > /tmp/availability.php <<'PHP'
<?php
use Casoware\CraftClock\Stock;

$counts = static function ( WC_Product $product, int $stock, int $made_to_order ): void {
	Stock::set_availability( $product, 'buckets', $made_to_order );
	$product->set_stock_quantity( $stock );
	$product->save();
};

$length = new WC_Product_Attribute();
$length->set_name( 'Length' );
$length->set_options( array( '1 m', '2 m', '3 m', '5 m', '10 m' ) );
$length->set_visible( true );
$length->set_variation( true );
$cable = new WC_Product_Variable();
$cable->set_name( 'Patch Cable' );
$cable->set_slug( 'patch-cable' );
$cable->set_attributes( array( $length ) );
$cable->set_default_attributes( array( 'length' => '2 m' ) );
$cable->save();
foreach ( array( '1 m' => array( 12, 10, 8 ), '2 m' => array( 2, 5, 11 ), '3 m' => array( 0, 4, 14 ) ) as $option => list( $stock, $made_to_order, $price ) ) {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $cable->get_id() );
	$variation->set_menu_order( (int) $option ); // Otherwise the editor lists the newest first.
	$variation->set_attributes( array( 'length' => $option ) );
	$variation->set_sku( 'CABLE-' . str_replace( ' ', '', $option ) );
	$variation->set_regular_price( (string) $price );
	$counts( $variation, $stock, $made_to_order );
}
// Made to order only: one with a number that can be made, one without a limit.
foreach ( array( '5 m' => array( 6, 18 ), '10 m' => array( null, 29 ) ) as $option => list( $made_to_order, $price ) ) {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $cable->get_id() );
	$variation->set_menu_order( (int) $option );
	$variation->set_attributes( array( 'length' => $option ) );
	$variation->set_sku( 'CABLE-' . str_replace( ' ', '', $option ) );
	$variation->set_regular_price( (string) $price );
	Stock::set_availability( $variation, 'made_to_order', null );
	$variation->set_manage_stock( null !== $made_to_order );
	$variation->set_stock_quantity( $made_to_order );
	$variation->save();
}
WC_Product_Variable::sync( $cable->get_id() );

// One number of units that can be made for all lengths, and units on the shelf for two of them.
$length = clone $length;
$length->set_options( array( '1 m', '2 m', '5 m' ) );
$speaker = new WC_Product_Variable();
$speaker->set_name( 'Speaker Cable' );
$speaker->set_attributes( array( $length ) );
$speaker->set_manage_stock( true );
$speaker->set_stock_quantity( 20 );
Stock::set_availability( $speaker, 'buckets', null );
$speaker->save();
foreach ( array( '1 m' => array( 3, 9 ), '2 m' => array( null, 12 ), '5 m' => array( 1, 19 ) ) as $option => list( $stock, $price ) ) {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $speaker->get_id() );
	$variation->set_menu_order( (int) $option );
	$variation->set_attributes( array( 'length' => $option ) );
	$variation->set_regular_price( (string) $price );
	$variation->set_manage_stock( null !== $stock );
	$variation->set_stock_quantity( $stock );
	$variation->save();
}
WC_Product_Variable::sync( $speaker->get_id() );

$product = static function ( string $name, string $price ): WC_Product_Simple {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( $price );
	return $product;
};
$counts( $product( 'Walnut Serving Board', '36' ), 4, 6 );

$hook = $product( 'Brass Wall Hook', '22' );
Stock::set_availability( $hook, 'made_to_order', null );
$hook->set_manage_stock( true );
$hook->set_stock_quantity( 8 );
$hook->save();

$towel = wc_get_product( wc_get_products( array( 'name' => 'Linen Tea Towel', 'return' => 'ids' ) )[0] );
Stock::set_availability( $towel, 'ready', null );
$towel->save();
PHP
wp eval-file /tmp/availability.php --user=demo

wp plugin is-active casoware-craftclock
