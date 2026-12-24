<?php
/** Stock tracked on a variable product hides what its variations have. Every place that sets their counts says so. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Admin;
use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
$key = api_key();

/* Which warnings are visible in some HTML: out, backorder. */
$visible = static function ( string $html ): array {
	preg_match_all( '/class="cwcc-warning cwcc-product-([a-z-]+?)( cwcc-off)?"/', $html, $matches, PREG_SET_ORDER );
	return array_values( array_map( static fn( array $match ): string => $match[1], array_filter( $matches, static fn( array $match ): bool => empty( $match[2] ) ) ) );
};
$props   = static fn( int $stock, string $backorders ): array => array( 'manage_stock' => true, 'stock_quantity' => $stock, 'backorders' => $backorders );

foreach ( array(
	// Product, buckets on a variation, visible warning, a word of the text.
	'not tracked'   => array( array(), true, array(), '' ),
	'units left'    => array( $props( 4, 'no' ), true, array(), '' ),
	'used up'       => array( $props( 0, 'no' ), true, array( 'out-of-stock' ), 'out of stock' ),
	'at threshold'  => array( $props( 2, 'no' ), true, array( 'out-of-stock' ), 'out of stock' ),
	'on backorder'  => array( $props( 0, 'yes' ), true, array( 'on-backorder' ), 'on backorder' ),
	'without counts' => array( $props( 0, 'no' ), false, array(), '' ),
) as $name => list( $product, $buckets, $warnings, $word ) ) {
	update_option( 'woocommerce_notify_no_stock_amount', 'at threshold' === $name ? 2 : 0 );
	list( $parent, $all ) = variable_product( $product );
	if ( $buckets ) {
		$response = rest_api( $key, 'PUT', "products/{$parent->get_id()}/variations/{$all[0]->get_id()}", array( 'stock_quantity' => 3, 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 5 ) ) );
		check( "$name: REST write", array( 200, 'buckets' ), array( $response['status'], $response['json']['casoware_craftclock']['availability'] ?? null ) );
		$field = $response['json']['casoware_craftclock'] ?? array();
		check( "$name: REST warning", array( true, '' !== $word, true ), array( array_key_exists( 'warning', $field ), is_string( $field['warning'] ?? null ), '' === $word || str_contains( (string) ( $field['warning'] ?? '' ), $word ) ) );
	}
	$product_object = reload_product( $parent );
	$GLOBALS['product_object'] = $product_object;
	check( "$name: Variations tab", $warnings, $visible( capture( static fn() => do_action( 'woocommerce_variable_product_before_variations' ) ) ) );
	check( "$name: Bulk availability tab", $warnings, $visible( capture( array( Admin::class, 'render_bulk_panel' ) ) ) );
	$badge = Admin::add_badge_to_stock_html( '<mark>Any</mark>', $product_object );
	check( "$name: products list", array( array() !== $warnings, true ), array( str_contains( $badge, 'cwcc-badge-warning' ), '' === $word || str_contains( $badge, $word ) ) );
}
update_option( 'woocommerce_notify_no_stock_amount', 0 );

$response = rest_api( $key, 'PUT', "products/{$parent->get_id()}/variations/{$all[1]->get_id()}", array( 'casoware_craftclock' => array( 'availability' => 'follow', 'warning' => null ) ) );
check( 'no warning for other items, and it can be sent back', array( 200, null ), array( $response['status'], $response['json']['casoware_craftclock']['warning'] ?? null ) );
$schema = rest_api( $key, 'OPTIONS', 'products' )['json']['schema']['properties']['casoware_craftclock']['properties'];
check( 'schema', array( array( 'string', 'null' ), true ), array( $schema['warning']['type'] ?? null, $schema['warning']['readonly'] ?? null ) );
