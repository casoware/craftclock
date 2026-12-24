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
							'description' => __( 'Units that can be sold as made to order once no ready units are left.', 'casoware-craftclock' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'context'     => array( 'view', 'edit' ),
						),
						'state'                  => array(
							'description' => __( 'What a shopper gets now.', 'casoware-craftclock' ),
							'type'        => 'string',
							'enum'        => self::STATES,
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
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
				'made_to_order_quantity' => Stock::get_made_to_order_quantity( $product ),
				'state'                  => Stock::get_state( $product ),
			);
		}

		return $response;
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
		if ( ! $product instanceof \WC_Product || ! $request instanceof \WP_REST_Request || ! $request->has_param( self::FIELD ) ) {
			return $product;
		}

		$value = $request->get_param( self::FIELD );
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			return self::error( __( 'casoware_craftclock must be an object.', 'casoware-craftclock' ) );
		}

		$unknown = array_diff( array_keys( $value ), array( 'availability', 'made_to_order_quantity', 'state' ) );
		if ( $unknown ) {
			/* translators: %s: field name */
			return self::error( sprintf( __( 'Unknown field: %s.', 'casoware-craftclock' ), reset( $unknown ) ) );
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

		if ( array_key_exists( 'made_to_order_quantity', $value ) ) {
			$quantity = $value['made_to_order_quantity'];
			if ( ! rest_is_integer( $quantity ) || $quantity < 0 ) {
				return self::error( __( 'made_to_order_quantity must be a whole number, 0 or more.', 'casoware-craftclock' ) );
			}
			$quantity = (int) $quantity;
			if ( $quantity > 0 && ! $product->is_type( array( 'simple', 'variation' ) ) ) {
				return self::error( __( 'made_to_order_quantity applies to variations and simple products only.', 'casoware-craftclock' ) );
			}
		}

		$managed = true === $product->get_manage_stock( 'edit' );

		try {
			Stock::set_availability( $product, $mode, $quantity );
		} catch ( \InvalidArgumentException $exception ) {
			return self::error( $exception->getMessage() );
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
	 * Error for an invalid value.
	 */
	private static function error( string $message ): \WP_Error {
		return new \WP_Error( self::ERROR_CODE, $message, array( 'status' => 400 ) );
	}
}
