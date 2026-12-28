<?php
/**
 * Connect Back In Stock Notifier ("the notifier") with Waiting_Customers: count its subscribers, hold its mails back while
 * a question is open, and start them after a yes. Everything that is known about the notifier is in this class, and it
 * is only names: no code of it is used.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Back_In_Stock_Notifier {
	private const PLUGIN         = 'back-in-stock-notifier-for-woocommerce/cwginstocknotifier.php';
	private const TESTED         = array( '7.5.10', '7.6.1' );
	private const PROBLEM_OPTION = 'cwcc_notifier_problem';

	/** An add-on did this before it became a part of the plugin. */
	private const ADD_ON = 'Casoware\Restock_Notices\Bridge';

	/** @var ?array<int, int> Waiting people by product or variation, null when it has to be read again. */
	private static ?array $counts = null;

	/** @var array<int, true> Items whose mails were started in this request. */
	private static array $started = array();

	/** @var array<int, int> Items for which the notifier asked its filter in this request, with the people to tell after a yes. */
	private static array $asked = array();

	/** @var string[] What this class needs and did not find. */
	private static array $missing = array();

	private static bool $is_connected = false;

	/**
	 * Connect when all plugins are loaded. They are already when CraftClock is being activated.
	 */
	public static function init(): void {
		if ( did_action( 'plugins_loaded' ) ) {
			self::connect();
		} else {
			add_action( 'plugins_loaded', array( __CLASS__, 'connect' ), 98 ); // The add-on connects with 99.
		}
	}

	public static function connect(): void {
		if ( ! self::is_active() || ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		if ( class_exists( self::ADD_ON, false ) ) {
			if ( has_filter( 'cwcc_waiting_customers', array( self::ADD_ON, 'add_count' ) ) ) {
				return; // It was connected before CraftClock was activated, and does the work until this request ends.
			}
			remove_action( 'plugins_loaded', array( self::ADD_ON, 'connect' ), 99 );
			remove_action( 'admin_notices', array( self::ADD_ON, 'show_problem' ) );
			delete_option( 'cwrn_problem' );
			add_action( 'admin_notices', array( __CLASS__, 'render_add_on_notice' ) );
		}
		add_action( 'admin_notices', array( __CLASS__, 'render_problem' ) );

		// Not the version decides, but what is there: a newer notifier must not mail without a question.
		self::$missing = array_keys(
			array_filter(
				array(
					'cwg_before_process_instock_email' => ! has_filter( 'cwg_before_process_instock_email' ),
					'cwginstock_trigger_status'        => ! has_action( 'cwginstock_trigger_status' ),
					'CWG_Instock_API'                  => ! class_exists( 'CWG_Instock_API' ),
				)
			)
		);
		if ( self::$missing ) {
			return;
		}
		self::$is_connected = true;
		add_filter( 'cwcc_waiting_customers', array( __CLASS__, 'add_count' ), 10, 2 );
		add_filter( 'cwg_before_process_instock_email', array( __CLASS__, 'hold_back' ), PHP_INT_MAX, 3 ); // The last word, after the notifier's own checks.
		add_action( 'cwginstock_trigger_status', array( __CLASS__, 'note_start' ), 1 );
		add_action( 'cwcc_tell_waiting_customers', array( __CLASS__, 'tell' ) );
		foreach ( array( 'product', 'variation' ) as $type ) {
			add_action( "woocommerce_{$type}_set_stock_status", array( __CLASS__, 'check_filter' ), PHP_INT_MAX, 2 );
		}
		add_action( 'clean_post_cache', array( __CLASS__, 'forget_counts' ), 10, 2 ); // The notifier does this for every change of a subscriber.
		add_action( 'save_post_cwginstocknotifier', array( __CLASS__, 'forget_counts' ), 10, 0 );
	}

	/**
	 * One line for the settings screen, empty when the notifier is not connected.
	 */
	public static function describe(): string {
		/* translators: 1: version of Back In Stock Notifier, 2: versions */
		return self::$is_connected ? sprintf( __( 'Back In Stock Notifier %1$s is connected. Tested with %2$s.', 'casoware-craftclock' ), self::get_version(), implode( ', ', self::TESTED ) ) : '';
	}

	/**
	 * People who get a mail when the notifier starts for this item: subscribed, and not told since it last returned. The
	 * notifier never starts for a variable product itself: see tells_people_of_parent().
	 */
	public static function add_count( $count, $product_id ): int {
		global $wpdb;
		if ( null === self::$counts ) {
			$rows = $wpdb->get_results(
				"SELECT CAST(item.meta_value AS UNSIGNED) AS product, COUNT(DISTINCT person.ID) AS people
				FROM {$wpdb->posts} person
				JOIN {$wpdb->postmeta} item ON item.post_id = person.ID AND item.meta_key = 'cwginstock_pid'
				JOIN {$wpdb->posts} thing ON thing.ID = CAST(item.meta_value AS UNSIGNED) AND thing.post_type IN ('product', 'product_variation')
				LEFT JOIN {$wpdb->postmeta} told ON told.post_id = person.ID AND told.meta_key = 'cwginstock_notified_restock'
				LEFT JOIN {$wpdb->postmeta} restock ON restock.post_id = CAST(item.meta_value AS UNSIGNED) AND restock.meta_key = '_cwg_restock_marker'
				LEFT JOIN {$wpdb->postmeta} sold_out ON sold_out.post_id = CAST(item.meta_value AS UNSIGNED) AND sold_out.meta_key = '_cwg_restock_open'
				WHERE person.post_type = 'cwginstocknotifier' AND person.post_status = 'cwg_subscribed'
				AND (told.meta_value IS NULL OR restock.meta_value IS NULL OR told.meta_value <> restock.meta_value OR sold_out.meta_value IS NOT NULL)
				GROUP BY product"
			);
			self::$counts = array_map( 'intval', array_column( $rows, 'people', 'product' ) );
		}
		$people = self::$counts[ $product_id ] ?? 0;
		if ( $people && 'variable' === \WC_Product_Factory::get_product_type( $product_id ) ) {
			$people = 0;
		}
		if ( self::tells_people_of_parent() ) {
			$parent = (int) wp_get_post_parent_id( $product_id );
			$people = $parent ? $people + ( self::$counts[ $parent ] ?? 0 ) : $people;
		}
		return (int) $count + $people;
	}

	/**
	 * People who wait for any variation of a product. add_count() has them for each variation, and each gets one mail.
	 */
	public static function count_people_of_parent( int $product_id ): int {
		if ( ! self::$is_connected || ! self::tells_people_of_parent() ) {
			return 0;
		}
		self::add_count( 0, 0 );
		return self::$counts[ $product_id ] ?? 0;
	}

	/**
	 * For a variable product the notifier sends nothing. It goes on to the variations with the stock of the product then, and
	 * asks for each of them.
	 *
	 * @param mixed  $send   Whether the notifier starts its mails.
	 * @param int    $id     Product or variation.
	 * @param string $status New stock status.
	 */
	public static function hold_back( $send, $id, $status ) {
		if ( 'instock' !== $status ) {
			return $send;
		}
		self::$asked[ (int) $id ] = 0;
		if ( 'variable' === \WC_Product_Factory::get_product_type( (int) $id ) ) {
			return $send;
		}
		$would = $send;
		$send  = apply_filters( 'cwcc_may_tell_waiting_customers', $would, (int) $id );
		if ( $would && ! $send ) {
			self::move_baseline( (int) $id );
		} elseif ( $send && apply_filters( 'cwcc_may_tell_waiting_customers', false, (int) $id ) ) {
			self::$asked[ (int) $id ] = self::add_count( 0, (int) $id );
			self::lift_pause( (int) $id );
		}
		return $send;
	}

	/**
	 * A yes: start the mails, whatever the notifier's minimum quantity says.
	 */
	public static function tell( int $id ): void {
		$product = wc_get_product( $id );
		$before  = self::add_count( 0, $id );
		if ( isset( self::$started[ $id ] ) || ! $product || ! $before ) {
			return;
		}
		self::lift_pause( $id );
		do_action( 'cwginstock_trigger_status', $id, 'instock', $product );
		self::check_start( $id, $before );
	}

	public static function note_start( $id ): void {
		self::$started[ (int) $id ] = true;
	}

	/**
	 * The notifier's recurring check compares the stock status with the one it saw last. Let it see no change, or it would
	 * send what was held back.
	 */
	private static function move_baseline( int $id ): void {
		if ( '' !== get_post_meta( $id, '_cwg_last_seen_stock_status', true ) ) {
			update_post_meta( $id, '_cwg_last_seen_stock_status', 'instock' );
		}
	}

	/**
	 * With "any variation" the notifier skips the other variations of a product for three minutes. A yes is for all of them.
	 */
	private static function lift_pause( int $id ): void {
		if ( self::tells_people_of_parent() ) {
			delete_transient( 'email_sent_for_' . wp_get_post_parent_id( $id ) );
		}
	}

	private static function tells_people_of_parent(): bool {
		return '1' === (string) ( ( (array) get_option( 'cwginstocksettings' ) )['variable_any_variation_backinstock'] ?? '' );
	}

	public static function forget_counts( $post_id = 0, $post = null ): void {
		if ( ! $post || 'cwginstocknotifier' === $post->post_type ) {
			self::$counts = null;
		}
	}

	/* ---- Changes in the notifier ---- */

	/**
	 * After a yes, fewer people wait. Not always nobody: the notifier can send to as many as there are units.
	 */
	private static function check_start( int $id, int $before ): void {
		self::$counts = null;
		if ( $before && self::add_count( 0, $id ) >= $before ) {
			self::report( $id );
		}
	}

	/**
	 * After the notifier's turn: did it ask? If not, its mails cannot be held back any more.
	 */
	public static function check_filter( $id, $status ): void {
		if ( 'instock' !== $status ) {
			return;
		}
		if ( ! isset( self::$asked[ (int) $id ] ) ) {
			self::report();
			return;
		}
		$problem = get_option( self::PROBLEM_OPTION );
		if ( $problem && ( ! $problem[1] || self::$asked[ (int) $id ] ) ) {
			delete_option( self::PROBLEM_OPTION ); // Works again. If mails do not start, the next line says so again.
		}
		self::check_start( (int) $id, self::$asked[ (int) $id ] );
	}

	/**
	 * @param int $id Item whose mails did not start, or 0 when the notifier did not ask.
	 */
	private static function report( int $id = 0 ): void {
		update_option( self::PROBLEM_OPTION, array( self::get_version(), $id ) );
	}

	private static function is_active(): bool {
		return in_array( self::PLUGIN, (array) get_option( 'active_plugins' ), true ) || isset( ( (array) get_site_option( 'active_sitewide_plugins' ) )[ self::PLUGIN ] );
	}

	private static function get_version(): string {
		return defined( 'CWGINSTOCK_VERSION' ) ? (string) CWGINSTOCK_VERSION : '?';
	}

	public static function render_problem(): void {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$found = get_option( self::PROBLEM_OPTION );
		$text  = '';
		if ( ! post_type_exists( 'cwginstocknotifier' ) || ! get_post_status_object( 'cwg_subscribed' ) ) {
			$text = __( 'It keeps its subscribers in another way now, so they cannot be counted.', 'casoware-craftclock' );
		} elseif ( self::$missing ) {
			/* translators: %s: names of hooks and classes */
			$text = sprintf( __( 'It no longer has: %s.', 'casoware-craftclock' ), implode( ', ', self::$missing ) );
		} elseif ( is_array( $found ) && self::get_version() === $found[0] ) { // What another version did says nothing about this one.
			$text = $found[1]
				/* translators: %d: product ID */
				? sprintf( __( 'You said yes, but it did not start the emails for item #%d.', 'casoware-craftclock' ), $found[1] )
				: __( 'It did not ask before it told customers.', 'casoware-craftclock' );
		}
		if ( '' !== $text ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s %s</p></div>',
				/* translators: %s: version */
				esc_html( sprintf( __( 'CraftClock does not work with Back In Stock Notifier %s.', 'casoware-craftclock' ), self::get_version() ) ),
				esc_html( $text ),
				esc_html__( 'Customers may be told without a question, or not at all. Do not add units to sold-out items before this is fixed.', 'casoware-craftclock' )
			);
		}
	}

	public static function render_add_on_notice(): void {
		if ( current_user_can( 'activate_plugins' ) ) {
			printf( '<div class="notice notice-info"><p>%s</p></div>', esc_html__( 'CraftClock now asks about restock emails itself. The plugin “Casoware Restock Notices” is not used any more, and you can delete it.', 'casoware-craftclock' ) );
		}
	}
}
