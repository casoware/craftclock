<?php
/** With a WooCommerce that is too old there are no availability fields, a notice says why, and REST writes are refused. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

use Casoware\CraftClock\Stock;

$supported = version_compare( WC_VERSION, '11.3.1', '>=' );
check( 'predicate', $supported, Stock::is_supported() );

// Notice.
$admin  = get_user_by( 'login', 'admin' )->ID;
$notice = static function ( string $screen, int $user ): bool {
	wp_set_current_user( $user );
	set_current_screen( $screen );
	$html = capture( static fn() => Casoware\CraftClock\Admin::render_version_notice() );
	return str_contains( $html, 'notice-warning' ) && str_contains( $html, '11.3.1' ) && str_contains( $html, WC_VERSION );
};
foreach ( array( 'plugins', 'product', 'edit-product', 'casoware_page_casoware-craftclock' ) as $screen ) {
	check( "notice on $screen", ! $supported, $notice( $screen, $admin ) );
}
check( 'no notice elsewhere', false, $notice( 'dashboard', $admin ) );
$editor = wp_insert_user( array( 'user_login' => 'editor-' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
check( 'no notice for others', false, $notice( 'plugins', $editor ) );
wp_set_current_user( $admin );

// Fields. The item has the setting from before.
$product = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 2 ) );
$product->update_meta_data( Stock::MODE_META, 'buckets' );
$product->update_meta_data( Stock::QUANTITY_META, 5 );
$product->save();
$GLOBALS['product_object'] = $product_object = reload_product( $product );
$html = capture( static fn() => do_action( 'woocommerce_product_options_stock_status' ) );
check( 'fields in the editor', $supported, str_contains( $html, 'cwcc_product_availability' ) );
check( 'tab in the editor', $supported, isset( apply_filters( 'woocommerce_product_data_tabs', array() )['cwcc_bulk'] ) );
check( 'badge', $supported, str_contains( apply_filters( 'woocommerce_admin_stock_html', '<mark>In stock</mark> (2)', $product_object ), 'can be made' ) );

// REST.
$key  = api_key();
$read = rest_api( $key, 'GET', "products/{$product->get_id()}" )['json'];
check( 'read', array( 'availability' => 'buckets', 'made_to_order_quantity' => 5, 'pool' => null, 'state' => 'ready_to_ship', 'warning' => null, 'waiting_customers' => null, 'resolved_availability' => $supported ? 'buckets' : 'ready' ), $read['casoware_craftclock'] ?? null );
$response = rest_api( $key, 'PUT', "products/{$product->get_id()}", array( 'casoware_craftclock' => array( 'made_to_order_quantity' => 7 ) ) );
check( 'write', $supported ? 200 : 400, $response['status'] );
check( 'error names the version', ! $supported, 'casoware_craftclock_invalid' === ( $response['json']['code'] ?? '' ) && str_contains( $response['json']['message'], '11.3.1' ) );
check( 'stored', $supported ? 7 : 5, Stock::get_made_to_order_quantity( reload_product( $product ) ) );
if ( ! $supported ) {
	check( 'other writes', array( 200, false ), array( rest_api( $key, 'PUT', "products/{$product->get_id()}", array( 'manage_stock' => false ) )['status'], reload_product( $product )->get_manage_stock() ) );
}

$response = rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( array( 'id' => $product->get_id(), 'made_to_order_quantity' => 1, 'request_id' => 'version-' . wp_rand() ) ) ) );
check( 'adjustment', $supported ? array( 200, 8 ) : array( 400, 'casoware_craftclock_invalid' ), array( $response['status'], $response['json']['adjustments'][0]['made_to_order_quantity'] ?? $response['json']['code'] ?? null ) );
