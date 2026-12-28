<?php
/**
 * Relative stock changes over REST: add or remove units, each exactly once however often a client sends it.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Adjustments {
	/** WooCommerce accepts its API keys for namespaces that start with "wc-". */
	private const REST_NAMESPACE = 'wc-casoware-craftclock/v1';
	private const ROUTE          = '/adjustments';

	private const MAX_ITEMS = 100;
	private const MAX_UNITS = 1000000000;
	private const KEEP_DAYS = 30;

	private const FIELDS = array( 'id', 'stock_quantity', 'made_to_order_quantity', 'request_id', 'allow_negative', 'tell_waiting_customers' );

	/** Database errors in this request before the current step. */
	private static int $errors = 0;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_filter( 'wpmu_drop_tables', array( __CLASS__, 'drop_with_site' ) );
	}

	/**
	 * Register POST /wc-casoware-craftclock/v1/adjustments.
	 */
	public static function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'handle' ),
					'permission_callback' => array( __CLASS__, 'check_permission' ),
					'args'                => array(
						'adjustments' => array(
							'description' => __( 'Changes to make, in this order.', 'casoware-craftclock' ),
							'type'        => 'array',
							'required'    => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_ITEMS,
							// The fields are checked for each item, so that one mistake does not stop the others.
							'items'       => array( 'type' => 'object' ),
						),
					),
				),
				'schema' => array( __CLASS__, 'get_schema' ),
			)
		);
	}

	/**
	 * Schema of the request and its answer.
	 */
	public static function get_schema(): array {
		$field = static fn( string|array $type, string $description, array $more = array() ): array => array(
			'type'        => $type,
			'description' => $description,
			'context'     => array( 'view', 'edit' ),
		) + $more;

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'casoware_craftclock_adjustments',
			'type'       => 'object',
			'properties' => array(
				'adjustments' => $field(
					'array',
					__( 'Changes in the request, results in the response.', 'casoware-craftclock' ),
					array(
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'                     => $field( 'integer', __( 'Product or variation that manages its own stock.', 'casoware-craftclock' ) ),
								'stock_quantity'         => $field( 'integer', __( 'Request: units to add, or to remove when negative. Response: the count after it. For a variable product whose availability is "buckets" these are the units that can be made.', 'casoware-craftclock' ) ),
								'made_to_order_quantity' => $field( array( 'integer', 'null' ), __( 'The same for units that can be made to order, only for items whose availability is "buckets".', 'casoware-craftclock' ) ),
								'request_id'             => $field( 'string', __( 'Your own ID for this change: 1 to 100 letters, digits and - _ . : characters. The same ID never changes stock twice.', 'casoware-craftclock' ) ),
								'allow_negative'         => $field( 'boolean', __( 'Let stock_quantity go below 0.', 'casoware-craftclock' ), array( 'default' => false ) ),
								'tell_waiting_customers' => $field( 'boolean', __( 'Request: true tells the customers who wait for the item, if it can be bought, false does not. Left out, a person is asked in the admin first when the item goes from sold out to available.', 'casoware-craftclock' ) ),
								'waiting_customers'      => $field( array( 'integer', 'null' ), __( 'How many customers wait to hear that they can buy the item. Null when no other plugin counts them.', 'casoware-craftclock' ), array( 'readonly' => true ) ),
								'state'                  => $field( 'string', __( 'What a shopper who buys the item on its own gets now.', 'casoware-craftclock' ), array( 'readonly' => true ) ),
								'stock_status'           => $field( 'string', __( 'WooCommerce stock status.', 'casoware-craftclock' ), array( 'readonly' => true ) ),
								'repeated'               => $field( 'boolean', __( 'Whether this ID was applied before. The rest is the first answer then.', 'casoware-craftclock' ), array( 'readonly' => true ) ),
							),
						),
					)
				),
			),
		);
	}

	/**
	 * Whether the user edits products at all. Each item has its own check, the same as for writing the product.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_permission() {
		return current_user_can( 'edit_products' ) ? true : self::cannot_edit();
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( $request ) {
		if ( ! Stock::is_supported() ) {
			return Rest::version_error();
		}
		if ( ! self::create_table() ) {
			return new \WP_Error( 'casoware_craftclock_storage', __( 'The database table for adjustments could not be created. Nothing was changed.', 'casoware-craftclock' ), array( 'status' => 500 ) );
		}
		self::forget_old();

		$results = array();
		foreach ( $request['adjustments'] as $values ) {
			$values = (array) $values;
			$result = self::adjust( $values );
			if ( is_wp_error( $result ) ) {
				$result = array(
					'id'         => $values['id'] ?? null,
					'request_id' => $values['request_id'] ?? null,
					'error'      => array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
						'data'    => $result->get_error_data(),
					),
				);
			}
			$results[] = $result;
		}
		return rest_ensure_response( array( 'adjustments' => $results ) );
	}

	/**
	 * @param array $values One adjustment as the client sent it.
	 * @return array|\WP_Error Result.
	 */
	private static function adjust( array $values ) {
		$error = self::find_mistake( $values );
		if ( '' !== $error ) {
			return self::invalid( $error );
		}

		$change = array(
			'id'             => (int) $values['id'],
			'ready'          => (int) ( $values['stock_quantity'] ?? 0 ),
			'made_to_order'  => (int) ( $values['made_to_order_quantity'] ?? 0 ),
			'allow_negative' => rest_sanitize_boolean( $values['allow_negative'] ?? false ),
			'request_id'     => $values['request_id'],
			'tell'           => isset( $values['tell_waiting_customers'] ) ? rest_sanitize_boolean( $values['tell_waiting_customers'] ) : null,
		);

		self::expect_answers();
		$product = wc_get_product( $change['id'] );
		if ( $product && ! self::may_edit( $product ) ) {
			return self::cannot_edit();
		}

		// The first lock is for the client's ID, so that a repeat waits for the answer of the first call. That it changes
		// nothing does not depend on the lock, see apply(). The second one keeps sales of the item out.
		try {
			$result = Stock::locked(
				array( 'request ' . $change['request_id'] ),
				static fn() => self::repeat( $change ) ?? Stock::locked( array( $change['id'] ), static fn() => self::adjust_once( $change ) )
			);
		} catch ( Busy ) {
			return self::not_saved( $change );
		}
		// A refusal is final for the client, so it must not come from something that could not be read.
		return is_wp_error( $result ) && self::has_missed_answer() ? self::not_saved( $change ) : $result;
	}

	/**
	 * WordPress reads nothing and goes on when a query fails, so an item can seem to have no stock, or another type.
	 * From here on, has_missed_answer() tells whether that happened.
	 */
	private static function expect_answers(): void {
		self::$errors = count( $GLOBALS['EZSQL_ERROR'] ?? array() ); // WordPress collects them for the whole request.
	}

	private static function has_missed_answer(): bool {
		return count( $GLOBALS['EZSQL_ERROR'] ?? array() ) > self::$errors;
	}

	/**
	 * The same permission as for writing the item itself.
	 */
	private static function may_edit( \WC_Product $product ): bool {
		return wc_rest_check_post_permissions( $product->is_type( 'variation' ) ? 'product_variation' : 'product', 'edit', $product->get_id() );
	}

	/**
	 * What is wrong with the values themselves, '' when nothing is.
	 */
	private static function find_mistake( array $values ): string {
		$unknown = array_diff( array_keys( $values ), self::FIELDS );
		if ( $unknown ) {
			/* translators: %s: field name */
			return sprintf( __( 'Unknown field: %s.', 'casoware-craftclock' ), reset( $unknown ) );
		}
		// A number that is too large would become the ID of another item.
		if ( ! rest_is_integer( $values['id'] ?? null ) || ! filter_var( $values['id'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) ) {
			return __( 'id must be the ID of a product or variation.', 'casoware-craftclock' );
		}
		if ( ! is_string( $values['request_id'] ?? null ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{1,100}\z/', $values['request_id'] ) ) {
			return __( 'request_id is required: 1 to 100 letters, digits and - _ . : characters.', 'casoware-craftclock' );
		}
		$total = 0;
		foreach ( array( 'stock_quantity', 'made_to_order_quantity' ) as $field ) {
			if ( ! array_key_exists( $field, $values ) ) {
				continue;
			}
			if ( ! rest_is_integer( $values[ $field ] ) || abs( $values[ $field ] ) > self::MAX_UNITS ) {
				/* translators: %s: field name */
				return sprintf( __( '%s must be a whole number: units to add, or to remove when negative.', 'casoware-craftclock' ), $field );
			}
			$total += abs( $values[ $field ] );
		}
		if ( ! $total ) {
			return __( 'stock_quantity or made_to_order_quantity must be other than 0.', 'casoware-craftclock' );
		}
		if ( array_key_exists( 'allow_negative', $values ) && ! rest_is_boolean( $values['allow_negative'] ) ) {
			return __( 'allow_negative must be true or false.', 'casoware-craftclock' );
		}
		if ( array_key_exists( 'tell_waiting_customers', $values ) && ! rest_is_boolean( $values['tell_waiting_customers'] ) ) {
			return __( 'tell_waiting_customers must be true or false.', 'casoware-craftclock' );
		}
		return '';
	}

	/**
	 * The first answer, for an ID that was applied before.
	 *
	 * @return array|\WP_Error|null Null when it was not.
	 */
	private static function repeat( array $change ) {
		$record = self::read_record( $change['request_id'] );
		if ( ! $record || ! $record->applied ) {
			return null;
		}
		if ( self::describe( $change ) !== $record->content ) {
			return new \WP_Error( 'casoware_craftclock_request_id_used', __( 'This request_id was used for another adjustment. Nothing was changed.', 'casoware-craftclock' ), array( 'status' => 409 ) );
		}
		// The first call can have ended between the change and its answer.
		$result = null === $record->result ? Stock::locked( array( $change['id'] ), static fn() => self::finish( $change ) ) : json_decode( $record->result, true ) + array( 'waiting_customers' => null );
		return is_wp_error( $result ) ? $result : array_merge( $result, array( 'repeated' => true ) );
	}

	/**
	 * Runs under the lock of the item.
	 *
	 * @return array|\WP_Error
	 */
	private static function adjust_once( array $change ) {
		Stock::forget_caches( $change['id'] ); // The request may have loaded the item before it had the lock.
		$product = wc_get_product( $change['id'] );
		if ( ! $product ) {
			return new \WP_Error( 'casoware_craftclock_not_found', __( 'There is no product with this ID.', 'casoware-craftclock' ), array( 'status' => 404 ) );
		}
		if ( ! self::may_edit( $product ) ) {
			return self::cannot_edit();
		}
		if ( ! $product->is_type( array( 'simple', 'variation', 'variable' ) ) ) {
			return self::invalid( __( 'id must be a simple or variable product or a variation.', 'casoware-craftclock' ) );
		}
		$shared_id = Stock::get_shared_id( $product ) ?: ( Stock::is_pool( $product ) ? $product->get_id() : 0 );
		if ( 0 !== $change['made_to_order'] && $shared_id && null === Rest::get_quantity( $product ) ) {
			/* translators: %d: product ID. */
			return self::invalid( sprintf( __( 'The units that can be made are the stock_quantity of product %d. Adjust that instead.', 'casoware-craftclock' ), $shared_id ) );
		}
		if ( 0 !== $change['made_to_order'] && null === Rest::get_quantity( $product ) ) {
			return self::invalid( __( 'made_to_order_quantity can only be changed on an item whose availability is buckets.', 'casoware-craftclock' ) );
		}
		if ( 'parent' === $product->managing_stock() ) {
			/* translators: %d: product ID. */
			return self::invalid( sprintf( __( 'The variation does not manage its own stock. It uses the stock_quantity of product %d. Adjust that instead.', 'casoware-craftclock' ), $product->get_parent_id() ) );
		}
		if ( true !== $product->managing_stock() ) {
			return self::invalid( __( 'The item does not manage its own stock.', 'casoware-craftclock' ) );
		}

		$units = Stock::read_exact_quantities( $product );
		if ( self::has_missed_answer() ) {
			return self::not_saved( $change );
		}
		if ( ! self::is_enough( $change, $units ) ) {
			return self::not_enough( $product, $units );
		}
		Waiting_Customers::remember( $product );
		if ( self::apply( $change ) ) {
			$result = self::finish( $change, $product );
			return is_wp_error( $result ) ? $result : array_merge( $result, array( 'repeated' => false ) );
		}

		// Locks are given up after a while, and WooCommerce sells other items without ours. So the same request can have been
		// faster, or the units can be gone by now.
		$result = self::repeat( $change );
		if ( $result ) {
			return $result;
		}
		$units = Stock::read_exact_quantities( $product );
		return self::is_enough( $change, $units ) ? self::not_saved( $change ) : self::not_enough( $product, $units );
	}

	/**
	 * Adding units is always possible, also when a count is below 0 and stays there.
	 */
	private static function is_enough( array $change, array $units ): bool {
		return ( $change['ready'] >= 0 || $change['allow_negative'] || $units['ready'] + $change['ready'] >= 0 ) &&
			( $change['made_to_order'] >= 0 || $units['made_to_order'] + $change['made_to_order'] >= 0 );
	}

	/**
	 * Change the counts and mark the client's ID as used in one statement. The database does all of it or nothing, so
	 * neither two calls at the same moment nor a crash can separate them, with or without a lock.
	 *
	 * @return bool Whether this call changed the counts.
	 */
	private static function apply( array $change ): bool {
		global $wpdb;

		$table   = self::get_table();
		$content = self::describe( $change );
		// A row that is not applied is from a call that ended early, and its ID is free.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i ( request_id, content, created ) VALUES ( %s, %s, UTC_TIMESTAMP() )
				ON DUPLICATE KEY UPDATE created = IF( applied, created, VALUES( created ) ), content = IF( applied, content, VALUES( content ) )',
				$table,
				$change['request_id'],
				$content
			)
		);

		$joins  = '';
		$sets   = 'record.applied = 1';
		$limits = '';
		foreach ( array(
			'ready'         => array( '_stock', $change['allow_negative'] ),
			'made_to_order' => array( Stock::QUANTITY_META, false ),
		) as $count => list( $key, $allow_negative ) ) {
			$units = $change[ $count ];
			if ( 0 === $units ) {
				continue;
			}
			add_post_meta( $change['id'], $key, 0, true ); // There has to be a row to change.
			$joins .= $wpdb->prepare( ' JOIN %i %i ON %i.post_id = %d AND %i.meta_key = %s', $wpdb->postmeta, $count, $count, $change['id'], $count, $key );
			// Stored as 7 and not as 7.000000, which a decimal would give. Only units in stock can have parts.
			$number = Stock::get_number_sql( "$count.meta_value" );
			if ( 'made_to_order' === $count ) {
				$number = "TRUNCATE( $number, 0 )";
				$sum    = "$number + %d";
			} else {
				$sum = "TRIM( TRAILING '.' FROM TRIM( TRAILING '0' FROM $number + %d ) )";
			}
			$sets .= $wpdb->prepare( ", %i.meta_value = $sum", $count, $units ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $units < 0 && ! $allow_negative ) {
				$limits .= $wpdb->prepare( " AND $number + %d >= 0", $units ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		$query = $wpdb->prepare( 'UPDATE %i record', $table ) . $joins . " SET $sets" .
			$wpdb->prepare( ' WHERE record.request_id = %s AND record.content = %s AND record.applied = 0', $change['request_id'], $content ) . $limits;

		// The database ends one of two statements that wait for each other. It has changed nothing then.
		$tries = 0;
		do {
			$changed = $wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} while ( false === $changed && ++$tries < 5 );
		Stock::forget_caches( $change['id'] );

		if ( ! $changed ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE request_id = %s AND applied = 0', $table, $change['request_id'] ) );
		}
		return (bool) $changed;
	}

	/**
	 * Let WooCommerce and other plugins know about the new counts, and keep the answer.
	 *
	 * @param array            $change  Adjustment, already applied.
	 * @param \WC_Product|null $product The item as it was before, null when that is not known any more.
	 * @return array|\WP_Error Result.
	 */
	private static function finish( array $change, ?\WC_Product $product = null ) {
		global $wpdb;

		self::expect_answers();
		$product = $product ?? wc_get_product( $change['id'] );
		$result  = array(
			'id'                     => $change['id'],
			'request_id'             => $change['request_id'],
			'stock_quantity'         => null,
			'made_to_order_quantity' => null,
			'state'                  => 'out_of_stock',
			'stock_status'           => 'outofstock',
			'waiting_customers'      => null,
		);
		if ( $product ) {
			$product->read_meta_data( true );
			$units = Stock::read_exact_quantities( $product );
		}
		$may_tell = ! self::has_missed_answer() && ( false === $change['tell'] || self::start_telling( $change ) );
		if ( self::has_missed_answer() ) {
			return self::not_saved( $change ); // The client sends it again, and gets the answer then.
		}
		if ( $product ) {
			try {
				if ( $may_tell ) {
					Waiting_Customers::set_answer( $product, $change['tell'] );
					self::announce( $change, $product );
					Waiting_Customers::follow_answer( $change['id'] );
				} else {
					Waiting_Customers::repair( $change['id'], true, static fn() => self::announce( $change, $product ) );
				}
			} catch ( \Throwable $error ) {
				// Another plugin failed. The units are counted, and the client has to know that.
				wc_get_logger()->error( $error->getMessage(), array( 'source' => 'casoware-craftclock' ) );
			}
			$result = array_merge(
				$result,
				array(
					'stock_quantity'         => $units['ready'],
					'made_to_order_quantity' => null === Rest::get_quantity( $product ) ? null : $units['made_to_order'],
					'state'                  => Stock::get_state( $product ),
					'stock_status'           => $product->get_stock_status(),
					'waiting_customers'      => Waiting_Customers::count_all( $change['id'] ),
				)
			);
		}

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET result = %s WHERE request_id = %s AND applied > 0', self::get_table(), wp_json_encode( $result ), $change['request_id'] ) );
		return $result;
	}

	/**
	 * Write down that waiting customers are told from now on, before anybody is. Only one call can do that: if it ends
	 * early, a repeat cannot know how many were told, and a second mail cannot be taken back.
	 *
	 * @return bool Whether this call may tell them.
	 */
	private static function start_telling( array $change ): bool {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET applied = 2 WHERE request_id = %s AND applied = 1', self::get_table(), $change['request_id'] ) );
	}

	/**
	 * Status, caches, WooCommerce's stock actions, webhooks and mail.
	 */
	private static function announce( array $change, \WC_Product $product ): void {
		if ( 0 !== $change['ready'] ) {
			// WooCommerce's function does everything that belongs to a stock change. The count is written already, so add 0.
			wc_update_product_stock( $product, 0, 'increase' );
		} else {
			$product->save();
		}
		if ( Stock::is_pool( $product ) ) {
			$units = Stock::read_quantities( $product )['ready'];
			Order_Stock::send_pool_mail( $product->get_id(), $units - $change['ready'], $units );
		} elseif ( min( $change['ready'], $change['made_to_order'] ) < 0 ) {
			Order_Stock::send_stock_mail( $product, $change['ready'] < 0 );
		}
	}

	/**
	 * An adjustment as text, to tell a repeat from another one with the same ID. The answer about waiting customers belongs
	 * to it. Without one the text stays as earlier versions stored it.
	 */
	private static function describe( array $change ): string {
		return implode( ' ', array( $change['id'], $change['ready'], $change['made_to_order'], (int) $change['allow_negative'] ) ) .
			( null === $change['tell'] ? '' : ( $change['tell'] ? ' tell' : ' quiet' ) );
	}

	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( Rest::ERROR_CODE, $message, array( 'status' => 400 ) );
	}

	private static function cannot_edit(): \WP_Error {
		return new \WP_Error( 'woocommerce_rest_cannot_edit', __( 'Sorry, you are not allowed to change stock.', 'casoware-craftclock' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Error for an adjustment that did not get through, or whose answer is not known.
	 */
	private static function not_saved( array $change ): \WP_Error {
		Stock::forget_caches( $change['id'] ); // What could not be read can be there as empty.
		return new \WP_Error( 'casoware_craftclock_not_saved', __( 'The database was too busy or reported an error. Send the same adjustment again, with the same request_id.', 'casoware-craftclock' ), array( 'status' => 503 ) );
	}

	/**
	 * Error with the current counts.
	 */
	private static function not_enough( \WC_Product $product, array $units ): \WP_Error {
		$made  = null === Rest::get_quantity( $product ) ? null : $units['made_to_order'];
		return new \WP_Error(
			'casoware_craftclock_not_enough',
			null === $made
				/* translators: %s: number of units. */
				? sprintf( __( 'Not enough units. stock_quantity is %s. Nothing was changed.', 'casoware-craftclock' ), $units['ready'] )
				/* translators: 1 and 2: number of units. */
				: sprintf( __( 'Not enough units. stock_quantity is %1$s and made_to_order_quantity is %2$d. Nothing was changed.', 'casoware-craftclock' ), $units['ready'], $made ),
			array(
				'status'                 => 400,
				'stock_quantity'         => $units['ready'],
				'made_to_order_quantity' => $made,
			)
		);
	}

	private static function get_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'cwcc_adjustments';
	}

	/**
	 * Only stores that use adjustments have the table. An update of the plugin does not run its activation.
	 * applied is 0 before the counts change, 1 after, and 2 once waiting customers may have been told.
	 */
	private static function create_table(): bool {
		global $wpdb;

		$table  = self::get_table();
		$exists = static fn(): bool => $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( $exists() ) {
			return true;
		}
		$wpdb->query(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
					request_id varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
					content varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
					applied tinyint(1) NOT NULL DEFAULT 0,
					result text NULL,
					created datetime NOT NULL,
					PRIMARY KEY (request_id),
					KEY created (created)
				) ENGINE=InnoDB',
				$table
			) . ' ' . $wpdb->get_charset_collate() // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		return $exists();
	}

	private static function read_record( string $request_id ): ?object {
		global $wpdb;
		$record = $wpdb->get_row( $wpdb->prepare( 'SELECT content, applied, result FROM %i WHERE request_id = %s', self::get_table(), $request_id ) );
		if ( $record ) {
			$record->applied = (bool) $record->applied;
		}
		return $record;
	}

	private static function forget_old(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < UTC_TIMESTAMP() - INTERVAL %d DAY LIMIT 1000', self::get_table(), self::KEEP_DAYS ) );
	}

	/**
	 * Each site of a network has its own table, which goes when the site is deleted.
	 *
	 * @param string[] $tables Tables of the site.
	 * @return string[]
	 */
	public static function drop_with_site( $tables ) {
		$tables[] = self::get_table();
		return $tables;
	}
}
