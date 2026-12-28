<?php
/**
 * A store that does not use availability per item sees no difference from release 1.0.0: pages, cart data, orders, mail
 * and stock, except for the stock text of tagged items. run.sh puts that release next to the working tree.
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/rest.php';

// Items of other cases may have one.
delete_post_meta_by_key( '_cwcc_availability' );
wp_cache_flush();

// Order numbers that no size or color on a page can be equal to.
$GLOBALS['wpdb']->query( "ALTER TABLE {$GLOBALS['wpdb']->posts} AUTO_INCREMENT = 7000001" );

$key    = api_key( 'administrator' );
$tagged = simple_product( array( 'name' => 'Oak Side Table', 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 50 ) );
$plain  = simple_product( array( 'name' => 'Ceramic Mug', 'manage_stock' => true, 'stock_quantity' => 3, 'backorders' => 'notify' ) );
list( $parent, $variations ) = variable_product( array( 'name' => 'Patch Cable', 'tagged' => true ) );

// The Cart block lists the newest products. Keep items of other cases out of it.
for ( $i = 0; $i < 10; $i++ ) {
	simple_product();
}

/** Without what differs between any two requests: plugin folder and version, nonces, tokens, keys, order numbers and times. */
$normalize = static function ( string $html, ?WC_Order $order = null ): string {
	$html = str_replace( 'craftclock-1.0.0', 'casoware-craftclock', $html );
	$html = preg_replace( '#(casoware-craftclock/assets/[\w./-]+\?ver=)\d+\.\d+\.\d+#', '$1VERSION', $html );
	// Script settings, one per line, for a readable difference.
	$html = preg_replace_callback( "/decodeURIComponent\( ['\"]([^'\"]+)['\"]/", static fn( array $match ): string => str_replace( ',"', ",\n\"", rawurldecode( $match[1] ) ), $html );
	$html = $order ? str_replace( array( $order->get_order_key(), (string) $order->get_id() ), array( 'KEY', 'ORDER' ), $html ) : $html;
	return preg_replace( array( '/\beyJ[\w.-]+/', '/\bquantity_[0-9a-f]{13}\b/', '/\b[0-9a-f]{10}\b/', '/\b[0-9a-f]{32,64}\b/', '/\d+(\.\d+)? ?(ms|seconds)/', '/\b1[78]\d{8}\b/', '/\d\d?:\d\d(:\d\d)?/' ), '#', $html );
};
$record = static function () use ( $key, $tagged, $plain, $parent, $variations, $normalize ): array {
	$seen  = array();
	$carts = array( 'plain' => array( $plain ), 'tagged' => array( $tagged ), 'mixed' => array( $plain, $tagged, $variations[1] ) );
	foreach ( array( $tagged, $plain, $parent ) as $product ) {
		$page = ( new Shopper() )->get( get_permalink( $product->get_id() ) )['body'];
		// Below the product are other products, at random.
		$seen[ "page of {$product->get_name()}" ] = $normalize( strstr( $page, 'data-block-name="woocommerce/product-template"', true ) ?: $page );
	}
	foreach ( $carts as $name => $items ) {
		foreach ( array( 'classic', 'blocks' ) as $path ) {
			$shopper = new Shopper();
			foreach ( $items as $item ) {
				$shopper->add( $item, 2 );
			}
			$seen[ "$path $name cart data" ]     = $normalize( wp_json_encode( $shopper->cart() ) );
			$seen[ "$path $name cart page" ]     = $normalize( $shopper->get( 'classic' === $path ? '/classic-cart/' : '/cart/' )['body'] );
			$seen[ "$path $name checkout page" ] = $normalize( $shopper->get( 'classic' === $path ? '/classic-checkout/' : '/checkout/' )['body'] );
			reset_mail();
			$order = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
			$mail  = implode( "\n", array_map( static fn( array $mail ): string => "{$mail['subject']}\n{$mail['message']}", mails() ) );

			$seen[ "$path $name confirmation" ] = $normalize( $shopper->get( $order->get_checkout_order_received_url() )['body'], $order );
			$seen[ "$path $name mail" ]         = $normalize( $mail, $order );
			$seen[ "$path $name lines" ]        = line_meta( $order );
			$seen[ "$path $name flag" ]         = $order->get_meta( '_cwcc_has_made_to_order' );
			$seen[ "$path $name stock" ]        = array( reload_product( $plain )->get_stock_quantity(), reload_product( $tagged )->get_stock_quantity() );
			rest_api( $key, 'PUT', "orders/{$order->get_id()}", array( 'status' => 'cancelled' ) );
			$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
			$seen[ "$path $name notes and stock when cancelled" ] = array( $notes, reload_product( $plain )->get_stock_quantity(), reload_product( $tagged )->get_stock_quantity() );
		}
	}
	return $seen;
};

$now     = $record();
$plugins = get_option( 'active_plugins' );
update_option( 'active_plugins', str_replace( 'casoware-craftclock/', 'craftclock-1.0.0/', $plugins ) );
try {
	$before = $record();
} finally {
	update_option( 'active_plugins', $plugins );
}
check( 'the release was active', true, count( $before ) === count( $now ) && str_contains( $before['classic tagged cart page'], 'cwcc-order-notice' ) );
// The one exception: that release said "50 in stock" for an item that is made to order.
$stock_text = '#<p class="stock in-stock">[^<]*</p>|&quot;availability_html&quot;:.*?(?=,&quot;backorders_allowed)#';
foreach ( array( $tagged, $parent ) as $product ) {
	$page = "page of {$product->get_name()}";
	check( "$page: made to order", array( false, true ), array( str_contains( $before[ $page ], 'Made to Order' ), (bool) preg_match( '#stock in-stock[^<]*Made to Order|stock in-stock.{0,20}&gt;Made to Order#', $now[ $page ] ) ) );
	$before[ $page ] = preg_replace( $stock_text, '', $before[ $page ] );
	$now[ $page ]    = preg_replace( $stock_text, '', $now[ $page ] );
}
foreach ( $now as $name => $value ) {
	if ( is_string( $value ) && $value !== $before[ $name ] ) {
		// Name the lines that differ, not two whole pages.
		$lines = array( explode( "\n", $before[ $name ] ), explode( "\n", $value ) );
		check( $name, array_values( array_diff( ...$lines ) ), array_values( array_diff( $lines[1], $lines[0] ) ) );
	} else {
		check( $name, $before[ $name ], $value );
	}
}
