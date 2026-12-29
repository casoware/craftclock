<?php
/**
 * Availability and made-to-order quantity in the WooCommerce REST API and webhooks.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Rest {
	public const FIELD      = 'casoware_craftclock';
	public const ERROR_CODE = 'casoware_craftclock_invalid';

	private const STATES = array( 'ready_to_ship', 'made_to_order', 'out_of_stock' );

	/**
	 * Register REST hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_field' ) );

		// WordPress's own public product route shares the object type. Its responses do not get the field.
		add_filter( 'rest_prepare_product', array( __CLASS__, 'remove_from_wp_route' ) );

		foreach ( array( 'product', 'product_variation' ) as $type ) {
			add_filter( "woocommerce_rest_prepare_{$type}_object", array( __CLASS__, 'add_to_response' ), 10, 2 );
			add_filter( "woocommerce_rest_pre_insert_{$type}_object", array( __CLASS__, 'set_from_request' ), 10, 2 );
			add_action( "woocommerce_rest_insert_{$type}_object", array( __CLASS__, 'tell_waiting_customers' ) );
		}
	}

	/**
	 * Add the field to the product and variation schema.
	 */
	public static function register_field(): void {
		register_rest_field(
			array( 'product', 'product_variation' ),
			self::FIELD,
			array(
				// Reserves the place, so WordPress applies _fields. add_to_response() has the product object and fills it.
				'get_callback' => '__return_null',
				'schema'       => array(
					'description' => __( 'Made-to-order availability.', 'casoware-craftclock' ),
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
					'properties'  => array(
						'availability'           => array(
							'description' => __( 'Own setting of this item. "follow" uses the parent product or, on a product, the made-to-order tag.', 'casoware-craftclock' ),
							'type'        => 'string',
							'enum'        => array( 'follow', ...Stock::MODES ),
							'context'     => array( 'view', 'edit' ),
						),
						'made_to_order_quantity' => array(
							'description' => __( 'Units that can still be made to order. Null unless the availability is "buckets", and for a variable product.', 'casoware-craftclock' ),
							'type'        => array( 'integer', 'null' ),
							'minimum'     => 0,
							'context'     => array( 'view', 'edit' ),
						),
						'pool'                   => array(
							'description' => __( 'The number of units that can be made for all variations together, for a variable product whose availability is "buckets" and its variations that use it. It is the stock_quantity of that product. Null for all others.', 'casoware-craftclock' ),
							'type'        => array( 'object', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
							'properties'  => array(
								'product_id' => array( 'type' => 'integer' ),
								'quantity'   => array( 'type' => 'integer' ),
							),
						),
						'state'                  => array(
							'description' => __( 'What a shopper who buys the item on its own gets now.', 'casoware-craftclock' ),
							'type'        => 'string',
							'enum'        => self::STATES,
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
						'warning'                => array(
							'description' => __( 'Why the shop does not sell the item as its counts say, or null.', 'casoware-craftclock' ),
							'type'        => array( 'string', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
						'waiting_customers'      => array(
							'description' => __( 'How many customers wait to hear that they can buy the item. Null when no other plugin counts them.', 'casoware-craftclock' ),
							'type'        => array( 'integer', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
						'resolved_availability'  => array(
							'description' => __( 'The setting that applies after following the product and its tag, even when sold out.', 'casoware-craftclock' ),
							'type'        => 'string',
							'enum'        => Stock::MODES,
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
						// No context, so it is not part of a response.
						'tell_waiting_customers' => array(
							'description' => __( 'Only in a request. true: tell the waiting customers, if the item can be bought. false: do not. Left out: when the item goes from sold out to available, a person is asked in the admin first.', 'casoware-craftclock' ),
							'type'        => 'boolean',
							'context'     => array(),
						),
					),
					// Batch requests skip argument validation, so set_from_request() validates for every route.
					'arg_options' => array(
						'validate_callback' => '__return_true',
						'sanitize_callback' => null,
					),
				),
			)
		);
	}

	/**
	 * Fill the field in WooCommerce's product and variation responses, which are also the webhook payloads.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WC_Data          $product  Product or variation.
	 * @return \WP_REST_Response
	 */
	public static function add_to_response( $response, $product ) {
		if (
			$product instanceof \WC_Product &&
			$response instanceof \WP_REST_Response &&
			is_array( $response->data ) &&
			array_key_exists( self::FIELD, $response->data )
		) {
			$response->data[ self::FIELD ] = array(
				'availability'           => Stock::get_own_mode( $product ),
				'made_to_order_quantity' => self::get_quantity( $product ),
				'pool'                   => self::get_pool( $product ),
				'state'                  => Stock::get_state( $product ),
				'warning'                => self::get_warning( $product ),
				'waiting_customers'      => Waiting_Customers::count_all( $product->get_id() ),
				'resolved_availability'  => self::get_resolved_availability( $product ),
			);
		}

		return $response;
	}

	/**
	 * What the counts mean even when they are empty. A variable product owns the pool
	 * but is never itself sold from it, so get_mode() alone would miss that case.
	 */
	private static function get_resolved_availability( \WC_Product $product ): string {
		if ( Stock::is_pool( $product ) ) {
			return 'buckets';
		}
		return Stock::get_mode( $product ) ?: ( Stock::has_tag( $product ) ? 'made_to_order' : 'ready' );
	}

	/**
	 * The made-to-order quantity, only for items that use it. The others can have one from before, which counts for
	 * nothing until the item uses both counts again.
	 */
	public static function get_quantity( \WC_Product $product ): ?int {
		return 'buckets' === Stock::get_own_mode( $product ) && ! $product->is_type( 'variable' ) ? Stock::get_own_quantity( $product ) : null;
	}

	/**
	 * The shared number that an item sells from. It can be below 0, as WooCommerce's stock can.
	 *
	 * @return array{product_id:int,quantity:int}|null
	 */
	private static function get_pool( \WC_Product $product ): ?array {
		$id = Stock::is_pool( $product ) ? $product->get_id() : Stock::get_shared_id( $product );
		return $id ? array(
			'product_id' => $id,
			'quantity'   => (int) get_post_meta( $id, '_stock', true ),
		) : null;
	}

	/**
	 * Warning for a variation whose counts are hidden by stock that is tracked for the whole product.
	 */
	private static function get_warning( \WC_Product $product ): ?string {
		$parent = $product->is_type( 'variation' ) && Stock::is_bucket( $product ) ? wc_get_product( $product->get_parent_id() ) : null;
		return $parent ? ( Admin::get_product_stock_warning( $parent ) ?: null ) : null;
	}

	/**
	 * Remove the field from a /wp/v2/product response.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return \WP_REST_Response
	 */
	public static function remove_from_wp_route( $response ) {
		if ( $response instanceof \WP_REST_Response && is_array( $response->data ) ) {
			unset( $response->data[ self::FIELD ] );
		}
		return $response;
	}

	/**
	 * Apply the field to the product that WooCommerce is about to save, so everything is one save.
	 *
	 * @param \WC_Product|\WP_Error $product Product with the other request values set.
	 * @param \WP_REST_Request      $request Request.
	 * @return \WC_Product|\WP_Error
	 */
	public static function set_from_request( $product, $request ) {
		if ( ! $product instanceof \WC_Product || ! $request instanceof \WP_REST_Request ) {
			return $product;
		}

		$result = $request->has_param( self::FIELD ) ? self::set_field( $product, $request ) : $product;
		if (
			$result instanceof \WC_Product &&
			Stock::is_supported() &&
			'buckets' === Stock::get_own_mode( $result ) &&
			$result->is_type( array( 'simple', 'variation', 'variable' ) ) &&
			self::turns_off_managed_stock( $request )
		) {
			return self::error( __( 'manage_stock must stay true while availability is buckets, because sales would not be counted without it. To turn it off, set availability to another value in the same request.', 'casoware-craftclock' ) );
		}
		if ( $result instanceof \WC_Product && $result->get_id() ) {
			Waiting_Customers::set_answer( $result, isset( $request[ self::FIELD ]['tell_waiting_customers'] ) ? rest_sanitize_boolean( $request[ self::FIELD ]['tell_waiting_customers'] ) : null );
		}
		return $result;
	}

	/**
	 * After the item is saved and before the response is made.
	 *
	 * @param \WC_Product $product Product or variation.
	 */
	public static function tell_waiting_customers( $product ): void {
		Waiting_Customers::follow_answer( $product->get_id() );
	}

	/**
	 * Whether the client itself sends a manage_stock that is not true. WordPress fills in false for new items, and
	 * WooCommerce says false for every item while stock management is off for the whole store.
	 */
	private static function turns_off_managed_stock( \WP_REST_Request $request ): bool {
		if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
			return false;
		}
		$sent = array_merge( $request->get_query_params(), $request->get_body_params(), $request->get_json_params() ?? array() );
		return isset( $sent['manage_stock'] ) && ! wc_string_to_bool( $sent['manage_stock'] );
	}

	/**
	 * Validate the field and set it on the product.
	 *
	 * @return \WC_Product|\WP_Error
	 */
	private static function set_field( \WC_Product $product, \WP_REST_Request $request ) {
		$value = $request->get_param( self::FIELD );
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return self::error( __( 'casoware_craftclock must be an object.', 'casoware-craftclock' ) );
		}

		$unknown = array_diff( array_keys( $value ), array( 'availability', 'resolved_availability', 'made_to_order_quantity', 'pool', 'state', 'warning', 'waiting_customers', 'tell_waiting_customers' ) );
		if ( $unknown ) {
			/* translators: %s: field name */
			return self::error( sprintf( __( 'Unknown field: %s.', 'casoware-craftclock' ), reset( $unknown ) ) );
		}

		if ( array_key_exists( 'tell_waiting_customers', $value ) && ! rest_is_boolean( $value['tell_waiting_customers'] ) ) {
			return self::error( __( 'tell_waiting_customers must be true or false.', 'casoware-craftclock' ) );
		}

		$mode     = null;
		$quantity = null;

		if ( array_key_exists( 'availability', $value ) ) {
			$mode = $value['availability'];
			if ( ! in_array( $mode, array( 'follow', ...Stock::MODES ), true ) ) {
				/* translators: %s: comma-separated list of values */
				return self::error( sprintf( __( 'availability must be one of: %s.', 'casoware-craftclock' ), implode( ', ', array( 'follow', ...Stock::MODES ) ) ) );
			}
		}

		if ( isset( $value['made_to_order_quantity'] ) ) {
			$quantity = $value['made_to_order_quantity'];
			if ( ! rest_is_integer( $quantity ) || $quantity < 0 ) {
				return self::error( __( 'made_to_order_quantity must be a whole number, 0 or more.', 'casoware-craftclock' ) );
			}
			$quantity = (int) $quantity;
		}

		// A client may send back what it read, also for an item that cannot have these values any more.
		$own_mode   = Stock::get_own_mode( $product );
		$has_counts = $product->is_type( array( 'simple', 'variation' ) );
		if ( self::get_quantity( $product ) === $quantity ) {
			$quantity = null;
		}
		if ( $own_mode === $mode && ( ! $has_counts || ! Stock::is_supported() ) ) {
			$mode = null;
		}
		if ( null === $mode && null === $quantity ) {
			return $product;
		}

		if ( ! Stock::is_supported() ) {
			return self::version_error();
		}
		if ( null !== $quantity && ( ! $has_counts || 'buckets' !== ( $mode ?? $own_mode ) ) ) {
			return self::error( __( 'made_to_order_quantity can only be set on a simple product or variation whose own availability is buckets. Set availability to buckets in the same request, or leave the quantity out. A variable product has its number in stock_quantity.', 'casoware-craftclock' ) );
		}

		$managed = true === $product->get_manage_stock( 'edit' );

		try {
			Stock::set_availability( $product, $mode, $quantity );
		} catch ( \InvalidArgumentException $exception ) {
			return self::error(
				Stock::REFUSED_UNDER_POOL === $exception->getCode()
					? __( '“buckets” is not available for a variation of a product with one shared made-to-order number. Set availability to “follow” to use that number.', 'casoware-craftclock' )
					: $exception->getMessage()
			);
		}

		// WooCommerce drops these two for an item without managed stock. Buckets have just turned it on.
		if ( ! $managed && true === $product->get_manage_stock( 'edit' ) ) {
			if ( isset( $request['stock_quantity'] ) ) {
				$product->set_stock_quantity( wc_stock_amount( $request['stock_quantity'] ) );
			}
			if ( isset( $request['low_stock_amount'] ) ) {
				$product->set_low_stock_amount( wc_stock_amount( $request['low_stock_amount'] ) );
			}
		}

		return $product;
	}

	/**
	 * Error for a write with a WooCommerce that is too old.
	 */
	public static function version_error(): \WP_Error {
		if ( ! defined( 'WC_VERSION' ) ) {
			/* translators: %s: required WooCommerce version */
			return self::error( sprintf( __( 'casoware_craftclock can be written with WooCommerce %s or newer, which is not active.', 'casoware-craftclock' ), Stock::MINIMUM_WOOCOMMERCE ) );
		}
		/* translators: 1: required WooCommerce version, 2: installed WooCommerce version */
		return self::error( sprintf( __( 'casoware_craftclock can be written with WooCommerce %1$s or newer. This store has %2$s.', 'casoware-craftclock' ), Stock::MINIMUM_WOOCOMMERCE, WC_VERSION ) );
	}

	/**
	 * Error for an invalid value.
	 */
	private static function error( string $message ): \WP_Error {
		return new \WP_Error( self::ERROR_CODE, $message, array( 'status' => 400 ) );
	}
}
