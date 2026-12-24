<?php
/**
 * Cart, checkout, order, email and Store API behavior.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private const ORDER_FLAG_META        = '_cwcc_has_made_to_order';
	private const ITEM_META_AVAILABILITY = 'Availability';
	private const ITEM_META_LEAD_TIME    = 'Production Lead Time';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'add_cart_item_data' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'snapshot_order_line_item' ), 20, 4 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'snapshot_classic_order' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'snapshot_store_api_order' ), 20, 1 );

		// Classic Cart/Checkout notice fallbacks. Blocks use Store API extension data and SlotFill.
		add_action( 'woocommerce_before_cart_totals', array( __CLASS__, 'render_classic_cart_notice' ), 20 );
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'render_classic_checkout_notice' ), 20 );

		// Customer, admin, and email order presentation.
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'render_order_notice' ), 20, 1 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_admin_order_notice' ), 20, 1 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'render_email_notice' ), 20, 4 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_order_item_meta_from_admin' ), 20, 1 );

		// Store API data used by Cart/Checkout Blocks.
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api_data' ) );
		add_action( 'woocommerce_blocks_cart_block_registration', array( __CLASS__, 'register_blocks_integration' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( __CLASS__, 'register_blocks_integration' ) );

		add_shortcode( 'cwcc_lead_time', array( __CLASS__, 'lead_time_shortcode' ) );
	}

	/**
	 * Add compact availability information to cart/checkout line-item data.
	 *
	 * @param array $item_data Existing item data.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public static function add_cart_item_data( array $item_data, array $cart_item ): array {
		$info = self::get_product_info_from_cart_item( $cart_item );

		if ( null === $info ) {
			return $item_data;
		}

		if ( $info['made_to_order'] ) {
			if ( '' !== $info['lead_time'] ) {
				$item_data[] = array(
					'key'   => $info['made_to_order_label'],
					'value' => $info['lead_time'],
				);
			} else {
				$item_data[] = array(
					'key'   => (string) Settings::get( 'availability_label', __( 'Availability', 'casoware-craftclock' ) ),
					'value' => $info['made_to_order_label'],
				);
			}
			return $item_data;
		}

		if ( (bool) Settings::get( 'show_in_stock', true ) ) {
			$item_data[] = array(
				'key'   => (string) Settings::get( 'availability_label', __( 'Availability', 'casoware-craftclock' ) ),
				'value' => $info['availability'],
			);
		}

		return $item_data;
	}

	/**
	 * Snapshot availability and lead-time metadata onto each new order line.
	 *
	 * @param \WC_Order_Item_Product $item Order line item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values Cart item values.
	 * @param \WC_Order              $order Order object.
	 */
	public static function snapshot_order_line_item( $item, $cart_item_key, $values, $order ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$info = self::get_product_info_from_cart_item( is_array( $values ) ? $values : array() );

		if ( null === $info || ! is_object( $item ) || ! is_callable( array( $item, 'add_meta_data' ) ) ) {
			return;
		}

		$item->add_meta_data( self::ITEM_META_AVAILABILITY, $info['availability'], true );

		if ( $info['made_to_order'] && '' !== $info['lead_time'] ) {
			$item->add_meta_data( self::ITEM_META_LEAD_TIME, $info['lead_time'], true );
		}
	}

	/**
	 * Snapshot the whole-order made-to-order flag for classic checkout.
	 *
	 * @param \WC_Order $order Order object.
	 * @param array    $data Checkout data.
	 */
	public static function snapshot_classic_order( $order, $data ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'update_meta_data' ) ) ) {
			return;
		}

		$order->update_meta_data( self::ORDER_FLAG_META, self::cart_has_made_to_order() ? 'yes' : 'no' );
	}

	/**
	 * Snapshot Block Checkout data against the real Store API order.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public static function snapshot_store_api_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$has_made_to_order = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();
			$info    = self::get_product_info( $product );

			if ( null === $info ) {
				continue;
			}

			$item->update_meta_data( self::ITEM_META_AVAILABILITY, $info['availability'] );

			if ( $info['made_to_order'] ) {
				$has_made_to_order = true;
				if ( '' !== $info['lead_time'] ) {
					$item->update_meta_data( self::ITEM_META_LEAD_TIME, $info['lead_time'] );
				} else {
					$item->delete_meta_data( self::ITEM_META_LEAD_TIME );
				}
			} else {
				$item->delete_meta_data( self::ITEM_META_LEAD_TIME );
			}

			$item->save();
		}

		$order->update_meta_data( self::ORDER_FLAG_META, $has_made_to_order ? 'yes' : 'no' );
		$order->save_meta_data();
	}

	/**
	 * Render classic Cart order-level notice.
	 */
	public static function render_classic_cart_notice(): void {
		if ( ! self::cart_has_made_to_order() ) {
			return;
		}

		echo wp_kses_post( self::get_notice_html( 'cart', self::get_lead_time() ) );
	}

	/**
	 * Render classic Checkout order-level notice.
	 */
	public static function render_classic_checkout_notice(): void {
		if ( ! self::cart_has_made_to_order() ) {
			return;
		}

		echo wp_kses_post( self::get_notice_html( 'checkout', self::get_lead_time() ) );
	}

	/**
	 * Register cart extension data in the Store API.
	 */
	public static function register_store_api_data(): void {
		if (
			! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ||
			! class_exists( '\Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema' )
		) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => 'casoware-craftclock',
				'data_callback'   => array( __CLASS__, 'get_store_api_cart_data' ),
				'schema_callback' => array( __CLASS__, 'get_store_api_cart_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Store API cart extension data.
	 *
	 * @return array
	 */
	public static function get_store_api_cart_data(): array {
		$lead_time = self::get_lead_time();
		$data      = array(
			'has_made_to_order' => self::cart_has_made_to_order(),
		);

		foreach ( array( 'cart', 'checkout' ) as $area ) {
			$config = Settings::get_area_config( $area, $lead_time );
			$prefix = $area . '_';

			$data[ $prefix . 'enabled' ] = (bool) $config['enabled'];
			$data[ $prefix . 'title' ]   = (string) $config['title'];
			$data[ $prefix . 'text' ]    = (string) $config['text'];

			foreach ( $config['style'] as $style_key => $style_value ) {
				$data[ $prefix . $style_key ] = $style_value;
			}
		}

		return $data;
	}

	/**
	 * Store API extension schema.
	 *
	 * @return array
	 */
	public static function get_store_api_cart_schema(): array {
		$schema = array(
			'has_made_to_order' => array(
				'description' => __( 'Whether the cart contains at least one made-to-order product.', 'casoware-craftclock' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
		);

		foreach ( array( 'cart', 'checkout' ) as $area ) {
			$prefix = $area . '_';
			$schema[ $prefix . 'enabled' ] = self::schema_field( 'boolean' );
			$schema[ $prefix . 'title' ]   = self::schema_field( 'string' );
			$schema[ $prefix . 'text' ]    = self::schema_field( 'string' );

			foreach ( array( 'background_color', 'accent_color', 'text_color' ) as $key ) {
				$schema[ $prefix . $key ] = self::schema_field( 'string' );
			}

			foreach ( array( 'accent_width', 'border_radius', 'padding_vertical', 'padding_horizontal', 'margin_top', 'margin_bottom' ) as $key ) {
				$schema[ $prefix . $key ] = self::schema_field( 'integer' );
			}

			foreach ( array( 'font_size', 'line_height' ) as $key ) {
				$schema[ $prefix . $key ] = self::schema_field( 'number' );
			}
		}

		return $schema;
	}

	/**
	 * Register the frontend Blocks integration.
	 *
	 * @param object $integration_registry Integration registry.
	 */
	public static function register_blocks_integration( $integration_registry ): void {
		if ( ! interface_exists( '\Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
			return;
		}

		if ( is_callable( array( $integration_registry, 'register' ) ) ) {
			$integration_registry->register( new Blocks_Integration() );
		}
	}

	/**
	 * Render customer order details / confirmation notice.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public static function render_order_notice( $order ): void {
		if ( ! self::order_has_made_to_order( $order ) ) {
			return;
		}

		echo wp_kses_post( self::get_notice_html( 'order', self::get_order_lead_time( $order ) ) );
	}

	/**
	 * Render compact admin order summary.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public static function render_admin_order_notice( $order ): void {
		if (
			! self::order_has_made_to_order( $order ) ||
			! (bool) Settings::get( 'admin_summary_enabled', true )
		) {
			return;
		}

		$text = Settings::get_admin_summary_text( self::get_order_lead_time( $order ) );
		if ( '' === $text ) {
			return;
		}

		echo '<p class="cwcc-admin-order-summary" style="margin:12px 0 0;"><strong>' . esc_html( $text ) . '</strong></p>';
	}

	/**
	 * Hide plugin-owned line-item metadata from the admin order table only.
	 *
	 * @param array $hidden_meta Existing hidden keys.
	 * @return array
	 */
	public static function hide_order_item_meta_from_admin( array $hidden_meta ): array {
		$hidden_meta[] = self::ITEM_META_AVAILABILITY;
		$hidden_meta[] = self::ITEM_META_LEAD_TIME;
		return array_values( array_unique( $hidden_meta ) );
	}

	/**
	 * Render WooCommerce email notice.
	 *
	 * @param \WC_Order $order Order object.
	 * @param bool     $sent_to_admin Whether email is admin-facing.
	 * @param bool     $plain_text Plain-text email.
	 * @param object   $email Email object.
	 */
	public static function render_email_notice( $order, $sent_to_admin, $plain_text, $email ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! self::order_has_made_to_order( $order ) ) {
			return;
		}

		$config = Settings::get_area_config( 'email', self::get_order_lead_time( $order ) );
		if ( ! $config['enabled'] ) {
			return;
		}

		if ( $plain_text ) {
			if ( '' !== $config['title'] ) {
				echo "\n" . esc_html( $config['title'] ) . "\n";
			}
			if ( '' !== $config['text'] ) {
				echo esc_html( $config['text'] ) . "\n";
			}
			return;
		}

		echo wp_kses_post( self::notice_html_from_config( $config ) );
	}

	/**
	 * Shortcode for displaying the configured current lead time elsewhere.
	 *
	 * @return string
	 */
	public static function lead_time_shortcode(): string {
		return esc_html( self::get_lead_time() );
	}

	/**
	 * Resolve product info from a cart item.
	 *
	 * @param array $cart_item Cart item.
	 * @return array|null
	 */
	private static function get_product_info_from_cart_item( array $cart_item ): ?array {
		$product = isset( $cart_item['data'] ) && $cart_item['data'] instanceof \WC_Product
			? $cart_item['data']
			: null;

		if ( ! $product ) {
			$product_id = ! empty( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : absint( $cart_item['product_id'] ?? 0 );
			$product    = $product_id ? wc_get_product( $product_id ) : null;
		}

		return self::get_product_info( $product );
	}

	/**
	 * Resolve availability and lead-time information for a product.
	 * Variations inherit the configured product tag from their parent product.
	 *
	 * @param \WC_Product|false|null $product Product object.
	 * @return array|null
	 */
	private static function get_product_info( $product ): ?array {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		$tag_product_id      = self::get_tag_product_id( $product );
		$tag_slug            = (string) Settings::get( 'tag_slug', 'made-to-order' );
		$made_to_order       = '' !== $tag_slug && has_term( $tag_slug, 'product_tag', $tag_product_id );
		$made_to_order_label = (string) Settings::get( 'made_to_order_label', __( 'Made to Order', 'casoware-craftclock' ) );
		$in_stock_value      = (string) Settings::get( 'in_stock_value', __( 'In Stock', 'casoware-craftclock' ) );

		return array(
			'made_to_order'       => $made_to_order,
			'made_to_order_label' => $made_to_order_label,
			'availability'        => $made_to_order ? $made_to_order_label : $in_stock_value,
			'lead_time'           => $made_to_order ? self::get_lead_time() : '',
		);
	}

	/**
	 * Product ID whose tags should be checked. Variations use their parent.
	 *
	 * @param \WC_Product $product Product object.
	 * @return int
	 */
	private static function get_tag_product_id( \WC_Product $product ): int {
		$parent_id = $product->get_parent_id();
		return $parent_id > 0 ? $parent_id : $product->get_id();
	}

	/**
	 * Current configured production lead time.
	 *
	 * @return string
	 */
	private static function get_lead_time(): string {
		return trim( (string) Settings::get( 'lead_time', '' ) );
	}

	/**
	 * Whether the current cart contains made-to-order items.
	 */
	private static function cart_has_made_to_order(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$info = self::get_product_info_from_cart_item( $cart_item );
			if ( null !== $info && $info['made_to_order'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a persisted order was snapshotted as made to order.
	 *
	 * @param \WC_Order|mixed $order Order object.
	 */
	private static function order_has_made_to_order( $order ): bool {
		return $order instanceof \WC_Order && 'yes' === $order->get_meta( self::ORDER_FLAG_META, true );
	}

	/**
	 * Read the historical snapshotted lead time from an order.
	 *
	 * @param \WC_Order|mixed $order Order object.
	 * @return string
	 */
	private static function get_order_lead_time( $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$lead_time = trim( (string) $item->get_meta( self::ITEM_META_LEAD_TIME, true ) );
			if ( '' !== $lead_time ) {
				return $lead_time;
			}
		}

		return '';
	}

	/**
	 * Build notice HTML for an area.
	 */
	private static function get_notice_html( string $area, string $lead_time ): string {
		$config = Settings::get_area_config( $area, $lead_time );
		return $config['enabled'] ? self::notice_html_from_config( $config ) : '';
	}

	/**
	 * Build notice HTML from resolved configuration.
	 */
	private static function notice_html_from_config( array $config ): string {
		$style      = isset( $config['style'] ) && is_array( $config['style'] ) ? $config['style'] : array();
		$style_attr = self::style_attribute( $style );
		$title      = (string) ( $config['title'] ?? '' );
		$text       = (string) ( $config['text'] ?? '' );

		if ( '' === $title && '' === $text ) {
			return '';
		}

		$html = '<div class="cwcc-order-notice" role="note" style="' . esc_attr( $style_attr ) . '">';
		if ( '' !== $title ) {
			$html .= '<strong style="display:block;margin-bottom:6px;">' . esc_html( $title ) . '</strong>';
		}
		if ( '' !== $text ) {
			$html .= '<p style="margin:0;">' . nl2br( esc_html( $text ) ) . '</p>';
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * Convert sanitized style settings into safe inline CSS.
	 */
	private static function style_attribute( array $style ): string {
		$background = sanitize_hex_color( (string) ( $style['background_color'] ?? '#eef5e4' ) ) ?: '#eef5e4';
		$accent     = sanitize_hex_color( (string) ( $style['accent_color'] ?? '#7bb861' ) ) ?: '#7bb861';
		$text       = sanitize_hex_color( (string) ( $style['text_color'] ?? '#000000' ) ) ?: '#000000';

		return sprintf(
			'box-sizing:border-box;background:%1$s;border-left:%2$dpx solid %3$s;border-radius:%4$dpx;color:%5$s;font-size:%6$sem;line-height:%7$s;margin:%8$dpx 0 %9$dpx;padding:%10$dpx %11$dpx;',
			$background,
			(int) ( $style['accent_width'] ?? 5 ),
			$accent,
			(int) ( $style['border_radius'] ?? 0 ),
			$text,
			(float) ( $style['font_size'] ?? 0.95 ),
			(float) ( $style['line_height'] ?? 1.45 ),
			(int) ( $style['margin_top'] ?? 12 ),
			(int) ( $style['margin_bottom'] ?? 0 ),
			(int) ( $style['padding_vertical'] ?? 14 ),
			(int) ( $style['padding_horizontal'] ?? 18 )
		);
	}

	/**
	 * Small helper for Store API schema fields.
	 */
	private static function schema_field( string $type ): array {
		return array(
			'description' => __( 'Made-to-order notice configuration.', 'casoware-craftclock' ),
			'type'        => $type,
			'readonly'    => true,
		);
	}
}
