<?php
/**
 * Test store only: outgoing mail is written to files instead of being sent, and items can have an extra option.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_wp_mail',
	static function ( $sent, array $mail ): bool {
		$dir = WP_CONTENT_DIR . '/uploads/test-mail';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . hrtime( true ) . '-' . wp_generate_password( 6, false ) . '.json', wp_json_encode( $mail ) );
		return true;
	},
	10,
	2
);

// Action Scheduler's own requests: once an admin page has sent the first, each sends the next after five seconds for as long
// as WooCommerce has something to do, which here is always. Each is a visitor who repairs items while a case counts its own.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

// "engraving" with an item makes a cart line of its own, as plugins for extra options do.
add_filter(
	'woocommerce_add_cart_item_data',
	static fn( array $data ): array => isset( $_REQUEST['engraving'] ) ? $data + array( 'engraving' => sanitize_text_field( wp_unslash( $_REQUEST['engraving'] ) ) ) : $data
);

/*
 * Items made of parts, as another plugin sells them. "part_of" with an item is the cart key of the item that it belongs to,
 * and the order lines remember it. With the option "cwcc_test_hidden_parts" the rows of parts are not shown, and the
 * function says which rows belong together. Emails to the store list them all the same. Its values: "yes"; "shown": the rows are shown all the same, as by a template that
 * does not ask; or something that the function must not return.
 */
add_filter(
	'woocommerce_add_cart_item_data',
	static fn( array $data ): array => isset( $_REQUEST['part_of'] ) ? $data + array( 'part_of' => sanitize_key( $_REQUEST['part_of'] ) ) : $data
);
add_action(
	'woocommerce_checkout_create_order_line_item',
	static function ( $item, $key, $values ): void {
		$mains = array_column( WC()->cart->get_cart(), 'part_of' );
		if ( isset( $values['part_of'] ) ) {
			$item->add_meta_data( '_test_part_of', $values['part_of'], true );
		} elseif ( in_array( $key, $mains, true ) ) {
			$item->add_meta_data( '_test_key', $key, true );
		}
	},
	10,
	3
);
if ( get_option( 'cwcc_test_hidden_parts' ) ) {
	add_action(
		'plugins_loaded',
		static function (): void {
			function cwchoice_shown_rows( $row ): array|string|null {
				$bad = array(
					'null'    => null,
					'text'    => 'nonsense',
					'mixed'   => array( $row, 'nonsense' ),
					'foreign' => array( $row, is_array( $row ) ? array( 'key' => 'elsewhere' ) + $row : new WC_Order_Item_Product() ),
					'keyless' => array( is_array( $row ) ? array_diff_key( $row, array( 'key' => 0 ) ) : $row ),
					'other'   => array_slice( is_array( $row ) ? array_values( WC()->cart->get_cart() ) : array_values( $row->get_order()->get_items() ), -1 ),
				);
				$how = get_option( 'cwcc_test_hidden_parts' );
				if ( array_key_exists( $how, $bad ) ) {
					return $bad[ $how ];
				}
				if ( is_array( $row ) ) {
					$key = $row['key'] ?? '';
					return isset( $row['part_of'] ) ? array() : array( $row, ...array_values( array_filter( WC()->cart->get_cart(), static fn( array $part ): bool => ( $part['part_of'] ?? null ) === $key ) ) );
				}
				$key = $row->get_meta( '_test_key' );
				return $row->get_meta( '_test_part_of' ) ? array() : array( $row, ...array_values( array_filter( $row->get_order()->get_items(), static fn( $part ): bool => '' !== $key && $key === $part->get_meta( '_test_part_of' ) ) ) );
			}
		},
		20
	);
	if ( 'yes' === get_option( 'cwcc_test_hidden_parts' ) ) {
		foreach ( array( 'cart_item', 'checkout_cart_item', 'widget_cart_item' ) as $place ) {
			add_filter( "woocommerce_{$place}_visible", static fn( $visible, $row ) => $visible && ! isset( $row['part_of'] ), 10, 2 );
		}
		$is_for_store = false;
		add_action( 'woocommerce_email_order_details', static function ( $order, $sent_to_admin ) use ( &$is_for_store ): void { $is_for_store = $sent_to_admin; }, 0, 2 );
		add_filter( 'woocommerce_order_item_visible', static function ( $visible, $item ) use ( &$is_for_store ) { return $visible && ( $is_for_store || ! $item->get_meta( '_test_part_of' ) ); }, 10, 2 );
	}
}

/*
 * Two requests that meet at a certain point, for cases about races. Headers: "X-Test-Wait: 1" starts a second later,
 * "X-Test-Pause: _qty" stops for two seconds right before that value of an order line is written, and "X-Test-Pause: stock"
 * right after WooCommerce has changed the first count.
 */
if ( isset( $_SERVER['HTTP_X_TEST_WAIT'] ) ) {
	usleep( (int) ( 1000000 * (float) $_SERVER['HTTP_X_TEST_WAIT'] ) );
}
if ( isset( $_SERVER['HTTP_X_TEST_PAUSE'] ) ) {
	$pause = static function ( bool $is_here ): void {
		static $is_done = false;
		if ( ! $is_done && $is_here ) {
			$is_done = true;
			sleep( 2 );
		}
	};
	foreach ( array( 'add', 'update' ) as $change ) {
		add_filter(
			"{$change}_order_item_metadata",
			static function ( $check, $id, $key ) use ( $pause ) {
				$pause( $key === $_SERVER['HTTP_X_TEST_PAUSE'] );
				return $check;
			},
			10,
			3
		);
	}
	add_action( 'woocommerce_product_set_stock', static fn() => $pause( 'stock' === $_SERVER['HTTP_X_TEST_PAUSE'] ) );
}

// Every payment fails: the order stays unpaid, and the shopper keeps the cart.
if ( get_option( 'cwcc_test_no_payment' ) ) {
	add_filter( 'woocommerce_cod_process_payment_order_status', static fn() => throw new Exception( 'No payment.' ) );
}

// The payment page is somewhere else, and the shopper does not finish there: the order waits with its stock on hold.
if ( get_option( 'cwcc_test_left_payment' ) ) {
	add_filter(
		'woocommerce_payment_gateways',
		static function ( array $gateways ): array {
			$gateways[] = new class() extends WC_Payment_Gateway {
				public $id       = 'elsewhere';
				public $title    = 'Elsewhere';
				public $enabled  = 'yes';
				public $supports = array( 'products' );
				public function process_payment( $order_id ): array {
					return array(
						'result'   => 'success',
						'redirect' => 'https://pay.example.com/',
					);
				}
			};
			return $gateways;
		}
	);
}

// Requests give up at once instead of waiting 10 seconds for an item that somebody else is changing.
if ( get_option( 'cwcc_test_no_waiting' ) ) {
	add_filter( 'query', static fn( $query ) => preg_replace( '/^(SELECT GET_LOCK\(.*), 10 \)$/', '$1, 0 )', $query ) );
}

/*
 * A plugin that keeps customers who wait for an item, as documented for Waiting_Customers. Only while a case uses it.
 * It counts in options and writes down whom it told, and why: a change of stock status, or the plugin's action.
 */
function cwcc_test_waiting_customers(): void {
	static $is_active = false;
	if ( $is_active ) {
		return;
	}
	$is_active = true;

	$read = static fn( int $id ): int => (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", "cwcc_test_waiting_$id" ) );
	$tell = static function ( int $id, string $why ) use ( $read ): void {
		if ( $read( $id ) ) {
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->options, array( 'option_value' => 0 ), array( 'option_name' => "cwcc_test_waiting_$id" ) );
			file_put_contents( WP_CONTENT_DIR . '/uploads/told.log', "$id $why\n", FILE_APPEND );
		}
	};
	add_filter( 'cwcc_waiting_customers', static fn( $count, $id ) => $count + $read( $id ), 10, 2 );
	add_action( 'cwcc_tell_waiting_customers', static fn( $id ) => $tell( $id, 'action' ) );
	foreach ( array( 'product', 'variation' ) as $type ) {
		add_action(
			"woocommerce_{$type}_set_stock_status",
			static function ( $id, $status ) use ( $tell ): void {
				if ( 'instock' === $status && apply_filters( 'cwcc_may_tell_waiting_customers', true, $id ) ) {
					$tell( $id, 'status' );
				}
			},
			999,
			2
		);
	}
}
// Not on the command line: there the option can be left from the case before, and set_waiting() calls the function.
if ( ! defined( 'WP_CLI' ) && get_option( 'cwcc_test_integration' ) ) {
	cwcc_test_waiting_customers();
}

// Another plugin with an entry in the Casoware menu. "first": it runs before this plugin and adds the menu. "last": after it.
// "open": as "first", and users who can open none of the entries may see the menu itself.
if ( get_option( 'cwcc_test_other_menu' ) ) {
	$add_other = static function (): void {
		add_action(
			'admin_menu',
			static function (): void {
				if ( ! isset( $GLOBALS['admin_page_hooks']['casoware'] ) ) {
					add_menu_page( 'Casoware', 'Casoware', 'open' === get_option( 'cwcc_test_other_menu' ) ? 'read' : 'manage_woocommerce', 'casoware', '', 'none', '55.4' );
				}
			},
			9
		);
		add_action(
			'admin_menu',
			static function (): void {
				add_submenu_page( 'casoware', 'Other', 'Other', 'manage_woocommerce', 'casoware-other', static fn() => print( 'Other screen' ), 1 );
				remove_submenu_page( 'casoware', 'casoware' );
			}
		);
	};
	'last' === get_option( 'cwcc_test_other_menu' ) ? add_action( 'plugins_loaded', $add_other ) : $add_other();
}
