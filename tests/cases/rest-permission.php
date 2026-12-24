<?php
/** Only a key that may write and belongs to someone who edits products changes anything. */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

list( $parent, $all ) = variable_product();
$id                   = $all[0]->get_id();
$change               = array( 'casoware_craftclock' => array( 'availability' => 'buckets', 'made_to_order_quantity' => 5 ) );

$response = rest_api( api_key( 'shop_manager', 'read' ), 'PUT', "products/{$parent->get_id()}/variations/$id", $change );
check( 'read-only key', array( 401, 'woocommerce_rest_authentication_error' ), array( $response['status'], $response['json']['code'] ) );

$customer = api_key( 'customer' );
$response = rest_api( $customer, 'PUT', "products/{$parent->get_id()}/variations/$id", $change );
check( 'customer', array( 403, 'woocommerce_rest_cannot_edit' ), array( $response['status'], $response['json']['code'] ) );
$response = rest_api( $customer, 'POST', "products/{$parent->get_id()}/variations/batch", array( 'update' => array( array( 'id' => $id ) + $change ) ) );
check( 'customer batch', 403, $response['status'] );
check( 'customer reads nothing', 403, rest_api( $customer, 'GET', "products/$id" )['status'] );

$response = rest_api( '', 'PUT', "products/{$parent->get_id()}/variations/$id", $change );
check( 'no login', array( 401, 'woocommerce_rest_cannot_edit' ), array( $response['status'], $response['json']['code'] ) );
check( 'no login, product', 401, rest_api( '', 'PUT', "products/{$parent->get_id()}", array( 'casoware_craftclock' => array( 'availability' => 'made_to_order' ) ) )['status'] );
check( 'no login, batch', 401, rest_api( '', 'POST', "products/{$parent->get_id()}/variations/batch", array( 'update' => array( array( 'id' => $id ) + $change ) ) )['status'] );
check( 'no login, new product', 401, rest_api( '', 'POST', 'products', array( 'name' => 'Oak Side Table' ) + $change )['status'] );
check( 'product unchanged', 'follow', Stock::get_own_mode( reload_product( $parent ) ) );

$product = reload_product( $id );
check( 'unchanged', array( 'follow', 0 ), array( Stock::get_own_mode( $product ), Stock::get_made_to_order_quantity( $product ) ) );
