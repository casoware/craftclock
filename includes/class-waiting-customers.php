<?php
/**
 * Ask the merchant before customers who wait for an item are told that it can be bought.
 *
 * The plugin keeps no list of customers and sends no messages. A plugin or script that does connects with:
 * - filter cwcc_waiting_customers( int $count, int $product_id ): how many customers wait for the item;
 * - filter cwcc_may_tell_waiting_customers( bool $may, int $product_id ): ask it before telling anybody because of a change
 *   of stock. true after a yes, false after a no and while a merchant still has to answer, otherwise the value passed in;
 * - action cwcc_tell_waiting_customers( int $product_id ): tell them now, a merchant or API client said yes.
 *
 * An answer counts for one request and is not stored. When a merchant could not be asked before saving, the question is
 * stored, and it decides nothing by itself.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Waiting_Customers {
	/** On the item, one row for each user who still has to answer. 0 stands for everybody who may edit the item. */
	private const QUESTION_META = '_cwcc_waiting_question';

	/** Fields of the forms: yes or no, and the IDs of the items the question named. */
	private const ANSWER_FIELD = 'cwcc_tell_waiting_customers';
	private const ITEMS_FIELD  = 'cwcc_waiting_items';

	/** Items in one notice. An import can raise hundreds. */
	private const QUESTIONS_PER_PAGE = 20;

	private const ANSWER_ACTION  = 'cwcc_answer_waiting_customers';
	private const REFRESH_ACTION = 'cwcc_waiting_customers';

	/** @var array<int, bool> Answers for this request. */
	private static array $answers = array();
	private static bool $is_form_read = false;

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

		add_action( 'transition_post_status', array( __CLASS__, 'ask_after_schedule' ), 10, 3 );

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
		add_action( 'admin_notices', array( __CLASS__, 'render_notices' ) );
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
	 * @param bool $may        Answer when there is none.
	 * @param int  $product_id Product or variation.
	 * @return bool
	 */
	public static function may_tell( $may, $product_id ) {
		$product_id = (int) $product_id;
		$has_to_ask = self::has_to_ask(); // Reads the form, too.
		if ( isset( self::$answers[ $product_id ] ) && ! self::$is_repair ) {
			return self::$answers[ $product_id ] && self::read_offer( $product_id )['for_sale'];
		}
		if ( $has_to_ask && ! array_key_exists( $product_id, self::$before ) ) {
			// Reported by something else than a save. Ask if it can be bought.
			self::$before[ $product_id ] = self::nothing();
		}
		return $has_to_ask ? false : $may;
	}

	/**
	 * Set the answer of an API client for an item, saved or about to be. A product becomes available with its first
	 * variation. A yes for a product is also for the variations that are sold through its stock, never for the others.
	 *
	 * @param bool|null $answer Null for no answer.
	 */
	public static function set_answer( \WC_Product $product, ?bool $answer ): void {
		unset( self::$answers[ $product->get_id() ] );
		if ( null === $answer || null === self::count( $product->get_id() ) ) {
			return;
		}
		self::$answers[ $product->get_id() ] = $answer;
		if ( $product->is_type( 'variation' ) ) {
			self::$answers[ $product->get_parent_id() ] = $answer || ! empty( self::$answers[ $product->get_parent_id() ] );
		} elseif ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $id ) {
				$variation = $answer ? wc_get_product( $id ) : null;
				if ( ! $answer || ( $variation && true === $product->managing_stock() && ! $variation->get_manage_stock( 'edit' ) ) ) {
					self::$answers += array( $id => $answer );
				}
			}
		}
	}

	/**
	 * After an API client's change: tell the customers if the client said so, whether or not the stock status changed.
	 */
	public static function follow_answer( int $product_id ): void {
		foreach ( array_keys( self::$answers, true, true ) as $id ) {
			if ( $id === $product_id || wp_get_post_parent_id( $id ) === $product_id ) {
				self::tell( $id );
			}
		}
	}

	/**
	 * Save an item that this plugin repairs, or whose customers may have been told already. Nobody is told, and everybody
	 * who may edit the item is asked: it is chance whose request repairs it.
	 *
	 * @param int      $id     Product or variation.
	 * @param bool     $again  Whether a request before this one did not finish. The item can be available since then.
	 * @param callable $repair Saves the item.
	 */
	public static function repair( int $id, bool $again, callable $repair ): void {
		$before          = self::$before;
		self::$before    = array();
		self::$is_repair = true;
		try {
			if ( $again ) {
				foreach ( array_filter( array( $id, (int) wp_get_post_parent_id( $id ) ) ) as $one ) {
					self::$before[ $one ] = self::nothing();
				}
			}
			$repair();
		} finally {
			try {
				self::settle(); // Also after an error, which can come when the item is available already.
			} finally {
				self::$is_repair = false;
				self::$before    = $before; // Whatever else this request changes is not a repair.
			}
		}
	}

	/* ---- When a merchant changes an item ---- */

	/**
	 * Whether somebody works in the admin and has to be asked first. Everything there counts that is not about an order,
	 * so that a page of another plugin asks too rather than telling customers without an answer.
	 */
	private static function has_to_ask(): bool {
		if ( ! has_filter( 'cwcc_waiting_customers' ) ) {
			return false;
		}
		if ( self::$is_repair ) {
			return true;
		}
		if ( self::$is_job || wp_doing_cron() || ! did_action( 'set_current_user' ) || ! current_user_can( 'edit_products' ) ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			// Without a key somebody signed in: with a phone app, or in the browser, as WooCommerce's own admin pages do.
			return ! self::$has_api_key && ! self::$is_order_route;
		}
		if ( ! is_admin() || self::is_order_request() ) {
			return false;
		}
		self::read_form();
		return true;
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
	 * The answer that was given in the editor. It counts for the items the question named. What is asked about here is
	 * saved by WordPress and WooCommerce, which check the nonce and the capability.
	 */
	private static function read_form(): void {
		if ( self::$is_form_read ) {
			return;
		}
		self::$is_form_read = true;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- See above.
		$answer = $_POST[ self::ANSWER_FIELD ] ?? '';
		$items  = $_POST[ self::ITEMS_FIELD ] ?? '';
		// phpcs:enable
		if ( in_array( $answer, array( 'yes', 'no' ), true ) && is_string( $items ) ) {
			self::$answers = array_fill_keys( wp_parse_id_list( $items ), 'yes' === $answer );
			self::$named   = 'yes' === $answer ? wp_parse_id_list( $items ) : array();
		}
	}

	/**
	 * Keep what an item offers before it changes, and everything that changes with it.
	 *
	 * @param \WC_Product|int $product Product or its ID.
	 */
	public static function remember( $product ): void {
		if ( ! self::has_to_ask() ) {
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
	 * @return array{listed: bool, for_sale: bool, backorder: bool, ready: float, made_to_order: int, state: string, name: string}
	 */
	private static function read_offer( int $id ): array {
		Stock::forget_caches( $id );
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return self::nothing();
		}
		// WooCommerce lets a merchant buy what is not published yet.
		$is_listed = 'publish' === $product->get_status() && $product->is_purchasable();
		return array(
			'listed'        => $is_listed,
			'for_sale'      => $is_listed && $product->is_in_stock() && ( ! $product->get_parent_id() || 'publish' === get_post_status( $product->get_parent_id() ) ),
			'backorder'     => 'onbackorder' === $product->get_stock_status(),
			'ready'         => $product->managing_stock() ? (float) $product->get_stock_quantity() : 0.0,
			'made_to_order' => Stock::is_bucket( $product ) ? Stock::get_made_to_order_quantity( $product ) : 0,
			'state'         => $product->is_type( 'variable' ) ? '' : Stock::get_state( $product ),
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

	private static function nothing(): array {
		return array(
			'listed'        => false,
			'for_sale'      => false,
			'backorder'     => false,
			'ready'         => 0.0,
			'made_to_order' => 0,
			'state'         => 'out_of_stock',
			'name'          => '',
		);
	}

	/**
	 * The stock status changes to in stock, and a yes is known. Whoever tells the customers does it now.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $status     New stock status.
	 */
	public static function note_status( $product_id, $status ): void {
		if ( 'instock' === $status && self::may_tell( false, $product_id ) ) {
			self::$told[ (int) $product_id ] = true;
		}
	}

	/**
	 * After the changes of a merchant: do what the answer says, or ask.
	 */
	public static function settle(): void {
		foreach ( array_filter( self::$before ) as $id => $before ) {
			$offer   = self::read_offer( $id );
			$is_more = ! $before['for_sale'] || $offer['ready'] > $before['ready'] || $offer['made_to_order'] > $before['made_to_order'] || ( $before['backorder'] && ! $offer['backorder'] );
			if ( ! $offer['for_sale'] || ! $is_more ) {
				continue; // Also with a yes: the variation panels were saved and told in a request of their own.
			}
			if ( self::$is_repair ) {
				if ( self::count( $id ) ) {
					self::ask_later( $id, 0 );
				}
			} elseif ( ! empty( self::$answers[ $id ] ) ) {
				self::tell( $id );
			} elseif ( isset( self::$answers[ $id ] ) ) {
				self::close_question( $id );
			} elseif ( self::count( $id ) ) {
				self::ask_later( $id, get_current_user_id() );
			}
		}
	}

	/**
	 * Store the question for a user, 0 for everybody who may edit the item.
	 */
	private static function ask_later( int $id, int $user ): void {
		if ( ! in_array( (string) $user, get_post_meta( $id, self::QUESTION_META ), true ) ) {
			add_post_meta( $id, self::QUESTION_META, $user );
		}
	}

	/**
	 * After a no: this user is not asked any more. The questions to other users stay.
	 */
	private static function close_question( int $id ): void {
		foreach ( array( '0', (string) get_current_user_id() ) as $user ) {
			delete_post_meta( $id, self::QUESTION_META, $user );
		}
	}

	/**
	 * A scheduled product goes live, and nobody saves it: its author is asked. A merchant who saves it is asked by
	 * settle(). A request with an API key that has no answer tells nobody and asks nobody, as with all it changes.
	 *
	 * @param string   $status New status.
	 * @param string   $former Former status.
	 * @param \WP_Post $post   Post.
	 */
	public static function ask_after_schedule( $status, $former, $post ): void {
		if ( 'publish' !== $status || 'future' !== $former || 'product' !== $post->post_type || ! has_filter( 'cwcc_waiting_customers' ) ) {
			return;
		}
		if ( self::$has_api_key || ( self::has_to_ask() && array_key_exists( $post->ID, self::$before ) ) ) {
			return;
		}
		$product = wc_get_product( $post->ID );
		$ids     = $product && $product->is_type( 'variable' ) ? $product->get_children() : array();
		foreach ( array( $post->ID, ...$ids ) as $id ) {
			if ( false !== ( self::$answers[ $id ] ?? null ) && self::count( $id ) && self::read_offer( $id )['for_sale'] ) {
				self::ask_later( $id, user_can( (int) $post->post_author, 'edit_post', $id ) ? (int) $post->post_author : 0 );
			}
		}
	}

	/**
	 * The page was out of date and WooCommerce refused a change: say that the yes was not followed.
	 */
	public static function report_refused(): void {
		if ( ! self::$named || ! class_exists( '\WC_Admin_Meta_Boxes', false ) || ! \WC_Admin_Meta_Boxes::$meta_box_errors ) {
			return;
		}
		self::settle();
		$names = array();
		foreach ( self::$named as $id ) {
			if ( ! isset( self::$told[ $id ] ) && self::count( $id ) ) {
				$names[ $id ] = self::read_offer( $id );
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

	/* ---- Question before saving, in the product editor ---- */

	/**
	 * Load the script where somebody waits, and nowhere else.
	 */
	public static function enqueue_script(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'product', 'edit-product' ), true ) || ! has_filter( 'cwcc_waiting_customers' ) ) {
			return;
		}
		$product_id = 'product' === $screen->id ? (int) get_the_ID() : 0;
		$ids        = $product_id ? array( $product_id ) : wp_list_pluck( $GLOBALS['wp_query']->posts ?? array(), 'ID' );
		$items      = array_reduce( $ids, static fn( array $items, $id ): array => $items + self::get_items( (int) $id ), array() );
		if ( ! $items ) {
			return;
		}

		wp_enqueue_style( 'cwcc-admin', CWCC_URL . 'assets/css/admin.css', array(), CWCC_VERSION );
		wp_enqueue_script( 'cwcc-waiting-customers', CWCC_URL . 'assets/js/waiting-customers.js', array( 'jquery' ), CWCC_VERSION, true );
		wp_add_inline_script(
			'cwcc-waiting-customers',
			'var cwccWaitingCustomers = ' . wp_json_encode(
				array(
					'items'       => (object) ( $product_id ? $items : array() ),
					'product'     => $product_id,
					'published'   => $product_id && 'publish' === get_post_status( $product_id ),
					'answerField' => self::ANSWER_FIELD,
					'itemsField'  => self::ITEMS_FIELD,
					'action'      => self::REFRESH_ACTION,
					'nonce'       => wp_create_nonce( self::REFRESH_ACTION ),
					'texts'       => array(
						'title'         => __( 'Tell the customers who are waiting?', 'casoware-craftclock' ),
						'intro'         => __( 'They asked to hear when these items can be ordered. A message cannot be taken back.', 'casoware-craftclock' ),
						/* translators: 1: product or variation, 2: number of customers. */
						'one'           => __( '%1$s: %2$s customer waiting', 'casoware-craftclock' ),
						/* translators: 1: product or variation, 2: number of customers. */
						'many'          => __( '%1$s: %2$s customers waiting', 'casoware-craftclock' ),
						'ready_to_ship' => __( 'in stock after saving', 'casoware-craftclock' ),
						'made_to_order' => __( 'made to order after saving', 'casoware-craftclock' ),
						'no'            => __( 'If you do not tell them, they keep waiting, and you are asked again with the next units.', 'casoware-craftclock' ),
						'yesButton'     => __( 'Save and tell them', 'casoware-craftclock' ),
						'noButton'      => __( 'Save, don’t tell them', 'casoware-craftclock' ),
						'cancelButton'  => __( 'Cancel', 'casoware-craftclock' ),
					),
				)
			) . ';',
			'before'
		);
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
					'sold_as' => $item && Stock::is_made_to_order( $item ) ? 'made_to_order' : 'ready_to_ship',
				);
			}
		}
		return self::tell_apart( $items );
	}

	/**
	 * Ajax: items and open questions, after a save that did not load the page again.
	 */
	public static function send_current(): void {
		check_ajax_referer( self::REFRESH_ACTION, 'security' );
		$product_id = absint( $_POST['product_id'] ?? 0 );
		if ( ! current_user_can( $product_id ? 'edit_product' : 'edit_products', $product_id ) ) {
			wp_die( -1, 403 );
		}
		ob_start();
		self::render_questions();
		wp_send_json_success(
			array(
				'items'  => (object) ( $product_id ? self::get_items( $product_id ) : array() ),
				'notice' => ob_get_clean(),
			)
		);
	}

	/* ---- Question after saving ---- */

	/**
	 * Items the current user still has to answer for, a page of them. The next ones follow after the answers.
	 *
	 * @return array<int, array> Offer with the number of customers, by product ID.
	 */
	private static function get_questions(): array {
		if ( ! has_filter( 'cwcc_waiting_customers' ) || ! current_user_can( 'edit_products' ) ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::QUESTION_META,
						'value'   => array( '0', (string) get_current_user_id() ),
						'compare' => 'IN',
					),
				),
			)
		);

		$questions = array();
		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$count = self::count( $id );
			$offer = $count ? self::read_offer( $id ) : self::nothing();
			if ( ! $offer['for_sale'] ) {
				delete_post_meta( $id, self::QUESTION_META ); // Settled in another way.
				continue;
			}
			$questions[ $id ] = $offer + array( 'waiting' => $count );
			if ( count( $questions ) >= self::QUESTIONS_PER_PAGE ) {
				break;
			}
		}
		return self::tell_apart( $questions );
	}

	/**
	 * Show the open questions, and what became of the last answer.
	 */
	public static function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only a message.
		if ( isset( $_GET['cwcc_told'] ) && current_user_can( 'edit_products' ) ) {
			$told    = absint( $_GET['cwcc_told'] );
			$missed  = absint( $_GET['cwcc_not_told'] ?? 0 );
			$message = $told
				/* translators: %s: number of items */
				? sprintf( _n( 'The customers waiting for %s item are being told.', 'The customers waiting for %s items are being told.', $told, 'casoware-craftclock' ), number_format_i18n( $told ) )
				: '';
			if ( $missed ) {
				/* translators: %s: number of items */
				$message .= ' ' . sprintf( _n( 'Nobody was told about %s item: it cannot be bought any more, or nobody is waiting any more.', 'Nobody was told about %s items: they cannot be bought any more, or nobody is waiting any more.', $missed, 'casoware-craftclock' ), number_format_i18n( $missed ) );
			}
			if ( '' !== $message ) {
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $missed ? 'warning' : 'success', esc_html( trim( $message ) ) );
			}
		}
		// phpcs:enable
		self::render_questions();
	}

	private static function render_questions(): void {
		$questions = self::get_questions();
		if ( ! $questions ) {
			return;
		}
		$states = array(
			'ready_to_ship' => __( 'in stock now', 'casoware-craftclock' ),
			'made_to_order' => __( 'made to order now', 'casoware-craftclock' ),
		);
		$button = static function ( string $name, string $value, string $text, string $label ): void {
			printf( ' <button type="submit" class="button" name="%s" value="%s" aria-label="%s">%s</button>', esc_attr( $name ), esc_attr( $value ), esc_attr( $label ), esc_html( $text ) );
		};
		$yes    = __( 'Tell them now', 'casoware-craftclock' );
		$no     = __( 'Not now', 'casoware-craftclock' );
		?>
		<div class="notice notice-warning cwcc-waiting-customers" tabindex="-1">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ANSWER_ACTION ); ?>">
				<input type="hidden" name="items" value="<?php echo esc_attr( implode( ',', array_keys( $questions ) ) ); ?>">
				<?php wp_nonce_field( self::ANSWER_ACTION, '_wpnonce', false ); // Not the referer: the form can come from an Ajax request. ?>
				<p><strong><?php esc_html_e( 'Customers are waiting for items that can be ordered now. Tell them?', 'casoware-craftclock' ); ?></strong>
				<?php esc_html_e( 'Nobody has been told yet. A message cannot be taken back. With “Not now” they keep waiting, and you are asked again with the next units.', 'casoware-craftclock' ); ?></p>
				<div class="cwcc-questions">
					<?php
					foreach ( $questions as $id => $question ) {
						$text = sprintf(
							/* translators: 1: number of customers, 2: product or variation */
							_n( '%1$s customer waits for %2$s', '%1$s customers wait for %2$s', $question['waiting'], 'casoware-craftclock' ),
							number_format_i18n( $question['waiting'] ),
							$question['name']
						);
						echo '<p>' . esc_html( $text . ( isset( $states[ $question['state'] ] ) ? ' (' . $states[ $question['state'] ] . ')' : '' ) . '.' );
						$button( "answer[$id]", 'yes', $yes, "$yes: {$question['name']}" );
						$button( "answer[$id]", 'no', $no, "$no: {$question['name']}" );
						echo '</p>';
					}
					?>
				</div>
				<?php
				if ( count( $questions ) > 1 ) {
					echo '<p>';
					$button( 'answer[all]', 'yes', __( 'Tell all of them now', 'casoware-craftclock' ), __( 'Tell all of them now', 'casoware-craftclock' ) );
					$button( 'answer[all]', 'no', __( 'Not now, for all', 'casoware-craftclock' ), __( 'Not now, for all', 'casoware-craftclock' ) );
					if ( count( $questions ) >= self::QUESTIONS_PER_PAGE ) {
						echo ' ' . esc_html__( 'If there are more items, they follow after your answer.', 'casoware-craftclock' );
					}
					echo '</p>';
				}
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * The answer to a question after saving.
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
		foreach ( $answers as $id => $answer ) {
			$id   = absint( $id );
			$mine = array_intersect( array( '0', (string) get_current_user_id() ), get_post_meta( $id, self::QUESTION_META ) );
			if ( ! current_user_can( 'edit_post', $id ) || ! in_array( $answer, array( 'yes', 'no' ), true ) ) {
				continue;
			}
			if ( 'no' === $answer ) {
				self::close_question( $id );
				continue;
			}
			// Of two people who answer at the same moment, only one removes the question.
			if ( $mine && delete_post_meta( $id, self::QUESTION_META ) && self::tell( $id ) ) {
				++$told;
			} else {
				++$missed;
			}
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'cwcc_told'     => $told,
					'cwcc_not_told' => $missed ?: false,
				),
				remove_query_arg( array( 'cwcc_told', 'cwcc_not_told' ), wp_get_referer() ?: admin_url( 'edit.php?post_type=product' ) )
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
