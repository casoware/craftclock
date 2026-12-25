<?php
/**
 * Product page text that follows the chosen quantity.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Product_Page {
	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// Classic forms and the Add to Cart blocks all run this.
		add_action( 'woocommerce_before_add_to_cart_form', array( __CLASS__, 'enqueue_script' ) );
	}

	/**
	 * Load the script when the product, or one of its variations or grouped products, has ready units and can be made to order as well.
	 */
	public static function enqueue_script(): void {
		global $product;

		$items = array();
		foreach ( $product instanceof \WC_Product ? array( $product->get_id(), ...$product->get_children() ) : array() as $id ) {
			$item = Stock::has_bucket_meta( $id ) ? wc_get_product( $id ) : null;
			if ( ! $item || ! Stock::is_bucket( $item ) || Stock::get_made_to_order_quantity( $item ) < 1 ) {
				continue;
			}
			$ready = Stock::get_free_quantities( $item, Stock::get_own_order_id() )['ready'];
			if ( $ready > 0 ) {
				$items[ $id ] = array(
					'ready' => $ready,
					'text'  => trim( Settings::get_product_text( 'made_to_order_text' ) . "\n" . Settings::get_product_text( 'limited_text', $ready ) ),
				);
			}
		}

		if ( $items ) {
			wp_enqueue_script( 'cwcc-product', CWCC_URL . 'assets/js/product.js', array(), CWCC_VERSION, true );
			wp_add_inline_script( 'cwcc-product', 'window.cwccProducts = Object.assign( window.cwccProducts || {}, ' . wp_json_encode( $items, JSON_HEX_TAG | JSON_HEX_AMP ) . ' );', 'before' );
		}
	}
}
