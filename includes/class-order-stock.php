<?php
/**
 * What an order promises, and the units it takes from the two counts of an item and returns to them.
 *
 * Handles order lines of items in stock buckets inside WooCommerce's own stock functions. WooCommerce handles the
 * other lines. A line has:
 * - the promise: ready and made-to-order units the shopper was told at checkout,
 * - what it has taken: units it currently holds from each count. "_reduced_stock" is their sum, as in WooCommerce,
 * - the pool that made-to-order units came from, if they were not the item's own. They go back there, whatever the item
 *   is set to by then,
 * - the item both are about. The store can put another item on the line, and the units still belong to the old one,
 * - what is due: a change of the units that somebody else or the database did not let through. It is done later.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

final class Order_Stock {
	const READY_META               = '_cwcc_ready_quantity';
	const MADE_TO_ORDER_META       = '_cwcc_made_to_order_quantity';
	const READY_TAKEN_META         = '_cwcc_ready_taken';
	const MADE_TO_ORDER_TAKEN_META = '_cwcc_made_to_order_taken';
	const PRODUCT_META             = '_cwcc_product_id';

	/** Product whose pool the made-to-order units of a line came from. A line without it took them from the item's own count. */
	const POOL_META = '_cwcc_made_to_order_from';

	/**
	 * What is due, as "line ID:units the line is for:units to return for refunds". The second is empty when only refunds are
	 * due, and does not know about refunds, so that it stays right when another request returns units at the same time.
	 * Copies of a line, on a refund or in a duplicated order, still have the ID of the first line. Nothing is due for them.
	 */
	const DUE_META = '_cwcc_units_due';

	/** Whether something is due for the line that "due" is the DUE_META of. For $wpdb->prepare(). */
	private const IS_DUE_SQL = "due.meta_value LIKE CONCAT( due.order_item_id, ':%%' )";

	/** Value of DUE_META when nothing is due any more. */
	private const NOTHING_DUE = '-';

	/** Statuses in which WooCommerce adjusts the stock when a line is edited. */
	private const ACTIVE_STATUSES = array( 'processing', 'completed', 'on-hold' );

	/** Orders for which the scheduled action was planned since their last change of status in this request, by ID. */
	private static array $planned = array();

	/** The one call that run_woocommerce() is making: name of WooCommerce's function, and the order. */
	private static array $own_call = array();

	/** Order the Checkout block is placing from a cart in this request. */
	private static int $cart_order_id = 0;

	/** What the Checkout block sent about the units and the lead time it showed, see read_shown(). */
	private static array $shown_in_block = array();

	/** Scheduled action that does what could not be done with the stock of an order. */
	const FINISH_ACTION = 'cwcc_finish_order_stock';

	/** Orders for which not even that could be stored: order ID => whether WooCommerce has taken their stock, as before. */
	private static array $unchanged = array();

	/** Whether this is the scheduled action. The order has a note already then. */
	private static bool $is_finishing = false;

	/** Whether the order screen is saving lines. */
	private static bool $is_order_screen = false;

	/** Lines that get another item in this request, by line ID. */
	private static array $replaced = array();

	/** Orders of the lines that are being deleted, by line ID. */
	private static array $deleted = array();

	/** Taken stock that may need mail: product ID => ready units taken. */
	private static array $to_announce = array();

	/** The same for pools: product ID => units before the first change and after the last one. */
	private static array $pools_to_announce = array();

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// Before WooCommerce holds the stock.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'release_older_order' ), 5 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'release_older_block_order' ), 10, 2 );
		// Right after that, before payment.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'confirm_classic_checkout' ), 11 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'forget_promise' ), 30 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'forget_promise' ), 6, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'read_block_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'confirm_store_api_checkout' ), 1 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'confirm_pay_page' ) );

		// Order screen, REST API and everything else that edits orders.
		add_action( 'woocommerce_before_order_item_object_save', array( __CLASS__, 'complete_line' ) );
		add_action( 'woocommerce_before_order_item_object_save', array( __CLASS__, 'remember_item' ), 11 );
		add_action( 'woocommerce_after_order_item_object_save', array( __CLASS__, 'follow_edit' ) );
		add_action( 'woocommerce_before_delete_order_item', array( __CLASS__, 'remember_order' ) );
		add_action( 'woocommerce_delete_order_item', array( __CLASS__, 'follow_deletion' ) );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( __CLASS__, 'hide_outdated_text' ), 20, 2 );

		// Last, so that a plugin that keeps WooCommerce from changing stock is respected.
		add_filter( 'woocommerce_can_reduce_order_stock', array( __CLASS__, 'take_order' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_can_restore_order_stock', array( __CLASS__, 'return_order' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_can_restock_refunded_items', array( __CLASS__, 'restock_refund' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( __CLASS__, 'adjust_line' ), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'announce' ) );
		foreach ( array( 'processing', 'on-hold', 'completed' ) as $status ) {
			add_action( "woocommerce_order_status_$status", array( __CLASS__, 'refresh_order' ), 11, 2 );
		}

		// Right after WooCommerce.
		foreach ( array( 'payment_complete', 'order_status_processing', 'order_status_on-hold', 'order_status_completed', 'order_status_cancelled', 'order_status_pending', 'order_status_failed' ) as $action ) {
			add_action( "woocommerce_$action", array( __CLASS__, 'keep_unchanged' ), 11 );
		}
		foreach ( self::ACTIVE_STATUSES as $status ) {
			add_action( "woocommerce_order_status_$status", array( __CLASS__, 'finish_active' ), 12 );
		}
		add_action( self::FINISH_ACTION, array( __CLASS__, 'finish' ) );
		add_action( 'woocommerce_cleanup_sessions', array( __CLASS__, 'plan_due' ) ); // WooCommerce's own cleaning, twice a day.
		add_filter( 'woocommerce_pre_delete_order', array( __CLASS__, 'finish_before_deletion' ), 10, 3 );
		add_filter( 'pre_delete_post', array( __CLASS__, 'finish_before_post_deletion' ), 10, 2 );
		add_action( 'woocommerce_before_save_order_items', array( __CLASS__, 'check_order_screen' ), 10, 2 );
		add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'leave_order_screen' ) );
	}

	/**
	 * The split an order line promises, or null when it has none. A split that is about another item, or does not add up
	 * to the quantity of the line, is from before an edit that the plugin did not see, and promises nothing.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return array{ready:int,made_to_order:int}|null
	 */
	public static function get_promise( $item ): ?array {
		$promise = self::get_stored_promise( $item );
		if ( null === $promise || self::is_replaced( $item ) ) {
			return null;
		}
		if ( array_sum( $promise ) === (int) $item->get_quantity() ) {
			return $promise;
		}
		// Another plugin may count the units of a line in its own way.
		$order = $item->get_order();
		return $order instanceof \WC_Order && array_sum( $promise ) === self::get_quantity( $order, $item ) ? $promise : null;
	}

	/**
	 * The stored split of an order line, whether or not it still adds up.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return array{ready:int,made_to_order:int}|null
	 */
	private static function get_stored_promise( $item ): ?array {
		$ready = $item->get_meta( self::READY_META );
		$made  = $item->get_meta( self::MADE_TO_ORDER_META );
		return '' === $ready && '' === $made ? null : self::pair( (int) $ready, (int) $made );
	}

	/**
	 * @param \WC_Order $order New order, with its stock on hold.
	 * @throws \Exception When the page showed fewer made-to-order units than the order needs, or another lead time, or when
	 *                    there are not enough units.
	 */
	public static function confirm_classic_checkout( $order ): void {
		// phpcs:disable WordPress.Security -- WooCommerce checked the nonce. Only numbers are read from the units, and the lead time is only compared.
		$shown = self::read_shown(
			array(
				Plugin::UNITS_FIELD     => $_POST[ 'cwcc_' . Plugin::UNITS_FIELD ] ?? null,
				Plugin::LEAD_TIME_FIELD => wp_unslash( $_POST[ 'cwcc_' . Plugin::LEAD_TIME_FIELD ] ?? null ),
			)
		);
		// phpcs:enable
		try {
			$message = self::promise( $order, $shown );
		} catch ( \Exception $error ) {
			$message = $error->getMessage();
		}
		if ( '' !== $message ) {
			WC()->session?->set( 'refresh_totals', true ); // The checkout page loads its order review again.
			throw new \Exception( esc_html( $message ) );
		}
	}

	/**
	 * A shopper whose payment failed or was left orders again with another cart or another way of shipping. WooCommerce then
	 * makes a new order, and the old one keeps its hold. The page shows these units as the shopper's own, so the new order
	 * gets them. Should the old one be paid after all, confirm_payment() looks for units again.
	 *
	 * @param \WC_Order $order New order, before its stock is held.
	 */
	public static function release_older_order( $order ): void {
		$id    = Stock::get_own_order_id();
		$older = $id && $id !== $order->get_id() && array_filter( array_column( self::get_lines( $order ), 'has_mode' ) ) ? wc_get_order( $id ) : null;
		if (
			$older instanceof \WC_Order
			&& in_array( $older->get_customer_id(), array( 0, get_current_user_id() ), true )
			&& in_array( self::read_status( $older ), array( 'checkout-draft', 'pending', 'failed' ), true ) // Its payment can have arrived a moment ago.
			&& ! $older->get_data_store()->get_stock_reduced( $id )
		) {
			wc_release_stock_for_order( $older );
		}
	}

	/**
	 * The same for the Checkout block.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Checkout request.
	 */
	public static function release_older_block_order( $order, $request ): void {
		if ( Plugin::is_checkout_request( $request ) ) {
			self::release_older_order( $order );
		}
	}

	/**
	 * Between hold and new promise, other orders must not read the promise of an earlier attempt.
	 *
	 * @param \WC_Order             $order   Order made from the cart.
	 * @param \WP_REST_Request|null $request Checkout request.
	 */
	public static function forget_promise( $order, $request = null ): void {
		if ( ! Plugin::is_checkout_attempt( $order, $request ) ) {
			return;
		}
		self::$cart_order_id = $order->get_id();

		foreach ( $order->get_items() as $item ) {
			if ( null !== self::get_stored_promise( $item ) ) {
				$item->delete_meta_data( self::READY_META );
				$item->delete_meta_data( self::MADE_TO_ORDER_META );
				$item->save();
			}
		}
	}

	/**
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Checkout request.
	 */
	public static function read_block_checkout( $order, $request ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$shown                = $request['extensions']['casoware-craftclock'] ?? array();
		self::$shown_in_block = self::read_shown( is_array( $shown ) ? $shown : array() );
	}

	/**
	 * What the page that placed the order showed. This only decides whether the shopper gets a message, never what the
	 * order promises. A page that does not say it, such as a wallet button, told nothing that can be wrong.
	 *
	 * @param array $sent Values as the shopper's browser sent them back: text from Plugin::get_cart_units(), and Plugin::get_lead_time_id().
	 * @return array{units:?array<int,int>,lead_time:?string} Made-to-order units by product ID. Null for what is not known.
	 */
	private static function read_shown( array $sent ): array {
		$units     = $sent[ Plugin::UNITS_FIELD ] ?? null;
		$lead_time = $sent[ Plugin::LEAD_TIME_FIELD ] ?? null;
		if ( is_string( $units ) ) {
			preg_match_all( '/\b(\d+):(\d+)\b/', $units, $matches );
			$units = array_map( 'intval', array_combine( $matches[1], $matches[2] ) );
		}
		return array(
			'units'     => is_array( $units ) ? $units : null,
			'lead_time' => is_string( $lead_time ) ? $lead_time : null,
		);
	}

	/**
	 * @param \WC_Order $order Order with its stock on hold, or an existing order that is being paid.
	 * @throws RouteException When the page showed fewer made-to-order units than the order needs, or another lead time, or
	 *                        when there are not enough units.
	 */
	public static function confirm_store_api_checkout( $order ): void {
		try {
			$message = $order->get_id() === self::$cart_order_id
				? self::promise( $order, self::$shown_in_block ?: self::read_shown( array() ) )
				: self::confirm_payment( $order );
		} catch ( \Exception $error ) {
			$message = $error->getMessage();
		}
		if ( '' !== $message ) {
			// Status 409 makes WooCommerce release the hold and send the new cart along.
			throw new RouteException( 'casoware_craftclock_availability_changed', esc_html( $message ), 409 );
		}
	}

	/**
	 * @param \WC_Order $order Order about to be paid on the pay page. A notice stops the payment.
	 */
	public static function confirm_pay_page( $order ): void {
		try {
			$message = self::confirm_payment( $order );
		} catch ( \Exception $error ) {
			$message = $error->getMessage();
		}
		if ( '' !== $message ) {
			wc_add_notice( esc_html( $message ), 'error' );
		}
	}

	/**
	 * WooCommerce writes the values of a new line one by one. Another request that reads the line in between, and then
	 * saves the order, would write zeros for the product and quantity it did not see. The units that the line took could
	 * never be returned. Wait for the request that adds the line, and read it again.
	 *
	 * @param \WC_Order_Item $item Order line about to be saved.
	 */
	public static function complete_line( $item ): void {
		$last_value = '_line_tax_data';
		if ( ! $item instanceof \WC_Order_Item_Product || ! $item->get_id() || metadata_exists( 'order_item', $item->get_id(), $last_value ) ) {
			return;
		}
		Stock::locked(
			array( $item->get_order_id() ),
			static function () use ( $item, $last_value ): void {
				wp_cache_delete( $item->get_id(), 'order_item_meta' );
				if ( metadata_exists( 'order_item', $item->get_id(), $last_value ) ) { // A line without it is from another program, and stays as it is.
					self::refresh( $item );
				}
			}
		);
	}

	/**
	 * A line is about to get another item. The units it has taken, and what the shopper was told, are about the old one.
	 * Lines that the plugin has not handled yet do not say which one that is, so write it down.
	 *
	 * @param \WC_Order_Item $item Order line about to be saved.
	 */
	public static function remember_item( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $item->get_id() || ! array_intersect_key( $item->get_changes(), array( 'product_id' => 0, 'variation_id' => 0 ) ) || ! Stock::is_used() ) {
			return;
		}
		Stock::locked(
			array( $item->get_order_id() ),
			static function () use ( $item ): void {
				$id = $item->get_id();
				wp_cache_delete( $id, 'order_item_meta' ); // Another request can be faster with the same change.
				$old = (int) get_metadata( 'order_item', $id, '_variation_id', true ) ?: (int) get_metadata( 'order_item', $id, '_product_id', true );
				if ( ! $old || self::get_item_id( $item ) === $old ) {
					return;
				}
				$modes = array_map( static fn( $product ): string => $product ? Stock::get_mode( $product ) : '', array( wc_get_product( $old ), $item->get_product() ) );
				if ( array_filter( $modes ) ) {
					add_metadata( 'order_item', $id, self::PRODUCT_META, $old, true );
				}
				self::$replaced[ $id ] = metadata_exists( 'order_item', $id, self::PRODUCT_META );
			}
		);
	}

	/**
	 * Decide about a line again after its item or quantity was changed. Other lines keep what the shopper was told.
	 *
	 * @param \WC_Order_Item $item Saved order line.
	 */
	public static function follow_edit( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		if ( self::$replaced[ $item->get_id() ] ?? false ) {
			unset( self::$replaced[ $item->get_id() ] );
			self::refresh( $item ); // It does not know yet what remember_item() has written.
		}
		// Read it again: another line that was saved before can have changed what this one says for its parts.
		if ( ! self::is_outdated( $item ) || ! self::refresh( $item ) ) {
			return;
		}

		$order     = $item->get_order();
		$is_active = $order->has_status( self::ACTIVE_STATUSES );
		if ( self::is_deleted( $item ) ) {
			// No count to take units from. More of the same: ready to ship if all of them were.
			self::fit_promise( $order, $item, self::get_quantity( $order, $item ), self::get_stored_promise( $item )['made_to_order'] > 0 ? 0 : PHP_INT_MAX );
		} elseif ( ! $item->get_meta( '_reduced_stock' ) ) {
			try {
				self::decide_line( $order, $item );
			} catch ( Busy ) {
				self::finish_later( $order, 'adjust', array( $item ) );
			}
		} elseif ( self::is_replaced( $item ) || ( ! $is_active && self::handles( $item ) && in_array( self::read_status( $order ), self::ACTIVE_STATUSES, true ) ) ) {
			// Also when the order was paid since this request loaded it: WooCommerce does not know that and leaves the line alone.
			// WooCommerce asks this before it adjusts a line, and adjust_line() answers. Another plugin can say no.
			apply_filters( 'woocommerce_prevent_adjust_line_item_product_stock', false, $item, -1 );
		} elseif ( ! $is_active || ! self::handles( $item ) ) {
			// WooCommerce does not adjust the stock now, or does it by itself. Otherwise it calls adjust_line().
			$product  = $item->get_product();
			$is_ready = $product && ! Stock::is_bucket( $product ) && ! Stock::is_made_to_order( $product );
			self::fit_promise( $order, $item, self::get_quantity( $order, $item ), $is_ready ? PHP_INT_MAX : 0 );
		}
	}

	/**
	 * After the deletion nothing says which order the line was in.
	 *
	 * @param int $item_id Line ID.
	 */
	public static function remember_order( $item_id ): void {
		self::$deleted[ $item_id ] = Stock::is_used() || Plugin::can_find_shown_rows() ? (int) wc_get_order_id_by_order_item_id( $item_id ) : 0;
	}

	/**
	 * The deleted line can have been the only one that has to be made, of the order or of the parts of another line.
	 *
	 * @param int $item_id Line ID.
	 */
	public static function follow_deletion( $item_id ): void {
		$order_id = self::$deleted[ $item_id ] ?? 0;
		unset( self::$deleted[ $item_id ] );
		wp_cache_delete( "order-items-$order_id", 'orders' );
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( $order instanceof \WC_Order && Plugin::is_flagged( $order ) ) {
			Plugin::flag_order( $order, false, true );
		} elseif ( $order ) {
			Plugin::store_order_texts( $order );
		}
	}

	/**
	 * Do not show the text of a split that does not add up.
	 *
	 * @param array          $meta Meta to display: objects with a "key".
	 * @param \WC_Order_Item $item Order line.
	 * @return array
	 */
	public static function hide_outdated_text( $meta, $item ) {
		return self::is_outdated( $item ) ? array_filter( $meta, static fn( $entry ): bool => ! in_array( $entry->key, Plugin::LINE_TEXT_META, true ) ) : $meta;
	}

	/**
	 * Take the units an order needs. WooCommerce then skips these lines, because "_reduced_stock" is set.
	 *
	 * @param bool      $can   Whether stock may be reduced.
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function take_order( $can, $order ) {
		if ( self::is_own_call( 'wc_reduce_stock_levels', $order ) || ! $can || ! $order instanceof \WC_Order ) {
			return $can;
		}

		$lines = self::get_lines( $order );
		// Also an ordinary line can be ours: what is stored about it is still about the item it had before.
		$is_own = static fn( array $line ): bool => Stock::is_bucket( $line['product'] ) || self::get_due( $line['item'] ) || self::is_replaced( $line['item'] );
		if ( ! array_filter( array_column( $lines, 'has_mode' ) ) && ! array_filter( $lines, $is_own ) ) {
			return self::let_woocommerce_take( $order, $lines, $is_own );
		}
		foreach ( $lines as $line ) {
			if ( Stock::is_uncounted( $line['product'] ) ) {
				// Turns counting on again, so that these units are counted too.
				wc_get_product( Stock::get_pool_id( $line['product'] ) ?: $line['product']->get_id() )->save();
			}
		}

		$changes = array();
		$reread  = static fn( array $line ): array => self::refresh( $line['item'] ) ? self::get_line( $order, $line['item'] ) : array();
		try {
			Stock::locked(
				self::get_lock_ids( $order ),
				static function () use ( $order, &$lines, $reread, $is_own, &$changes ): void {
					// Another request may have confirmed the same payment, or edited the order.
					$lines = array_filter( array_map( $reread, $lines ) );
					$plan  = Stock::allocate( $lines, $order->get_id() );
					self::promise_missing( $lines, $plan );
					foreach ( $lines as $key => $line ) {
						$item = $line['item'];
						$due  = self::get_due( $item );
						$has  = $item->get_meta( '_reduced_stock' );
						if ( ! $is_own( $line ) || ( $has && ! $due ) ) {
							continue;
						}
						if ( $has || ! empty( $due['quantity'] ) || ! Stock::is_bucket( $line['product'] ) ) {
							$changes[ $key ] = self::settle( $order, $item, $line['quantity'] );
							continue;
						}

						$quantity = $line['quantity'];
						$returned = (int) $item->get_meta( '_restock_refunded_items' ) + ( $due['refunded'] ?? 0 );
						$values   = $due ? array(
							self::DUE_META            => self::NOTHING_DUE,
							'_restock_refunded_items' => $returned,
						) : array();
						if ( $quantity > $returned ) {
							$quantity -= $returned;
						} else {
							$values['_restock_refunded_items'] = 0; // Fully refunded and now active again: all units go out.
						}
						$changes[ $key ] = self::take( $order, $item, $line['product'], $quantity, $plan[ $key ], 'ready', $values );
						$changes[ $key ]['item'] = $item;
					}
				}
			);
		} catch ( Busy ) {
			// The one who kept the items can have been a second request for the same order.
			$lines   = array_filter( array_map( $reread, $lines ) );
			$missing = array_filter( $lines, static fn( array $line ): bool => $is_own( $line ) && $line['product']->managing_stock() && ( ! $line['item']->get_meta( '_reduced_stock' ) || self::get_due( $line['item'] ) ) );
			foreach ( $missing as $line ) {
				if ( (int) $line['item']->get_meta( '_restock_refunded_items' ) >= $line['quantity'] && empty( self::get_due( $line['item'] )['quantity'] ) ) {
					update_metadata( 'order_item', $line['item']->get_id(), '_restock_refunded_items', 0 ); // Active again, see above.
				}
			}
			$can     = ! $missing || self::finish_later( $order, 'take', array_column( $missing, 'item' ), static fn( $item ): int => self::get_quantity( $order, $item ), array(), ! $changes );
			$plain   = array_diff_key( $lines, $missing );
			self::promise_missing( $plain, Stock::allocate( $plain ) );
		}
		Plugin::flag_order( $order, false );
		self::report( $order, $changes );

		// WooCommerce takes the units of the other lines. For these it would take ready ones only.
		$own = array_filter( $lines, static fn( array $line ): bool => $is_own( $line ) && ! $line['item']->get_meta( '_reduced_stock' ) );
		if ( $can && $own ) {
			self::hide_from_woocommerce( array_map( static fn( array $line ): int => $line['item']->get_id(), $own ), 'woocommerce_reduce_order_stock' );
		}
		return $can && self::let_woocommerce_take( $order, array_filter( $lines, static fn( array $line ): bool => ! $is_own( $line ) ), $is_own );
	}

	/**
	 * @param array[]  $lines  Lines from get_lines() for WooCommerce.
	 * @param callable $is_own Whether a line is one of ours.
	 * @return bool Whether WooCommerce still has to do it.
	 */
	private static function let_woocommerce_take( \WC_Order $order, array $lines, callable $is_own ): bool {
		$items    = array_column( array_filter( $lines, static fn( array $line ): bool => ! $line['is_taken'] ), 'item' );
		$replaced = self::run_woocommerce(
			$order,
			$items,
			static fn( $item ): bool => ( $line = self::get_line( $order, $item ) ) && $is_own( $line ),
			'wc_reduce_stock_levels'
		);
		return $replaced ? self::take_order( true, $order ) : null === $replaced;
	}

	/**
	 * WooCommerce changes the count of an item, and then writes that on the line, both without a lock. Let it do so while no
	 * other request can put another item on one of these lines. The units would be returned twice, or to the new item.
	 *
	 * @param \WC_Order_Item[] $items  Lines for WooCommerce.
	 * @param callable         $is_own Whether a line is one of ours.
	 * @param string           $name   WooCommerce's function.
	 * @param mixed            ...$more What it gets after the order.
	 * @return \WC_Order_Item[]|null Lines that became ours meanwhile. Nothing was done then. Null when WooCommerce can go on
	 *                               without this.
	 */
	private static function run_woocommerce( \WC_Order $order, array $items, callable $is_own, string $name, ...$more ): ?array {
		$items = array_filter( $items, static fn( $item ): bool => ( $product = $item->get_product() ) && $product->managing_stock() );
		if ( ! $items || ! Stock::is_used() ) {
			return null;
		}
		try {
			$replaced = Stock::locked(
				array( $order->get_id() ),
				static function () use ( $order, $items, $is_own, $name, $more ): array|\Throwable {
					$replaced = array_filter( $items, static fn( $item ): bool => self::refresh( $item ) && $is_own( $item ) );
					if ( $replaced ) {
						return $replaced;
					}
					self::$own_call = array( $name, $order );
					try {
						$name( $order, ...$more );
						return array();
					} catch ( Busy $error ) {
						return $error; // Not about this lock.
					} finally {
						self::$own_call = array(); // It can have returned without asking.
					}
				}
			);
		} catch ( Busy ) {
			return null;
		}
		return $replaced instanceof Busy ? throw $replaced : $replaced;
	}

	/**
	 * Whether WooCommerce asks for run_woocommerce(). Only once: other plugins can change the same order while it runs.
	 */
	private static function is_own_call( string $name, $order ): bool {
		if ( array( $name, $order ) !== self::$own_call ) {
			return false;
		}
		self::$own_call = array();
		return true;
	}

	/**
	 * Without a checkout nothing was promised yet. A text without a promise is from before the item had a mode.
	 *
	 * @param array[] $lines Lines from get_lines().
	 * @param array[] $plan  Their split from Stock::allocate().
	 */
	private static function promise_missing( array $lines, array $plan ): void {
		foreach ( $lines as $key => $line ) {
			if ( $line['has_mode'] && ! $line['is_taken'] && ! isset( $line['split'] ) && ( self::is_outdated( $line['item'] ) || ! Plugin::has_line_text( $line['item'] ) ) ) {
				self::set_promise( $line['item'], $line['product'], $plan[ $key ], Plugin::get_lead_time() );
				$line['item']->save();
			}
		}
	}

	/**
	 * WooCommerce takes or returns the stock of all lines of an order, or of none. It skips a line without a product, so
	 * take the product away from some of them while it does.
	 *
	 * @param int[]  $ids   Line IDs.
	 * @param string $until Action at the end of WooCommerce's function.
	 */
	private static function hide_from_woocommerce( array $ids, string $until ): void {
		$hide = static fn( $product, $item ) => in_array( $item->get_id(), $ids, true ) ? false : $product;
		$show = static function () use ( &$show, $hide, $until ): void {
			remove_filter( 'woocommerce_order_item_product', $hide, PHP_INT_MAX );
			remove_action( $until, $show, PHP_INT_MIN );
		};
		add_filter( 'woocommerce_order_item_product', $hide, PHP_INT_MAX, 2 );
		add_action( $until, $show, PHP_INT_MIN );
	}

	/**
	 * Add a note about changed counts, and tell other plugins, as WooCommerce does when it takes or returns units.
	 *
	 * @param array[] $changes From settle() or take(), with the line as "item".
	 */
	private static function report( \WC_Order $order, array $changes ): void {
		$notes = array();
		foreach ( array_filter( $changes, static fn( array $change ): bool => '' !== $change['note'] ) as $change ) {
			$product = $change['product'] ?? null;
			if ( isset( $change['taken'] ) ) {
				$notes[ __( 'Stock taken:', 'casoware-craftclock' ) ][] = $change['note'];

				self::$to_announce[ $product->get_id() ] = ( self::$to_announce[ $product->get_id() ] ?? 0 ) + $change['taken']['ready'];
				if ( $change['pool_id'] && $change['taken']['made_to_order'] ) {
					self::$pools_to_announce[ $change['pool_id'] ] = array(
						'before' => self::$pools_to_announce[ $change['pool_id'] ]['before'] ?? $change['before']['made_to_order'],
						'after'  => $change['after']['made_to_order'],
					);
				}
				$count = Stock::has_pool_only( $product ) ? 'made_to_order' : 'ready'; // The number that WooCommerce would have changed.
				/** This action is documented in WooCommerce: includes/wc-stock-functions.php */
				do_action(
					'woocommerce_reduce_order_item_stock',
					$change['item'],
					array(
						'product' => $product,
						'from'    => $change['before'][ $count ],
						'to'      => $change['after'][ $count ],
					),
					$order
				);
			} elseif ( ! empty( $change['refunded'] ) && $product ) {
				$count = Stock::has_pool_only( $product ) ? 'made_to_order' : 'ready';
				/** This filter is documented in WooCommerce: includes/wc-order-functions.php */
				self::add_note( $order, apply_filters( 'woocommerce_refund_restock_note', __( 'Stock returned:', 'casoware-craftclock' ) . ' ' . $change['note'], $change['before'][ $count ], $change['after'][ $count ], $order, $product ) );
				/** This action is documented in WooCommerce: includes/wc-order-functions.php */
				do_action( 'woocommerce_restock_refunded_item', $product->get_id(), $change['before'][ $count ], $change['after'][ $count ], $order, $product );
			} elseif ( ! isset( $change['before'] ) ) {
				$notes[ __( 'Stock adjusted:', 'casoware-craftclock' ) ][] = $change['note']; // The units are of an item that the line does not have any more.
			} else {
				$notes[ __( 'Stock returned:', 'casoware-craftclock' ) ][] = $change['note'];

				$count = $product && Stock::has_pool_only( $product ) ? 'made_to_order' : 'ready';
				/** This action is documented in WooCommerce: includes/wc-stock-functions.php */
				do_action( 'woocommerce_restore_order_item_stock', $change['item'], $change['after'][ $count ], $change['before'][ $count ], $order );
			}
		}
		foreach ( $notes as $label => $texts ) {
			self::add_note( $order, $label . ' ' . implode( ' ', $texts ) );
		}
	}

	/**
	 * Return the units of an order to the counts they came from. WooCommerce then skips these lines.
	 *
	 * @param bool      $can   Whether stock may be restored.
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function return_order( $can, $order ) {
		if ( self::is_own_call( 'wc_increase_stock_levels', $order ) || ! $can || ! $order instanceof \WC_Order ) {
			return $can;
		}

		$changes = array();
		try {
			// Another request may be adding a line. Wait for it, then read which lines there are.
			$items = Stock::locked(
				array( $order->get_id() ),
				static function () use ( $order ): array {
					wp_cache_delete( 'order-items-' . $order->get_id(), 'orders' );
					$items = $order->get_items() + $order->get_data_store()->read_items( $order, 'line_item' );
					foreach ( $items as $item ) {
						// This request may have read the line before all of it was written.
						if ( ! $item->get_product() ) {
							self::refresh( $item );
						}
					}
					return $items;
				}
			);

			$items = array_filter( $items, array( __CLASS__, 'handles' ) );
			// Another request may have cancelled the same order, or refunded a part of it.
			$missing = self::change_lines( $order, $items, static fn( \WC_Order_Item_Product $item ): array => self::settle( $order, $item, 0 ), $changes );
		} catch ( Busy ) {
			$items   = array_filter( $order->get_items(), array( __CLASS__, 'handles' ) );
			$missing = $items;
		}
		self::report( $order, $changes );

		$missing = array_filter( $missing, static fn( $item ): bool => $item->get_meta( '_reduced_stock' ) || self::get_due( $item ) );
		if ( $missing ) {
			$can = self::finish_later( $order, 'return', $missing, static fn(): int => 0, array(), ! $changes );
			// WooCommerce returns the units of the other lines. These would all become ready ones.
			if ( $can ) {
				self::hide_from_woocommerce( array_map( static fn( $item ): int => $item->get_id(), array_values( $missing ) ), 'woocommerce_restore_order_stock' );
			}
		}
		if ( ! $can ) {
			return false;
		}
		$replaced = self::run_woocommerce( $order, array_diff_key( $order->get_items(), $items ), array( __CLASS__, 'handles' ), 'wc_increase_stock_levels' );
		return $replaced ? self::return_order( true, $order ) : null === $replaced;
	}

	/**
	 * Return refunded units to the counts they came from. WooCommerce would add all of them to its stock quantity, and
	 * by what the lines had when this request started, so it only gets the other lines.
	 *
	 * @param bool      $can   Whether refunded items are restocked.
	 * @param \WC_Order $order Order.
	 * @param array     $lines Refunded lines: item ID => array with "qty".
	 * @return bool
	 */
	public static function restock_refund( $can, $order, $lines ) {
		if ( self::is_own_call( 'wc_restock_refunded_items', $order ) || ! $can ) {
			return $can;
		}

		$items = array_filter( $order->get_items(), static fn( int $id ): bool => (int) ( $lines[ $id ]['qty'] ?? 0 ) > 0, ARRAY_FILTER_USE_KEY );
		$own   = array_filter( $items, array( __CLASS__, 'handles' ) );
		$rest  = array_diff_key( $lines, $own );
		if ( $own ) {
			self::restock_lines( $order, $own, array_map( static fn( array $line ): int => (int) ( $line['qty'] ?? 0 ), array_intersect_key( $lines, $own ) ) );
		}
		$replaced = self::run_woocommerce( $order, array_diff_key( $items, $own ), array( __CLASS__, 'handles' ), 'wc_restock_refunded_items', $rest );
		if ( $replaced ) {
			self::restock_refund( true, $order, $rest );
		} elseif ( null === $replaced && ! $own ) {
			return $can;
		} elseif ( null === $replaced ) {
			wc_restock_refunded_items( $order, $rest );
		}
		return false;
	}

	/**
	 * @param \WC_Order_Item_Product[] $items      Lines that the plugin handles, by ID.
	 * @param int[]                    $quantities Units to return, by line ID.
	 */
	private static function restock_lines( \WC_Order $order, array $items, array $quantities ): void {
		$changes = array();
		// Another request may have refunded or cancelled the same units.
		$missing = self::change_lines( $order, $items, static fn( \WC_Order_Item_Product $item ): array => self::settle( $order, $item, null, $quantities[ $item->get_id() ] ), $changes );
		self::report( $order, $changes );
		self::announce();
		if ( $missing ) {
			self::finish_later( $order, 'return', $missing, null, $quantities );
		}
	}

	/**
	 * Change several lines. One lock for all of them, so that an item that somebody else keeps is waited for once.
	 *
	 * @param \WC_Order_Item_Product[] $items   Lines by key.
	 * @param callable                 $change  Changes a line, and returns what settle() returns.
	 * @param array[]                  $changes Gets the changes, by the key of the line.
	 * @return \WC_Order_Item_Product[] Lines that could not be changed now.
	 */
	private static function change_lines( \WC_Order $order, array $items, callable $change, array &$changes ): array {
		if ( ! $items ) {
			return array();
		}
		try {
			return Stock::locked(
				array_merge( array( $order->get_id() ), ...array_values( array_map( array( __CLASS__, 'get_item_ids' ), $items ) ) ),
				static function () use ( $items, $change, &$changes ): array {
					$missing = array();
					foreach ( $items as $key => $item ) {
						try {
							$changes[ $key ] = $change( $item );
						} catch ( Busy ) { // The database did not save this one.
							$missing[ $key ] = $item;
						}
					}
					return $missing;
				}
			);
		} catch ( Busy ) {
			return $items;
		}
	}

	/**
	 * A line of a paid order was edited or is about to be deleted: take or return the difference.
	 *
	 * @param bool                  $prevent  Whether WooCommerce leaves the stock alone.
	 * @param \WC_Order_Item        $item     Order line.
	 * @param int|float             $quantity New quantity, 0 before deletion, -1 to read it from the line.
	 * @return bool True when it was handled here.
	 * @throws Busy When the units of a line that is about to be deleted cannot be returned now. Then it is not deleted.
	 */
	public static function adjust_line( $prevent, $item, $quantity ) {
		if ( $prevent || ! $item instanceof \WC_Order_Item_Product || ! self::handles( $item ) ) {
			return $prevent;
		}

		$order    = $item->get_order();
		$quantity = max( -1, (int) $quantity );
		try {
			$change = Stock::locked( self::get_lock_ids( $order, $item ), static fn(): array => self::settle( $order, $item, $quantity ) );
			$note   = $change['note'];
		} catch ( Busy $error ) {
			if ( 0 === $quantity ) {
				self::answer_order_screen( $error );
				throw $error;
			}
			$note = '';
			self::finish_later( $order, 'adjust', array( $item ), static fn( $item ): int => $quantity < 0 ? (int) $item->get_quantity() : $quantity );
		}
		if ( '' !== $note ) {
			self::add_note( $order, __( 'Stock adjusted:', 'casoware-craftclock' ) . ' ' . $note );
		}
		if ( ! empty( $change['pool_id'] ) ) {
			self::send_pool_mail( $change['pool_id'], $change['before']['made_to_order'], $change['after']['made_to_order'] );
		}
		return true;
	}

	/**
	 * WooCommerce's order screen deletes lines with quantity 0 and does not catch exceptions. When their units cannot be
	 * returned now, say so before anything is saved.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $posted   Values of the form.
	 */
	public static function check_order_screen( $order_id, $posted ): void {
		$order = wc_get_order( $order_id );
		$zero  = array_filter( (array) ( $posted['order_item_qty'] ?? array() ), static fn( $quantity ): bool => '0' === $quantity );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		self::$is_order_screen = true;
		if ( array_filter( array_intersect_key( $order->get_items(), $zero ), array( __CLASS__, 'handles' ) ) ) {
			try {
				Stock::locked( self::get_lock_ids( $order ), static fn() => null );
			} catch ( Busy $error ) {
				self::answer_order_screen( $error );
			}
		}
	}

	/**
	 * The lines are saved.
	 */
	public static function leave_order_screen(): void {
		self::$is_order_screen = false;
	}

	/**
	 * Show the merchant a message instead of a fatal error. Does nothing for other programs, which get the exception.
	 */
	private static function answer_order_screen( Busy $error ): void {
		if ( self::$is_order_screen && wp_doing_ajax() ) {
			wp_send_json_error( array( 'error' => $error->getMessage() ) );
		}
		if ( self::$is_order_screen ) {
			wp_die( esc_html( $error->getMessage() ), '', array( 'back_link' => true ) );
		}
	}

	/**
	 * Make a line have the units it should: take or return the difference, along with what was due before. Runs under the
	 * lock of the order and of its items.
	 *
	 * @param int|null $quantity Units the line is for, refunded ones included: 0 when it is about to be deleted or the order was
	 *                           cancelled, -1 to read it from the line. Null when that did not change.
	 * @param int      $refunded Units to return for a refund.
	 * @return array{item:\WC_Order_Item_Product,note:string,refunded:int,taken?:array,before?:array,after?:array,product?:?\WC_Product}
	 *               The note is empty when the counts did not change.
	 * @throws Busy When that is not possible now. What is due stays due then.
	 */
	private static function settle( \WC_Order $order, \WC_Order_Item_Product $item, ?int $quantity, int $refunded = 0 ): array {
		$result = array(
			'item'     => $item,
			'note'     => '',
			'refunded' => 0,
		);
		// Another request may have edited, refunded or cancelled the same units. The last one leaves them right.
		if ( ! self::refresh( $item ) ) {
			return $result;
		}

		if ( self::is_deleted( $item ) ) {
			self::set_due( $item, self::NOTHING_DUE );
			return $result;
		}

		$due       = self::get_due( $item );
		$refunded += $due['refunded'] ?? 0;
		$shown     = -1 === $quantity ? (int) $item->get_quantity() : $quantity ?? self::get_quantity( $order, $item );
		$quantity  = null === $quantity ? $due['quantity'] ?? null : $shown;
		if ( 0 === $quantity ) {
			$change = $item->get_meta( '_reduced_stock' ) ? self::return_all( $item, $refunded, self::get_done( $item ) ) : array();
			self::set_due( $item, self::NOTHING_DUE );
			return $change + $result;
		}

		$is_for_new = null !== $quantity && self::is_replaced( $item );
		$had_units  = $due || $item->get_meta( '_reduced_stock' );
		$notes      = $is_for_new ? array( self::replace( $order, $item ) ) : array();
		$product    = null === $quantity ? self::get_source( $item ) : $item->get_product();
		$is_plain   = $is_for_new && ! self::handles( $item ); // From now on WooCommerce handles the line.
		if ( ! $product || ! $product->managing_stock() || ( $is_plain && ! $had_units ) ) {
			self::set_due( $item, self::NOTHING_DUE );
			if ( $due ) {
				self::follow_edit( $item );
			}
			return array( 'note' => implode( ' ', $notes ) ) + $result;
		}

		$taken    = self::get_taken( $item );
		$returned = (int) $item->get_meta( '_restock_refunded_items' ); // They are back already.
		$target   = null === $quantity ? array_sum( $taken ) : max( 0, $quantity - $returned );
		$refunded = min( $refunded, $target );
		$change   = $target - $refunded - array_sum( $taken );
		$values   = self::get_done( $item ) + ( $refunded ? array( '_restock_refunded_items' => $returned + $refunded ) : array() );
		$is_over  = $change > 0 && in_array( self::read_status( $order ), array( 'cancelled', 'pending', 'failed' ), true );

		// Cancelled since this request loaded the order: the units are returned already, or about to be.
		if ( 0 === $change || $is_over ) {
			if ( $values && ! Stock::change_quantities( $product->get_id(), 0, 0, $item, $values ) ) {
				throw new Busy();
			}
			if ( null === $quantity && ! $due ) {
				return $result;
			}
			if ( $item->get_meta( '_reduced_stock' ) && self::is_outdated( $item ) && ! self::is_replaced( $item ) ) {
				self::fit_promise( $order, $item, $shown, $is_over ? 0 : max( 0, $taken['ready'] - self::get_stored_promise( $item )['ready'] ) );
			} else {
				self::follow_edit( $item );
			}
			return array( 'note' => implode( ' ', $notes ) ) + $result;
		}

		if ( $is_plain ) {
			$before = Stock::read_quantities( $product );
			if ( ! Stock::change_quantities( $product->get_id(), -$change, 0, $item, $values + array( '_reduced_stock' => $change ) ) ) {
				throw new Busy();
			}
			$notes[] = self::describe_change( $product, $before, self::pair( $before['ready'] - $change, $before['made_to_order'] ) );
			return array( 'note' => implode( ' ', array_filter( $notes ) ) ) + $result;
		}

		if ( $change > 0 && $taken['made_to_order'] > 0 && self::get_pool_id( $item ) !== Stock::get_pool_id( $product ) ) {
			// The item takes its units from another count by now, and a line has room for one. Take all of them from there.
			$notes[] = self::return_all( $item )['note'];
			$change  = array_sum( $taken ) + $change;
			$taken   = self::pair( 0, 0 );
		}
		if ( $change > 0 ) {
			$promise = self::get_stored_promise( $item ) ?? self::get_line( $order, $item )['split'] ?? $taken;
			$open    = self::pair( max( 0, $promise['ready'] - $taken['ready'] ), max( 0, $promise['made_to_order'] - $taken['made_to_order'] ) );
			$done    = self::take( $order, $item, $product, $change, $open, self::has_made_to_order_units( $order ) ? 'made_to_order' : 'ready', $values );
			self::fit_promise( $order, $item, $shown, max( 0, $done['taken']['ready'] - $open['ready'] ) );
		} else {
			$done             = self::return_units( $item, $product, $taken, -$change, $refunded, $values );
			$done['refunded'] = $refunded;
			if ( null !== $quantity ) {
				self::fit_promise( $order, $item, $shown, 0 );
			}
		}
		if ( null !== $quantity && ! $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) {
			$order->get_data_store()->set_stock_reduced( $order->get_id(), true );
		}
		$done['note'] = implode( ' ', array_filter( array( ...$notes, $done['note'] ) ) );
		return $done + $result;
	}

	/**
	 * The store put another item on a line: return the units of the old one, and decide again what the line promises.
	 * Runs under the lock of both items and of the order.
	 *
	 * @return string Note about the counts, '' when they did not change.
	 */
	private static function replace( \WC_Order $order, \WC_Order_Item_Product $item ): string {
		$note    = $item->get_meta( '_reduced_stock' ) ? self::return_all( $item )['note'] : '';
		$product = $item->get_product();
		if ( ! $product ) {
			$item->update_meta_data( self::PRODUCT_META, self::get_item_id( $item ) );
			Plugin::clear_line_text( $item );
			$item->delete_meta_data( self::READY_META );
			$item->delete_meta_data( self::MADE_TO_ORDER_META );
			$item->save();
		} else {
			self::decide( $order, $item, $product );
		}
		self::follow_line( $order, $item );
		return $note;
	}

	/**
	 * What is due for a line, or null.
	 *
	 * @param \WC_Order_Item $item Order line.
	 * @return array{quantity:?int,refunded:int}|null
	 */
	private static function get_due( $item ): ?array {
		$due = explode( ':', (string) $item->get_meta( self::DUE_META ) );
		return 3 !== count( $due ) || (int) $due[0] !== $item->get_id() ? null : array(
			'quantity' => '' === $due[1] ? null : (int) $due[1],
			'refunded' => (int) $due[2],
		);
	}

	/**
	 * Values for Stock::change_quantities(), so that what is due ends in the same statement in which it is done.
	 *
	 * @return array<string,string>
	 */
	private static function get_done( \WC_Order_Item_Product $item ): array {
		return self::get_due( $item ) ? array( self::DUE_META => self::NOTHING_DUE ) : array();
	}

	/**
	 * Store what is due, unless another request has changed it since the line was read.
	 */
	private static function set_due( \WC_Order_Item_Product $item, string $due ): void {
		$old = (string) $item->get_meta( self::DUE_META );
		if ( $old === $due || ( '' === $old && self::NOTHING_DUE === $due ) ) {
			return;
		}
		$is_stored = update_metadata( 'order_item', $item->get_id(), self::DUE_META, $due, $old );
		self::refresh( $item );
		if ( ! $is_stored ) {
			throw new Busy();
		}
	}

	/**
	 * Units that are due and not taken yet, as SQL for their number. They are not for sale. Whether the order still holds
	 * them does not matter then: WooCommerce ends the hold of a paid order in any case. Units that the line still has of
	 * another item do not make it fewer. Starts with the few lines that something is due for.
	 */
	public static function get_due_query( int $product_id, int $exclude_order_id ): string {
		global $wpdb;
		$meta   = $wpdb->order_itemmeta;
		$number = array( Stock::class, 'get_number_sql' );
		$item   = "IF( COALESCE( variation.meta_value, '' ) IN ( '', '0' ), product.meta_value, variation.meta_value )";
		$units  = $number( "SUBSTRING_INDEX( SUBSTRING_INDEX( due.meta_value, ':', 2 ), ':', -1 )" ) . ' - ' . $number( "SUBSTRING_INDEX( due.meta_value, ':', -1 )" ) . ' - ' . $number( "COALESCE( returned.meta_value, '0' )" )
			. " - IF( COALESCE( source.meta_value, $item ) = $item, " . $number( "COALESCE( taken.meta_value, '0' )" ) . ', 0 )';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->prepare(
			"SELECT STRAIGHT_JOIN COALESCE( SUM( GREATEST( 0, $units ) ), 0 ) FROM $meta due
			JOIN {$wpdb->prefix}woocommerce_order_items line ON line.order_item_id = due.order_item_id AND line.order_id != %d
			JOIN $meta product ON product.order_item_id = due.order_item_id AND product.meta_key = '_product_id'
			LEFT JOIN $meta variation ON variation.order_item_id = due.order_item_id AND variation.meta_key = '_variation_id'
			LEFT JOIN $meta source ON source.order_item_id = due.order_item_id AND source.meta_key = %s
			LEFT JOIN $meta returned ON returned.order_item_id = due.order_item_id AND returned.meta_key = '_restock_refunded_items'
			LEFT JOIN $meta taken ON taken.order_item_id = due.order_item_id AND taken.meta_key = '_reduced_stock'
			WHERE due.meta_key = %s AND " . self::IS_DUE_SQL . " AND %s IN ( product.meta_value, variation.meta_value )",
			$exclude_order_id,
			self::PRODUCT_META,
			self::DUE_META,
			(string) $product_id
		);
		// phpcs:enable
	}

	/**
	 * Orders with something due.
	 *
	 * @param int $order_id Only this one, 0 for all.
	 * @return int[]
	 */
	private static function find_due_orders( int $order_id = 0 ): array {
		global $wpdb;
		$only = $order_id ? $wpdb->prepare( 'AND line.order_id = %d', $order_id ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT line.order_id FROM $wpdb->order_itemmeta due JOIN {$wpdb->prefix}woocommerce_order_items line ON line.order_item_id = due.order_item_id WHERE due.meta_key = %s AND " . self::IS_DUE_SQL . " $only", self::DUE_META ) ) );
	}

	/**
	 * Plan again what is due: the scheduled action can have run while the plugin was off, or somebody deleted it.
	 */
	public static function plan_due(): void {
		array_map( array( __CLASS__, 'plan' ), self::find_due_orders() );
	}

	/**
	 * The order gets another status. Do what is due for it, unless that was just impossible for the same change.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function finish_active( $order_id ): void {
		$order = isset( self::$planned[ $order_id ] ) || ! self::find_due_orders( (int) $order_id ) ? null : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			self::plan( $order->get_id() );
			// The scheduled action does it when somebody else keeps the items. Waiting here would add up in a bulk action.
			Stock::locked( self::get_lock_ids( $order ), static fn() => self::finish( $order_id ), true );
		}
		unset( self::$planned[ $order_id ] );
	}

	/**
	 * Something about the stock of an order could not be done now. Store on the lines what is due, say so on the order, and
	 * plan to do it. Somebody else has the lock, so other requests can change the lines at the same time.
	 *
	 * @param string                   $task         take, return or adjust.
	 * @param \WC_Order_Item_Product[] $items        Lines it is about.
	 * @param callable|null            $get_quantity Returns the units a line is for. Null when that does not change.
	 * @param int[]                    $refunded     Units to return for a refund, by line ID.
	 * @param bool                     $is_whole     Whether WooCommerce asked, and nothing was changed for the order yet.
	 * @return bool False when WooCommerce has to leave the order alone, because it could not be stored. The next change of the
	 *              status does it then.
	 */
	private static function finish_later( \WC_Order $order, string $task, array $items, ?callable $get_quantity = null, array $refunded = array(), bool $is_whole = false ): bool {
		$texts = array(
			/* translators: %s: names of order lines. */
			'take'   => __( 'Stock not taken yet: %s.', 'casoware-craftclock' ),
			/* translators: %s: names of order lines. */
			'return' => __( 'Stock not returned yet: %s.', 'casoware-craftclock' ),
			/* translators: %s: names of order lines. */
			'adjust' => __( 'Stock not adjusted yet: %s.', 'casoware-craftclock' ),
		);
		$note  = sprintf( $texts[ $task ], implode( ', ', array_map( static fn( $item ): string => $item->get_name(), $items ) ) ) . ' ' . __( 'Something else is using the items, or the database did not save the change.', 'casoware-craftclock' ) . ' ';
		$is_stored = true;
		foreach ( $items as $item ) {
			try {
				self::make_due( $item, $get_quantity, $refunded[ $item->get_id() ] ?? 0 );
			} catch ( Busy ) {
				$is_stored = false;
			}
		}
		self::plan( $order->get_id() );

		if ( ! $is_stored ) {
			self::add_note( $order, $note . __( 'This could not be stored for later either. Check the stock of these items.', 'casoware-craftclock' ) );
			if ( $is_whole ) {
				self::$unchanged[ $order->get_id() ] = 'return' === $task;
				return false;
			}
		} elseif ( ! self::$is_finishing ) {
			self::add_note( $order, $note . __( 'It is tried again every minute until it works.', 'casoware-craftclock' ) );
		}
		return true;
	}

	/**
	 * Add to what is due for a line.
	 *
	 * @param callable|null $get_quantity Returns the units the line is for. Null when that does not change.
	 * @param int           $refunded     Units to return for a refund.
	 * @throws Busy When it cannot be stored.
	 */
	private static function make_due( \WC_Order_Item_Product $item, ?callable $get_quantity, int $refunded ): void {
		$tries = 0;
		do {
			$errors = count( $GLOBALS['EZSQL_ERROR'] ?? array() ); // WordPress collects them for the whole request.
			if ( ! self::refresh( $item ) && count( $GLOBALS['EZSQL_ERROR'] ?? array() ) === $errors ) {
				return; // Deleted.
			}
			$due      = self::get_due( $item );
			$quantity = $get_quantity ? $get_quantity( $item ) : $due['quantity'] ?? '';
			try {
				self::set_due( $item, $item->get_id() . ':' . $quantity . ':' . ( $refunded + ( $due['refunded'] ?? 0 ) ) );
				return;
			} catch ( Busy $error ) {
				++$tries;
			}
		} while ( $tries < 5 );
		throw $error;
	}

	/**
	 * Plan the scheduled action for an order. One that is running already may have read the lines before this change.
	 */
	private static function plan( int $order_id ): void {
		self::$planned[ $order_id ] = true;
		$action = array(
			'hook'   => self::FINISH_ACTION,
			'args'   => array( $order_id ),
			'status' => \ActionScheduler_Store::STATUS_PENDING,
		);
		if ( ! as_get_scheduled_actions( $action, 'ids' ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::FINISH_ACTION, $action['args'], 'casoware-craftclock' );
		}
	}

	/**
	 * Scheduled action: do what is due for an order, whatever its status is called by now.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function finish( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && self::get_due_lines( $order ) ) {
			self::plan( $order->get_id() ); // First, because this process can be ended at any time. The last one finds nothing to do.
			self::finish_order( $order );
		}
	}

	/**
	 * @return \WC_Order_Item_Product[] Lines for which something is due.
	 */
	private static function get_due_lines( \WC_Order $order ): array {
		return array_filter( $order->get_items(), static fn( $item ): bool => self::refresh( $item ) && self::get_due( $item ) );
	}

	/**
	 * Do what is due for an order. What the lines say decides, and it ends in the same statement, so nothing is done twice.
	 *
	 * @return bool Whether all of it is done.
	 */
	private static function finish_order( \WC_Order $order ): bool {
		$changes            = array();
		self::$is_finishing = true;
		try {
			$missing = Stock::locked(
				self::get_lock_ids( $order ),
				static function () use ( $order, &$changes ): array {
					$due   = self::get_due_lines( $order );
					$lines = self::get_lines( $order );
					self::promise_missing( array_intersect_key( $lines, $due ), Stock::allocate( $lines, $order->get_id() ) );
					return self::change_lines( $order, $due, static fn( \WC_Order_Item_Product $item ): array => self::settle( $order, $item, null ), $changes );
				}
			);
		} catch ( Busy ) {
			return false;
		} finally {
			self::$is_finishing = false;
		}
		Plugin::flag_order( $order, false );
		self::report( $order, $changes );
		self::announce();
		return ! $missing;
	}

	/**
	 * After the deletion nothing says any more what is due. Do it now, or keep the order.
	 *
	 * @param mixed     $check Null to go on.
	 * @param \WC_Order $order Order.
	 * @param bool      $force Whether it is deleted for good.
	 * @return mixed False when the order cannot be deleted now.
	 */
	public static function finish_before_deletion( $check, $order, $force ) {
		if ( null !== $check || ! $force || ! $order instanceof \WC_Order || ! self::get_due_lines( $order ) || self::finish_order( $order ) ) {
			return $check;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			/* translators: %s: order number. */
			wp_die( esc_html( sprintf( __( 'Order %s cannot be deleted yet: the stock of its items still has to be changed. Please try again in a moment.', 'casoware-craftclock' ), $order->get_order_number() ) ), '', array( 'back_link' => true ) );
		}
		return false;
	}

	/**
	 * The same for an order that is deleted as a post.
	 *
	 * @param mixed    $check Null to go on.
	 * @param \WP_Post $post  Post.
	 * @return mixed
	 */
	public static function finish_before_post_deletion( $check, $post ) {
		return 'shop_order' === $post->post_type ? self::finish_before_deletion( $check, wc_get_order( $post->ID ), true ) : $check;
	}

	/**
	 * WooCommerce writes down that it took or returned the stock of an order, also when it did not. The next change of the
	 * status would skip the order then.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function keep_unchanged( $order_id ): void {
		if ( isset( self::$unchanged[ $order_id ] ) ) {
			\WC_Data_Store::load( 'order' )->set_stock_reduced( $order_id, self::$unchanged[ $order_id ] );
			unset( self::$unchanged[ $order_id ] );
		}
	}

	/**
	 * Stock mail for the units an order took. Sent after the hold is released, because sending can take a while.
	 */
	public static function announce(): void {
		$taken                   = self::$to_announce;
		$pools                   = self::$pools_to_announce;
		self::$to_announce       = array();
		self::$pools_to_announce = array();

		foreach ( $taken as $product_id => $ready_taken ) {
			self::send_stock_mail( wc_get_product( $product_id ), $ready_taken > 0 );
		}
		foreach ( $pools as $product_id => $units ) {
			self::send_pool_mail( $product_id, $units['before'], $units['after'] );
		}
	}

	/**
	 * Mail for a pool that has fewer units than before: when it passes a threshold, and not again for every order after that.
	 */
	public static function send_pool_mail( int $product_id, int $before, int $after ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}
		/* These actions are documented in WooCommerce: includes/wc-stock-functions.php */
		foreach ( array(
			'woocommerce_no_stock'  => absint( get_option( 'woocommerce_notify_no_stock_amount', 0 ) ),
			'woocommerce_low_stock' => absint( wc_get_low_stock_amount( $product ) ),
		) as $action => $amount ) {
			if ( $after <= $amount ) {
				if ( $before > $amount ) {
					do_action( $action, $product );
				}
				return;
			}
		}
	}

	/**
	 * Stock mail for an item that has fewer units than before.
	 *
	 * @param \WC_Product $product        Product.
	 * @param bool        $is_ready_lower Whether ready units are among those that are gone.
	 */
	public static function send_stock_mail( \WC_Product $product, bool $is_ready_lower ): void {
		if ( Stock::has_pool_only( $product ) ) {
			return; // Its number is the pool, see send_pool_mail().
		}
		$quantity = Stock::read_quantities( $product );
		$made     = Stock::is_bucket( $product ) ? $quantity['made_to_order'] : 0;
		$low      = wc_get_low_stock_amount( $product );
		if ( Stock::get_pool_id( $product ) ) {
			if ( ! $is_ready_lower || ( $quantity['ready'] < 1 && $made > 0 ) ) {
				return; // The mail about the pool says it, or nothing is short: the pool serves it.
			}
			// The threshold of the product is about the pool.
			$own = $product->get_low_stock_amount( 'edit' );
			$low = (int) ( '' === $own || null === $own ? get_option( 'woocommerce_notify_low_stock_amount', 2 ) : $own );
		}
		/* These actions are documented in WooCommerce: includes/wc-stock-functions.php */
		if ( $made < 1 && $quantity['ready'] <= absint( get_option( 'woocommerce_notify_no_stock_amount', 0 ) ) ) {
			do_action( 'woocommerce_no_stock', $product );
		} elseif ( $is_ready_lower && $quantity['ready'] <= $low ) {
			do_action( 'woocommerce_low_stock', $product );
		}
	}

	/**
	 * WooCommerce reduces stock on its own copy of the order, and then sends mail about this one. Load the split that
	 * an order without a checkout just got.
	 *
	 * @param int       $order_id Order ID.
	 * @param \WC_Order $order    Order that changed its status.
	 */
	public static function refresh_order( $order_id, $order ): void {
		$stale = false;
		foreach ( $order->get_items() as $item ) {
			$product = Plugin::has_line_text( $item ) ? null : $item->get_product();
			if ( $product && '' !== Stock::get_mode( $product ) ) {
				$item->read_meta_data( true );
				$stale = true;
			}
		}
		if ( $stale ) {
			$order->read_meta_data( true );
		}
	}

	/**
	 * Decide the split of every line of a new order whose item has a mode, and store it on the line.
	 *
	 * @param \WC_Order $order Order that was just made from the cart, with its stock on hold.
	 * @param array     $shown What the shopper saw on the page that placed the order, see read_shown().
	 * @return string A message for the shopper when more has to be made than that, or takes another time. '' when the order
	 *                can go on.
	 * @throws \Exception When there are not enough units.
	 */
	private static function promise( \WC_Order $order, array $shown ): string {
		$lines    = array_map( static fn( array $line ): array => array_diff_key( $line, array( 'split' => 0 ) ), self::get_lines( $order ) );
		$has_mode = (bool) array_filter( array_column( $lines, 'has_mode' ) );
		if ( $has_mode ) {
			$splits = Stock::locked(
				self::get_lock_ids( $order ),
				static function () use ( $order, $lines ): array {
					self::check_supply( $order, $lines ); // The store can have corrected the counts since the hold.
					$splits = Stock::allocate( $lines, $order->get_id() );
					foreach ( $lines as $key => $line ) {
						if ( $line['has_mode'] ) {
							self::set_promise( $line['item'], $line['product'], $splits[ $key ], Plugin::get_lead_time() );
							$line['item']->save();
						}
					}
					return $splits;
				}
			);
			Plugin::flag_order( $order, true );
			Stock::forget_cart_allocation();
		} elseif ( null === $shown['units'] && null === $shown['lead_time'] ) {
			return '';
		} else {
			$splits = Stock::allocate( $lines );
		}

		$totals = array();
		$items  = array();
		$units  = array();
		foreach ( $lines as $key => $line ) {
			$id             = $line['product']->get_id();
			$items[ $id ][] = $line['item'];
			$totals[ $id ]  = self::pair( ( $totals[ $id ]['ready'] ?? 0 ) + $splits[ $key ]['ready'], ( $totals[ $id ]['made_to_order'] ?? 0 ) + $splits[ $key ]['made_to_order'] );
			// Also for an item without a mode: it can have lost it, or got the product tag, since the page was shown.
			$units[ $id ] = null === $shown['units'] ? PHP_INT_MAX : $shown['units'][ $id ] ?? 0;
		}
		$has_other_time = null !== $shown['lead_time'] && Plugin::get_lead_time_id() !== $shown['lead_time'];
		$has_other_unit = false;
		$changes        = array();
		foreach ( $totals as $id => $total ) {
			$is_more        = $total['made_to_order'] > $units[ $id ];
			$has_other_unit = $has_other_unit || $is_more;
			if ( $is_more || ( $has_other_time && $total['made_to_order'] > 0 ) ) {
				$changes[] = array( $items[ $id ], $total );
			}
		}
		return self::describe_changes( $order, $changes, ! $has_other_unit );
	}

	/**
	 * Decide the split of an order again that is being paid later, because a promise does not stand any more. Lines that get
	 * the same split again keep what the shopper was told, with the lead time of that day.
	 *
	 * @return string A message for the shopper that names every other line.
	 */
	private static function promise_again( \WC_Order $order ): string {
		$changes = Stock::locked(
			self::get_lock_ids( $order ),
			static function () use ( $order ): array {
				array_map( array( __CLASS__, 'refresh' ), $order->get_items() ); // One that was just decided can have changed the text of another.
				$lines   = self::get_lines( $order );
				$is_open = static fn( array $line ): bool => ! $line['is_taken'] && ( Stock::is_bucket( $line['product'] ) || self::has_to_be_made_now( $line ) );
				$splits  = Stock::allocate( array_map( static fn( array $line ): array => $is_open( $line ) ? array_diff_key( $line, array( 'split' => 0 ) ) : $line, $lines ), $order->get_id() );
				$changes = array();
				foreach ( $lines as $key => $line ) {
					$split = self::pair( $splits[ $key ]['ready'], $splits[ $key ]['made_to_order'] );
					if ( ! $is_open( $line ) || ( $line['split'] ?? null ) === $split ) {
						continue;
					}
					self::set_promise( $line['item'], $line['product'], $split, Plugin::get_lead_time() );
					$line['item']->save();
					$changes[] = array( array( $line['item'] ), $split );
				}
				return $changes;
			}
		);
		Plugin::flag_order( $order, false, true );
		Stock::forget_cart_allocation();
		return self::describe_changes( $order, $changes );
	}

	/**
	 * @param \WC_Order $order        Order.
	 * @param array     $changes      Lines and new split of each changed item.
	 * @param bool      $is_time_only Whether only the lead time is another one.
	 * @return string Message for the shopper, '' when nothing changed.
	 */
	private static function describe_changes( \WC_Order $order, array $changes, bool $is_time_only = false ): string {
		if ( ! $changes ) {
			return '';
		}
		$texts = array_map( static fn( array $change ): string => self::name_lines( $order, $change[0] ) . ': ' . Plugin::describe_split( $change[1], Plugin::get_lead_time() ), $changes );
		return sprintf(
			$is_time_only
				/* translators: %s: items with their new lead time, such as "Oak Side Table: Made to Order (2-3 Weeks)". */
				? __( 'The production lead time has changed. %s. Please check your order and place it again.', 'casoware-craftclock' )
				/* translators: %s: items with their new availability, such as "Oak Side Table: Made to Order (2-3 Weeks)". */
				: __( 'Availability has changed. %s. Please check your order and place it again.', 'casoware-craftclock' ),
			implode( '; ', $texts )
		);
	}

	/**
	 * Name an item with all its lines. Lines that the shopper sees have the same name.
	 *
	 * @param \WC_Order_Item_Product[] $items Order lines of one item.
	 */
	private static function name_lines( \WC_Order $order, array $items ): string {
		$names = array();
		foreach ( $items as $item ) {
			$own  = $item->get_name();
			$name = self::name_line( $order, $item, $own );

			$names[ $name === $own ? '' : $name ] = $name;
		}
		return implode( ', ', $names );
	}

	/**
	 * Name an order line so that the shopper recognizes it. For a part whose line another plugin does not show, that takes
	 * the name of the line that stands for it.
	 *
	 * @param string $name Name of the item.
	 */
	private static function name_line( \WC_Order $order, \WC_Order_Item_Product $item, string $name ): string {
		foreach ( $order->get_items() as $main ) {
			foreach ( array_slice( Plugin::get_shown_rows( $main ), 1 ) as $part ) {
				if ( $part->get_id() === $item->get_id() ) {
					/* translators: 1: name of an item, 2: name of a part that belongs to it. */
					return sprintf( __( '%1$s (%2$s)', 'casoware-craftclock' ), $main->get_name(), $name );
				}
			}
		}
		return $name;
	}

	/**
	 * Decide the split of one line of an order that holds no units for it. The other lines keep theirs.
	 *
	 * @return array{ready:int,made_to_order:int}
	 */
	private static function decide_line( \WC_Order $order, \WC_Order_Item_Product $item ): array {
		return Stock::locked(
			self::get_lock_ids( $order, $item ),
			static function () use ( $order, $item ): array {
				// Another request may have edited the line again, or confirmed the payment.
				if ( ! self::refresh( $item ) ) {
					return self::pair( 0, 0 );
				}
				if ( $item->get_meta( '_reduced_stock' ) ) {
					self::adjust_line( false, $item, -1 );
				}
				// With units it can be outdated only because of another request, which adjusts it next. Which item the units are
				// from must stay on the line until then.
				$product = $item->get_product();
				if ( $product && ! $item->get_meta( '_reduced_stock' ) && self::is_outdated( $item ) ) {
					self::decide( $order, $item, $product );
					self::follow_line( $order, $item );
				}
				return self::get_promise( $item ) ?? self::pair( 0, 0 );
			}
		);
	}

	/**
	 * Decide what an edited line promises, and store it. Runs under the lock of the order's items.
	 */
	private static function decide( \WC_Order $order, \WC_Order_Item_Product $item, \WC_Product $product ): void {
		$lines                    = self::get_lines( $order );
		$lines[ $item->get_id() ] = array_diff_key( self::get_line( $order, $item ), array( 'split' => 0 ) );
		self::set_promise( $item, $product, Stock::allocate( $lines, $order->get_id() )[ $item->get_id() ], Plugin::get_line_lead_time( $item ) ?: Plugin::get_lead_time() );
		$item->save();
	}

	/**
	 * An existing order is about to be paid. Check that there still are units for it, and that its promise stands. A hold
	 * says who may have the units, not that they exist: the store can have corrected the counts. If the hold ran out or
	 * was released since the order was placed, hold the units again.
	 *
	 * @return string A message for the shopper when the promise does not stand. '' when the payment can go on.
	 * @throws \Exception When there are not enough units.
	 */
	private static function confirm_payment( \WC_Order $order ): string {
		if ( $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) {
			return ''; // It has its units.
		}

		$lines  = array_filter( self::get_lines( $order ), static fn( array $line ): bool => ! $line['is_taken'] );
		$wanted = array();
		foreach ( $lines as $line ) {
			// WooCommerce checks this only for orders whose payment failed before.
			if ( Stock::is_uncounted( $line['product'] ) ) {
				/* translators: %s: product name. */
				throw new \Exception( esc_html( sprintf( __( '“%s” is out of stock, so this order cannot be paid for.', 'casoware-craftclock' ), self::name_line( $order, $line['item'], $line['product']->get_name() ) ) ) );
			}
			if ( Stock::is_bucket( $line['product'] ) ) {
				$id            = $line['product']->get_stock_managed_by_id();
				$wanted[ $id ] = ( $wanted[ $id ] ?? 0 ) + $line['quantity'];
			}
		}

		foreach ( $wanted as $id => $quantity ) {
			if ( self::get_held_quantity( $order->get_id(), $id ) < $quantity ) {
				wc_reserve_stock_for_order( $order );
				break;
			}
		}
		try {
			// Under the lock, so that units that another order is just taking are not subtracted twice. Not for orders with
			// nothing but ordinary items: these are paid as always, also when the database gives no lock.
			if ( array_filter( $lines, array( __CLASS__, 'has_supply' ) ) ) {
				Stock::locked( self::get_lock_ids( $order ), static fn() => self::check_supply( $order, $lines ) );
			}
		} catch ( Busy $error ) {
			throw $error;
		} catch ( \Exception $error ) {
			wc_release_stock_for_order( $order ); // Another order that waits for these units may be able to have them.
			throw $error;
		}

		// Lines edited while the plugin did not see it. The shopper was shown no availability for them.
		$changes = array();
		foreach ( array_filter( $order->get_items(), array( __CLASS__, 'is_outdated' ) ) as $item ) {
			$split = self::decide_line( $order, $item );
			if ( $split['made_to_order'] > 0 ) {
				$changes[] = array( array( $item ), $split );
			}
		}
		if ( $changes ) {
			return self::describe_changes( $order, $changes );
		}

		$ready = array();
		$made  = array();
		foreach ( array_intersect_key( self::get_lines( $order ), $lines ) as $line ) {
			if ( self::has_to_be_made_now( $line ) ) {
				return self::promise_again( $order );
			}
			if ( Stock::is_bucket( $line['product'] ) ) {
				$id              = $line['product']->get_id();
				$source          = Stock::get_pool_id( $line['product'] ) ?: $id;
				$ready[ $id ]    = ( $ready[ $id ] ?? 0 ) + ( $line['split']['ready'] ?? 0 );
				$made[ $source ] = ( $made[ $source ] ?? 0 ) + ( $line['split']['made_to_order'] ?? 0 );
				$free            = Stock::get_free_quantities( $line['product'], $order->get_id() );
				if ( $ready[ $id ] > $free['ready'] || $made[ $source ] > $free['made_to_order'] ) {
					return self::promise_again( $order );
				}
			}
		}
		return '';
	}

	/**
	 * Check that no item has fewer units than an order needs, apart from those that other orders hold or are still to get.
	 * Items that never had a mode are left to WooCommerce.
	 *
	 * @param array[] $lines Lines from get_lines() that have not taken their units.
	 * @throws \Exception When there are not enough units.
	 */
	private static function check_supply( \WC_Order $order, array $lines ): void {
		$lines   = array_filter( $lines, array( __CLASS__, 'has_supply' ) );
		$counted = array_filter( $lines, static fn( array $line ): bool => Stock::is_bucket( $line['product'] ) || Stock::get_shared_id( $line['product'] ) );
		$short   = Stock::find_shortage( $counted, $order->get_id() );
		$wanted  = array();
		foreach ( array_diff_key( $lines, $counted ) as $key => $line ) {
			$id            = $line['product']->get_stock_managed_by_id();
			$free          = max( 0, Stock::read_quantities( $line['product'] )['ready'] - (int) wc_get_held_stock_quantity( $line['product'], $order->get_id() ) );
			$wanted[ $id ] = ( $wanted[ $id ] ?? 0 ) + $line['quantity'];
			if ( $wanted[ $id ] > $free ) {
				$short ??= array(
					'key'       => $key,
					'available' => $free,
				);
			}
		}
		if ( $short ) {
			$line = $lines[ $short['key'] ];
			throw new \Exception( esc_html( Stock::get_shortage_message( self::name_line( $order, $line['item'], $line['product']->get_name() ), $short['available'] ) ) );
		}
	}

	/**
	 * Whether there is a number of units that check_supply() compares a line with.
	 *
	 * @param array $line Line from get_lines().
	 */
	private static function has_supply( array $line ): bool {
		return ( $line['has_mode'] || isset( $line['split'] ) ) && $line['product']->managing_stock() && ! $line['product']->backorders_allowed();
	}

	/**
	 * Whether a line of an unpaid order was called ready to ship, but its item is always made to order by now.
	 *
	 * @param array $line Line from get_lines().
	 */
	private static function has_to_be_made_now( array $line ): bool {
		return ! empty( $line['split']['ready'] ) && ! Stock::is_bucket( $line['product'] ) && Stock::is_made_to_order( $line['product'] );
	}

	/**
	 * Take units for a line, as planned where possible. What one count lacks comes from the other. Runs under the lock
	 * of the item.
	 *
	 * @param int    $quantity Units to take, more than 0.
	 * @param array  $plan     Units to take from each count.
	 * @param string $first    Count to take units from that are not in the plan.
	 * @param array  $values   Other numbers to store on the line, by meta key.
	 * @return array{taken:array,before:array,after:array,note:string,pool_id:int,product:\WC_Product} The product has its new counts.
	 * @throws Busy When the units cannot be taken now. Nothing changed then.
	 */
	private static function take( \WC_Order $order, \WC_Order_Item_Product $item, \WC_Product $product, int $quantity, array $plan, string $first = 'ready', array $values = array() ): array {
		if ( ! $item->get_id() ) {
			$item->save();
		}
		$had       = self::get_taken( $item );
		$pool_id   = Stock::is_bucket( $product ) ? Stock::get_pool_id( $product ) : 0;
		$pool_only = $pool_id && Stock::has_pool_only( $product );

		// Without a hold nothing is set aside for this order, so leave what others were promised.
		$is_held = array_sum( array_intersect_key( $plan, self::pair( 0, 0 ) ) ) >= $quantity && self::get_held_quantity( $order->get_id(), $product->get_stock_managed_by_id() ) > 0;

		$tries = 0;
		do {
			$errors = count( $GLOBALS['EZSQL_ERROR'] ?? array() ); // WordPress collects them for the whole request.
			$before = Stock::read_quantities( $product );
			$free   = $is_held ? $before : Stock::get_free_quantities( $product, $order->get_id() );
			// Should other code keep changing the made-to-order count at the same time, do without it.
			$free = self::pair( max( 0, $free['ready'] ), Stock::is_bucket( $product ) && $tries < 5 ? max( 0, $free['made_to_order'] ) : 0 );

			$ready = min( $quantity, $plan['ready'], $free['ready'] );
			$made  = min( $quantity - $ready, $plan['made_to_order'], $free['made_to_order'] );
			if ( 'made_to_order' === $first ) {
				$made = min( $quantity - $ready, $free['made_to_order'] );
			}
			$ready = min( $quantity - $made, $free['ready'] );
			$made  = min( $quantity - $ready, $free['made_to_order'] );
			// The order exists already, so WooCommerce's count goes below zero for the rest, as it does by itself.
			$missing = $quantity - $ready - $made;
			$taken   = $pool_only ? self::pair( 0, $made + $missing ) : self::pair( $ready + $missing, $made );
			// A count that could not be read seems to be 0.
			if ( ++$tries > 6 || count( $GLOBALS['EZSQL_ERROR'] ?? array() ) > $errors || self::get_taken( $item ) !== $had ) {
				throw new Busy();
			}
			$changed = Stock::change_quantities(
				$product->get_id(),
				-$taken['ready'],
				-$taken['made_to_order'],
				$item,
				$values + self::describe_taken( $item, self::pair( $had['ready'] + $taken['ready'], $had['made_to_order'] + $taken['made_to_order'] ), $pool_id ),
				$pool_id,
				$pool_only ? $missing : 0
			);
		} while ( ! $changed );

		$after = self::pair( $before['ready'] - $taken['ready'], $before['made_to_order'] - $taken['made_to_order'] );
		$note  = self::describe_change( $product, $before, $after );
		$moved = min( $made, max( 0, $plan['ready'] - $ready ) );
		$found = min( $ready, max( 0, $plan['made_to_order'] - $made ) );
		if ( $moved ) {
			/* translators: %d: number of units. */
			$note .= ' ' . sprintf( _n( '%d unit was promised as ready to ship but has to be made to order.', '%d units were promised as ready to ship but have to be made to order.', $moved, 'casoware-craftclock' ), $moved );
		}
		if ( $found ) {
			/* translators: %d: number of units. */
			$note .= ' ' . sprintf( _n( '%d unit was promised as made to order but comes from stock.', '%d units were promised as made to order but come from stock.', $found, 'casoware-craftclock' ), $found );
		}
		if ( $missing ) {
			/* translators: %d: number of units. */
			$note .= ' ' . sprintf( __( 'Units are missing: this order needs %d more than there are.', 'casoware-craftclock' ), $missing );
		}

		return compact( 'taken', 'before', 'after', 'note', 'pool_id' ) + array( 'product' => $changed );
	}

	/**
	 * Return everything a line has taken, to the item it came from. Runs under the lock of that item.
	 *
	 * @param int   $refunded How many of the units are for refunds.
	 * @param array $values   Other values to store on the line, by meta key.
	 * @return array{before:array,after:array,note:string,product:?\WC_Product}
	 * @throws Busy When that is not possible now. The line still has its units then.
	 */
	private static function return_all( \WC_Order_Item_Product $item, int $refunded = 0, array $values = array() ): array {
		$source = self::get_source( $item );
		$taken  = self::get_taken( $item );
		$change = array(
			'before'  => self::pair( 0, 0 ),
			'after'   => self::pair( 0, 0 ),
			/* translators: 1: name of the order line, 2: number of units. */
			'note'    => sprintf( __( '%1$s: the item that %2$d units came from does not exist or is not counted any more.', 'casoware-craftclock' ), $item->get_name(), array_sum( $taken ) ),
			'product' => $source,
		);
		if ( $source && $source->managing_stock() ) {
			$units    = array_sum( $taken );
			$refunded = min( $refunded, $units );
			$returned = array( '_restock_refunded_items' => (int) $item->get_meta( '_restock_refunded_items' ) + $refunded );
			$change   = self::return_units( $item, $source, $taken, $units, $refunded, $values + ( $refunded ? $returned : array() ) );
		}
		$item->delete_meta_data( '_reduced_stock' );
		$item->delete_meta_data( self::READY_TAKEN_META );
		$item->delete_meta_data( self::MADE_TO_ORDER_TAKEN_META );
		$item->delete_meta_data( self::POOL_META );
		$item->save();
		return $change;
	}

	/**
	 * Return units of a line to the two counts. Made-to-order units first: they are the ones that may not have been made
	 * yet. Runs under the lock of the item.
	 *
	 * @param array $taken    Units that the line has.
	 * @param int   $units    How many to return.
	 * @param int   $refunded How many of them are for refunds. The store decides where those go when they were made to order.
	 * @param array $values   Other values to store on the line, by meta key.
	 * @return array{before:array,after:array,note:string,product:\WC_Product} The product has its new counts.
	 * @throws Busy When that is not possible now. Nothing changed then.
	 */
	private static function return_units( \WC_Order_Item_Product $item, \WC_Product $product, array $taken, int $units, int $refunded, array $values = array() ): array {
		$made  = min( $units, $taken['made_to_order'] );
		$ready = min( $units - $made, $taken['ready'] );
		$left  = self::pair( $taken['ready'] - $ready, $taken['made_to_order'] - $made );
		$moved = 'ready' === Settings::get( 'restock_made_to_order_to' ) ? min( $made, $refunded ) : 0;

		$pool_id = self::get_pool_id( $item );
		$is_gone = $pool_id === $product->get_id(); // The variation was deleted. Only the pool can get units back.
		$moved   = $is_gone || Stock::has_pool_only( $product ) ? 0 : $moved;
		$before  = Stock::read_quantities( $product );
		$changed = Stock::change_quantities( $product->get_id(), $is_gone ? 0 : $ready + $moved, $made - $moved, $item, $values + self::describe_taken( $item, $left, $pool_id ), $pool_id );
		if ( ! $changed ) {
			throw new Busy();
		}
		$after = self::pair( $before['ready'] + $ready + $moved, $before['made_to_order'] + $made - $moved );
		if ( $pool_id !== Stock::get_pool_id( $product ) || Stock::has_pool_only( $product ) ) {
			$after = Stock::read_quantities( $changed ); // The units came from another count than the one the item has now.
		}
		$note = self::describe_change( $product, $before, $after );
		if ( $pool_id && $pool_id !== Stock::get_pool_id( $product ) ) {
			/* translators: 1: number of units, 2: product name. */
			$note = trim( ( $is_gone ? '' : $note . ' ' ) . sprintf( __( '%1$d made-to-order units went back to %2$s.', 'casoware-craftclock' ), $made - $moved, get_the_title( $pool_id ) ) );
		}
		return array(
			'before'  => $before,
			'after'   => $after,
			'note'    => $note,
			'product' => $changed,
		);
	}

	/**
	 * Whether the plugin, and not WooCommerce, takes and returns the units of a line. The item counts too and not only
	 * the line, which can be half written by another request.
	 */
	private static function handles( \WC_Order_Item $item ): bool {
		if ( self::is_replaced( $item ) ) {
			return true;
		}
		$product = $item->get_product();
		return $product && $product->managing_stock() && ( Stock::is_bucket( $product ) || $item->meta_exists( self::READY_TAKEN_META ) || self::get_due( $item ) );
	}

	/**
	 * Product or variation of a line.
	 */
	private static function get_item_id( \WC_Order_Item_Product $item ): int {
		return $item->get_variation_id() ?: $item->get_product_id();
	}

	/**
	 * Whether what is stored about a line is still about another item than the one it has.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	private static function is_replaced( $item ): bool {
		$id = $item instanceof \WC_Order_Item_Product ? (int) $item->get_meta( self::PRODUCT_META ) : 0;
		if ( ! $id || self::get_item_id( $item ) === $id ) {
			return false;
		}
		// A line whose product was deleted has none, and one whose variation was deleted has the product of that. Nobody has
		// put another item on it.
		$product    = $item->get_variation_id() ? null : $item->get_product();
		$is_deleted = $product ? $product->is_type( 'variable' ) : ! self::get_item_id( $item );
		return ! $is_deleted || wc_get_product( $id );
	}

	/**
	 * Whether the product of a line does not exist any more. The line keeps what it says, and its units have no count.
	 */
	private static function is_deleted( \WC_Order_Item_Product $item ): bool {
		return ! $item->get_product() && ! self::is_replaced( $item );
	}

	/**
	 * The item that the units of a line came from. When that is gone, the product whose pool some of them came from, or null.
	 */
	private static function get_source( \WC_Order_Item_Product $item ): ?\WC_Product {
		$id = (int) $item->get_meta( self::PRODUCT_META );
		return ( $id && self::get_item_id( $item ) !== $id ? wc_get_product( $id ) : $item->get_product() ) ?: ( wc_get_product( self::get_pool_id( $item ) ) ?: null );
	}

	/**
	 * The product whose pool the made-to-order units of a line came from, 0 for the item's own count.
	 */
	public static function get_pool_id( \WC_Order_Item_Product $item ): int {
		$id = (int) $item->get_meta( self::POOL_META );
		return $id ?: ( self::has_taken_from_product( $item ) ? $item->get_product_id() : 0 );
	}

	/**
	 * Whether WooCommerce took the units of a line from the number that is now a pool. It did so before the product had a
	 * pool, unless the variation had a count of its own at that time.
	 */
	private static function has_taken_from_product( \WC_Order_Item_Product $item ): bool {
		if ( ! $item->get_meta( '_reduced_stock' ) || $item->meta_exists( self::READY_TAKEN_META ) || ! Stock::has_pool_meta( $item->get_product_id() ) ) {
			return false;
		}
		$product = wc_get_product( (int) $item->get_meta( self::PRODUCT_META ) ?: self::get_item_id( $item ) );
		return $product && Stock::get_pool_id( $product ) === $item->get_product_id() && ! Stock::was_counted( $product );
	}

	/**
	 * Items to lock for a line: the one it has, the one its units came from, and the products whose pools they share.
	 *
	 * @return int[]
	 */
	private static function get_item_ids( \WC_Order_Item_Product $item ): array {
		return array_filter(
			array(
				self::get_item_id( $item ),
				(int) $item->get_meta( self::PRODUCT_META ),
				(int) $item->get_meta( self::POOL_META ),
				Stock::has_pool_meta( $item->get_product_id() ) ? $item->get_product_id() : 0,
			)
		);
	}

	/**
	 * Read a line again, past every cache, because another request may have changed it. Use it under the lock.
	 *
	 * @return bool False when the line does not exist any more.
	 */
	private static function refresh( \WC_Order_Item_Product $item ): bool {
		if ( ! $item->get_id() ) {
			return true; // Not saved yet, so only this request knows it.
		}
		wp_cache_delete( 'item-' . $item->get_id(), 'order-items' );
		wp_cache_delete( $item->get_id(), 'order_item_meta' );
		try {
			$item->get_data_store()->read( $item );
		} catch ( \Exception ) {
			return false;
		}
		$item->read_meta_data( true );
		return true;
	}

	/**
	 * Status of an order in the database, past every cache, because another request may have changed it. WooCommerce
	 * returns the units of an order after it has saved the new status.
	 */
	private static function read_status( \WC_Order $order ): string {
		$store = $order->get_data_store();
		if ( $store->has_callable( 'clear_cached_data' ) ) {
			$store->clear_cached_data( array( $order->get_id() ) );
		} else {
			clean_post_cache( $order->get_id() );
		}
		return ( new \WC_Order( $order->get_id() ) )->get_status();
	}

	/**
	 * Units of an item that WooCommerce holds for an unfinished order.
	 */
	private static function get_held_quantity( int $order_id, int $product_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d AND product_id = %d AND expires > NOW()", $order_id, $product_id ) );
	}

	/**
	 * Units of an item that unfinished orders hold, by what they were promised, and those that paid orders still have to take.
	 *
	 * @param \WC_Product $product          Product or variation. For a product with a pool, only "others" counts.
	 * @param int         $exclude_order_id Order that does not count.
	 * @return array{ready:int,made_to_order:int,unknown:int,others:int} Unknown: for an order that has no split yet, or could
	 *               not take its units yet. Others: units of the pool that other variations need.
	 */
	public static function get_held_quantities( \WC_Product $product, int $exclude_order_id ): array {
		global $wpdb;

		$product_id = $product->get_id();
		$pool_id    = Stock::is_pool( $product ) ? $product_id : Stock::get_shared_id( $product );
		$none       = self::pair( 0, 0 ) + array( 'unknown' => 0 );
		$held       = array( $product_id => $none );
		$statuses   = self::get_holding_statuses();
		$family     = $pool_id ? $wpdb->prepare( " OR product_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' )", $pool_id ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, product_id, stock_quantity FROM {$wpdb->wc_reserved_stock} WHERE ( product_id = %d$family ) AND order_id != %d AND expires > NOW()", $pool_id ?: $product_id, $exclude_order_id ) );
		$holds = array();
		foreach ( $rows as $row ) {
			$holds[ $row->order_id ][ $row->product_id ] = (int) $row->stock_quantity; // Units added to the order after it placed the hold are not set aside.
		}
		foreach ( $holds as $order_id => $rest ) {
			$order = wc_get_order( $order_id );
			foreach ( $order instanceof \WC_Order && $order->has_status( $statuses ) ? $order->get_items() : array() as $item ) {
				$id  = self::get_item_id( $item );
				$row = isset( $rest[ $id ] ) || $item->get_product_id() !== $pool_id ? $id : $pool_id; // Variations without a count hold units of the product.
				if ( ! isset( $rest[ $row ] ) ) {
					continue;
				}
				$item->read_meta_data( true ); // Another request may just have written it.
				if ( $item->get_meta( '_reduced_stock' ) || self::get_due( $item ) ) {
					continue; // Taken, or counted below. The hold is about to be released.
				}
				$held[ $id ] ??= $none;
				$promise       = self::get_line( $order, $item )['split'] ?? null;
				foreach ( $promise ?? array( 'unknown' => self::get_quantity( $order, $item ) ) as $count => $quantity ) {
					$quantity               = min( $quantity, $rest[ $row ] );
					$held[ $id ][ $count ] += $quantity;
					$rest[ $row ]          -= $quantity;
				}
			}
		}
		foreach ( $pool_id ? self::find_due_variations( $pool_id ) : array( $product_id ) as $id ) {
			$held[ $id ]           ??= $none;
			$held[ $id ]['unknown'] += (int) $wpdb->get_var( self::get_due_query( $id, $exclude_order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$others = 0;
		if ( $pool_id ) {
			foreach ( $held as $id => $units ) {
				if ( $id !== $product_id || $id === $pool_id ) {
					$others += array_sum( $units ) ? self::count_pool_units( $id, $units ) : 0;
				}
			}
		}
		return $held[ $product_id ] + array( 'others' => $others );
	}

	/**
	 * How many of the units that orders need of a variation come from the pool of its product.
	 *
	 * @param int   $id    Variation. The product itself for lines whose variation was deleted.
	 * @param array $units Units by ready, made_to_order and unknown.
	 */
	private static function count_pool_units( int $id, array $units ): int {
		$product = wc_get_product( $id );
		if ( ! $product || Stock::is_pool( $product ) || Stock::has_pool_only( $product ) ) {
			return array_sum( $units );
		}
		if ( ! Stock::get_pool_id( $product ) ) {
			return 0;
		}
		// What its own ready units do not cover.
		$ready = max( 0, Stock::read_quantities( $product )['ready'] ) - $units['ready'];
		return $units['made_to_order'] + max( 0, $units['unknown'] - max( 0, $ready ) ) + max( 0, -$ready );
	}

	/**
	 * Variations of a product that units are due for.
	 *
	 * @return int[]
	 */
	private static function find_due_variations( int $product_id ): array {
		global $wpdb;
		$meta = $wpdb->order_itemmeta;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_filter( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT STRAIGHT_JOIN DISTINCT variation.meta_value FROM $meta due JOIN $meta product ON product.order_item_id = due.order_item_id AND product.meta_key = '_product_id' JOIN $meta variation ON variation.order_item_id = due.order_item_id AND variation.meta_key = '_variation_id' WHERE due.meta_key = %s AND " . self::IS_DUE_SQL . ' AND product.meta_value = %s', self::DUE_META, (string) $product_id ) ) ) );
	}

	/**
	 * SQL for the units that all variations of a product need of its pool, by their holds alone: whatever a variation holds
	 * beyond its own ready units. For the moment in which WooCommerce places a hold.
	 *
	 * @param int $pool_id          Product with the pool.
	 * @param int $except_id        Item whose own hold is counted by the caller: a variation, or the product for those without a count.
	 * @param int $exclude_order_id Order whose hold does not count.
	 */
	public static function get_held_pool_query( int $pool_id, int $except_id, int $exclude_order_id ): string {
		global $wpdb;

		$due = 0;
		foreach ( self::find_due_variations( $pool_id ) as $id ) {
			if ( $id !== $except_id ) {
				$units = array( 'unknown' => (int) $wpdb->get_var( self::get_due_query( $id, $exclude_order_id ) ) ) + self::pair( 0, 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$due  += self::count_pool_units( $id, $units );
			}
		}
		// The ready units are numbers here, read a moment ago: a hold on another variation keeps its rows locked while it waits
		// for this product.
		$ready = array( $pool_id => 0 );
		foreach ( Stock::read_variations( $pool_id ) as $row ) {
			$is_counted = 'yes' === $row->managed;
			if ( ! $is_counted || ! in_array( $row->mode, Stock::MODES, true ) ) {
				$ready[ (int) $row->ID ] = $is_counted ? max( 0, (int) $row->stock ) : 0;
			}
		}
		unset( $ready[ $except_id ] );
		if ( ! $ready ) {
			return (string) $due;
		}
		$is_hpos  = OrderUtil::custom_orders_table_usage_is_enabled();
		$orders   = $is_hpos ? "{$wpdb->prefix}wc_orders" : $wpdb->posts;
		$status   = $is_hpos ? 'status' : 'post_status';
		$statuses = "'wc-" . implode( "', 'wc-", array_map( 'esc_sql', self::get_holding_statuses() ) ) . "'";
		$cases    = implode( ' ', array_map( static fn( int $id, int $units ): string => "WHEN $id THEN $units", array_keys( $ready ), $ready ) );
		$ids      = implode( ', ', array_keys( $ready ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return "( $due + " . $wpdb->prepare(
			"( SELECT COALESCE( SUM( GREATEST( 0, held.units - CASE held.product_id $cases END ) ), 0 ) FROM (
				SELECT hold.product_id, SUM( hold.stock_quantity ) AS units FROM {$wpdb->wc_reserved_stock} hold
				JOIN $orders orders ON orders.ID = hold.order_id AND orders.$status IN ( $statuses )
				WHERE hold.product_id IN ( $ids ) AND hold.expires > NOW() AND hold.order_id != %d
				GROUP BY hold.product_id LOCK IN SHARE MODE
			) held ) )",
			$exclude_order_id
		);
		// phpcs:enable
	}

	/**
	 * Statuses in which WooCommerce counts the hold of an order. It has no public function for this.
	 *
	 * @return string[] Without the "wc-" prefix.
	 */
	private static function get_holding_statuses(): array {
		$defaults = array( 'wc-checkout-draft', 'wc-pending', 'wc-failed', 'wc-processing', 'wc-on-hold', 'wc-completed' );
		/** This filter is documented in WooCommerce: src/Checkout/Helpers/ReserveStock.php */
		$statuses = apply_filters( 'woocommerce_reserved_stock_order_statuses', $defaults );
		$statuses = is_array( $statuses ) ? array_filter( $statuses, 'is_string' ) : array();
		return preg_replace( '/^wc-/', '', $statuses ?: $defaults );
	}

	/**
	 * Lines of an order as Stock::allocate() takes them, with the promise as their split.
	 *
	 * @return array<int|string,array{item:\WC_Order_Item_Product,product:\WC_Product,quantity:int,has_mode:bool,is_taken:bool,split?:array}>
	 */
	private static function get_lines( \WC_Order $order ): array {
		return array_filter( array_map( static fn( $item ): array => self::get_line( $order, $item ), $order->get_items() ) );
	}

	/**
	 * @param \WC_Order_Item_Product $item Order line.
	 * @return array Line for get_lines(), empty when the product is gone.
	 */
	private static function get_line( \WC_Order $order, $item ): array {
		$product = $item->get_product();
		if ( ! $product ) {
			return array();
		}
		$quantity = self::get_quantity( $order, $item );
		$has_mode = '' !== Stock::get_mode( $product );
		$promise  = self::get_promise( $item );
		if ( $has_mode && null === self::get_stored_promise( $item ) && ! self::is_replaced( $item ) && Plugin::has_line_text( $item ) ) {
			// Placed before the item had a mode, so the shopper was told the same about all units.
			$promise = Plugin::is_line_made_to_order( $item ) ? self::pair( 0, $quantity ) : self::pair( $quantity, 0 );
		}
		return array(
			'item'     => $item,
			'product'  => $product,
			'quantity' => $quantity,
			'has_mode' => $has_mode,
			'is_taken' => (bool) $item->get_meta( '_reduced_stock' ),
		) + ( null === $promise ? array() : array( 'split' => $promise ) );
	}

	/**
	 * Whether the stored split of a line is about another item, or does not add up to its quantity any more. Refunds have copies of the lines, with
	 * the refunded quantity, and those are left alone.
	 *
	 * @param \WC_Order_Item $item Order line.
	 */
	public static function is_outdated( $item ): bool {
		return ( self::is_replaced( $item ) || ( null !== self::get_stored_promise( $item ) && null === self::get_promise( $item ) ) ) && $item->get_order() instanceof \WC_Order;
	}

	/**
	 * What to lock while the stock of an order changes: the order and its items.
	 *
	 * @param \WC_Order_Item_Product|null $item Line that the order may not know yet.
	 * @return int[]
	 */
	private static function get_lock_ids( \WC_Order $order, ?\WC_Order_Item_Product $item = null ): array {
		$items = $item ? array( ...$order->get_items(), $item ) : $order->get_items();
		return array_merge( array( $order->get_id() ), ...array_values( array_map( array( __CLASS__, 'get_item_ids' ), $items ) ) );
	}

	/**
	 * Whether an existing order contains made-to-order units.
	 */
	private static function has_made_to_order_units( \WC_Order $order ): bool {
		$lines = array();
		foreach ( self::get_lines( $order ) as $line ) {
			// For lines from before the item used buckets, what they took counts more than their text.
			$has_promise = null !== self::get_promise( $line['item'] ) || ! Stock::is_bucket( $line['product'] ) || ( isset( $line['split'] ) && ! $line['is_taken'] );
			$lines[]     = $has_promise ? $line : array( 'split' => self::get_taken( $line['item'] ) ) + $line;
		}
		return array_sum( array_column( Stock::allocate( $lines ), 'made_to_order' ) ) > 0;
	}

	/**
	 * Make the promise of a line match its quantity: set it for a line without a checkout, and follow an edit of the
	 * quantity by the store. In all other cases it stays what the shopper was told.
	 *
	 * @param int $quantity Quantity of the line.
	 * @param int $ready    Ready units taken beyond the promise.
	 */
	private static function fit_promise( \WC_Order $order, \WC_Order_Item_Product $item, int $quantity, int $ready ): void {
		$promise = self::get_stored_promise( $item );
		if ( null === $promise && Plugin::has_line_text( $item ) ) {
			return; // Placed before the item had a mode.
		}

		$promise ??= self::pair( 0, 0 );
		$more      = $quantity - array_sum( $promise );
		if ( 0 === $more ) {
			return;
		}
		$ready = $more > 0 ? $promise['ready'] + min( $more, $ready ) : min( $quantity, $promise['ready'] );
		self::set_promise( $item, $item->get_product() ?: null, self::pair( $ready, $quantity - $ready ), Plugin::get_line_lead_time( $item ) ?: Plugin::get_lead_time() );
		$item->save();
		self::follow_line( $order, $item );
	}

	/**
	 * The promise of a line was changed and saved: update what the order and its other lines say.
	 *
	 * @param \WC_Order_Item_Product $item The line. It is read again, because its text can be stored in another way now.
	 */
	private static function follow_line( \WC_Order $order, \WC_Order_Item_Product $item ): void {
		Plugin::flag_order( wc_get_order( $order->get_id() ), false, true ); // The given order still has the old line.
		self::refresh( $item );
	}

	/**
	 * Store what the shopper is told about a line. The caller saves it.
	 *
	 * @param \WC_Product|null $product Item of the line. One without a mode has the text only. Null when it is gone.
	 */
	private static function set_promise( \WC_Order_Item_Product $item, ?\WC_Product $product, array $split, string $lead_time ): void {
		if ( $product && '' === Stock::get_mode( $product ) ) {
			$item->delete_meta_data( self::READY_META );
			$item->delete_meta_data( self::MADE_TO_ORDER_META );
		} else {
			$item->update_meta_data( self::READY_META, $split['ready'] );
			$item->update_meta_data( self::MADE_TO_ORDER_META, $split['made_to_order'] );
		}
		if ( $product ) {
			$item->update_meta_data( self::PRODUCT_META, $product->get_id() );
		}
		Plugin::set_line_text( $item, Plugin::describe_split( $split ), $split['made_to_order'] > 0 ? $lead_time : '' );
	}

	/**
	 * Units a line holds from each count. WooCommerce's "_reduced_stock" is the total. If it changed while the plugin
	 * was off, that happened as it would have here: made-to-order units returned first, and more units came from the
	 * ready count.
	 *
	 * @return array{ready:int,made_to_order:int}
	 */
	private static function get_taken( \WC_Order_Item_Product $item ): array {
		$total = (int) $item->get_meta( '_reduced_stock' );
		if ( self::has_taken_from_product( $item ) ) {
			return self::pair( 0, $total );
		}
		$made     = (int) $item->get_meta( self::MADE_TO_ORDER_TAKEN_META );
		$returned = max( 0, (int) $item->get_meta( self::READY_TAKEN_META ) + $made - $total );
		$made     = max( 0, $made - $returned );
		return self::pair( $total - $made, $made );
	}

	/**
	 * What a line has taken, as the numbers in its meta. A line that WooCommerce handled so far says which item that is about.
	 *
	 * @param int $pool_id Product whose pool the made-to-order units are from, 0 for the item's own count.
	 * @return array<string,int>
	 */
	private static function describe_taken( \WC_Order_Item_Product $item, array $taken, int $pool_id = 0 ): array {
		return array(
			self::READY_TAKEN_META         => $taken['ready'],
			self::MADE_TO_ORDER_TAKEN_META => $taken['made_to_order'],
			'_reduced_stock'               => array_sum( $taken ),
		) + ( $pool_id || $item->meta_exists( self::POOL_META ) ? array( self::POOL_META => $pool_id ) : array() ) + ( $item->get_meta( self::PRODUCT_META ) ? array() : array( self::PRODUCT_META => self::get_item_id( $item ) ) );
	}

	/**
	 * @param \WC_Order_Item $item Order line.
	 */
	private static function get_quantity( \WC_Order $order, $item ): int {
		/** This filter is documented in WooCommerce: includes/wc-stock-functions.php */
		return (int) apply_filters( 'woocommerce_order_item_quantity', $item->get_quantity(), $order, $item );
	}

	/**
	 * @return array{ready:int,made_to_order:int}
	 */
	private static function pair( int $ready, int $made_to_order ): array {
		return array(
			'ready'         => $ready,
			'made_to_order' => $made_to_order,
		);
	}

	private static function describe_change( \WC_Product $product, array $before, array $after ): string {
		return sprintf(
			/* translators: 1: product name, 2 and 3: ready units before and after, 4 and 5: made-to-order units before and after. */
			__( '%1$s: ready to ship %2$d&rarr;%3$d, made to order %4$d&rarr;%5$d.', 'casoware-craftclock' ),
			$product->get_name(),
			$before['ready'],
			$after['ready'],
			$before['made_to_order'],
			$after['made_to_order']
		);
	}

	/**
	 * Add a note to the group that WooCommerce uses for its own notes about stock.
	 *
	 * @param mixed $note Text, which other plugins may have filtered.
	 */
	private static function add_note( \WC_Order $order, $note ): void {
		$order->add_order_note( $note, 0, false, array( 'note_group' => 'product_stock' ) );
	}
}
