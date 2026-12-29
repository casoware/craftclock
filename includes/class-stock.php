<?php
/**
 * Availability modes, and the two counts of items in stock buckets.
 *
 * WooCommerce's stock quantity is what is ready to ship. The plugin adds how many more can be made to order. For the
 * variations of a product that shares this number, it is the stock quantity of the product: the pool.
 * Order_Stock takes units for orders and returns them.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Stock {
	const MODE_META     = '_cwcc_availability';
	const QUANTITY_META = '_cwcc_made_to_order_quantity';
	const MODES         = array( 'ready', 'made_to_order', 'buckets' );

	/**
	 * How "buckets" is stored on a variable product, whose quantity is the pool then. "buckets" itself was never possible
	 * there and means nothing, for products that got it from an import or as a simple product.
	 */
	private const POOL_MODE = 'shared';

	/** Code of the exception of set_availability() for two counts of its own on a variation of a product with a pool. */
	const REFUSED_UNDER_POOL = 1;

	/** IDs of the variations that had a count of their own when their product got its pool, stored on the product. */
	private const COUNTED_META = '_cwcc_counted_variations';

	/** The first WooCommerce version with everything this class needs to keep items from being oversold. */
	const MINIMUM_WOOCOMMERCE = '11.3.1';

	/** Whether items were repaired: yes, no after a request with a WooCommerce that is too old, empty after an activation. */
	private const SUPPORTED_OPTION = 'cwcc_supported';

	/** The repair while it is under way: the item it is at, and how often that was tried. Not tried means that it is done. */
	private const REPAIR_OPTION = 'cwcc_repair';

	/** Seconds that one request spends on the repair, and how often it tries an item. */
	private const REPAIR_SECONDS = 0.5;
	private const REPAIR_TRIES   = 3;

	/** Order that WooCommerce is placing a stock hold for. */
	private static int $holding_order_id = 0;

	/** Products that share no number any more once they are saved, by ID. */
	private static array $leaving = array();

	/** Allocation of the cart, and the lines it was made for. */
	private static ?array $cart_allocation = null;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_product_class', array( __CLASS__, 'product_class' ), 10, 4 );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'prepare_save' ), 20 );
		add_filter( 'woocommerce_product_is_in_stock', array( __CLASS__, 'refuse_uncounted' ), 20, 2 );
		add_action( 'wp_loaded', array( __CLASS__, 'repair_when_supported' ) );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'forget_cart_allocation' ) );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'update_variations' ) );
		add_filter( 'woocommerce_product_variation_get_backorders', array( __CLASS__, 'refuse_backorders' ), 20, 2 );

		// Cart and checkout limits.
		add_filter( 'woocommerce_order_hold_stock_minutes', array( __CLASS__, 'remember_holding_order' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_order_note_added', array( __CLASS__, 'forget_holding_order' ) );
		add_filter( 'woocommerce_query_for_reserved_stock', array( __CLASS__, 'count_made_to_order_units' ), 20, 3 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart' ), 20 );
		add_filter( 'woocommerce_quantity_input_max', array( __CLASS__, 'max_quantity' ), 20, 2 );
		add_filter( 'woocommerce_cart_product_not_enough_stock_message', array( __CLASS__, 'not_enough_message' ), 20, 2 );
		add_filter( 'woocommerce_cart_product_not_enough_stock_already_in_cart_message', array( __CLASS__, 'not_enough_message' ), 20, 2 );

		// Text and mail.
		add_filter( 'woocommerce_get_availability_text', array( __CLASS__, 'availability_text' ), 20, 2 );
		add_filter( 'woocommerce_product_get_low_stock_amount', array( __CLASS__, 'hide_low_stock_badge' ), 20, 2 );
		add_filter( 'woocommerce_product_variation_get_low_stock_amount', array( __CLASS__, 'hide_low_stock_badge' ), 20, 2 );
		add_filter( 'woocommerce_should_send_no_stock_notification', array( __CLASS__, 'should_send_no_stock' ), 20, 2 );
	}

	/**
	 * Whether items can have an availability of their own. With an older WooCommerce only the product tag counts, and
	 * items in stock buckets sell like any other item: what is on the shelf.
	 *
	 * Ask when it matters and never while plugins load: WooCommerce loads after this plugin.
	 */
	public static function is_supported(): bool {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, self::MINIMUM_WOOCOMMERCE, '>=' );
	}

	/**
	 * The item's own setting: follow, ready, made_to_order or buckets. It is stored whether or not it is supported.
	 */
	public static function get_own_mode( \WC_Product $product ): string {
		$mode = $product->get_meta( self::MODE_META );
		if ( $product->is_type( 'variable' ) ) {
			$mode = array( self::POOL_MODE => 'buckets', 'buckets' => 'follow' )[ $mode ] ?? $mode;
		}
		return in_array( $mode, self::MODES, true ) ? $mode : 'follow';
	}

	/**
	 * The setting that applies: ready, made_to_order, buckets, or '' when the product tag decides.
	 * Variations that follow use their product's mode.
	 */
	public static function get_mode( \WC_Product $product ): string {
		if ( ! self::is_supported() ) {
			return '';
		}
		if ( self::get_pool_id( $product ) ) {
			return 'buckets';
		}
		$mode = self::get_own_mode( $product );

		if ( 'follow' === $mode && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$mode   = $parent ? self::get_own_mode( $parent ) : $mode;
			return in_array( $mode, array( 'follow', 'buckets' ), true ) ? '' : $mode;
		}

		return 'follow' === $mode || ( 'buckets' === $mode && ! self::sells_from_own_counts( $product ) ) ? '' : $mode;
	}

	/**
	 * Whether the stock quantity of this product is a pool: units that can be made, for its variations.
	 */
	public static function is_pool( \WC_Product $product ): bool {
		return self::is_supported() && $product->is_type( 'variable' ) && 'buckets' === self::get_own_mode( $product );
	}

	/**
	 * The product whose quantity is the "can be made" count of a variation, 0 when it has none or its own. These are the
	 * variations that follow. One that is always made to order and counts nothing itself is the same as one that follows.
	 */
	public static function get_pool_id( \WC_Product $product ): int {
		if ( ! $product->is_type( 'variation' ) || ! self::has_pool_meta( $product->get_parent_id() ) ) {
			return 0;
		}
		$mode = self::get_own_mode( $product );
		return 'follow' === $mode || ( 'made_to_order' === $mode && true !== $product->get_manage_stock( 'edit' ) ) ? $product->get_parent_id() : 0;
	}

	/**
	 * The product whose pool an item takes any units from. Unlike get_pool_id() also for a variation that is sold as in
	 * stock only and counts nothing itself: it counts down the product's quantity, as WooCommerce does.
	 */
	public static function get_shared_id( \WC_Product $product ): int {
		return self::get_pool_id( $product ) ?: ( 'parent' === $product->managing_stock() && self::has_pool_meta( $product->get_parent_id() ) ? $product->get_parent_id() : 0 );
	}

	/**
	 * The same as get_shared_id() for the ID of a variation, from the stored values. Loads no product.
	 */
	public static function get_shared_id_of( int $variation_id ): int {
		$parent = (int) wp_get_post_parent_id( $variation_id );
		return self::has_pool_meta( $parent ) && self::shares_pool( (string) get_post_meta( $variation_id, self::MODE_META, true ), 'yes' === get_post_meta( $variation_id, '_manage_stock', true ) ) ? $parent : 0;
	}

	/**
	 * Whether a variation with this stored choice sells units of the pool, if its product has one.
	 */
	public static function shares_pool( string $mode, bool $is_counted ): bool {
		return ! in_array( $mode, self::MODES, true ) || ( ! $is_counted && 'buckets' !== $mode );
	}

	/**
	 * Whether all units of an item come from the pool, because it has no count of its own.
	 */
	public static function has_pool_only( \WC_Product $product ): bool {
		return true !== $product->managing_stock() && self::get_shared_id( $product );
	}

	/**
	 * Whether the item sells from the two counts.
	 */
	public static function is_bucket( \WC_Product $product ): bool {
		return self::has_bucket_mode( $product ) && self::is_counted( $product );
	}

	/**
	 * Whether the item should sell from the two counts but nothing is counted, see refuse_uncounted().
	 */
	public static function is_uncounted( \WC_Product $product ): bool {
		return self::has_bucket_mode( $product ) && ! self::is_counted( $product );
	}

	/**
	 * Units that are ready to ship: WooCommerce's stock quantity, unless that is the pool.
	 */
	public static function get_ready_quantity( \WC_Product $product ): int {
		return self::has_pool_only( $product ) ? 0 : (int) $product->get_stock_quantity();
	}

	/**
	 * Units that can still be made to order, from the pool or the item's own count.
	 */
	public static function get_made_to_order_quantity( \WC_Product $product ): int {
		$pool_id = self::get_pool_id( $product );
		return $pool_id ? self::get_pool_quantity( $pool_id ) : self::get_own_quantity( $product );
	}

	/**
	 * The item's own "can be made to order" count, whether or not it is used.
	 */
	public static function get_own_quantity( \WC_Product $product ): int {
		return max( 0, (int) $product->get_meta( self::QUANTITY_META ) );
	}

	/**
	 * Units in the pool of a product. WooCommerce's stock can be below zero, which is the same as none.
	 */
	public static function get_pool_quantity( int $product_id ): int {
		return max( 0, (int) get_post_meta( $product_id, '_stock', true ) );
	}

	/**
	 * Whether any item of the store has a setting of its own.
	 */
	public static function is_used(): bool {
		global $wpdb;
		return self::is_supported() && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", self::MODE_META ) );
	}

	/**
	 * Set mode and made-to-order quantity on the object, without saving it.
	 *
	 * @param \WC_Product $product                Product or variation.
	 * @param string|null $mode                   follow, ready, made_to_order or buckets. Null leaves it alone.
	 * @param int|null    $made_to_order_quantity 0 or more. Null leaves it alone.
	 * @param bool|null   $has_pool               Whether the product of a variation has a pool once everything is saved.
	 *                                            Null: as it is stored.
	 * @throws \InvalidArgumentException When a value does not fit the item.
	 */
	public static function set_availability( \WC_Product $product, ?string $mode, ?int $made_to_order_quantity, ?bool $has_pool = null ): void {
		if ( null !== $mode && 'follow' !== $mode && ! in_array( $mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Unknown availability.', 'casoware-craftclock' ) );
		}
		if ( 'buckets' === $mode && ! self::supports_buckets( $product ) ) {
			throw new \InvalidArgumentException( esc_html__( '“In stock first, then made to order” needs a simple or variable product or a variation.', 'casoware-craftclock' ) );
		}
		if ( null !== $made_to_order_quantity && $made_to_order_quantity < 0 ) {
			throw new \InvalidArgumentException( esc_html__( 'The made-to-order quantity must be 0 or more.', 'casoware-craftclock' ) );
		}

		if ( null !== $made_to_order_quantity && 'buckets' === $mode && $product->is_type( 'variable' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'What a variable product can make is its stock quantity.', 'casoware-craftclock' ) );
		}

		// Under a shared number no variation gets two counts of its own. One that has them already keeps them.
		if ( 'buckets' === $mode && $product->is_type( 'variation' ) && 'buckets' !== get_post_meta( $product->get_id(), self::MODE_META, true ) && ( $has_pool ?? self::has_pool_meta( $product->get_parent_id() ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Availability and quantities were not saved: “In stock first, then made to order” is not available for a variation of a product with one shared made-to-order number. Choose “Follow product” to use that number.', 'casoware-craftclock' ), self::REFUSED_UNDER_POOL );
		}

		if ( 'follow' === $mode ) {
			$product->delete_meta_data( self::MODE_META );
		} elseif ( null !== $mode ) {
			$product->update_meta_data( self::MODE_META, 'buckets' === $mode && $product->is_type( 'variable' ) ? self::POOL_MODE : $mode );
		}

		if ( 'buckets' === $mode ) {
			$product->set_manage_stock( true );
			$product->set_backorders( 'no' );
			$product->set_stock_quantity( $product->get_stock_quantity( 'edit' ) ?? 0 );
		}

		// An unchanged value is not written, so it cannot undo a sale that happened meanwhile.
		if ( null !== $made_to_order_quantity && self::get_own_quantity( $product ) !== $made_to_order_quantity ) {
			$product->update_meta_data( self::QUANTITY_META, $made_to_order_quantity );
		}
	}

	/**
	 * What the item is right now: ready_to_ship, made_to_order or out_of_stock.
	 */
	public static function get_state( \WC_Product $product ): string {
		if ( ! $product->is_in_stock() ) {
			return 'out_of_stock';
		}
		if ( self::is_bucket( $product ) ) {
			if ( self::get_ready_quantity( $product ) > 0 ) {
				return 'ready_to_ship';
			}
			return self::get_made_to_order_quantity( $product ) > 0 ? 'made_to_order' : 'out_of_stock';
		}
		return self::is_made_to_order( $product ) ? 'made_to_order' : 'ready_to_ship';
	}

	/**
	 * Decide for a whole cart or order how many units of each line are ready to ship and how many are made to order.
	 *
	 * An order ships as a whole. Once it contains a made-to-order unit, its items in stock buckets are made to order
	 * too, as far as they can be, and the ready units stay for shoppers who buy only those. Variations that share a pool
	 * get units for what their shelf does not have first. Only what is left of the pool replaces ready units.
	 *
	 * @param array $lines            Lines with "product" (\WC_Product) and "quantity". A line with "split" (ready and
	 *                                made_to_order) keeps it, and only counts for the rest of the order. Its units are
	 *                                left for it, unless "is_taken" says that it has them already.
	 * @param int   $exclude_order_id Order whose own hold does not count.
	 * @return array<int|string,array{ready:int,made_to_order:int,reason:string}> With the keys of $lines. The reason a
	 *         line is made to order: "limited" when only some of its units are ready, "switched" when all of them are but
	 *         the order contains other made-to-order units, '' otherwise.
	 */
	public static function allocate( array $lines, int $exclude_order_id = 0 ): array {
		$result        = array();
		$buckets       = array();
		$wanted        = array();
		$made_to_order = false;

		foreach ( $lines as $key => $line ) {
			$product  = $line['product'];
			$quantity = (int) $line['quantity'];

			if ( ! isset( $line['split'] ) && self::is_bucket( $product ) ) {
				$buckets[ $product->get_id() ] = $product;
				$wanted[ $product->get_id() ]  = ( $wanted[ $product->get_id() ] ?? 0 ) + $quantity;
				$result[ $key ]                = array(); // Filled in below, in the order of the lines.
				continue;
			}

			$made           = isset( $line['split'] ) ? $line['split']['made_to_order'] : ( self::is_made_to_order( $product ) ? $quantity : 0 );
			$made_to_order  = $made_to_order || $made > 0;
			$result[ $key ] = array(
				'ready'         => isset( $line['split'] ) ? $line['split']['ready'] : $quantity - $made,
				'made_to_order' => $made,
				'reason'        => '',
			);
		}

		$free = array();
		$left = array(); // Units that can be made, by the product that counts them.
		foreach ( $buckets as $id => $product ) {
			$free[ $id ] = self::get_free_quantities( $product, $exclude_order_id );
			$source      = self::get_pool_id( $product ) ?: $id;
			// All variations see the same number, apart from one that owes units of its own.
			$left[ $source ] = max( $left[ $source ] ?? 0, $free[ $id ]['made_to_order'] );
		}
		foreach ( $lines as $line ) {
			$id     = $line['product']->get_id();
			$source = self::get_shared_id( $line['product'] ) ?: $id;
			if ( ! isset( $left[ $source ] ) || ! empty( $line['is_taken'] ) || ( ! isset( $line['split'] ) && isset( $free[ $id ] ) ) ) {
				continue;
			}
			// This line keeps its units: the others get what it leaves.
			$split = $line['split'] ?? array( 'ready' => (int) $line['quantity'], 'made_to_order' => 0 );
			$made  = $split['made_to_order'] + ( self::has_pool_only( $line['product'] ) ? $split['ready'] : 0 );

			$left[ $source ] = max( 0, $left[ $source ] - $made );
			if ( isset( $free[ $id ] ) ) {
				$free[ $id ]['ready'] = max( 0, $free[ $id ]['ready'] - $split['ready'] );
			}
		}

		$made = array_fill_keys( array_keys( $free ), 0 );
		$give = static function ( int $id, int $units ) use ( &$made, &$left, $free, $buckets ): void {
			$source          = self::get_pool_id( $buckets[ $id ] ) ?: $id;
			$units           = max( 0, min( $units, $free[ $id ]['made_to_order'] - $made[ $id ], $left[ $source ] ) );
			$made[ $id ]     += $units;
			$left[ $source ] -= $units;
		};
		$short = array_filter( array_map( static fn( int $id ): int => max( 0, $wanted[ $id ] - $free[ $id ]['ready'] ), array_combine( array_keys( $free ), array_keys( $free ) ) ) );
		foreach ( $short as $id => $units ) {
			$give( $id, $units );
		}
		if ( $made_to_order || $short ) {
			foreach ( $short + $free as $id => $units ) {
				$give( $id, $wanted[ $id ] - $made[ $id ] );
			}
		}

		$ready   = array();
		$reasons = array();
		foreach ( $free as $id => $units ) {
			// Units that neither count covers are never called ready. WooCommerce does not sell them.
			$ready[ $id ]   = min( $wanted[ $id ] - $made[ $id ], $units['ready'] );
			$reasons[ $id ] = $wanted[ $id ] <= $units['ready'] ? 'switched' : ( $units['ready'] > 0 ? 'limited' : '' );
		}

		foreach ( $lines as $key => $line ) {
			if ( ! $result[ $key ] ) {
				$id             = $line['product']->get_id();
				$from_ready     = min( (int) $line['quantity'], $ready[ $id ] );
				$made           = (int) $line['quantity'] - $from_ready;
				$ready[ $id ]  -= $from_ready;
				$result[ $key ] = array(
					'ready'         => $from_ready,
					'made_to_order' => $made,
					'reason'        => $made > 0 ? $reasons[ $id ] : '',
				);
			}
		}
		return $result;
	}

	/**
	 * Allocation of the current cart, by cart item key.
	 *
	 * @return array<string,array{ready:int,made_to_order:int,reason:string}>
	 */
	public static function allocate_cart(): array {
		$lines = array();
		$key   = self::get_own_order_id() . ':';
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $cart_key => $item ) {
			if ( $item['data'] instanceof \WC_Product ) {
				$lines[ $cart_key ] = array(
					'product'  => $item['data'],
					'quantity' => $item['quantity'],
				);
				$key               .= $cart_key . '=' . $item['quantity'] . ';';
			}
		}

		// Every line and notice of a page asks for this.
		if ( ( self::$cart_allocation['key'] ?? null ) !== $key ) {
			self::$cart_allocation = array(
				'key'   => $key,
				'lines' => self::allocate( $lines, self::get_own_order_id() ),
			);
		}
		return self::$cart_allocation['lines'];
	}

	/**
	 * WooCommerce compares each item of the cart with its own number. Variations that share a pool can each be covered, and
	 * not all of them together.
	 */
	public static function check_cart(): void {
		$lines = array();
		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
			if ( $item['data'] instanceof \WC_Product && self::get_shared_id( $item['data'] ) ) {
				$lines[] = array(
					'product'  => $item['data'],
					'quantity' => $item['quantity'],
				);
			}
		}
		$short = self::find_shortage( $lines, self::get_own_order_id() );
		if ( ! $short ) {
			return;
		}
		// WooCommerce has its own message for an item that is short alone.
		$id    = $lines[ $short['key'] ]['product']->get_stock_managed_by_id();
		$alone = array_filter( $lines, static fn( array $line ): bool => $line['product']->get_stock_managed_by_id() === $id );
		if ( ! self::find_shortage( $alone, self::get_own_order_id() ) ) {
			wc_add_notice( esc_html( self::get_shortage_message( $lines[ $short['key'] ]['product']->get_name(), $short['available'] ) ), 'error' );
		}
	}

	/**
	 * @param string $name      Name of the item.
	 * @param int    $available Units there are for it.
	 */
	public static function get_shortage_message( string $name, int $available ): string {
		/* translators: 1: product name, 2: number of units. */
		return sprintf( __( 'There are not enough units of “%1$s” for this order. Available: %2$d.', 'casoware-craftclock' ), $name, $available );
	}

	/**
	 * The first line that the two counts do not cover together with the lines before it.
	 *
	 * @param array $lines            Lines with "product" and "quantity", of items that sell from two counts or share a pool.
	 * @param int   $exclude_order_id Order whose own hold does not count.
	 * @return array{key:int|string,available:int}|null Units there are for the item of that line. Null when there are enough.
	 */
	public static function find_shortage( array $lines, int $exclude_order_id ): ?array {
		$free   = array();
		$wanted = array();
		$used   = array();
		foreach ( $lines as $key => $line ) {
			$product         = $line['product'];
			$id              = $product->get_id();
			$source          = self::get_shared_id( $product ) ?: $id;
			$free[ $id ]   ??= self::get_free_quantities( $product, $exclude_order_id );
			$wanted[ $id ]   = ( $wanted[ $id ] ?? 0 ) + (int) $line['quantity'];

			$used[ $source ][ $id ] = max( 0, $wanted[ $id ] - $free[ $id ]['ready'] );

			$others = array_sum( array_diff_key( $used[ $source ], array( $id => 0 ) ) );
			if ( $used[ $source ][ $id ] > max( 0, $free[ $id ]['made_to_order'] - $others ) ) {
				return array(
					'key'       => $key,
					'available' => $free[ $id ]['ready'] + max( 0, $free[ $id ]['made_to_order'] - $others ),
				);
			}
		}
		return null;
	}

	/**
	 * Counts or holds changed in this request.
	 */
	public static function forget_cart_allocation(): void {
		self::$cart_allocation = null;
	}

	/**
	 * Units of each count that no other unfinished order was promised.
	 *
	 * @param \WC_Product $product          Item in stock buckets, or one that sells units of a pool as ready.
	 * @param int         $exclude_order_id Order whose own hold does not count.
	 * @return array{ready:int,made_to_order:int}
	 */
	public static function get_free_quantities( \WC_Product $product, int $exclude_order_id = 0 ): array {
		if ( self::has_pool_only( $product ) ) {
			return array(
				'ready'         => 0,
				'made_to_order' => max( 0, self::get_free_pool( self::get_shared_id( $product ), $exclude_order_id ) ),
			);
		}
		// Holds first: an order that takes its units in between is then subtracted twice instead of not at all.
		$held  = Order_Stock::get_held_quantities( $product, $exclude_order_id );
		$units = self::read_quantities( $product );
		$ready = $units['ready'] - $held['ready'];
		// A pool below zero is empty, and no reason to keep ready units back.
		$made = max( 0, $units['made_to_order'] ) - $held['others'] - $held['made_to_order'];

		// An order that holds units but has no split yet gets ready ones first.
		$from_ready = min( $held['unknown'], max( 0, $ready ) );
		$ready     -= $from_ready;
		$made      -= $held['unknown'] - $from_ready;

		// What one count lacks for the orders before this one comes from the other. What the pool lacks for other variations
		// does not come from this one.
		$lack = max( -$held['made_to_order'] - $held['unknown'], min( 0, $made ) );
		return array(
			'ready'         => max( 0, $ready + $lack ),
			'made_to_order' => max( 0, $made + min( 0, $ready ) ),
		);
	}

	/**
	 * Units of a pool that other orders leave, for all variations together.
	 */
	private static function get_free_pool( int $product_id, int $exclude_order_id ): int {
		$product = wc_get_product( $product_id );
		$held    = $product ? Order_Stock::get_held_quantities( $product, $exclude_order_id )['others'] : 0; // Holds first, as in get_free_quantities().
		return max( 0, (int) $GLOBALS['wpdb']->get_var( self::ready_query( $product_id ) ) ) - $held; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Whether the product has the made-to-order tag. Variations use the tags of their product.
	 */
	public static function has_tag( \WC_Product $product ): bool {
		$slug = (string) Settings::get( 'tag_slug', 'made-to-order' );
		return '' !== $slug && has_term( $slug, 'product_tag', $product->get_parent_id() ?: $product->get_id() );
	}

	/**
	 * Whether both counts together cover a quantity, for the product classes.
	 *
	 * @param \WC_Product $product  Product or variation.
	 * @param mixed       $quantity Quantity.
	 */
	public static function covers( \WC_Product $product, $quantity ): bool {
		return self::is_bucket( $product ) && self::get_total( $product ) >= $quantity;
	}

	/**
	 * Run a callback while no other order changes the counts of these items.
	 *
	 * @param array<int|string> $product_ids Product IDs, or other names to lock.
	 * @param callable          $callback    Callback.
	 * @param bool              $or_skip     Whether to do nothing instead of waiting for somebody else.
	 * @throws Busy When somebody else kept an item for 10 seconds. The callback did not run then.
	 */
	public static function locked( array $product_ids, callable $callback, bool $or_skip = false ): mixed {
		global $wpdb;

		// Always in the same order, so that two orders with the same items cannot wait for each other.
		sort( $product_ids );
		$names = array_map( static fn( int|string $id ): string => 'cwcc_' . md5( DB_NAME . $wpdb->prefix . $id ), array_unique( $product_ids ) );
		$own   = array();
		try {
			foreach ( $names as $name ) {
				if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $or_skip ? 0 : 10 ) ) ) {
					if ( $or_skip ) {
						return null;
					}
					throw new Busy();
				}
				$own[] = $name;
			}
			return $callback();
		} finally {
			// Only these: the caller can have a lock on another one already.
			foreach ( $own as $name ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
			}
		}
	}

	/**
	 * Both counts from the database, past every cache.
	 *
	 * @return array{ready:int,made_to_order:int} What can be made is below 0 when a pool is.
	 */
	public static function read_quantities( \WC_Product $product ): array {
		return array_map( 'intval', self::read_exact_quantities( $product ) );
	}

	/**
	 * The same, with parts of units in a store that sells those.
	 *
	 * @return array{ready:int|float,made_to_order:int}
	 */
	public static function read_exact_quantities( \WC_Product $product ): array {
		global $wpdb;
		$pool_id = self::get_pool_id( $product );
		return array(
			'ready'         => $pool_id && self::has_pool_only( $product ) ? 0 : wc_stock_amount( (float) $wpdb->get_var( self::ready_query( $product->get_stock_managed_by_id() ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'made_to_order' => (int) $wpdb->get_var( $pool_id ? self::ready_query( $pool_id ) : self::made_to_order_query( $product->get_id() ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * SQL for the number in a meta value, 0 if there is none. A database in strict mode stops a change at the first text
	 * that is not a number, also in rows of other keys, because it may look at the number before the key.
	 *
	 * @param string $column Column, safe to use in SQL.
	 */
	public static function get_number_sql( string $column ): string {
		return "CAST( CASE WHEN $column REGEXP '^-?[0-9]+([.][0-9]+)?$' THEN $column ELSE '0' END AS DECIMAL(30,6) )";
	}

	/**
	 * Change both counts, and what an order line says about them, in one statement. The database does all of it or nothing,
	 * so units cannot move without their record, nor twice. Then save the product, so that status, caches, parent and
	 * webhooks follow. The made-to-order count never goes below zero, apart from a pool by as many units as the caller says.
	 *
	 * @param int                         $product_id    Product or variation.
	 * @param int|float                   $ready         Units to add to WooCommerce's stock, or to remove when negative.
	 * @param int                         $made_to_order The same for units that can be made to order.
	 * @param \WC_Order_Item_Product|null $item          Saved order line, without changes that still have to be saved.
	 * @param array<string,int|float|string> $values     New values in the meta of the line, by key.
	 * @param int                         $pool_id       Product whose pool the made-to-order units belong to, 0 for the item's own count.
	 * @param int                         $missing       How many of the units taken from the pool do not have to be there.
	 * @return \WC_Product|null The product with its new counts. Null when there were fewer made-to-order units than asked
	 *                          for, or the line does not have the numbers any more that $item has. Nothing changed then.
	 * @throws Busy When the database reported an error. Nothing changed then either.
	 */
	public static function change_quantities( int $product_id, int|float $ready, int $made_to_order, ?\WC_Order_Item_Product $item = null, array $values = array(), int $pool_id = 0, int $missing = 0 ): ?\WC_Product {
		global $wpdb;

		$stock_id = $ready ? wc_get_product( $product_id )->get_stock_managed_by_id() : 0;
		if ( $stock_id && $stock_id === $pool_id ) { // The item has lost its own count since, so there is one number to change.
			$made_to_order += (int) $ready;
			$ready          = 0;
		}

		$tables = array();
		$sets   = array();
		$wheres = array();
		$add    = static function ( string $table, string $column, int $id, string $key ) use ( &$tables, &$wheres, $wpdb ): string {
			$alias    = 'm' . count( $tables );
			$tables[] = "$table $alias";
			$wheres[] = $wpdb->prepare( "$alias.$column = %d AND $alias.meta_key = %s", $id, $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return "$alias.meta_value";
		};

		if ( $ready ) {
			add_post_meta( $stock_id, '_stock', 0, true ); // There has to be a row to change.
			$sets[] = self::get_sum_sql( $add( $wpdb->postmeta, 'post_id', $stock_id, '_stock' ), $ready );
		}
		if ( $made_to_order && $pool_id ) {
			add_post_meta( $pool_id, '_stock', 0, true );
			$count  = $add( $wpdb->postmeta, 'post_id', $pool_id, '_stock' );
			$number = self::get_number_sql( $count );
			$sets[] = self::get_sum_sql( $count, $made_to_order );
			if ( $made_to_order < 0 ) {
				$wheres[] = $wpdb->prepare( "$number + %d >= LEAST( 0, $number )", $missing + $made_to_order ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		} elseif ( $made_to_order ) {
			add_post_meta( $product_id, self::QUANTITY_META, 0, true );
			$count    = $add( $wpdb->postmeta, 'post_id', $product_id, self::QUANTITY_META );
			$number   = 'TRUNCATE( ' . self::get_number_sql( $count ) . ', 0 )';
			$sets[]   = $wpdb->prepare( "$count = $number + %d", $made_to_order ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wheres[] = $wpdb->prepare( "$number + %d >= 0", $made_to_order ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		foreach ( $values as $key => $value ) {
			$old = (string) $item->get_meta( $key );
			if ( '' === $old ) {
				$old = '0';
				add_metadata( 'order_item', $item->get_id(), $key, $old, true );
			}
			$column   = $add( $wpdb->order_itemmeta, 'order_item_id', $item->get_id(), $key );
			$sets[]   = $wpdb->prepare( "$column = %s", (string) $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wheres[] = $wpdb->prepare( "$column = %s", $old ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$changed = 1;
		if ( $sets ) {
			// The database ends one of two statements that wait for each other. It has changed nothing then.
			$tries = 0;
			do {
				$changed = $wpdb->query( 'UPDATE ' . implode( ', ', $tables ) . ' SET ' . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $wheres ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			} while ( false === $changed && ++$tries < 5 );
			if ( $item ) {
				wp_cache_delete( $item->get_id(), 'order_item_meta' );
				$item->read_meta_data( true );
			}
			self::forget_caches( $product_id );
			if ( $pool_id ) {
				self::forget_caches( $pool_id );
			}
		}
		if ( false === $changed ) {
			throw new Busy();
		}
		if ( ! $changed ) {
			return null;
		}

		if ( $ready && $stock_id !== $product_id ) {
			self::forget_caches( $stock_id );
		}
		$product = wc_get_product( $product_id );
		if ( $ready ) {
			// WooCommerce's function does everything that belongs to a stock change. The count is written already, so add 0.
			wc_update_product_stock( $product, 0, 'increase' );
		} elseif ( $made_to_order && ! $pool_id ) {
			$product->save();
		}
		if ( $made_to_order && $pool_id ) {
			wc_update_product_stock( $pool_id, 0, 'increase' ); // Saves the product, and that updates its variations.
			$product = wc_get_product( $product_id );
		}
		return $product;
	}

	/**
	 * SQL that adds to a stock quantity. Stored as 7 and not as 7.000000, which a decimal would give.
	 *
	 * @param string    $column Column, safe to use in SQL.
	 * @param int|float $units  Units to add, or to remove when negative.
	 */
	private static function get_sum_sql( string $column, int|float $units ): string {
		global $wpdb;
		return $wpdb->prepare( "$column = TRIM( TRAILING '.' FROM TRIM( TRAILING '0' FROM CAST( " . self::get_number_sql( $column ) . ' + %f AS DECIMAL(30,6) ) ) )', $units ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * After a change in the database only.
	 */
	public static function forget_caches( int $product_id ): void {
		self::forget_cart_allocation();
		clean_post_cache( $product_id );
		\WC_Cache_Helper::invalidate_cache_group( 'object_' . $product_id );
	}

	/**
	 * Load items in stock buckets with a class that knows both counts. Classes of other plugins are left alone.
	 *
	 * @param string $class_name Class name.
	 * @param string $type       Product type.
	 * @param string $post_type  Post type.
	 * @param int    $product_id Product ID.
	 * @return string
	 */
	public static function product_class( $class_name, $type, $post_type, $product_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed
		$classes = array(
			'WC_Product_Simple'    => Sellable_Simple::class,
			'WC_Product_Variation' => Sellable_Variation::class,
		);
		return isset( $classes[ $class_name ] ) && self::has_two_counts( (int) $product_id ) ? $classes[ $class_name ] : $class_name;
	}

	/**
	 * Every route that saves a product ends here: forms, quick and bulk edit, REST API, import and other plugins. Keep
	 * the item limited to its two counts, and for sale while units can be made.
	 *
	 * @param \WC_Product $product Product about to be saved.
	 */
	public static function prepare_save( $product ): void {
		if ( self::get_pool_id( $product ) ) {
			// Its own setting for backorders does not count, see refuse_backorders().
			$ready = true === $product->get_manage_stock( 'edit' ) ? (float) $product->get_stock_quantity( 'edit' ) : 0;
			$product->set_stock_status( $ready > self::get_no_stock_amount() || self::get_pool_quantity( $product->get_parent_id() ) > 0 ? 'instock' : 'outofstock' );
			return;
		}
		$is_pool = self::is_pool( $product );
		if ( ! $is_pool && $product->is_type( 'variable' ) && self::has_pool_meta( $product->get_id() ) ) {
			self::$leaving[ $product->get_id() ] = true;
		}
		if ( ! $is_pool && ! self::has_bucket_mode( $product ) ) {
			return;
		}
		if ( true !== $product->get_manage_stock( 'edit' ) ) {
			self::keep_counting( $product );
		}
		// Backorders have no limit, and WooCommerce places no hold for them.
		if ( 'no' !== $product->get_backorders( 'edit' ) ) {
			$product->set_backorders( 'no' );
			$product->validate_props();
		}
		if ( $is_pool ) {
			if ( ! self::has_pool_meta( $product->get_id() ) ) {
				$counted = array_filter( $product->get_id() ? self::read_variations( $product->get_id() ) : array(), static fn( object $row ): bool => 'yes' === $row->managed );
				$product->update_meta_data( self::COUNTED_META, array_map( 'intval', array_column( $counted, 'ID' ) ) );
			}
			// The number says nothing about ready units of the variations.
			$product->set_stock_status( self::is_any_in_stock( $product ) ? 'instock' : 'outofstock' );
			self::skip_status_of_variations( $product );
			return;
		}
		// WooCommerce marks an item without ready units as out of stock.
		if ( 'instock' !== $product->get_stock_status( 'edit' ) && self::get_quantity_to_save( $product ) > 0 ) {
			$product->set_stock_status( 'instock' );
		}
	}

	/**
	 * Whether a shopper can buy any variation of a product with a pool, once the product is saved.
	 */
	private static function is_any_in_stock( \WC_Product $product ): bool {
		$pool = array_key_exists( 'stock_quantity', $product->get_changes() ) || ! $product->get_id() ? (float) $product->get_stock_quantity( 'edit' ) : (float) self::read_quantities( $product )['ready'];
		$rows = $product->get_id() ? self::read_variations( $product->get_id() ) : array();
		foreach ( $rows as $row ) {
			if ( 'publish' === $row->post_status && 'outofstock' !== ( self::get_status_to_set( $row, $pool ) ?? $row->status ) ) {
				return true;
			}
		}
		return ! $rows && $pool > 0;
	}

	/**
	 * What decides about the stock of each variation of a product, in one query: a product can have hundreds.
	 *
	 * @return object[] Rows with ID, post_status, mode, managed, stock, backorders and status.
	 */
	public static function read_variations( int $product_id ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT variation.ID, variation.post_status,
					MAX( CASE WHEN meta.meta_key = %s THEN meta.meta_value END ) AS mode,
					MAX( CASE WHEN meta.meta_key = '_manage_stock' THEN meta.meta_value END ) AS managed,
					MAX( CASE WHEN meta.meta_key = '_stock' THEN meta.meta_value END ) AS stock,
					MAX( CASE WHEN meta.meta_key = '_backorders' THEN meta.meta_value END ) AS backorders,
					MAX( CASE WHEN meta.meta_key = '_stock_status' THEN meta.meta_value END ) AS status
				FROM {$wpdb->posts} variation LEFT JOIN {$wpdb->postmeta} meta ON meta.post_id = variation.ID
				WHERE variation.post_parent = %d AND variation.post_type = 'product_variation' AND variation.post_status IN ( 'publish', 'private' )
				GROUP BY variation.ID, variation.post_status",
				self::MODE_META,
				$product_id
			)
		);
	}

	/**
	 * The status a variation gets from its product's pool.
	 *
	 * @param object     $row  From read_variations().
	 * @param float|null $pool Units in the pool, null when the product has none any more.
	 * @return string|null Null when the pool has nothing to do with it.
	 */
	private static function get_status_to_set( object $row, ?float $pool ): ?string {
		$is_counted = 'yes' === $row->managed;
		$follows    = ! in_array( $row->mode, self::MODES, true );
		if ( $is_counted && ! $follows ) {
			return null;
		}
		if ( $is_counted && (float) $row->stock > self::get_no_stock_amount() ) {
			return 'instock';
		}
		if ( null === $pool ) {
			// WooCommerce does it for those without a count.
			return ! $is_counted ? null : ( in_array( $row->backorders, array( 'yes', 'notify' ), true ) ? 'onbackorder' : 'outofstock' );
		}
		return $pool > 0 && 'buckets' !== $row->mode ? 'instock' : 'outofstock';
	}

	/**
	 * WooCommerce gives the status of a product that counts stock to all its variations without a count. A product with a
	 * pool can be in stock because of the ready units of one variation, so update_variations() does it instead.
	 */
	private static function skip_status_of_variations( \WC_Product $product ): void {
		$hide = static fn( $manage, $asked ) => $asked === $product ? false : $manage;
		$skip = static function ( $id, $saved = null ) use ( $hide, $product ): void {
			if ( $saved === $product ) {
				add_filter( 'woocommerce_product_get_manage_stock', $hide, PHP_INT_MAX, 2 );
			}
		};
		$done = static function ( $saved ) use ( &$done, $skip, $hide, $product ): void {
			if ( $saved === $product ) {
				remove_action( 'woocommerce_update_product', $skip, PHP_INT_MAX );
				remove_filter( 'woocommerce_product_get_manage_stock', $hide, PHP_INT_MAX );
				remove_action( 'woocommerce_after_product_object_save', $done, 1 );
			}
		};
		add_action( 'woocommerce_update_product', $skip, PHP_INT_MAX, 2 ); // The last action before WooCommerce does that.
		add_action( 'woocommerce_after_product_object_save', $done, 1 );
	}

	/**
	 * After a product with a pool was saved: write the status of the variations it changes, and of no others.
	 *
	 * @param \WC_Product $product Saved product.
	 */
	public static function update_variations( $product ): void {
		$id = $product instanceof \WC_Product ? $product->get_id() : 0;
		if ( ! $id || ( ! self::is_pool( $product ) && ! isset( self::$leaving[ $id ] ) ) ) {
			return;
		}
		$pool = self::is_pool( $product ) ? (float) self::read_quantities( $product )['ready'] : null;
		unset( self::$leaving[ $id ] );

		$changed = array();
		foreach ( self::read_variations( $id ) as $row ) {
			$status = self::get_status_to_set( $row, $pool );
			if ( null !== $status && $status !== $row->status ) {
				$changed[ (int) $row->ID ] = $status;
			}
		}
		foreach ( $changed as $variation_id => $status ) {
			self::write_status( $variation_id, $status );
		}
		if ( $changed ) {
			wc_delete_product_transients( $id );
		}
		foreach ( $changed as $variation_id => $status ) {
			/** This action is documented in WooCommerce: includes/data-stores/class-wc-product-data-store-cpt.php */
			do_action( 'woocommerce_variation_set_stock_status', $variation_id, $status, wc_get_product( $variation_id ) );
		}
	}

	/**
	 * Everywhere WooCommerce keeps the stock status of a variation, without saving the rest of it.
	 */
	private static function write_status( int $variation_id, string $status ): void {
		global $wpdb;
		update_post_meta( $variation_id, '_stock_status', $status );
		$wpdb->update( $wpdb->wc_product_meta_lookup, array( 'stock_status' => $status ), array( 'product_id' => $variation_id ) );
		if ( 'outofstock' === $status ) {
			wp_set_post_terms( $variation_id, array( 'outofstock' ), 'product_visibility', true );
		} else {
			wp_remove_object_terms( $variation_id, 'outofstock', 'product_visibility' );
		}
		self::forget_caches( $variation_id );
		$lookup = 'Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore'; // For filters by attribute.
		if ( class_exists( $lookup ) ) {
			wc_get_container()->get( $lookup )->on_product_changed( wc_get_product( $variation_id ), array( 'stock_status' => $status ) );
		}
	}

	/**
	 * Backorders have no limit. A variation that follows a product with a pool never uses them, whatever it is set to.
	 *
	 * @param string      $backorders no, notify or yes.
	 * @param \WC_Product $product    Variation.
	 * @return string
	 */
	public static function refuse_backorders( $backorders, $product ) {
		return 'no' !== $backorders && self::is_supported() && self::get_shared_id( $product ) ? 'no' : $backorders;
	}

	/**
	 * Without stock management WooCommerce sells without limit. Turn it on again on the object, with the stored count,
	 * which WooCommerce has just emptied there.
	 */
	private static function keep_counting( \WC_Product $product ): void {
		$product->set_manage_stock( true );
		$product->set_low_stock_amount( $product->get_data()['low_stock_amount'] ); // The value from before the change.
		$product->set_stock_quantity( $product->get_id() ? self::read_quantities( $product )['ready'] : 0 );
		$product->validate_props();

		if ( '' !== (string) get_post_meta( $product->get_id(), '_stock', true ) ) {
			self::skip_count( $product );
		}
	}

	/**
	 * Do not write the count when this product is saved next: units may be sold between reading it and saving.
	 */
	public static function skip_count( \WC_Product $product ): void {
		$skip = static fn( $check, $id, $key ) => '_stock' === $key && (int) $id === $product->get_id() ? false : $check;
		$done = static function ( $saved ) use ( &$done, $skip, $product ): void {
			if ( $saved === $product ) {
				remove_filter( 'update_post_metadata', $skip );
				remove_action( 'woocommerce_after_product_object_save', $done );
			}
		};
		add_filter( 'update_post_metadata', $skip, 10, 3 );
		add_action( 'woocommerce_after_product_object_save', $done );
	}

	/**
	 * Stock management can still be off, for the whole store or for an item that was changed while the plugin was off,
	 * and backorders can still be on. Nothing would limit what is sold then, so sell nothing until that is repaired. And
	 * with a WooCommerce that is too old, an item can still be marked as in stock because units can be made.
	 *
	 * @param bool        $in_stock Whether the item is in stock.
	 * @param \WC_Product $product  Product.
	 * @return bool
	 */
	public static function refuse_uncounted( $in_stock, $product ) {
		if ( $in_stock && ! self::is_supported() ) {
			return 'buckets' !== self::get_own_mode( $product ) || true !== $product->managing_stock() || $product->backorders_allowed() || $product->get_stock_quantity() > 0;
		}
		return $in_stock && ! self::is_uncounted( $product ) && ( 'no' === $product->get_backorders( 'edit' ) || self::get_pool_id( $product ) || ! self::has_bucket_mode( $product ) );
	}

	/**
	 * Activation: repair with the next requests. In this one, plugins that work with this one may not be connected yet.
	 */
	public static function repair_later(): void {
		delete_option( self::REPAIR_OPTION );
		update_option( self::SUPPORTED_OPTION, '', true );
	}

	/**
	 * Repair after an activation, and after WooCommerce was too old. It can go back and forth between two versions, and
	 * its own version number and update hook only follow the first time. Every request does a part, one request at a time.
	 */
	public static function repair_when_supported(): void {
		if ( ! defined( 'WC_VERSION' ) ) {
			return;
		}
		$is_repaired = get_option( self::SUPPORTED_OPTION ); // Autoloaded.
		if ( self::is_supported() ) {
			if ( 'yes' !== $is_repaired ) {
				self::locked( array( 'repair' ), array( __CLASS__, 'repair_some' ), true );
			}
		} elseif ( 'no' !== $is_repaired ) {
			delete_option( self::REPAIR_OPTION );
			update_option( self::SUPPORTED_OPTION, 'no', true );
		}
	}

	/**
	 * While the plugin was off or WooCommerce was too old, stock management and backorders of an item could be changed,
	 * and saved items without ready units were marked as out of stock. Save the items this happened to, and no others. A
	 * product with a pool is also found by a variation with another stock status than get_status_to_set() gives it.
	 *
	 * The request can end at any point. What it was at is written down first, so that the next one tries it again, and
	 * goes on without it when it fails every time. An item that is still wrong is not sold, see refuse_uncounted().
	 */
	public static function repair_some(): void {
		global $wpdb;

		// Another request can have finished since this one read its options.
		if ( 'yes' === $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SUPPORTED_OPTION ) ) ) {
			return;
		}
		$end   = microtime( true ) + self::REPAIR_SECONDS;
		$at    = (array) get_option( self::REPAIR_OPTION ) + array( 'item' => 0, 'tries' => 0 );
		$limit = 100;
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT mode.post_id FROM {$wpdb->postmeta} mode
				LEFT JOIN {$wpdb->postmeta} managed ON managed.post_id = mode.post_id AND managed.meta_key = '_manage_stock'
				LEFT JOIN {$wpdb->postmeta} quantity ON quantity.post_id = mode.post_id AND quantity.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} status ON status.post_id = mode.post_id AND status.meta_key = '_stock_status'
				LEFT JOIN {$wpdb->postmeta} backorders ON backorders.post_id = mode.post_id AND backorders.meta_key = '_backorders'
				LEFT JOIN {$wpdb->postmeta} pool ON pool.post_id = mode.post_id AND pool.meta_key = '_stock' AND mode.meta_value <> 'buckets'
				WHERE mode.meta_key = %s AND mode.meta_value IN ( 'buckets', %s ) AND mode.post_id > %d
				AND (
					COALESCE( managed.meta_value, '' ) <> 'yes' OR backorders.meta_value <> 'no'
					OR ( status.meta_value <> 'instock' AND CAST( IF( mode.meta_value = 'buckets', quantity.meta_value, pool.meta_value ) AS SIGNED ) > 0 )
					OR ( mode.meta_value <> 'buckets' AND EXISTS (
						SELECT 1 FROM {$wpdb->posts} variation
						JOIN {$wpdb->postmeta} is_status ON is_status.post_id = variation.ID AND is_status.meta_key = '_stock_status'
						LEFT JOIN {$wpdb->postmeta} is_mode ON is_mode.post_id = variation.ID AND is_mode.meta_key = mode.meta_key
						LEFT JOIN {$wpdb->postmeta} is_managed ON is_managed.post_id = variation.ID AND is_managed.meta_key = '_manage_stock'
						LEFT JOIN {$wpdb->postmeta} ready ON ready.post_id = variation.ID AND ready.meta_key = '_stock' AND is_managed.meta_value = 'yes'
						WHERE variation.post_parent = mode.post_id AND variation.post_type = 'product_variation'
						AND (
							( status.meta_value <> 'instock' AND is_status.meta_value = 'instock' AND variation.post_status = 'publish' )
							OR (
								is_status.meta_value <> IF( CAST( pool.meta_value AS SIGNED ) > 0 OR CAST( ready.meta_value AS SIGNED ) > %d, 'instock', 'outofstock' )
								AND ( COALESCE( is_mode.meta_value, '' ) NOT IN ( 'ready', 'made_to_order', 'buckets' ) OR ( is_mode.meta_value <> 'buckets' AND is_managed.meta_value <> 'yes' ) )
							)
						)
					) )
				)
				ORDER BY mode.post_id LIMIT %d",
				self::QUANTITY_META,
				self::MODE_META,
				self::POOL_MODE,
				$at['item'],
				self::get_no_stock_amount(),
				$limit
			)
		);
		if ( $wpdb->last_error ) {
			return;
		}
		$is_last = count( $ids ) < $limit;
		$ids     = array_map( 'intval', $at['tries'] ? array( $at['item'], ...$ids ) : $ids );
		foreach ( $ids as $id ) {
			// At least one item, also when the query alone took too long. Otherwise a slow store never gets on.
			if ( $id !== $ids[0] && microtime( true ) > $end ) {
				$is_last = false;
				break;
			}
			$tries = $id === $at['item'] ? $at['tries'] : 0;
			$at    = array(
				'item'  => $id,
				'tries' => $tries + 1,
			);
			update_option( self::REPAIR_OPTION, $at, false );
			if ( self::REPAIR_TRIES === $tries ) {
				wc_get_logger()->error( "Item $id: gave up the repair after $tries tries. Check the item and save it.", array( 'source' => 'casoware-craftclock' ) );
			}
			if ( $tries <= self::REPAIR_TRIES ) {
				try {
					// After the last try only ask: a try that failed can have made the item available.
					Waiting_Customers::repair( $id, $tries > 0, $tries < self::REPAIR_TRIES ? static fn() => self::repair_item( $id ) : '__return_null' );
				} catch ( \Throwable $error ) {
					wc_get_logger()->error( "Item $id could not be repaired: " . $error->getMessage(), array( 'source' => 'casoware-craftclock' ) );
					return;
				}
			}
			$at['tries'] = 0;
		}
		if ( $is_last ) {
			Order_Stock::plan_due();
			update_option( self::SUPPORTED_OPTION, 'yes', true );
			delete_option( self::REPAIR_OPTION );
		} else {
			update_option( self::REPAIR_OPTION, $at, false );
		}
	}

	private static function repair_item( int $id ): void {
		$product = wc_get_product( $id );
		if ( $product && ( self::has_bucket_mode( $product ) || self::is_pool( $product ) ) ) {
			$product->save();
			\WC_Post_Data::do_deferred_product_sync(); // The product of a variation, too, rather than at the end of the request.
		}
	}

	/**
	 * @param int       $minutes Minutes.
	 * @param \WC_Order $order   Order.
	 * @return int
	 */
	public static function remember_holding_order( $minutes, $order ) {
		self::$holding_order_id = $minutes ? $order->get_id() : 0;
		self::forget_cart_allocation();
		return $minutes;
	}

	/**
	 * WooCommerce ends a hold with a note on the order.
	 */
	public static function forget_holding_order(): void {
		self::$holding_order_id = 0;
	}

	/**
	 * WooCommerce sells while "stock - held >= wanted". Subtracting the made-to-order units from "held" makes
	 * that "stock + made to order - held >= wanted" in the cart, the Store API, on the pay page and for holds. Units that
	 * a paid order could not take yet are held too.
	 *
	 * With a pool the units that other variations need of it count too. For the cart and the pay page the result is exact.
	 * While a hold is placed the database counts holds, and not what each order was promised, which Order_Stock::promise()
	 * compares right after that.
	 *
	 * @param string $query            Query for the units held by orders.
	 * @param int    $product_id       Product ID.
	 * @param int    $exclude_order_id Order whose hold does not count.
	 * @return string
	 */
	public static function count_made_to_order_units( $query, $product_id, $exclude_order_id ) {
		global $wpdb;
		$product_id = (int) $product_id;

		$product    = self::has_two_counts( $product_id ) || self::has_pool_meta( $product_id ) ? wc_get_product( $product_id ) : null;
		$is_bucket  = $product && self::is_bucket( $product );
		$pool_id    = $product ? ( self::is_pool( $product ) ? $product_id : self::get_pool_id( $product ) ) : 0;
		$is_holding = self::$holding_order_id && self::$holding_order_id === (int) $exclude_order_id;
		if ( $pool_id && ! $is_holding ) {
			$free = $pool_id === $product_id ? self::get_free_pool( $pool_id, (int) $exclude_order_id ) : array_sum( self::get_free_quantities( $product, (int) $exclude_order_id ) );
			return 'SELECT ( ' . self::ready_query( $product_id ) . $wpdb->prepare( ' ) - %d', $free );
		}

		$due = Order_Stock::get_due_query( $product_id, (int) $exclude_order_id );
		// Units of any item can be due: it can have been put on a line, or have had two counts before. Asked first, so that
		// holds of other items never wait for orders that are being written.
		if ( ! $is_bucket && ! $pool_id && ! (float) $wpdb->get_var( $due ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return $query;
		}

		// When it places a hold, WooCommerce ends the whole query with this clause so that it reads what other
		// checkouts just wrote. The clause does not reach nested queries. What is due does not need it: the database locks
		// what an INSERT reads from other tables, and a hold is one. So it can wait while an order with due units is written.
		$lock = $is_holding ? ' LOCK IN SHARE MODE' : '';
		if ( $pool_id ) {
			$used = Order_Stock::get_held_pool_query( $pool_id, $product_id, (int) $exclude_order_id );
			// Two shoppers with different variations wait for each other here: they both lock the number of the product.
			return $pool_id === $product_id
				? "SELECT ( $query$lock ) + $used"
				: 'SELECT - GREATEST( 0, GREATEST( 0, ( ' . self::ready_query( $pool_id ) . " FOR UPDATE ) ) - ( $used ) ) + ( $query$lock ) + ( $due )";
		}
		$made = $is_bucket ? ' - ( ' . self::made_to_order_query( $product_id ) . "$lock )" : '';
		return "SELECT ( $query$lock ) + ( $due )$made";
	}

	/**
	 * @param mixed       $max     Largest quantity, -1 for no limit.
	 * @param \WC_Product $product Product.
	 * @return mixed
	 */
	public static function max_quantity( $max, $product ) {
		return $product instanceof \WC_Product && ! $product->is_sold_individually() && self::is_bucket( $product ) ? self::get_total( $product ) : $max;
	}

	/**
	 * WooCommerce's messages name the ready units as all there is.
	 *
	 * @param string      $message Message.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function not_enough_message( $message, $product ) {
		if ( ! $product instanceof \WC_Product || ! self::is_bucket( $product ) ) {
			return $message;
		}
		/* translators: 1: product name, 2: number of units. */
		return sprintf( __( 'You cannot add that amount of &quot;%1$s&quot; to the cart. No more than %2$d can be ordered.', 'casoware-craftclock' ), $product->get_name(), max( 0, self::get_total( $product ) ) );
	}

	/**
	 * Product page text of items with a mode, and of items that the product tag makes made to order.
	 *
	 * @param string      $text    WooCommerce's text.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function availability_text( $text, $product ) {
		// The variations of a variable product can differ, so only they have a text.
		if ( ! $product instanceof \WC_Product || ! $product->is_in_stock() || $product->is_type( array( 'variable', 'grouped', 'external' ) ) ) {
			return $text;
		}

		$mode      = self::get_mode( $product );
		$is_bucket = self::is_bucket( $product );
		$ready     = $is_bucket ? self::get_free_quantities( $product, self::get_own_order_id() )['ready'] : 0;
		if ( $is_bucket ? $ready < 1 && self::get_made_to_order_quantity( $product ) > 0 : self::is_made_to_order( $product ) && ( '' !== $mode || ! $product->is_on_backorder( 1 ) ) ) {
			// No fallback to WooCommerce's text, which would say "in stock".
			return Settings::get_product_text( 'made_to_order_text' );
		}

		$own_text = '' === $mode || $product->is_on_backorder( 1 ) ? '' : Settings::get_product_text( 'ready_text' );
		if ( '' === $own_text && ! $is_bucket && self::get_shared_id( $product ) ) {
			return __( 'In stock', 'casoware-craftclock' ); // The number is not that of ready units.
		}
		return '' === $own_text ? $text : $own_text;
	}

	/**
	 * The Cart block and product blocks say "N left in stock" when few units are left. That is wrong while more
	 * can be made, and for units that all have to be made. Only the function that decides about this badge gets another threshold.
	 *
	 * @param mixed       $amount  Threshold, '' for the default.
	 * @param \WC_Product $product Product.
	 * @return mixed
	 */
	public static function hide_low_stock_badge( $amount, $product ) {
		if ( self::is_bucket( $product ) ? self::get_made_to_order_quantity( $product ) < 1 : ! self::is_made_to_order( $product ) && ! self::get_shared_id( $product ) ) {
			return $amount;
		}
		$callers = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 10 ), 'function' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		return in_array( 'get_low_stock_remaining', $callers, true ) ? PHP_INT_MIN : $amount;
	}

	/**
	 * @param bool $send       Whether to send the "out of stock" mail.
	 * @param int  $product_id Product ID.
	 * @return bool
	 */
	public static function should_send_no_stock( $send, $product_id ) {
		$product = $send ? wc_get_product( $product_id ) : null;
		return $product && self::is_bucket( $product ) ? self::get_made_to_order_quantity( $product ) < 1 : $send;
	}

	private static function supports_buckets( \WC_Product $product ): bool {
		return $product->is_type( array( 'simple', 'variation', 'variable' ) );
	}

	private static function sells_from_own_counts( \WC_Product $product ): bool {
		return 'buckets' === self::get_own_mode( $product ) && $product->is_type( array( 'simple', 'variation' ) );
	}

	private static function has_bucket_mode( \WC_Product $product ): bool {
		return self::is_supported() && ( self::sells_from_own_counts( $product ) || self::get_pool_id( $product ) );
	}

	/**
	 * Whether WooCommerce counts the stock of an item with two counts, and of the product with its pool.
	 */
	private static function is_counted( \WC_Product $product ): bool {
		$pool_id = self::get_pool_id( $product );
		return $pool_id ? $product->managing_stock() && 'yes' === get_post_meta( $pool_id, '_manage_stock', true ) : true === $product->managing_stock();
	}

	/**
	 * Quick check without loading the product: whether it has "buckets" itself.
	 */
	public static function has_bucket_meta( int $product_id ): bool {
		return $product_id > 0 && self::is_supported() && 'buckets' === get_post_meta( $product_id, self::MODE_META, true );
	}

	/**
	 * The same for a product with a pool.
	 */
	public static function has_pool_meta( int $product_id ): bool {
		return $product_id > 0 && self::is_supported() && self::POOL_MODE === get_post_meta( $product_id, self::MODE_META, true );
	}

	/**
	 * The same for every item that can sell from two counts, its own or the pool of its product.
	 */
	public static function has_two_counts( int $product_id ): bool {
		return self::has_bucket_meta( $product_id ) || ( self::is_supported() && 'product_variation' === get_post_type( $product_id ) && 'ready' !== get_post_meta( $product_id, self::MODE_META, true ) && self::has_pool_meta( (int) wp_get_post_parent_id( $product_id ) ) );
	}

	/**
	 * Whether a variation had a count of its own when its product got its pool. WooCommerce took the units of earlier
	 * orders from there then, and from the product's quantity otherwise.
	 */
	public static function was_counted( \WC_Product $variation ): bool {
		return in_array( $variation->get_id(), (array) get_post_meta( $variation->get_parent_id(), self::COUNTED_META, true ), true );
	}

	/**
	 * WooCommerce calls an item with this many units out of stock.
	 */
	private static function get_no_stock_amount(): int {
		return absint( get_option( 'woocommerce_notify_no_stock_amount', 0 ) );
	}

	/**
	 * Ready and made-to-order units together, including units held by orders.
	 */
	private static function get_total( \WC_Product $product ): int {
		return self::get_ready_quantity( $product ) + self::get_made_to_order_quantity( $product );
	}

	/**
	 * Whether an item that does not sell from two counts is made to order.
	 */
	public static function is_made_to_order( \WC_Product $product ): bool {
		$mode = self::get_mode( $product );
		if ( 'buckets' === $mode ) {
			// Not counted and not sold, see refuse_uncounted(). The store can still put it on an order, and a unit that may
			// have to be made is not called ready.
			return self::get_made_to_order_quantity( $product ) > 0;
		}
		return 'made_to_order' === $mode || ( '' === $mode && self::has_tag( $product ) );
	}

	/**
	 * The shopper's own unfinished order, found the way WooCommerce does for its cart check.
	 */
	public static function get_own_order_id(): int {
		if ( ! WC()->session ) {
			return 0;
		}
		return absint( WC()->session->get( 'order_awaiting_payment' ) ) ?: absint( WC()->session->get( 'store_api_draft_order' ) );
	}

	/**
	 * The made-to-order count the product will have once it is saved: the new value if this object changes it,
	 * else the one in the database, which an order may have changed since the object was loaded.
	 */
	private static function get_quantity_to_save( \WC_Product $product ): int {
		foreach ( $product->get_meta_data() as $meta ) {
			if ( self::QUANTITY_META === $meta->key && ( ! $meta->id || $meta->get_changes() ) ) {
				return (int) $meta->value;
			}
		}
		return $product->get_id() ? self::read_quantities( $product )['made_to_order'] : 0;
	}

	private static function ready_query( int $product_id ): string {
		return \WC_Data_Store::load( 'product' )->get_query_for_stock( $product_id );
	}

	private static function made_to_order_query( int $product_id ): string {
		global $wpdb;
		return $wpdb->prepare(
			"SELECT COALESCE( MAX( CAST( meta_value AS SIGNED ) ), 0 ) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
			$product_id,
			self::QUANTITY_META
		);
	}
}
