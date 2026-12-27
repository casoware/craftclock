<?php
/**
 * Product page: what an item and each of its variations is, and text that follows the chosen quantity.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Product_Page {
	/** Items of the products on this page, by product ID. The banner and the script both ask for them. */
	private static array $items = array();

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// Classic forms and the Add to Cart blocks all run this.
		add_action( 'woocommerce_before_add_to_cart_form', array( __CLASS__, 'enqueue_quantity_data' ) );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'forget_items' ) );
	}

	/**
	 * What a product is when a shopper chooses one unit. A variable product has an item for each variation. Those that
	 * cannot be chosen, or have no price, are left out.
	 *
	 * @return array<int, array{state: string, keeps_line: bool, ready?: int|float, beyond?: string, note?: string}>
	 *         See get_item().
	 */
	public static function get_items( \WC_Product $product ): array {
		return self::$items[ $product->get_id() ] ??= $product instanceof \WC_Product_Variable
			? self::get_variation_items( $product )
			: array_filter( array( $product->get_id() => self::get_item( $product ) ) );
	}

	/**
	 * After a product was saved in this request.
	 */
	public static function forget_items(): void {
		self::$items = array();
	}

	/**
	 * Most of 200 variations are alike. One object answers for all with the same settings, which are in the meta cache, so
	 * that every answer comes from the functions that also decide about the stock text, the cart and orders.
	 */
	private static function get_variation_items( \WC_Product_Variable $product ): array {
		$ids = $product->get_children();
		_prime_post_caches( $ids, false );

		$items = array();
		$alike = array();
		foreach ( $ids as $id ) {
			$meta = static fn( string $key ): string => (string) get_post_meta( $id, $key, true );
			$mode = $meta( Stock::MODE_META );
			// Here the variation's own numbers matter.
			$is_counted = 'buckets' === $mode || ( 'yes' === $meta( '_manage_stock' ) && 'no' !== $meta( '_backorders' ) );
			$key        = $is_counted ? $id : implode( '|', array( $mode, $meta( '_stock_status' ), $meta( '_manage_stock' ), get_post_status( $id ), '' === $meta( '_price' ) ? '' : 'price' ) );
			if ( ! array_key_exists( $key, $alike ) ) {
				$variation     = wc_get_product( $id );
				$alike[ $key ] = $variation ? self::get_item( $variation ) : null;
			}
			if ( $alike[ $key ] ) {
				$items[ $id ] = $alike[ $key ];
			}
		}
		return $items;
	}

	/**
	 * What a simple product or a variation is when a shopper chooses one unit.
	 *
	 * @return array{state: string, keeps_line: bool, ready?: int|float, beyond?: string, note?: string}|null
	 *         The state: "in_stock", "made_to_order", "backorder" or "out_of_stock"; and whether the stock text says something that
	 *         only it says. With "ready", more units than that are in the state "beyond", and
	 *         "note" says why. Null when it cannot be bought for another reason than its stock.
	 */
	public static function get_item( \WC_Product $product ): ?array {
		if ( ! $product->is_purchasable() ) {
			return null;
		}

		$state        = 'ready_to_ship' === Stock::get_state( $product ) ? 'in_stock' : Stock::get_state( $product );
		$is_backorder = $product->is_on_backorder( 1 );
		$beyond       = array();
		if ( 'in_stock' === $state && $is_backorder ) {
			$state = 'backorder';
		} elseif ( 'in_stock' === $state && Stock::is_bucket( $product ) && Stock::get_made_to_order_quantity( $product ) > 0 ) {
			$ready  = Stock::get_free_quantities( $product, Stock::get_own_order_id() )['ready'];
			$state  = $ready > 0 ? $state : 'made_to_order';
			$beyond = $ready > 0 ? array( $ready, 'made_to_order', Settings::get_product_text( 'limited_text', $ready ) ) : array();
		} elseif ( 'in_stock' === $state && $product->managing_stock() && $product->backorders_allowed() ) {
			$beyond = array( $product->get_stock_quantity(), 'backorder', '' );
		}

		$mode     = Stock::get_mode( $product );
		$notifies = $is_backorder && ! $product->managing_stock() || $product->backorders_require_notification();
		$item     = array(
			'state'      => $state,
			// Items with a mode usually have a text of this plugin instead of WooCommerce's, which mentions backorders.
			'keeps_line' => 'out_of_stock' === $state || ( $notifies && ( '' === $mode || ( 'ready' === $mode && '' === Settings::get( 'ready_text' ) ) ) ),
		);
		return $beyond ? $item + array_combine( array( 'ready', 'beyond', 'note' ), $beyond ) : $item;
	}

	/**
	 * Load the script when the product, or one of its variations or grouped products, has ready units and can be made to order as well.
	 */
	public static function enqueue_quantity_data(): void {
		global $product;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$items = array();
		if ( $product->is_type( 'grouped' ) ) {
			foreach ( array_filter( $product->get_children(), array( Stock::class, 'has_bucket_meta' ) ) as $id ) {
				$child        = wc_get_product( $id );
				$items[ $id ] = $child ? self::get_item( $child ) : null;
			}
		} else {
			$items = self::get_items( $product );
		}

		$data = array();
		foreach ( $items as $id => $item ) {
			if ( 'made_to_order' === ( $item['beyond'] ?? '' ) ) {
				$data[ $id ] = array(
					'ready' => $item['ready'],
					'text'  => trim( Settings::get_product_text( 'made_to_order_text' ) . "\n" . $item['note'] ),
				);
			}
		}
		if ( $data ) {
			self::enqueue_script( 'cwccProducts', $data );
		}
	}

	/**
	 * Load the script of the product page with data for it.
	 *
	 * @param string $name Global variable: an object by ID.
	 * @param array  $data What to add to it.
	 */
	public static function enqueue_script( string $name, array $data ): void {
		wp_enqueue_script( 'cwcc-product', CWCC_URL . 'assets/js/product.js', array(), CWCC_VERSION, true );
		wp_add_inline_script( 'cwcc-product', "window.$name = Object.assign( window.$name || {}, " . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ' );', 'before' );
	}
}
