<?php
/**
 * Product page: what an item and each of its variations is, text that follows the chosen quantity, and the status in the
 * variation dropdown.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Product_Page {
	/** Items of the products on this page, by product ID. The dropdowns, the banner and the script all ask for them. */
	private static array $items = array();

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// Classic forms and the Add to Cart blocks all run this.
		add_action( 'woocommerce_before_add_to_cart_form', array( __CLASS__, 'enqueue_quantity_data' ) );
		add_filter( 'woocommerce_dropdown_variation_attribute_options_html', array( __CLASS__, 'add_status_to_options' ), 20, 2 );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'forget_items' ) );
	}

	/**
	 * What a product is when a shopper chooses one unit. A variable product has an item for each variation. Those that
	 * cannot be chosen, or have no price, are left out.
	 *
	 * @return array<int, array{state: string, keeps_line: bool, status: string, ready?: int|float, beyond?: string, note?: string}>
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

		$items    = array();
		$alike    = array();
		$has_pool = Stock::is_pool( $product );
		foreach ( $ids as $id ) {
			$meta = static fn( string $key ): string => (string) get_post_meta( $id, $key, true );
			$mode = $meta( Stock::MODE_META );
			// Here the variation's own numbers matter.
			$is_counted = 'buckets' === $mode || ( 'yes' === $meta( '_manage_stock' ) && ( 'no' !== $meta( '_backorders' ) || ( $has_pool && $meta( '_stock' ) > 0 ) ) );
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
	 * @return array{state: string, keeps_line: bool, status: string, ready?: int|float, beyond?: string, note?: string}|null
	 *         The state: "in_stock", "made_to_order", "backorder" or "out_of_stock"; whether the stock text says something that
	 *         only it says; and the state in a few words. With "ready", more units than that are in the state "beyond", and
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
			'status'     => match ( $state ) {
				'in_stock'      => Plugin::get_in_stock_value(),
				'made_to_order' => (string) Settings::get( 'made_to_order_label' ),
				// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- The words of the stock text.
				'backorder'     => $notifies ? __( 'Available on backorder', 'woocommerce' ) : '',
				default         => __( 'Out of stock', 'woocommerce' ),
				// phpcs:enable WordPress.WP.I18n.TextDomainMismatch
			},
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

	/**
	 * Say in the variation dropdown what each choice is. Only the text of the options changes, and only in this dropdown: the
	 * names in the cart, in orders and in emails come from elsewhere.
	 *
	 * @param string $html Dropdown.
	 * @param array  $args Arguments of wc_dropdown_variation_attribute_options().
	 * @return string
	 */
	public static function add_status_to_options( $html, $args ) {
		$product = $args['product'] ?? null;
		if ( ! $product instanceof \WC_Product_Variable || ( is_admin() && ! wp_doing_ajax() ) || ! Settings::get( 'option_status' ) ) {
			return $html;
		}
		list( $attribute, $statuses ) = self::get_option_statuses( $product );
		if ( ! $statuses || sanitize_title( (string) $args['attribute'] ) !== sanitize_title( $attribute ) ) {
			return $html;
		}

		$tags   = new \WP_HTML_Tag_Processor( $html );
		$status = '';
		while ( $tags->next_token() ) {
			if ( '#text' === $tags->get_token_type() ) {
				if ( '' !== $status ) {
					$tags->set_modifiable_text( $tags->get_modifiable_text() . ' · ' . $status );
				}
				$status = '';
			} else {
				$value  = 'OPTION' === $tags->get_tag() && ! $tags->is_tag_closer() ? $tags->get_attribute( 'value' ) : null;
				$status = is_string( $value ) ? $statuses[ $value ] ?? '' : '';
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * The first attribute whose choice alone tells what an item is, and the status of each of its options. A variation for any
	 * value of the attribute counts for every option.
	 *
	 * @return array{0: string, 1: array<string, string>} No options when there is no such attribute, or all variations are the same.
	 */
	private static function get_option_statuses( \WC_Product_Variable $product ): array {
		$statuses = array_map( static fn( array $item ): string => $item['status'], self::get_items( $product ) );
		if ( count( array_unique( $statuses ) ) < 2 ) {
			return array( '', array() );
		}

		$chosen = array_map( 'wc_get_product_variation_attributes', array_combine( array_keys( $statuses ), array_keys( $statuses ) ) );
		foreach ( $product->get_variation_attributes() as $attribute => $options ) {
			$found = array();
			foreach ( $statuses as $id => $status ) {
				$value = $chosen[ $id ][ 'attribute_' . sanitize_title( $attribute ) ] ?? '';
				foreach ( '' === $value ? $options : array( $value ) as $option ) {
					$found[ $option ][] = $status;
				}
			}
			$found = array_map( 'array_unique', $found );
			if ( 1 === max( array_map( 'count', $found ) ?: array( 0 ) ) ) {
				return array( (string) $attribute, array_map( 'current', $found ) );
			}
		}
		return array( '', array() );
	}
}
