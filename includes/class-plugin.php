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
	private const ORDER_LABEL_META       = '_cwcc_made_to_order_label';
	private const ITEM_META_AVAILABILITY = 'Availability';
	private const ITEM_META_LEAD_TIME    = 'Production Lead Time';

	/** Cart data and checkout field: see get_cart_units(). The classic form puts "cwcc_" in front. */
	const UNITS_FIELD     = 'made_to_order_units';
	const LEAD_TIME_FIELD = 'lead_time';

	/** Keys of the text on an order line: availability and lead time. Pages, exports and other programs read it. */
	const LINE_TEXT_META = array( self::ITEM_META_AVAILABILITY, self::ITEM_META_LEAD_TIME );

	/**
	 * What the line itself was promised. Only on lines whose text says something else: a part whose row is not shown has no
	 * text, and the text of its main line can be about the part. An empty availability means that nothing was said about the line.
	 */
	const OWN_TEXT_META = array( '_cwcc_own_availability', '_cwcc_own_lead_time' );

	/** Order line whose details a page or an email prints right now. Null in all other uses of its data. */
	private static ?\WC_Order_Item $printed_item = null;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'add_cart_item_data' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'snapshot_order_line_item' ), 20, 4 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'snapshot_classic_order' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'snapshot_store_api_order' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'snapshot_store_api_order' ), 5, 2 );

		// The rows that belong together are known once the lines of an order have IDs. After Order_Stock has confirmed what the
		// order promises, before payment and before mail.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'store_order_texts' ), 12 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'store_order_texts' ), 2 );
		foreach ( array( 'processing', 'on-hold', 'completed' ) as $status ) {
			add_action( "woocommerce_order_status_$status", array( __CLASS__, 'store_paid_order_texts' ), 13, 3 );
		}

		// Classic Cart/Checkout notice fallbacks. Blocks use Store API extension data and SlotFill.
		add_action( 'woocommerce_before_cart_totals', array( __CLASS__, 'render_classic_cart_notice' ), 20 );
		add_action( 'woocommerce_review_order_after_cart_contents', array( __CLASS__, 'render_classic_units_field' ) );
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'render_classic_checkout_notice' ), 20 );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'refresh_classic_checkout_notice' ), 20 );

		// Every template for order pages, the pay page and emails runs these two around the details of a line. The REST API,
		// webhooks and the admin order screen do not.
		add_action( 'woocommerce_order_item_meta_start', array( __CLASS__, 'start_order_item' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_order_item_meta_end', array( __CLASS__, 'end_order_item' ), PHP_INT_MIN, 0 );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( __CLASS__, 'show_text_of_parts' ), 30, 2 );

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
	 * Rows that a row of the cart or of an order stands for: the row itself, then the parts that belong to it and that
	 * another plugin does not show. Only for texts. Every row keeps its own units and its own promise.
	 *
	 * @param array|\WC_Order_Item $row Cart item or order line.
	 * @return array Rows of the same kind, empty for a row that is not shown.
	 */
	public static function get_shown_rows( $row ): array {
		return self::find_shown_rows( $row ) ?? array( $row );
	}

	/**
	 * Whether another plugin can say which rows belong together.
	 */
	public static function can_find_shown_rows(): bool {
		return function_exists( 'cwchoice_shown_rows' );
	}

	/**
	 * @param array|\WC_Order_Item $row Cart item or order line.
	 * @return array|null See get_shown_rows(). Null when nothing says which rows belong together.
	 */
	private static function find_shown_rows( $row ): ?array {
		if ( ! self::can_find_shown_rows() || ! ( is_array( $row ) || $row instanceof \WC_Order_Item_Product ) ) {
			return null;
		}
		$rows = \cwchoice_shown_rows( $row );
		if ( ! is_array( $rows ) ) {
			return null;
		}

		// A list with anything but rows of this cart or order, or without the row itself in front, says nothing.
		$cart   = is_array( $row ) && WC()->cart ? WC()->cart->get_cart() : array();
		$result = array();
		foreach ( $rows as $other ) {
			if ( is_array( $row ) ) {
				$id    = is_array( $other ) && is_string( $other['key'] ?? null ) ? $other['key'] : '';
				$other = $cart[ $id ] ?? null;
			} else {
				$is_same_order = $other instanceof \WC_Order_Item_Product && $other->get_order_id() === $row->get_order_id();
				$id            = $is_same_order ? $other->get_id() : 0;
			}
			if ( ! $id || ! $other ) {
				return null;
			}
			$result[ $id ] = $other;
		}
		if ( ! $result ) {
			return array();
		}
		$own_id = is_array( $row ) ? $row['key'] ?? '' : $row->get_id();
		return array_key_first( $result ) === $own_id ? array_values( array( $own_id => $row ) + $result ) : null;
	}

	/**
	 * Add compact availability information to cart/checkout line-item data.
	 *
	 * @param array $item_data Existing item data.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public static function add_cart_item_data( array $item_data, array $cart_item ): array {
		$rows  = self::get_shown_rows( $cart_item );
		$infos = array_map( array( __CLASS__, 'get_product_info_from_cart_item' ), $rows );
		$info  = $infos[0] ?? null;

		if ( null === $info ) {
			return $item_data;
		}

		$has_made_part = (bool) array_filter( array_column( array_slice( $infos, 1 ), 'made_to_order' ) );
		$split         = $info['split'] ?? null;
		if ( ! $has_made_part && $split && $split['ready'] > 0 && $split['made_to_order'] > 0 ) {
			$item_data[] = array(
				'key'   => self::get_in_stock_value(),
				'value' => (string) $split['ready'],
			);
			$item_data[] = array(
				'key'   => $info['made_to_order_label'],
				'value' => $split['made_to_order'] . ( '' !== $info['lead_time'] ? ' (' . $info['lead_time'] . ')' : '' ),
			);
			return $item_data;
		}

		if ( $info['made_to_order'] || $has_made_part ) {
			$lead_time = self::get_lead_time();
			if ( '' !== $lead_time ) {
				$item_data[] = array(
					'key'   => $info['made_to_order_label'],
					'value' => $lead_time,
				);
			} else {
				$item_data[] = array(
					'key'   => (string) Settings::get( 'availability_label', __( 'Availability', 'casoware-craftclock' ) ),
					'value' => $info['made_to_order_label'],
				);
			}
			foreach ( self::get_row_notes( $rows, $infos ) as $note ) {
				$item_data[] = array(
					'key'   => __( 'Note', 'casoware-craftclock' ),
					'value' => $note,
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

		// Order_Stock decides about items with a mode once their stock is on hold.
		if ( null !== $info && $info['has_mode'] ) {
			return;
		}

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
	 * Whether the Checkout block is placing an order now. WooCommerce also updates the last unpaid order of a visitor from
	 * the cart, with the same action, when a page that has the block on it is only looked at. That includes the pay page.
	 *
	 * @param \WC_Order             $order   Order that the action is about.
	 * @param \WP_REST_Request|null $request Request of the action, when it has one.
	 */
	public static function is_checkout_attempt( \WC_Order $order, $request ): bool {
		if ( $order->has_status( 'checkout-draft' ) ) {
			return null === $request; // Nobody was told anything yet.
		}
		// Another attempt with an unpaid order. A request with an order ID in its address pays an order as it is.
		return self::is_checkout_request( $request );
	}

	/**
	 * Whether a request of the Checkout block places the cart as an order.
	 *
	 * @param \WP_REST_Request|null $request Request.
	 */
	public static function is_checkout_request( $request ): bool {
		return $request instanceof \WP_REST_Request && 'POST' === $request->get_method() && ! isset( $request->get_url_params()['id'] );
	}

	/**
	 * Snapshot Block Checkout data against the real Store API order.
	 *
	 * @param \WC_Order             $order   Order object.
	 * @param \WP_REST_Request|null $request Checkout request.
	 */
	public static function snapshot_store_api_order( $order, $request = null ): void {
		if ( ! $order instanceof \WC_Order || ! self::is_checkout_attempt( $order, $request ) ) {
			return;
		}

		$has_made_to_order = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			// WooCommerce keeps the lines of an earlier attempt with the same cart. This one can stop before store_order_texts().
			if ( $item->meta_exists( self::OWN_TEXT_META[0] ) ) {
				self::save_line_text( $item, self::get_own_text( $item ), self::get_own_text( $item ) );
			}

			$product = $item->get_product();
			$info    = self::get_product_info( $product );

			if ( null === $info || $info['has_mode'] ) {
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
		echo wp_kses_post( self::get_classic_checkout_notice() );
	}

	/**
	 * The form sends along what its order review shows. The fields are inside the table, so WooCommerce replaces all of it
	 * together. Browsers allow hidden fields between the rows.
	 */
	public static function render_classic_units_field(): void {
		$units = self::get_cart_units();
		if ( null !== $units ) {
			echo '<input type="hidden" name="cwcc_' . esc_attr( self::UNITS_FIELD ) . '" value="' . esc_attr( $units ) . '" />';
			echo '<input type="hidden" name="cwcc_' . esc_attr( self::LEAD_TIME_FIELD ) . '" value="' . esc_attr( self::get_lead_time_id() ) . '" />';
		}
	}

	/**
	 * The notice is outside of what WooCommerce reloads when the checkout page updates.
	 *
	 * @param array $fragments HTML by selector.
	 * @return array
	 */
	public static function refresh_classic_checkout_notice( $fragments ) {
		if ( Stock::is_used() ) {
			$fragments['.cwcc-checkout-notice'] = wp_kses_post( self::get_classic_checkout_notice() );
		}
		return $fragments;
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

		if ( Stock::is_supported() ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER,
					'namespace'       => 'casoware-craftclock',
					'schema_callback' => array( __CLASS__, 'get_store_api_checkout_schema' ),
					'schema_type'     => ARRAY_A,
				)
			);
		}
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
		$units     = self::get_cart_units();
		if ( null !== $units ) {
			$data[ self::UNITS_FIELD ]     = $units;
			$data[ self::LEAD_TIME_FIELD ] = self::get_lead_time_id();
		}

		foreach ( array( 'cart', 'checkout' ) as $area ) {
			$config = Settings::get_area_config( $area, $lead_time );
			$prefix = $area . '_';

			$data[ $prefix . 'enabled' ] = (bool) $config['enabled'];
			$data[ $prefix . 'title' ]   = (string) $config['title'];
			$data[ $prefix . 'text' ]    = self::with_mixed_text( (string) $config['text'] );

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
		if ( Stock::is_used() ) {
			$schema[ self::UNITS_FIELD ] = array(
				'description' => __( 'Made-to-order units in the cart: product or variation ID, colon, units, separated by commas. Empty when all units are ready to ship.', 'casoware-craftclock' ),
				'type'        => 'string',
				'readonly'    => true,
			);
			$schema[ self::LEAD_TIME_FIELD ] = array(
				'description' => __( 'Identifies the current production lead time. It changes when the lead time does.', 'casoware-craftclock' ),
				'type'        => 'string',
				'readonly'    => true,
			);
		}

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
	 * What the Checkout block sends along with an order.
	 *
	 * @return array
	 */
	public static function get_store_api_checkout_schema(): array {
		return array(
			self::UNITS_FIELD     => array(
				'description' => __( 'The value from the cart that the shopper saw when placing the order. The checkout stops with a message when more units have to be made to order by now.', 'casoware-craftclock' ),
				'type'        => array( 'string', 'null' ),
			),
			self::LEAD_TIME_FIELD => array(
				'description' => __( 'The value from the cart that the shopper saw when placing the order. The checkout stops with a message when units have to be made and take another time by now.', 'casoware-craftclock' ),
				'type'        => array( 'string', 'null' ),
			),
		);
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
		if ( ! self::is_flagged( $order ) ) {
			return;
		}

		echo wp_kses_post( self::get_notice_html( 'order', self::get_order_lead_time( $order ), self::get_order_label( $order ) ) );
	}

	/**
	 * Render compact admin order summary.
	 *
	 * @param \WC_Order $order Order object.
	 */
	public static function render_admin_order_notice( $order ): void {
		if (
			! self::is_flagged( $order ) ||
			! (bool) Settings::get( 'admin_summary_enabled', true )
		) {
			return;
		}

		$text = Settings::get_admin_summary_text( self::get_order_lead_time( $order ), self::get_order_label( $order ) );
		if ( '' === $text ) {
			return;
		}

		echo '<p class="cwcc-admin-order-summary" style="margin:12px 0 0;"><strong>' . esc_html( $text ) . '</strong></p>';
	}

	/**
	 * @param int            $item_id Order line ID.
	 * @param \WC_Order_Item $item    Order line whose details are printed next.
	 */
	public static function start_order_item( $item_id, $item = null ): void {
		self::$printed_item = $item instanceof \WC_Order_Item ? $item : null;
	}

	/**
	 * The details of the order line are printed.
	 */
	public static function end_order_item(): void {
		self::$printed_item = null;
	}

	/**
	 * On order pages and in emails, a line also speaks for its parts that are not shown, and these have no text. That is
	 * stored so, see store_order_texts(), but not in older orders.
	 *
	 * @param array          $meta Meta to display by meta ID: objects with a "key".
	 * @param \WC_Order_Item $item Order line.
	 * @return array
	 */
	public static function show_text_of_parts( $meta, $item ) {
		if ( null === self::$printed_item || $item !== self::$printed_item ) {
			return $meta;
		}
		$is_text = static fn( $entry ): bool => in_array( $entry->key, self::LINE_TEXT_META, true );
		$rows    = self::get_shown_rows( $item );
		$text    = $rows ? self::get_text_of_parts( $rows ) : array();
		if ( null === $text ) {
			return $meta;
		}
		$text = array_filter( $text ? array_combine( self::LINE_TEXT_META, $text ) : array(), 'strlen' );
		if ( array_column( array_filter( $meta, $is_text ), 'value', 'key' ) === $text ) {
			return $meta;
		}

		$texts = array();
		foreach ( $text as $key => $value ) {
			$entry = new \WC_Meta_Data( compact( 'key', 'value' ) );
			/* These filters are documented in WooCommerce: includes/class-wc-order-item.php */
			$texts[ $key ] = (object) array(
				'key'           => $key,
				'value'         => $value,
				'display_key'   => apply_filters( 'woocommerce_order_item_display_meta_key', $key, $entry, $item ),
				'display_value' => wpautop( make_clickable( apply_filters( 'woocommerce_order_item_display_meta_value', wp_kses_post( $value ), $entry, $item ) ) ),
			);
		}
		$result = array();
		foreach ( $meta as $id => $entry ) {
			$result += $is_text( $entry ) ? $texts : array( $id => $entry );
		}
		return $result + $texts;
	}

	/**
	 * What a line says when one of its parts that are not shown was promised as made to order: all of it is made to order.
	 *
	 * @param \WC_Order_Item[] $rows The line, then its parts, see get_shown_rows().
	 * @return string[]|null Availability and lead time. Null when the line says what it was promised itself.
	 */
	private static function get_text_of_parts( array $rows ): ?array {
		// The line itself is the first of the rows, so its own text comes before that of a part.
		$made      = array_filter( $rows, array( __CLASS__, 'is_line_promised_made_to_order' ) );
		$has_ready = static fn( $row ): bool => ! empty( Order_Stock::get_promise( $row )['ready'] );
		if ( ! array_diff_key( $made, array( 0 => 0 ) ) || ( isset( $made[0] ) && ! $has_ready( $rows[0] ) ) ) {
			return null;
		}
		$first = reset( $made );
		$text  = self::get_own_text( $first );
		if ( $has_ready( $first ) ) {
			$order   = $rows[0]->get_order();
			$text[0] = ( $order instanceof \WC_Order ? self::get_order_label( $order ) : '' ) ?: (string) Settings::get( 'made_to_order_label' );
		}
		return $text;
	}

	/**
	 * Store the text of each line as a reader needs it who sees only the rows that are shown: a line speaks for its parts,
	 * and these have none. What each line was promised itself stays on it, see OWN_TEXT_META, and only that counts for its
	 * units. Can run any number of times. Only the lines' meta is saved, so nothing is decided about an edited line here.
	 *
	 * @param \WC_Order|mixed $order Order whose lines are saved.
	 */
	public static function store_order_texts( $order ): void {
		if ( ! $order instanceof \WC_Order || ! self::can_find_shown_rows() ) {
			return;
		}
		$items     = $order->get_items();
		$is_simple = static fn( $item ): bool => array( $item ) === self::get_shown_rows( $item ) && ! $item->meta_exists( self::OWN_TEXT_META[0] );
		if ( ! array_diff_key( $items, array_filter( $items, $is_simple ) ) ) {
			return;
		}
		try {
			Stock::locked(
				array( $order->get_id() ),
				static function () use ( $items ): void {
					// Another copy of the order can have changed the lines.
					array_walk( $items, static fn( $item ) => $item->read_meta_data( true ) );
					foreach ( $items as $item ) {
						$rows = self::find_shown_rows( $item );
						if ( null === $rows ) {
							continue;
						}
						$own  = self::get_own_text( $item );
						$rows = array_map( static fn( $row ) => $items[ $row->get_id() ] ?? $row, $rows );
						self::save_line_text( $item, $own, $rows ? self::get_text_of_parts( $rows ) ?? $own : array( '', '' ) );
					}
				}
			);
		} catch ( Busy ) {
			return; // Somebody else keeps the order. The lines still say what they were promised.
		}
	}

	/**
	 * An order is paid or active again. WooCommerce makes the lines of an unpaid order again when the shopper looks at a page
	 * with the Checkout block. This is also the copy of the order that the emails are about.
	 *
	 * @param int       $order_id   Order ID.
	 * @param \WC_Order $order      Order.
	 * @param array     $transition Change of the status.
	 */
	public static function store_paid_order_texts( $order_id, $order = null, $transition = array() ): void {
		if ( in_array( $transition['from'] ?? '', array( '', 'checkout-draft', 'pending', 'failed', 'cancelled' ), true ) ) {
			self::store_order_texts( $order );
		}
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
		array_push( $hidden_meta, ...self::OWN_TEXT_META );
		$hidden_meta[] = Order_Stock::READY_META;
		$hidden_meta[] = Order_Stock::MADE_TO_ORDER_META;
		$hidden_meta[] = Order_Stock::READY_TAKEN_META;
		$hidden_meta[] = Order_Stock::MADE_TO_ORDER_TAKEN_META;
		$hidden_meta[] = Order_Stock::PRODUCT_META;
		$hidden_meta[] = Order_Stock::POOL_META;
		$hidden_meta[] = Order_Stock::DUE_META;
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
		if ( ! self::is_flagged( $order ) ) {
			return;
		}

		$config = Settings::get_area_config( 'email', self::get_order_lead_time( $order ), self::get_order_label( $order ) );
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
	 * Split as text, such as "2 In Stock, 3 Made to Order".
	 *
	 * @param array  $split     Units: ready and made_to_order.
	 * @param string $lead_time Lead time to add in parentheses.
	 */
	public static function describe_split( array $split, string $lead_time = '' ): string {
		$ready = self::get_in_stock_value();
		$made  = (string) Settings::get( 'made_to_order_label' );

		if ( $split['made_to_order'] < 1 ) {
			return $ready;
		}
		$text = $split['ready'] < 1
			? $made
			/* translators: 1 and 2: units and label for in stock, 3 and 4: units and label for made to order. */
			: sprintf( __( '%1$d %2$s, %3$d %4$s', 'casoware-craftclock' ), $split['ready'], $ready, $split['made_to_order'], $made );
		return '' === $lead_time ? $text : "$text ($lead_time)";
	}

	/**
	 * Set what the shopper is told about an order line itself. The caller saves it.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	public static function set_line_text( $item, string $availability, string $lead_time ): void {
		list( $availability_key, $lead_time_key ) = self::get_own_text_keys( $item );
		$item->update_meta_data( $availability_key, $availability );
		if ( '' !== $lead_time ) {
			$item->update_meta_data( $lead_time_key, $lead_time );
		} else {
			$item->delete_meta_data( $lead_time_key );
		}
	}

	/**
	 * Say nothing about an order line itself any more. The caller saves it.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	public static function clear_line_text( $item ): void {
		if ( self::OWN_TEXT_META === self::get_own_text_keys( $item ) ) {
			self::set_line_text( $item, '', '' ); // Its text is about its parts.
		} else {
			array_map( array( $item, 'delete_meta_data' ), self::LINE_TEXT_META );
		}
	}

	/**
	 * Where the promise of an order line itself is stored.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return string[] Keys for the availability and the lead time.
	 */
	private static function get_own_text_keys( $item ): array {
		return $item->meta_exists( self::OWN_TEXT_META[0] ) ? self::OWN_TEXT_META : self::LINE_TEXT_META;
	}

	/**
	 * What an order line itself was promised, whatever its text says for its parts.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return string[] Availability and lead time, '' for what was not said.
	 */
	private static function get_own_text( $item ): array {
		return array_map( static fn( string $key ): string => (string) $item->get_meta( $key ), self::get_own_text_keys( $item ) );
	}

	/**
	 * Save the text of an order line, and what it was promised itself if that is something else. One after the other, so that
	 * the promise can be read at any moment, also when this process ends in between.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @param string[]       $own  Its own availability and lead time.
	 * @param string[]       $text Those that it shows.
	 */
	private static function save_line_text( $item, array $own, array $text ): void {
		$is_same = $own === $text;
		if ( $is_same && ! $item->meta_exists( self::OWN_TEXT_META[0] ) ) {
			return;
		}
		$save = static function ( array $values ) use ( $item ): void {
			foreach ( $values as $key => $value ) {
				if ( null === $value ) {
					$item->delete_meta_data( $key );
				} elseif ( ! $item->meta_exists( $key ) || $value !== $item->get_meta( $key ) ) {
					$item->update_meta_data( $key, $value );
				}
			}
			$item->save_meta_data();
		};
		if ( ! $is_same ) {
			// The availability last: when it is there, these two are used.
			$save( array( self::OWN_TEXT_META[1] => '' === $own[1] ? null : $own[1], self::OWN_TEXT_META[0] => $own[0] ) );
		}
		$save( array_combine( self::LINE_TEXT_META, array_map( static fn( string $value ): ?string => '' === $value ? null : $value, $text ) ) );
		if ( $is_same ) {
			$save( array_fill_keys( self::OWN_TEXT_META, null ) );
		}
	}

	/**
	 * Whether anything was said at a checkout about an order line itself.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	public static function has_line_text( $item ): bool {
		return '' !== self::get_own_text( $item )[0];
	}

	/**
	 * @param \WC_Order_Item $item Order line.
	 */
	public static function get_line_lead_time( $item ): string {
		return trim( self::get_own_text( $item )[1] );
	}

	/**
	 * Whether an order line itself was called made to order. For text without a split.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	public static function is_line_made_to_order( $item ): bool {
		return '' !== self::get_line_lead_time( $item ) || Settings::get( 'made_to_order_label' ) === self::get_own_text( $item )[0];
	}

	/**
	 * Whether any unit of an order line was promised as made to order. Not for a line that says nothing about its units any more.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	private static function is_line_promised_made_to_order( $item ): bool {
		$promise = Order_Stock::get_promise( $item );
		return $promise ? $promise['made_to_order'] > 0 : ! Order_Stock::is_outdated( $item ) && self::is_line_made_to_order( $item );
	}

	/**
	 * Flag an order from the promises of its lines, and keep the label it was placed with. For an existing order, the texts of
	 * its lines follow as well. A new one can still be stopped, and nothing is said about parts then.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $new    Whether it was just made from the cart.
	 * @param bool      $edited Whether a line was edited. Otherwise the flag of an existing order is only ever switched on.
	 */
	public static function flag_order( \WC_Order $order, bool $new, bool $edited = false ): void {
		$promised = false;
		$tagged   = false;
		foreach ( $order->get_items() as $item ) {
			$promise = Order_Stock::get_promise( $item );
			$product = null === $promise && ! self::has_line_text( $item ) ? $item->get_product() : null;

			$promised = $promised || ( $promise && $promise['made_to_order'] > 0 );
			// The item can have got or lost the tag since the order was placed. The text on its line stays.
			$tagged = $tagged || ( $product && Stock::has_tag( $product ) ) || ( null === $promise && self::is_line_made_to_order( $item ) );
		}

		if ( $promised && ( $new || '' === $order->get_meta( self::ORDER_LABEL_META ) ) ) {
			$order->update_meta_data( self::ORDER_LABEL_META, (string) Settings::get( 'made_to_order_label' ) );
		}
		if ( $new || $edited || $promised ) {
			$order->update_meta_data( self::ORDER_FLAG_META, $promised || $tagged ? 'yes' : 'no' );
		}
		$order->save_meta_data();
		if ( ! $new ) {
			self::store_order_texts( $order );
		}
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

		$info = self::get_product_info( $product );
		if ( null !== $info && $info['has_mode'] ) {
			$split = Stock::allocate_cart()[ $cart_item['key'] ?? '' ] ?? Stock::allocate(
				array(
					array(
						'product'  => $product,
						'quantity' => $cart_item['quantity'] ?? 1,
					),
				)
			)[0];
			$info  = array_merge(
				$info,
				array(
					'split'         => $split,
					'made_to_order' => $split['made_to_order'] > 0,
					'availability'  => self::describe_split( $split ),
					'lead_time'     => $split['made_to_order'] > 0 ? self::get_lead_time() : '',
				)
			);
		}
		return $info;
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

		$made_to_order       = Stock::has_tag( $product );
		$made_to_order_label = (string) Settings::get( 'made_to_order_label', __( 'Made to Order', 'casoware-craftclock' ) );
		$in_stock_value      = (string) Settings::get( 'in_stock_value', __( 'In Stock', 'casoware-craftclock' ) );

		return array(
			'has_mode'            => '' !== Stock::get_mode( $product ),
			'made_to_order'       => $made_to_order,
			'made_to_order_label' => $made_to_order_label,
			'availability'        => $made_to_order ? $made_to_order_label : $in_stock_value,
			'lead_time'           => $made_to_order ? self::get_lead_time() : '',
		);
	}

	public static function get_in_stock_value(): string {
		return (string) Settings::get( 'in_stock_value' ) ?: __( 'In Stock', 'casoware-craftclock' );
	}

	/**
	 * Current configured production lead time.
	 *
	 * @return string
	 */
	public static function get_lead_time(): string {
		return trim( (string) Settings::get( 'lead_time', '' ) );
	}

	/**
	 * For a page to say which lead time it showed. The text itself does not come back from a form as it was printed:
	 * the browser turns "&lt;" into "<", for example.
	 */
	public static function get_lead_time_id(): string {
		return md5( self::get_lead_time() );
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
	 * Made-to-order units of the cart as text, such as "12:2,15:1": product or variation ID and units. An item that is
	 * not in it has none. Checkout pages send back what they show, so that Order_Stock can tell when it has changed.
	 *
	 * @return string|null Null in stores without availability per item, where nothing can change.
	 */
	private static function get_cart_units(): ?string {
		if ( ! WC()->cart || ! Stock::is_used() ) {
			return null;
		}
		$units = array();
		$cart  = WC()->cart->get_cart();
		foreach ( Stock::allocate_cart() as $key => $split ) {
			$id           = $cart[ $key ]['data']->get_id();
			$units[ $id ] = ( $units[ $id ] ?? 0 ) + $split['made_to_order'];
		}
		$units = array_filter( $units );
		return implode( ',', array_map( static fn( int $id, int $made ): string => "$id:$made", array_keys( $units ), $units ) );
	}

	/**
	 * Why a line in stock buckets is made to order, as text for the shopper.
	 */
	private static function get_line_note( \WC_Product $product, string $reason ): string {
		if ( 'switched' === $reason ) {
			return Settings::get_product_text( 'switched_text' );
		}
		return 'limited' === $reason ? Settings::get_product_text( 'limited_text', Stock::get_free_quantities( $product, Stock::get_own_order_id() )['ready'] ) : '';
	}

	/**
	 * Notes for a visible row of the cart. One that is about a part has the name of the part in front.
	 *
	 * @param array[] $rows  The row, then its parts, see get_shown_rows().
	 * @param array[] $infos Product info of each.
	 * @return string[]
	 */
	private static function get_row_notes( array $rows, array $infos ): array {
		$notes      = array();
		$is_own_way = null;
		foreach ( $rows as $i => $row ) {
			$reason = $infos[ $i ]['split']['reason'] ?? '';
			if ( 'switched' === $reason ) {
				$is_own_way ??= self::is_made_to_order_by_itself( $rows );
				$reason       = $is_own_way ? '' : $reason; // The shopper sees no other item that could be the reason.
			}
			$note = '' === $reason ? '' : self::get_line_note( $row['data'], $reason );
			// The other items of the order are the reason for all rows alike.
			if ( '' === $note || ( $i > 0 && 'switched' === $reason && 'switched' === ( $infos[0]['split']['reason'] ?? '' ) ) ) {
				continue;
			}
			/* translators: 1: name of a part of the item, 2: note about this part. */
			$notes[] = 0 === $i ? $note : sprintf( __( '%1$s: %2$s', 'casoware-craftclock' ), $row['data']->get_name(), $note );
		}
		return array_unique( $notes );
	}

	/**
	 * Whether the units of a row in the cart have to be made, and not only because of other items.
	 *
	 * @param array|null $split Split from Stock::allocate_cart().
	 */
	private static function has_to_be_made( ?array $split ): bool {
		return $split && $split['made_to_order'] > 0 && 'switched' !== $split['reason'];
	}

	/**
	 * Whether everything that makes the cart made to order is in rows that are shown as one. All rows of one item share its
	 * units, so each of them counts when these are too few.
	 *
	 * @param array[] $rows Rows from get_shown_rows().
	 */
	private static function is_made_to_order_by_itself( array $rows ): bool {
		$splits = Stock::allocate_cart();
		$cart   = WC()->cart ? WC()->cart->get_cart() : array();
		$get_id = static fn( $key ): int => $cart[ $key ]['data']->get_id();
		$ids    = array_map( $get_id, array_keys( array_filter( $splits, array( __CLASS__, 'has_to_be_made' ) ) ) );
		$others = array_map( $get_id, array_diff( array_keys( $splits ), array_column( $rows, 'key' ) ) );
		return ! array_intersect( $ids, $others );
	}

	/**
	 * Add that ordering separately is faster, when something in the cart could ship sooner in an order of its own. A row that
	 * stands for hidden parts can do that only together with all of them.
	 */
	private static function with_mixed_text( string $text ): string {
		if ( ! self::cart_has_mode() ) {
			return $text;
		}

		$splits        = Stock::allocate_cart();
		$cart          = WC()->cart->get_cart();
		$made_to_order = false;
		$in_stock      = false;
		foreach ( $splits as $key => $split ) {
			$rows          = self::get_shown_rows( $cart[ $key ] );
			$made_to_order = $made_to_order || $split['made_to_order'] > 0;
			$in_stock      = $in_stock || ( $rows && ! array_filter( $rows, static fn( array $row ): bool => self::has_to_be_made( $splits[ $row['key'] ?? $key ] ?? null ) ) );
		}
		return $made_to_order && $in_stock ? trim( $text . "\n\n" . Settings::get_product_text( 'mixed_text' ) ) : $text;
	}

	/**
	 * Whether the cart contains an item with a mode.
	 */
	private static function cart_has_mode(): bool {
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $cart_item ) {
			if ( $cart_item['data'] instanceof \WC_Product && '' !== Stock::get_mode( $cart_item['data'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Notice for the classic checkout page. Stock and availability can change while the page is open, so in stores with
	 * availability per item the notice has a container that can be filled later.
	 */
	private static function get_classic_checkout_notice(): string {
		$notice = self::cart_has_made_to_order() ? self::get_notice_html( 'checkout', self::get_lead_time() ) : '';
		return Stock::is_used() ? '<div class="cwcc-checkout-notice">' . $notice . '</div>' : $notice;
	}

	/**
	 * Whether a persisted order was snapshotted as made to order.
	 *
	 * @param \WC_Order|mixed $order Order object.
	 */
	public static function is_flagged( $order ): bool {
		return $order instanceof \WC_Order && 'yes' === $order->get_meta( self::ORDER_FLAG_META, true );
	}

	/**
	 * Read the historical snapshotted lead time from an order. Lines can have different ones when one of them was decided
	 * again later. All items ship together, so none of them is left out.
	 *
	 * @param \WC_Order|mixed $order Order object.
	 * @return string
	 */
	private static function get_order_lead_time( $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}

		return implode( ', ', array_unique( array_filter( array_map( array( __CLASS__, 'get_line_lead_time' ), $order->get_items() ), 'strlen' ) ) );
	}

	/**
	 * Made-to-order label the order was placed with. Empty for orders without items that have a mode.
	 */
	private static function get_order_label( \WC_Order $order ): string {
		return (string) $order->get_meta( self::ORDER_LABEL_META );
	}

	/**
	 * Build notice HTML for an area.
	 */
	private static function get_notice_html( string $area, string $lead_time, string $label = '' ): string {
		$config = Settings::get_area_config( $area, $lead_time, $label );
		if ( 'order' !== $area ) {
			$config['text'] = self::with_mixed_text( $config['text'] );
		}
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
