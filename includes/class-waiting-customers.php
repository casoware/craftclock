<?php
/**
 * Ask before customers who wait for an item are told that it can be bought.
 *
 * The plugin keeps no list of customers and sends no messages. A plugin or script that does connects with:
 * - filter cwcc_waiting_customers( int $count, int $product_id ): how many customers wait for the item;
 * - filter cwcc_may_tell_waiting_customers( bool $may, int $product_id ): ask it before telling anybody because of a change
 *   of stock. true after a yes, false after a no and while the question is open, otherwise the value passed in;
 * - action cwcc_tell_waiting_customers( int $product_id ): tell them now, somebody said yes.
 *
 * When the variations of a product share its number of units that can be made, they come back together. That is one question
 * and one row of the list, about the product, for the customers of all these variations.
 *
 * An answer counts for one request and is not stored. Whatever changes the stock without an answer puts the item on a list,
 * which decides nothing by itself. With the setting "restock_emails" on "send" only the answers of API clients count.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Waiting_Customers {
	/**
	 * On the item while its question is open: "since", a time, "order", a number, or "api" where that is known, and "pool" when
	 * the units that can be made for its product brought it back.
	 */
	private const QUESTION_META = '_cwcc_waiting_question';

	/** Fields of the forms: yes or no, and the IDs of the items the question named. */
	private const ANSWER_FIELD = 'cwcc_tell_waiting_customers';
	private const ITEMS_FIELD  = 'cwcc_waiting_items';

	/** Items that the list shows at once. An import can raise hundreds. */
	private const ROWS_PER_PAGE = 50;

	private const ANSWER_ACTION  = 'cwcc_answer_waiting_customers';
	private const REFRESH_ACTION = 'cwcc_waiting_customers';

	/** @var array<int, bool> Answers for this request. */
	private static array $answers = array();
	private static bool $is_form_read = false;

	/** @var array<int, true> Variations whose answer was given for their product and is about its shared units. */
	private static array $inherited = array();

	/** @var array<int, ?array> What an item offered before this request changed it. Null when nobody waits for it. */
	private static array $before = array();

	/** @var array<int, true> Items whose customers were told in this request. */
	private static array $told = array();

	/** Whether an item is being repaired. */
	private static bool $is_repair = false;

	/** Whether a background job is running, and what is known about the REST request. */
	private static bool $is_job         = false;
	private static bool $is_order_route = false;
	private static bool $has_api_key    = false;

	/** @var int[] Items that a form names with a yes. */
	private static array $named = array();

	/** Number of the order whose units are being returned. */
	private static string $order_number = '';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_filter( 'cwcc_may_tell_waiting_customers', array( __CLASS__, 'may_tell' ), 10, 2 );

		// Every way to save an item passes one of these before the database changes.
		add_action( 'pre_post_update', array( __CLASS__, 'remember' ) );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'remember' ), 1 );
		add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'remember' ), 1 );
		add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'remember' ), 1 );

		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'note_status' ), 1, 2 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'note_status' ), 1, 2 );

		// Early for others that finish their work on shutdown. Again at the end: WooCommerce updates parent products there.
		add_action( 'shutdown', array( __CLASS__, 'settle' ), 1 );
		add_action( 'shutdown', array( __CLASS__, 'settle' ), PHP_INT_MAX );

		// An order returns units, by being cancelled or refunded, and is done.
		add_filter( 'woocommerce_can_restore_order_stock', array( __CLASS__, 'note_order' ), 1, 2 );
		add_filter( 'woocommerce_can_restock_refunded_items', array( __CLASS__, 'note_order' ), 1, 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'forget_order' ) );
		add_action( 'woocommerce_refund_created', array( __CLASS__, 'forget_order' ) );

		// A yes, and WooCommerce refuses the change. It shows errors of the variation panels at once, others after a shutdown hook.
		add_action( 'woocommerce_ajax_save_product_variations', array( __CLASS__, 'report_refused' ), PHP_INT_MAX );
		add_action( 'shutdown', array( __CLASS__, 'report_refused' ), 2 );

		// Jobs can run in a request with the cookies of a merchant.
		add_action( 'action_scheduler_before_execute', array( __CLASS__, 'start_job' ) );
		add_action( 'action_scheduler_after_execute', array( __CLASS__, 'end_job' ) );
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'end_job' ) );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'note_route' ), 10, 3 );
		add_filter( 'woocommerce_disable_rest_api_access_log', array( __CLASS__, 'note_api_key' ) ); // Runs only for requests with a key.

		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_script' ), 20 );
		add_action( 'admin_post_' . self::ANSWER_ACTION, array( __CLASS__, 'handle_answer' ) );
		add_action( 'wp_ajax_' . self::REFRESH_ACTION, array( __CLASS__, 'send_current' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_query_args' ) );
		add_filter( 'woocommerce_duplicate_product_exclude_meta', array( __CLASS__, 'exclude_from_copy' ) );
	}

	/**
	 * How many customers wait for an item. Null when no plugin counts them.
	 */
	public static function count( int $product_id ): ?int {
		return has_filter( 'cwcc_waiting_customers' ) ? max( 0, (int) apply_filters( 'cwcc_waiting_customers', 0, $product_id ) ) : null;
	}

	/**
	 * The same for a product and the variations that sell its units that can be made, together.
	 */
	public static function count_all( int $product_id ): ?int {
		$count = self::count( $product_id );
		return null !== $count && Stock::has_pool_meta( $product_id ) ? self::count_each( $product_id, array( $product_id, ...self::get_sharing( $product_id ) ) ) : $count;
	}

	/**
	 * @param int   $product_id Variable product.
	 * @param int[] $ids        The product and variations of it, or some of these.
	 */
	private static function count_each( int $product_id, array $ids ): int {
		$variations = count( array_diff( $ids, array( $product_id ) ) );
		return array_sum( array_map( array( __CLASS__, 'count' ), $ids ) ) - max( 0, $variations - 1 ) * Back_In_Stock_Notifier::count_people_of_parent( $product_id );
	}

	/**
	 * @return int[] Public variations that sell the units that can be made for their product.
	 */
	private static function get_sharing( int $product_id ): array {
		$rows = array_filter( Stock::read_variations( $product_id ), static fn( $row ): bool => 'publish' === $row->post_status && Stock::shares_pool( (string) $row->mode, 'yes' === $row->managed ) );
		return array_map( 'intval', array_column( $rows, 'ID' ) );
	}

	/**
	 * The product to ask about when its shared units are what brings an item back. 0 when it has none, or the item uses none.
	 */
	private static function get_group( int $id ): int {
		$product_id = Stock::has_pool_meta( $id ) ? $id : Stock::get_shared_id_of( $id );
		return $product_id && Stock::get_pool_quantity( $product_id ) > 0 ? $product_id : 0;
	}

	/**
	 * Whether a connected plugin has to wait for an answer.
	 */
	private static function is_asking(): bool {
		return has_filter( 'cwcc_waiting_customers' ) && 'send' !== Settings::get( 'restock_emails' );
	}

	/**
	 * @param bool $may        Answer when there is none.
	 * @param int  $product_id Product or variation.
	 * @return bool
	 */
	public static function may_tell( $may, $product_id ) {
		$product_id = (int) $product_id;
		$answer     = self::get_answer( $product_id );
		if ( null === $answer && ( ! self::is_asking() || ! self::count( $product_id ) ) ) {
			return $may; // Without a customer who is counted there is nobody to ask about.
		}
		if ( $answer && self::read_offer( $product_id )['for_sale'] ) {
			return true;
		}
		if ( false !== $answer ) {
			self::ask( $product_id ); // Also after a yes for an item that is not public yet. The list shows it when it is.
		}
		return false;
	}

	/**
	 * The answer for an item in this request. Null when there is none, and while the item is being repaired.
	 */
	private static function get_answer( int $product_id ): ?bool {
		self::read_form();
		if ( self::$is_repair || ( isset( self::$inherited[ $product_id ] ) && ! self::get_group( $product_id ) ) ) {
			return null;
		}
		return self::$answers[ $product_id ] ?? null;
	}

	/**
	 * Set the answer of an API client for an item, saved or about to be. A product becomes available with its first
	 * variation. A yes for a product is also for the variations that are sold through its stock, never for the others.
	 *
	 * @param bool|null $answer Null for no answer.
	 */
	public static function set_answer( \WC_Product $product, ?bool $answer ): void {
		unset( self::$answers[ $product->get_id() ], self::$inherited[ $product->get_id() ] );
		if ( null === $answer || null === self::count( $product->get_id() ) ) {
			return;
		}
		self::$answers[ $product->get_id() ] = $answer;
		if ( $product->is_type( 'variation' ) ) {
			self::$answers[ $product->get_parent_id() ] = $answer || ! empty( self::$answers[ $product->get_parent_id() ] );
		} elseif ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $id ) {
				$variation = $answer ? wc_get_product( $id ) : null;
				$is_shared = $answer && Stock::get_shared_id_of( $id );
				if ( ! $answer || $is_shared || ( $variation && true === $product->managing_stock() && ! $variation->get_manage_stock( 'edit' ) ) ) {
					self::$answers += array( $id => $answer );
					if ( $is_shared ) {
						self::$inherited[ $id ] = true;
					}
				}
			}
		}
	}

	/**
	 * After an API client's change: tell the customers if the client said so, whether or not the stock status changed.
	 */
	public static function follow_answer( int $product_id ): void {
		foreach ( array_keys( self::$answers, true, true ) as $id ) {
			if ( ( $id === $product_id || wp_get_post_parent_id( $id ) === $product_id ) && self::get_answer( $id ) ) {
				self::tell( $id );
			}
		}
	}

	/**
	 * Save an item that this plugin repairs, or whose customers may have been told already. No answer counts for it: it is
	 * chance whose request repairs it.
	 *
	 * @param int      $id     Product or variation.
	 * @param bool     $again  Whether a request before this one did not finish. The item can be available since then.
	 * @param callable $repair Saves the item.
	 */
	public static function repair( int $id, bool $again, callable $repair ): void {
		self::$is_repair = true;
		try {
			$repair();
		} finally {
			self::$is_repair = false;
			$ids = $again ? array_filter( array( $id, (int) wp_get_post_parent_id( $id ), ...( Stock::has_pool_meta( $id ) ? self::get_sharing( $id ) : array() ) ) ) : array();
			foreach ( $ids as $one ) {
				if ( self::count( $one ) && self::read_offer( $one )['for_sale'] ) {
					self::ask( $one );
				}
			}
		}
	}

	/* ---- When a merchant changes an item ---- */

	/**
	 * Whether somebody changes items in the admin or with an app, and is asked about every increase, also of an item that is
	 * for sale already. Everything there counts that is not about an order. From other changes, only the ones that would
	 * send messages get to the list.
	 */
	private static function is_merchant(): bool {
		if ( self::$is_repair || self::$is_job || wp_doing_cron() || ! self::is_asking() || ! did_action( 'set_current_user' ) || ! current_user_can( 'edit_products' ) ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			// Without a key somebody signed in: with a phone app, or in the browser, as WooCommerce's own admin pages do.
			return ! self::$has_api_key && ! self::$is_order_route;
		}
		return is_admin() && ! self::is_order_request();
	}

	/**
	 * Cancelled orders, refunds and edited orders. Stock that returns with them is not a merchant's change to the item.
	 */
	private static function is_order_request(): bool {
		// phpcs:disable WordPress.Security.NonceVerification -- Only to tell pages apart.
		$value  = static fn( string $name ): string => isset( $_REQUEST[ $name ] ) && is_scalar( $_REQUEST[ $name ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $name ] ) ) : '';
		$post   = absint( $value( 'post_ID' ) ?: $value( 'post' ) );
		$action = $value( 'action' );
		// phpcs:enable
		return str_starts_with( $value( 'page' ), 'wc-orders' )
			|| 'shop_order' === ( $post ? get_post_type( $post ) : $value( 'post_type' ) )
			|| ( wp_doing_ajax() && preg_match( '/^woocommerce_(?!product_ordering).*(order|refund)/', $action ) );
	}

	/**
	 * The answer that was given in the product editor or on the order screen. It counts for the items the question named.
	 * What is asked about here is saved by WordPress and WooCommerce, which check the nonce and the capability.
	 */
	private static function read_form(): void {
		if ( self::$is_form_read || self::$is_job || ! is_admin() || ! did_action( 'set_current_user' ) ) {
			return;
		}
		self::$is_form_read = true;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- See above.
		$answer = $_POST[ self::ANSWER_FIELD ] ?? '';
		$items  = $_POST[ self::ITEMS_FIELD ] ?? '';
		// phpcs:enable
		if ( in_array( $answer, array( 'yes', 'no' ), true ) && is_string( $items ) ) {
			$items         = array_filter( wp_parse_id_list( $items ), static fn( int $id ): bool => current_user_can( 'edit_post', $id ) );
			self::$answers = array_fill_keys( $items, 'yes' === $answer );
			self::$named   = 'yes' === $answer ? $items : array();
		}
	}

	/**
	 * Keep what an item offers before it changes, and everything that changes with it.
	 *
	 * @param \WC_Product|int $product Product or its ID.
	 */
	public static function remember( $product ): void {
		if ( ! self::is_merchant() ) {
			return;
		}
		$id = $product instanceof \WC_Product ? $product->get_id() : (int) $product;
		if ( ! $id || ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		self::remember_one( $id );
		self::remember_one( (int) wp_get_post_parent_id( $id ) );
		$product = $product instanceof \WC_Product ? $product : wc_get_product( $id );
		if ( $product && $product->is_type( 'variable' ) ) {
			array_map( array( __CLASS__, 'remember_one' ), $product->get_children() );
		}
	}

	private static function remember_one( int $id ): void {
		if ( $id && ! array_key_exists( $id, self::$before ) ) {
			self::$before[ $id ] = self::count( $id ) ? self::read_offer( $id ) : null;
		}
	}

	/**
	 * What a shopper can get, from the stored values. An item is listed when only its stock or its product can keep it
	 * from being for sale.
	 *
	 * @return array{listed: bool, for_sale: bool, backorder: bool, ready: float, made_to_order: int, shares: bool, number: int, state: string, name: string}
	 *         "shares" says whether it sells the units that can be made for the whole product, "number" is the count of the product.
	 */
	private static function read_offer( int $id ): array {
		Stock::forget_caches( $id );
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return array(
				'listed'        => false,
				'for_sale'      => false,
				'backorder'     => false,
				'ready'         => 0.0,
				'made_to_order' => 0,
				'shares'        => false,
				'number'        => 0,
				'state'         => 'out_of_stock',
				'name'          => '',
			);
		}
		// WooCommerce lets a merchant buy what is not published yet.
		$is_listed = 'publish' === $product->get_status() && $product->is_purchasable();
		$is_pool   = Stock::is_pool( $product );
		$number    = Stock::get_pool_quantity( $product->get_parent_id() ?: $id );
		$is_shared = $is_pool || Stock::get_shared_id( $product );
		return array(
			'listed'        => $is_listed,
			'for_sale'      => $is_listed && $product->is_in_stock() && ( ! $product->get_parent_id() || 'publish' === get_post_status( $product->get_parent_id() ) ),
			'backorder'     => 'onbackorder' === $product->get_stock_status(),
			'ready'         => match ( true ) {
				$is_pool || Stock::has_pool_only( $product ) => 0.0,
				(bool) $product->managing_stock()            => (float) $product->get_stock_quantity(),
				default                                      => 0.0,
			},
			'made_to_order' => match ( true ) {
				$is_shared                   => $number,
				Stock::is_bucket( $product ) => Stock::get_made_to_order_quantity( $product ),
				default                      => 0,
			},
			'shares'        => (bool) $is_shared,
			'number'        => $number,
			'state'         => $is_pool && $number > 0 ? 'made_to_order' : ( $product->is_type( 'variable' ) ? '' : Stock::get_state( $product ) ),
			'name'          => html_entity_decode( wp_strip_all_tags( $product->get_title() . ( $product->is_type( 'variation' ) ? ' - ' . Admin::variation_name( $product ) : '' ) ), ENT_QUOTES ),
		);
	}

	/**
	 * Add the ID to names that several items have, such as variations for any value of every attribute.
	 *
	 * @param array<int, array> $items Offers by product ID.
	 * @return array<int, array>
	 */
	private static function tell_apart( array $items ): array {
		$times = array_count_values( array_column( $items, 'name' ) );
		foreach ( $items as $id => $item ) {
			if ( $times[ $item['name'] ] > 1 ) {
				$items[ $id ]['name'] .= " (#$id)";
			}
		}
		return $items;
	}

	/**
	 * The stock status changes to in stock, and a yes is known: whoever tells the customers does it now. When the item is
	 * sold out, its question is gone.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $status     New stock status.
	 */
	public static function note_status( $product_id, $status ): void {
		$product_id = (int) $product_id;
		if ( 'instock' === $status && self::get_answer( $product_id ) && self::read_offer( $product_id )['for_sale'] ) {
			self::$told[ $product_id ] = true;
		} elseif ( 'outofstock' === $status && has_filter( 'cwcc_waiting_customers' ) ) {
			delete_post_meta( $product_id, self::QUESTION_META );
		}
	}

	/**
	 * After the changes of a merchant: do what the answer says, or ask.
	 */
	public static function settle(): void {
		foreach ( array_filter( self::$before ) as $id => $before ) {
			$offer   = self::read_offer( $id );
			$is_more = ! $before['for_sale'];
			if ( $before['shares'] !== $offer['shares'] ) {
				// The same number means something else now. That gives nobody more units.
				$is_more = $is_more || $offer['number'] > $before['number'];
			} else {
				$is_more = $is_more || $offer['ready'] > $before['ready'] || $offer['made_to_order'] > $before['made_to_order'] || ( $before['backorder'] && ! $offer['backorder'] );
			}
			if ( ! $offer['for_sale'] || ! $is_more ) {
				continue; // Also with a yes: the variation panels were saved and told in a request of their own.
			}
			match ( self::get_answer( $id ) ) {
				true  => self::tell( $id ),
				false => delete_post_meta( $id, self::QUESTION_META ),
				null  => self::ask( $id, $before['for_sale'] && $offer['number'] <= $before['number'] ),
			};
		}
	}

	/**
	 * Put an item on the list, right when its message is held back. Of two requests at the same moment both may do it:
	 * it is one entry, and an answer removes both.
	 *
	 * @param bool $is_own Whether only the item has more units, not its product for all variations.
	 */
	private static function ask( int $id, bool $is_own = false ): void {
		if ( ! self::is_asking() || ! self::count( $id ) ) {
			return;
		}
		$row = array( 'since' => time() ) + ( ! $is_own && self::get_group( $id ) ? array( 'pool' => true ) : array() );
		if ( '' !== self::$order_number ) {
			$row['order'] = self::$order_number;
		} elseif ( self::$has_api_key ) {
			$row['api'] = true;
		}
		if ( ! add_post_meta( $id, self::QUESTION_META, $row, true ) && isset( $row['pool'] ) && ! self::is_about_pool( $id ) ) {
			update_post_meta( $id, self::QUESTION_META, $row );
		}
	}

	private static function is_about_pool( int $id ): bool {
		$row = get_post_meta( $id, self::QUESTION_META, true );
		return is_array( $row ) && isset( $row['pool'] );
	}

	/**
	 * @param bool      $can   Value of the filter, not changed.
	 * @param \WC_Order $order Order that returns units.
	 * @return bool
	 */
	public static function note_order( $can, $order ) {
		self::$order_number = $order instanceof \WC_Order ? (string) $order->get_order_number() : '';
		return $can;
	}

	public static function forget_order(): void {
		self::$order_number = '';
	}

	/**
	 * The page was out of date and WooCommerce refused a change: say that the yes was not followed.
	 */
	public static function report_refused(): void {
		self::read_form();
		if ( ! self::$named || self::is_order_request() || ! class_exists( '\WC_Admin_Meta_Boxes', false ) || ! \WC_Admin_Meta_Boxes::$meta_box_errors ) {
			return;
		}
		self::settle();
		$names = array();
		foreach ( self::$named as $id ) {
			if ( ! isset( self::$told[ $id ] ) && self::count( $id ) ) {
				$one           = self::get_group( $id ) ?: $id;
				$names[ $one ] = self::read_offer( $one );
			}
		}
		self::$named = array();
		$names       = array_column( self::tell_apart( $names ), 'name' );
		if ( $names ) {
			/* translators: %s: products or variations */
			\WC_Admin_Meta_Boxes::add_error( esc_html( sprintf( __( 'The save was not complete, so nobody was told about: %s. The customers keep waiting. Check the quantities and save again.', 'casoware-craftclock' ), implode( '; ', $names ) ) ) );
		}
	}

	/**
	 * Tell the customers of an item, once in a request and only if it can be bought.
	 *
	 * @return bool Whether there was somebody to tell.
	 */
	private static function tell( int $id ): bool {
		if ( isset( self::$told[ $id ] ) ) {
			delete_post_meta( $id, self::QUESTION_META );
			return true;
		}
		if ( ! self::count( $id ) || ! self::read_offer( $id )['for_sale'] ) {
			return false;
		}
		self::$told[ $id ]    = true;
		self::$answers[ $id ] = true;
		delete_post_meta( $id, self::QUESTION_META );

		/**
		 * Tell the customers who wait for an item that they can buy it.
		 *
		 * @param int $product_id Product or variation.
		 */
		do_action( 'cwcc_tell_waiting_customers', $id );
		return true;
	}

	public static function start_job(): void {
		self::$is_job = true;
	}

	public static function end_job(): void {
		self::$is_job = false;
	}

	/**
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function note_route( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed
		self::$is_order_route = (bool) preg_match( '#^/wc/store/|/(orders|refunds)(/|$)|/abilities/[^/]+/order#', $request->get_route() );
		return $response;
	}

	/**
	 * @param bool $value Value of the filter, not changed.
	 * @return bool
	 */
	public static function note_api_key( $value ) {
		self::$has_api_key = true;
		return $value;
	}

	/* ---- Question before saving, in the product editor and on the order screen ---- */

	/**
	 * Load the script where somebody waits, and nowhere else.
	 */
	public static function enqueue_script(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! self::is_asking() || ! current_user_can( 'edit_products' ) ) {
			return;
		}
		if ( 'product' === $screen->id ) {
			$data = self::get_product_data( (int) get_the_ID() );
		} elseif ( function_exists( 'wc_get_page_screen_id' ) && wc_get_page_screen_id( 'shop-order' ) === $screen->id ) {
			$data = self::get_order_data( absint( $_GET['id'] ?? get_the_ID() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads.
		} else {
			return;
		}
		if ( ! $data ) {
			return;
		}

		$data['answerField'] = self::ANSWER_FIELD;
		$data['itemsField']  = self::ITEMS_FIELD;
		$data['texts']       = ( $data['texts'] ?? array() ) + array(
			'title'         => __( 'Tell the customers who are waiting?', 'casoware-craftclock' ),
			'intro'         => __( 'They asked to hear when these items can be ordered. A message cannot be taken back.', 'casoware-craftclock' ),
			/* translators: 1: product or variation, 2: number of customers. */
			'one'           => __( '%1$s: %2$s customer waiting', 'casoware-craftclock' ),
			/* translators: 1: product or variation, 2: number of customers. */
			'many'          => __( '%1$s: %2$s customers waiting', 'casoware-craftclock' ),
			'ready_to_ship' => __( 'in stock after saving', 'casoware-craftclock' ),
			'made_to_order' => __( 'made to order after saving', 'casoware-craftclock' ),
			'no'            => __( 'If you do not tell them, they keep waiting, and you are asked again with the next units.', 'casoware-craftclock' ),
			'buttons'       => array( __( 'Save and tell them', 'casoware-craftclock' ), __( 'Save, don’t tell them', 'casoware-craftclock' ), __( 'Cancel', 'casoware-craftclock' ) ),
		);
		wp_enqueue_style( 'cwcc-admin', CWCC_URL . 'assets/css/admin.css', array(), CWCC_VERSION );
		wp_enqueue_script( 'cwcc-waiting-customers', CWCC_URL . 'assets/js/waiting-customers.js', array( 'jquery' ), CWCC_VERSION, true );
		wp_add_inline_script( 'cwcc-waiting-customers', 'var cwccWaitingCustomers = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	private static function get_product_data( int $product_id ): array {
		$items = self::get_items( $product_id );
		return $items ? array(
			'items'     => $items,
			'product'   => $product_id,
			'name'      => self::read_offer( $product_id )['name'],
			'published' => 'publish' === get_post_status( $product_id ),
			'repeated'  => Back_In_Stock_Notifier::count_people_of_parent( $product_id ),
			'action'    => self::REFRESH_ACTION,
			'nonce'     => wp_create_nonce( self::REFRESH_ACTION ),
		) : array();
	}

	/**
	 * For each line of an order: the sold-out items that somebody waits for and that return with its units. With the stock
	 * of the product, these are also other variations.
	 */
	private static function get_order_data( int $order_id ): array {
		$order = wc_get_order( $order_id );
		$lines = array();
		foreach ( $order instanceof \WC_Order ? $order->get_items() : array() as $line_id => $line ) {
			$product = $line->get_meta( '_reduced_stock' ) ? $line->get_product() : null;
			if ( ! $product ) {
				continue;
			}
			$pool = Order_Stock::get_pool_id( $line ) ?: ( Stock::has_pool_only( $product ) ? $product->get_parent_id() : 0 );
			if ( Stock::has_pool_meta( $pool ) ) {
				// The units come back for all variations that share them: one question, about the product.
				$items = array_filter( self::get_items( $pool ), static fn( array $item ): bool => ! $item['for_sale'] && $item['shares'] );
				if ( $items ) {
					$lines[ $line_id ][] = array(
						'id'      => implode( ',', array_keys( $items ) ),
						'name'    => self::read_offer( $pool )['name'],
						'waiting' => self::count_each( $pool, array_keys( $items ) ),
					);
				}
				continue;
			}
			$owner = $product->get_stock_managed_by_id();
			foreach ( self::get_items( $owner ) as $id => $item ) {
				if ( ! $item['for_sale'] && ( $id === $product->get_id() || ( $item['shared'] && $owner !== $product->get_id() ) ) ) {
					$lines[ $line_id ][] = array(
						'id'      => $id,
						'name'    => $item['name'],
						'waiting' => $item['waiting'],
					);
				}
			}
		}
		$back = __( 'Go back', 'casoware-craftclock' );
		return $lines ? array(
			'lines' => $lines,
			'texts' => array(
				'refund' => array( __( 'Refund and tell them', 'casoware-craftclock' ), __( 'Refund, don’t tell them', 'casoware-craftclock' ), $back ),
				'cancel' => array( __( 'Cancel the order and tell them', 'casoware-craftclock' ), __( 'Cancel the order, don’t tell them', 'casoware-craftclock' ), $back ),
			),
		) : array();
	}

	/**
	 * The items of a product that somebody waits for: the product itself and its variations.
	 *
	 * @return array<int, array>
	 */
	private static function get_items( int $product_id ): array {
		$product = wc_get_product( $product_id );
		$ids     = $product ? array( $product_id, ...( $product->is_type( 'variable' ) ? $product->get_children() : array() ) ) : array();
		$items   = array();
		foreach ( $ids as $id ) {
			$count = self::count( $id );
			if ( $count ) {
				$item         = wc_get_product( $id );
				$items[ $id ] = self::read_offer( $id ) + array(
					'waiting' => $count,
					'shared'  => $item && 'parent' === $item->managing_stock(),
					// Whether it sells the units that can be made for the whole product when that has them, and its own units.
					'follows' => $item && $item->is_type( 'variation' ) && Stock::shares_pool( (string) $item->get_meta( Stock::MODE_META, true, 'edit' ), true === $item->get_manage_stock( 'edit' ) ),
					'own'     => $item && true === $item->get_manage_stock( 'edit' ) ? (float) $item->get_stock_quantity( 'edit' ) : 0.0,
					'sold_as' => $item && Stock::is_made_to_order( $item ) ? 'made_to_order' : 'ready_to_ship',
				);
			}
		}
		return self::tell_apart( $items );
	}

	/**
	 * Ajax: the items after a save that did not load the page again.
	 */
	public static function send_current(): void {
		check_ajax_referer( self::REFRESH_ACTION, 'security' );
		$product_id = absint( $_POST['product_id'] ?? 0 );
		if ( ! current_user_can( 'edit_product', $product_id ) ) {
			wp_die( -1, 403 );
		}
		wp_send_json_success( (object) self::get_items( $product_id ) );
	}

	/* ---- The list ---- */

	/**
	 * Items whose question is open: they are for sale and somebody waits. Runs on every admin page for the menu, so it
	 * reads only items on the list and loads no products.
	 *
	 * @return array<int, int[]> For each row the items that it asks about, by the item it names. That is the product itself for
	 *                           the variations that sell its units that can be made.
	 */
	private static function get_open(): array {
		if ( ! self::is_asking() || ! current_user_can( 'edit_products' ) ) {
			return array();
		}
		$parents = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'id=>parent',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Few items have the first key.
					array(
						'key'     => self::QUESTION_META,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => '_stock_status',
						'value'   => 'outofstock',
						'compare' => '!=',
					),
					array(
						'key'     => '_price',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);
		_prime_post_caches( array_filter( array( ...array_keys( $parents ), ...array_values( $parents ) ) ), false, false );
		$open   = array_filter(
			array_keys( $parents ),
			static fn( int $id ): bool => ( ! $parents[ $id ] || 'publish' === get_post_status( $parents[ $id ] ) ) && current_user_can( 'edit_post', $id ) && self::count( $id )
		);
		$groups = array_combine( $open, array_map( array( __CLASS__, 'get_group' ), $open ) );
		$shared = array_flip( array_filter( array_map( static fn( int $id ): int => self::is_about_pool( $id ) ? $groups[ $id ] : 0, $open ) ) );
		$rows   = array();
		foreach ( $groups as $id => $group ) {
			$rows[ isset( $shared[ $group ] ) ? $group : $id ][] = $id;
		}
		return $rows;
	}

	/**
	 * The usual count for a menu entry, as HTML. Empty when no question is open.
	 */
	public static function get_menu_count(): string {
		$count = count( self::get_open() );
		return $count ? sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$count,
			esc_html( number_format_i18n( $count ) ),
			/* translators: %s: number of items */
			esc_html( sprintf( _n( '%s item to decide about', '%s items to decide about', $count, 'casoware-craftclock' ), number_format_i18n( $count ) ) )
		) : '';
	}

	/**
	 * The list on the settings screen, and what became of the last answer.
	 */
	public static function render_list(): void {
		if ( ! self::is_asking() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only a message.
		$told   = absint( $_GET['cwcc_told'] ?? 0 );
		$missed = absint( $_GET['cwcc_not_told'] ?? 0 );
		// phpcs:enable
		if ( $told ) {
			/* translators: %s: number of items */
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( _n( 'The customers waiting for %s item are being told.', 'The customers waiting for %s items are being told.', $told, 'casoware-craftclock' ), number_format_i18n( $told ) ) ) );
		}
		if ( $missed ) {
			/* translators: %s: number of items */
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( sprintf( _n( 'Nobody was told about %s item: it cannot be bought any more, nobody is waiting any more, or somebody else has answered.', 'Nobody was told about %s items: they cannot be bought any more, nobody is waiting any more, or somebody else has answered.', $missed, 'casoware-craftclock' ), number_format_i18n( $missed ) ) ) );
		}

		$open  = self::get_open();
		$items = array();
		foreach ( array_keys( array_slice( $open, 0, self::ROWS_PER_PAGE, true ) ) as $id ) {
			$items[ $id ] = self::read_offer( $id );
		}
		$items  = self::tell_apart( $items );
		$yes    = __( 'Tell them now', 'casoware-craftclock' );
		$no     = __( 'Not yet', 'casoware-craftclock' );
		$button = static function ( string $id, string $value, string $text, string $label ): void {
			printf( '<button type="submit" class="button" name="answer[%s]" value="%s" aria-label="%s">%s</button> ', esc_attr( $id ), esc_attr( $value ), esc_attr( $label ), esc_html( $text ) );
		};
		?>
		<h2><?php esc_html_e( 'Waiting for your answer', 'casoware-craftclock' ); ?></h2>
		<?php
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'No emails are held back.', 'casoware-craftclock' ) . '</p>';
			return;
		}
		?>
		<p><?php esc_html_e( 'These items can be bought again, and nobody has been told. A message cannot be taken back. With “Not yet” the customers keep waiting, and you are asked again with the next units.', 'casoware-craftclock' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ANSWER_ACTION ); ?>">
			<input type="hidden" name="items" value="<?php echo esc_attr( implode( ',', array_keys( $items ) ) ); ?>">
			<?php wp_nonce_field( self::ANSWER_ACTION ); ?>
			<table class="widefat striped cwcc-waiting">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Item', 'casoware-craftclock' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Waiting', 'casoware-craftclock' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Now', 'casoware-craftclock' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Since', 'casoware-craftclock' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Tell the customers?', 'casoware-craftclock' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $items as $id => $item ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( (string) get_edit_post_link( wp_get_post_parent_id( $id ) ?: $id ) ); ?>"><?php echo esc_html( $item['name'] ); ?></a></td>
							<td data-label="<?php esc_attr_e( 'Waiting', 'casoware-craftclock' ); ?>"><?php echo esc_html( number_format_i18n( self::count_each( $id, $open[ $id ] ) ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'Now', 'casoware-craftclock' ); ?>"><?php echo esc_html( self::describe_offer( $item ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'Since', 'casoware-craftclock' ); ?>"><?php echo esc_html( self::describe_question( $open[ $id ][0] ) ); ?></td>
							<td>
								<?php
								$button( (string) $id, 'yes', $yes, "$yes: {$item['name']}" );
								$button( (string) $id, 'no', $no, "$no: {$item['name']}" );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			if ( count( $items ) > 1 ) {
				$all = __( 'Tell all of them now', 'casoware-craftclock' );
				$not = __( 'Not yet, for all', 'casoware-craftclock' );
				echo '<p>';
				$button( 'all', 'yes', $all, $all );
				$button( 'all', 'no', $not, $not );
				if ( count( $open ) > count( $items ) ) {
					/* translators: %s: number of items */
					echo esc_html( sprintf( __( '%s more follow after your answers.', 'casoware-craftclock' ), number_format_i18n( count( $open ) - count( $items ) ) ) );
				}
				echo '</p>';
			}
			?>
		</form>
		<?php
	}

	/**
	 * What a shopper gets now, with the number of units if there is one.
	 */
	private static function describe_offer( array $offer ): string {
		if ( $offer['backorder'] ) {
			return __( 'On backorder', 'casoware-craftclock' );
		}
		$is_made = 'made_to_order' === $offer['state'];
		$text    = $is_made ? __( 'Made to order', 'casoware-craftclock' ) : __( 'In stock', 'casoware-craftclock' );
		$units   = $is_made && $offer['made_to_order'] ? $offer['made_to_order'] : $offer['ready'];
		return $units > 0 ? "$text: " . number_format_i18n( $units ) : $text;
	}

	/**
	 * When and why an item came to the list. Questions of development versions do not have that.
	 */
	private static function describe_question( int $id ): string {
		$row = get_post_meta( $id, self::QUESTION_META, true );
		if ( ! is_array( $row ) ) {
			return '';
		}
		$text = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $row['since'] ?? 0 ) );
		if ( isset( $row['order'] ) ) {
			/* translators: %s: order number */
			$text .= ' · ' . sprintf( __( 'Order #%s', 'casoware-craftclock' ), $row['order'] );
		} elseif ( isset( $row['api'] ) ) {
			$text .= ' · ' . __( 'API', 'casoware-craftclock' );
		}
		return $text;
	}

	/**
	 * An answer from the list.
	 */
	public static function handle_answer(): void {
		check_admin_referer( self::ANSWER_ACTION );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do this.', 'casoware-craftclock' ), 403 );
		}

		$answers = isset( $_POST['answer'] ) && is_array( $_POST['answer'] ) ? map_deep( wp_unslash( $_POST['answer'] ), 'sanitize_key' ) : array();
		if ( isset( $answers['all'] ) ) {
			// Only what was on the page.
			$items   = isset( $_POST['items'] ) && is_string( $_POST['items'] ) ? sanitize_text_field( wp_unslash( $_POST['items'] ) ) : '';
			$answers = array_fill_keys( wp_parse_id_list( $items ), $answers['all'] );
		}

		$told   = 0;
		$missed = 0;
		$open   = self::get_open();
		foreach ( $answers as $id => $answer ) {
			$id = absint( $id );
			if ( ! current_user_can( 'edit_post', $id ) || ! in_array( $answer, array( 'yes', 'no' ), true ) ) {
				continue;
			}
			$is_told = false;
			foreach ( $open[ $id ] ?? array( $id ) as $one ) {
				// Of two people who answer at the same moment, only one removes the question.
				$is_first = delete_post_meta( $one, self::QUESTION_META );
				$is_told  = ( $is_first && 'yes' === $answer && self::tell( $one ) ) || $is_told;
			}
			if ( 'yes' === $answer ) {
				$is_told ? ++$told : ++$missed;
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'cwcc_told'     => $told ?: false,
					'cwcc_not_told' => $missed ?: false,
				),
				Settings::get_url( 'restock' )
			)
		);
		exit;
	}

	/**
	 * @param string[] $args Query arguments that WordPress removes from the address.
	 * @return string[]
	 */
	public static function removable_query_args( $args ) {
		return array_merge( (array) $args, array( 'cwcc_told', 'cwcc_not_told' ) );
	}

	/**
	 * @param string[] $keys Meta keys that a duplicate of a product does not get.
	 * @return string[]
	 */
	public static function exclude_from_copy( $keys ) {
		return array_merge( (array) $keys, array( self::QUESTION_META ) );
	}
}
