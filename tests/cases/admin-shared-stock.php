<?php
/** Below the quantity of a variable product: which variations use it, and a warning when it counts different things as one number. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';

$unused = 'Not used: every variation counts its own stock. Turn off Stock management here.';
$shared = static fn( int $count ): string => "Shared by $count of 3 variations: those that do not manage their own stock.";

foreach ( array(
	// Product: tag, own choice. Then for each variation its choice, with "+" when it manages its own stock. Line, warning.
	'all follow'                    => array( false, 'follow', array( 'follow', 'follow', 'follow' ), $shared( 3 ), false ),
	'own stock does not share'      => array( false, 'follow', array( 'follow', 'ready+', 'made_to_order+' ), $shared( 1 ), false ),
	'two counts do not share'       => array( false, 'follow', array( 'buckets+', 'ready', 'follow' ), $shared( 2 ), false ),
	'nobody shares'                 => array( false, 'made_to_order', array( 'buckets+', 'ready+', 'follow+' ), $unused, false ),
	'different choices'             => array( false, 'follow', array( 'ready', 'made_to_order', 'buckets+' ), $shared( 2 ), true ),
	'follows made to order'         => array( false, 'made_to_order', array( 'follow', 'ready', 'follow+' ), $shared( 2 ), true ),
	'follows the tag'               => array( true, 'follow', array( 'follow', 'ready', 'follow' ), $shared( 3 ), true ),
	'the tag, but product in stock' => array( true, 'ready', array( 'follow', 'ready', 'follow' ), $shared( 3 ), false ),
	'all made to order'             => array( true, 'follow', array( 'follow', 'made_to_order', 'follow' ), $shared( 3 ), false ),
) as $name => list( $tagged, $choice, $variations, $line, $warns ) ) {
	list( $parent, $all ) = variable_product( array( 'tagged' => $tagged, 'manage_stock' => true, 'stock_quantity' => 5 ), array( '1 m', '2 m', '3 m' ) );
	foreach ( array( array( $parent, $choice ), ...array_map( null, $all, $variations ) ) as list( $item, $mode ) ) {
		$item = reload_product( $item );
		if ( $item->is_type( 'variation' ) ) {
			$item->set_manage_stock( str_ends_with( $mode, '+' ) );
			$item->set_stock_quantity( str_ends_with( $mode, '+' ) ? 2 : null );
		}
		Stock::set_availability( $item, rtrim( $mode, '+' ), null );
		$item->save();
	}

	$GLOBALS['product_object'] = reload_product( $parent );
	$html = capture( static fn() => do_action( 'woocommerce_product_options_stock_status' ) );
	check( "$name: line", $line, preg_match( '/<span class="description cwcc-shared-stock">([^<]*)</', $html, $match ) ? $match[1] : null );
	check( "$name: warning", $warns, str_contains( $html, 'class="cwcc-warning cwcc-shared-mixed"' ) );
}

$GLOBALS['product_object'] = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 5 ) );
check( 'not for a simple product', false, str_contains( capture( static fn() => do_action( 'woocommerce_product_options_stock_status' ) ), 'cwcc-shared' ) );
