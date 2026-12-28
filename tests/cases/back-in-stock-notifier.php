<?php
/**
 * With the real Back In Stock Notifier: real sign-ups, its own queue, and the mails that it sends. run.sh activates it for
 * this case. If the add-on that made this connection before is in the store, too, it is active all the time.
 */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;
use Casoware\CraftClock\Waiting_Customers;

global $wpdb;
$plugins    = array( 'craftclock' => 'casoware-craftclock/casoware-craftclock.php', 'notifier' => 'back-in-stock-notifier-for-woocommerce/cwginstocknotifier.php', 'add-on' => 'casoware-restock-notices/casoware-restock-notices.php' );
$has_add_on = is_file( WP_PLUGIN_DIR . "/{$plugins['add-on']}" );
if ( $has_add_on ) {
	update_option( 'cwrn_problem', array( 'x', 'y' ) );
	WP_CLI::runcommand( 'plugin activate casoware-restock-notices --quiet' );
}
$merchant = Shopper::admin();
$key      = api_key( 'administrator' );
$nonce    = static function ( string $action ) use ( $merchant ): string {
	$_COOKIE[ LOGGED_IN_COOKIE ] = ( fn() => $this->cookies[ LOGGED_IN_COOKIE ] )->call( $merchant );
	wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
	$nonce = wp_create_nonce( $action );
	wp_set_current_user( 0 );
	return $nonce;
};
$option   = static function ( string $name, ?string $value ): void {
	wp_cache_flush();
	update_option( 'cwginstocksettings', array_filter( array( $name => $value ) + (array) get_option( 'cwginstocksettings' ), static fn( $one ) => null !== $one ) );
};
/** People sign up, as the notifier stores them. */
$sign_up = static function ( WC_Product $product, int $people = 1, bool $any = false ): array {
	$parent = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
	$ids    = array();
	for ( $i = 0; $i < $people; $i++ ) {
		$api = new CWG_Instock_API( $parent ?: $product->get_id(), $parent && ! $any ? $product->get_id() : 0, 'person' . wp_rand() . '@example.com', 0 );
		$id  = $api->insert_subscriber( 'cwg_subscribed' );
		$api->insert_data( $id );
		$ids[] = $id;
	}
	return $ids;
};
/** Run the notifier's queue and count its mails since the last call. */
$sent    = static function (): int {
	WP_CLI::runcommand( 'action-scheduler run --hooks=cwginstock_notify_process --force --quiet', array( 'return' => 'all', 'exit_error' => false ) );
	$mails = array_filter( mails(), static fn( $mail ) => (bool) preg_match( '/^person\d+@/', implode( ',', (array) $mail['to'] ) ) );
	reset_mail();
	return count( $mails );
};
/** A merchant saves in the products list (quick edit), or with the variation panels. */
$save = static function ( WC_Product $product, int $stock, ?string $answer = null, ?int $made = null ) use ( $merchant, $nonce ): void {
	$id     = $product->get_id();
	$answer = $answer ? array( 'cwcc_tell_waiting_customers' => $answer, 'cwcc_waiting_items' => $id ) : array();
	if ( $product->is_type( 'variation' ) ) {
		$now = reload_product( $product );
		$merchant->post( '/wp-admin/admin-ajax.php', $answer + array( 'action' => 'woocommerce_save_variations', 'security' => $nonce( 'save-variations' ), 'product_id' => $product->get_parent_id(), 'product-type' => 'variable', 'variable_post_id' => array( $id ), 'variable_enabled' => array( 'on' ), 'variable_regular_price' => array( '10' ), 'variable_manage_stock' => array( 'on' ), 'variable_stock' => array( $stock ), 'variable_original_stock' => array( $now->get_stock_quantity() ), 'variable_backorders' => array( 'no' ) ) + ( null === $made ? array() : array( 'cwcc_availability' => array( 'buckets' ), 'cwcc_original_availability' => array( Stock::get_own_mode( $now ) ?: 'follow' ), 'cwcc_made_to_order_quantity' => array( $made ), 'cwcc_original_made_to_order_quantity' => array( buckets( $now )[1] ) ) ) );
		return;
	}
	$merchant->post( '/wp-admin/admin-ajax.php', $answer + array( 'action' => 'inline-save', 'post_type' => 'product', 'post_ID' => $id, 'post_title' => 'Saved', 'post_name' => "saved-$id", '_status' => 'publish', 'mm' => '01', 'jj' => '01', 'aa' => '2026', 'hh' => '00', 'mn' => '00', 'ss' => '00', 'screen' => 'edit-product', 'post_view' => 'list', 'woocommerce_quick_edit' => 1, '_manage_stock' => 'yes', '_stock' => $stock, '_regular_price' => '10', '_inline_edit' => $nonce( 'inlineeditnonce' ), 'woocommerce_quick_edit_nonce' => $nonce( 'woocommerce_quick_edit_nonce' ) ) );
};
$page  = static fn(): string => html_entity_decode( $merchant->get( '/wp-admin/index.php' )['body'], ENT_QUOTES );
$list  = static fn(): string => $merchant->get( '/wp-admin/admin.php?page=casoware-craftclock&tab=restock' )['body'];
$asked = static fn( WC_Product $product ): bool => str_contains( $list(), "name=\"answer[{$product->get_id()}]\"" );
$error = 'CraftClock does not work with Back In Stock Notifier';
$click = static fn( WC_Product $product, string $answer ) => $merchant->post( '/wp-admin/admin-post.php', array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => $nonce( 'cwcc_answer_waiting_customers' ), 'answer' => array( $product->get_id() => $answer ) ) );
$count = static function ( WC_Product $product ): ?int {
	wp_cache_flush();
	clean_post_cache( 0 );
	do_action( 'save_post_cwginstocknotifier' ); // This process does not see what requests changed.
	return Waiting_Customers::count( $product->get_id() );
};
$simple    = static fn( int $stock = 0 ): WC_Product => simple_product( array( 'manage_stock' => true, 'stock_quantity' => $stock ) );
$variation = static fn( int $stock = 0 ): WC_Product => variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => $stock ) )[1][0];

// Only $sent() runs the queue. A web request can start it, too, and mail before the test goes on.
file_put_contents( WPMU_PLUGIN_DIR . '/craftclock-notifier-queue.php', "<?php\nif ( ! defined( 'WP_CLI' ) ) { add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero', 999 ); }" );
$sent(); // Mails that a run before this one left in the queue.
check( 'no problem found, and the settings screen names the version', array( false, true ), array( str_contains( $page(), $error ), str_contains( $list(), 'Back In Stock Notifier ' . CWGINSTOCK_VERSION . ' is connected.' ) ) );
if ( $has_add_on ) {
	wp_cache_flush();
	check( 'the add-on is replaced', array( true, false ), array( str_contains( $page(), 'you can delete it' ), get_option( 'cwrn_problem' ) ) );
}

foreach ( array( 'simple' => $simple, 'variation' => $variation ) as $type => $create ) {
	$item = $create();
	$sign_up( $item, 3 );
	check( "$type: count", 3, $count( $item ) );
	$save( $item, 5, 'no' );
	check( "$type: no holds the mails back", array( 0, 3, 'instock', false ), array( $sent(), $count( $item ), reload_product( $item )->get_stock_status(), $asked( $item ) ) );
	$save( $item, 6 );
	check( "$type: more units ask again", array( 0, true ), array( $sent(), $asked( $item ) ) );
	$click( $item, 'yes' );
	check( "$type: tell them now", array( 3, 0, false ), array( $sent(), $count( $item ), $asked( $item ) ) );
	$sign_up( $item );
	$save( $item, 7, 'yes' );
	check( "$type: yes without a new stock status", array( 1, 0 ), array( $sent(), $count( $item ) ) );

	$item = $create();
	$sign_up( $item, 2 );
	$save( $item, 5, 'yes' );
	check( "$type: yes with a new stock status, one mail each", array( 2, 0 ), array( $sent(), $count( $item ) ) );
	$save( $item, 0 );
	$save( $item, 5, 'yes' );
	check( "$type: nobody is told twice", 0, $sent() );
}

// Units to make, then units on the shelf.
$item = $variation();
$sign_up( $item, 2 );
$save( $item, 0, 'no', 4 );
check( 'made to order, no', array( 0, 'instock', array( 0, 4 ) ), array( $sent(), reload_product( $item )->get_stock_status(), buckets( $item ) ) );
$save( $item, 3, null, 4 );
check( 'then the shelf: asked again', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'yes' );
check( 'and told', 2, $sent() );

// Stock of the product, shared by its variations.
foreach ( array( 'no' => 0, 'yes' => 2 ) as $answer => $mails ) {
	list( $parent, $all ) = variable_product( array( 'manage_stock' => true, 'stock_quantity' => 0 ), array( '1 m', '2 m' ) );
	$sign_up( $all[1], 2 );
	$rest = array( 'stock_quantity' => 4, 'casoware_craftclock' => array( 'tell_waiting_customers' => 'yes' === $answer ) );
	rest_api( $key, 'PUT', "products/{$parent->get_id()}", $rest );
	check( "stock of the product, $answer", array( $mails, 2 - $mails ), array( $sent(), $count( $all[1] ) ) );
}

// API clients and orders.
$item = $simple();
$sign_up( $item, 2 );
rest_api( $key, 'PUT', "products/{$item->get_id()}", array( 'stock_quantity' => 2 ) );
check( 'API without an answer: held back, asked', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'yes' );
$click( $item, 'yes' );
check( 'and told once', 2, $sent() );
$item = $simple();
$sign_up( $item, 2 );
$response = rest_api( $key, 'PUT', "products/{$item->get_id()}", array( 'stock_quantity' => 2, 'casoware_craftclock' => array( 'tell_waiting_customers' => false ) ) );
check( 'API, false', array( 0, 2 ), array( $sent(), $response['json']['casoware_craftclock']['waiting_customers'] ?? null ) );
$response = rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', array( 'adjustments' => array( array( 'id' => $item->get_id(), 'stock_quantity' => 1, 'request_id' => 'bridge-' . wp_rand(), 'tell_waiting_customers' => true ) ) ) );
check( 'adjustment, true', array( 2, 0 ), array( $sent(), $response['json']['adjustments'][0]['waiting_customers'] ?? null ) );
$item  = $simple( 2 );
$order = create_order( array( array( $item, 2 ) ) );
$sign_up( $item );
$order->update_status( 'cancelled' );
check( 'cancelled order: held back, asked', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'yes' );
check( 'and told', 1, $sent() );

// With the stock of the product: also people who wait for another variation than the one that was ordered.
list( , $all ) = variable_product( array( 'manage_stock' => true, 'stock_quantity' => 2 ), array( '1 m', '2 m' ) );
$order         = create_order( array( array( reload_product( $all[0] ), 2 ) ) );
$sign_up( $all[1], 2 );
$order->update_status( 'cancelled' );
check( 'cancelled order, stock of the product: held back, asked', array( 0, true ), array( $sent(), $asked( $all[1] ) ) );
$click( $all[1], 'yes' );
check( 'and told', 2, $sent() );

// The setting to send as the notifier does, with its minimum quantity.
set_settings( array( 'restock_emails' => 'send' ) );
$option( 'set_stock_quantity_for_instock_mail', '2' );
foreach ( array( 1 => 0, 2 => 1 ) as $units => $mails ) {
	$item = $simple();
	$sign_up( $item );
	$save( $item, $units );
	check( "send as the notifier does, $units units", array( $mails, false ), array( $sent(), $asked( $item ) ) );
}
$option( 'set_stock_quantity_for_instock_mail', null );
set_settings( array( 'restock_emails' => 'ask' ) );

/* ---- Settings of the notifier ---- */
// Minimum quantity: a yes counts more.
$option( 'set_stock_quantity_for_instock_mail', '5' );
$item = $simple();
$sign_up( $item );
$save( $item, 2 );
check( 'minimum quantity: asked', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'yes' );
check( 'minimum quantity: yes', 1, $sent() );
$item = $simple();
$sign_up( $item );
$save( $item, 2, 'yes' );
check( 'minimum quantity: yes before saving', 1, $sent() );
$option( 'set_stock_quantity_for_instock_mail', null );

// Keep subscribers: they are not waiting again before the item was sold out.
$option( 'keep_status_subscribed', '1' );
$item = $simple();
$sign_up( $item, 2 );
$save( $item, 2, 'yes' );
check( 'keep subscribers: told, nobody waits', array( 2, 0 ), array( $sent(), $count( $item ) ) );
$save( $item, 0 );
check( 'keep subscribers: sold out, they wait again', 2, $count( $item ) );
$option( 'keep_status_subscribed', null );

// People who wait for any variation.
$option( 'variable_any_variation_backinstock', '1' );
list( , $all ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
$sign_up( $all[0], 2, true );
$sign_up( $all[1] );
check( 'any variation: count', array( 2, 3 ), array( $count( $all[0] ), $count( $all[1] ) ) );
$save( $all[0], 1, 'no' );
check( 'any variation: no', 0, $sent() );
$save( $all[0], 2, 'yes' );
$save( $all[1], 2, 'yes' );
check( 'any variation: all told, also within three minutes', array( 3, 0, 0 ), array( $sent(), $count( $all[0] ), $count( $all[1] ) ) );
$option( 'variable_product_stock_check', '1' );
$sign_up( $all[0] );
$save( $all[0], 3, 'yes' );
check( 'any variation with the check for the product: refused, and a notice', array( 0, true ), array( $sent(), str_contains( $page(), 'did not start the emails' ) ) );
$option( 'variable_product_stock_check', null );
$option( 'variable_any_variation_backinstock', null );

// Variations that share one number of units that can be made. Each person gets one mail, after one answer.
$row = static function ( WC_Product $product ) use ( $list ): ?string {
	foreach ( explode( '<tr>', $list() ) as $part ) {
		if ( str_contains( $part, "name=\"answer[{$product->get_id()}]\"" ) ) {
			return preg_match( '#<td data-label="Waiting">(\d+)</td>#', $part, $match ) ? $match[1] : $part;
		}
	}
	return null;
};
delete_option( 'cwcc_notifier_problem' ); // Of the check above.
foreach ( array( '' => 5, '1' => 7 ) as $any => $people ) {
	$option( 'variable_any_variation_backinstock', $any ?: null );
	list( $parent, $all ) = pool_product( 0, array( 'a' => null, 'b' => 0, 'c' => null ) );
	WC_Product_Variable::sync( $parent->get_id() );
	$sign_up( $all['a'], 3 );
	$sign_up( $all['b'], 2 );
	$sign_up( $all['a'], 2, true ); // For any variation. Without the setting they get nothing, as ever.
	$save( $parent, 5 );
	check( "shared$any: one row, nobody told", array( 0, (string) $people, false, false ), array( $sent(), $row( $parent ), $asked( $all['a'] ), $asked( $all['b'] ) ) );
	$click( $parent, 'no' );
	check( "shared$any: no", array( 0, false ), array( $sent(), $asked( $parent ) ) );
	$save( $parent, 0 );
	$save( $parent, 4 );
	$click( $parent, 'yes' );
	check( "shared$any: each once", array( $people, 0, false ), array( $sent(), $sent(), $asked( $parent ) ) );
	$save( $parent, 0 );
	$save( $parent, 4 );
	check( "shared$any: nobody again", array( 0, false, false ), array( $sent(), $asked( $parent ), str_contains( $page(), $error ) ) );
	$sign_up( $all['c'], 2 );
	rest_api( $key, 'PUT', "products/{$parent->get_id()}", array( 'stock_quantity' => 0 ) );
	rest_api( $key, 'PUT', "products/{$parent->get_id()}", array( 'stock_quantity' => 3, 'casoware_craftclock' => array( 'tell_waiting_customers' => true ) ) );
	check( "shared$any: API, yes", array( 2, 0, false ), array( $sent(), $sent(), $asked( $parent ) ) );
}
$option( 'variable_any_variation_backinstock', null );

// Fair Sending: as many people as units.
$option( 'enable_fcfs_notification', '1' );
$item = $simple();
$sign_up( $item, 5 );
$save( $item, 2, 'yes' );
check( 'Fair Sending: two units, two mails', array( 2, 3 ), array( $sent(), $count( $item ) ) );
$save( $item, 4 );
check( 'Fair Sending: the others are asked about again', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'no' );
$option( 'enable_fcfs_notification', null );

// A repeated adjustment whose first answer got lost, and one whose process was killed right after the notifier started.
$option( 'enable_fcfs_notification', '1' );
foreach ( array( 'answer lost', 'process killed' ) as $n => $how ) {
	$item = $simple();
	$sign_up( $item, 5 );
	$change = array( 'adjustments' => array( array( 'id' => $item->get_id(), 'stock_quantity' => 2, 'request_id' => 'lost-' . wp_rand(), 'tell_waiting_customers' => true ) ) );
	if ( 'process killed' === $how ) {
		$code = WPMU_PLUGIN_DIR . '/kill-' . wp_generate_uuid4() . '.php';
		file_put_contents( $code, "<?php\nif ( ! defined( 'WP_CLI' ) ) { add_action( 'cwginstock_trigger_status', function () { posix_kill( getmypid(), 9 ); }, 9999 ); }" );
	}
	try {
		rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', $change );
	} catch ( RuntimeException ) {
		unlink( $code );
	}
	$first = $sent();
	$wpdb->query( "UPDATE {$wpdb->prefix}cwcc_adjustments SET result = NULL WHERE request_id = '{$change['adjustments'][0]['request_id']}'" );
	$again = rest_api( $key, 'POST', '/wc-casoware-craftclock/v1/adjustments', $change )['json']['adjustments'][0];
	check( "repeat, $how: two units, two mails, and a question about the others", array( 2, 0, true, 2, 3, true ), array( $first, $sent(), $again['repeated'] ?? $again, $again['stock_quantity'] ?? null, $count( $item ), $asked( $item ) ) );
	$click( $item, 'no' );
}
$option( 'enable_fcfs_notification', null );

// A yes for the whole product after a no for each variation.
list( $parent, $all ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
$quiet = array( 'casoware_craftclock' => array( 'tell_waiting_customers' => false ) );
foreach ( $all as $one ) {
	$sign_up( $one, 2 );
	rest_api( $key, 'PUT', "products/{$parent->get_id()}/variations/{$one->get_id()}", array( 'stock_quantity' => 3 ) + $quiet );
}
rest_api( $key, 'PUT', "products/{$parent->get_id()}", array( 'casoware_craftclock' => array( 'tell_waiting_customers' => true ) ) );
check( 'yes for the product: variations with their own stock get no mail', array( 0, 2, 2 ), array( $sent(), $count( $all[0] ), $count( $all[1] ) ) );

// The recurring check, which had seen the items sold out.
$option( 'update_stock_third_party', '1' );
list( $parent, $all ) = variable_product( array( 'manage_stock' => true, 'stock_quantity' => 0 ), array( '1 m', '2 m' ) );
$items                = array( $simple(), $variation(), $all[0] );
foreach ( $items as $item ) {
	$sign_up( $item );
}
$ids   = array_map( static fn( $item ) => $item->get_id(), $items );
$check = static fn() => WP_CLI::runcommand( "eval 'do_action( \"cwg_backward_stock_check\", array( " . implode( ',', $ids ) . " ) );'", array( 'return' => 'all' ) );
$check();
$save( $items[0], 3, 'no' );
$save( $items[1], 3, 'no' );
$merchant->post( "/wp-json/wc/v3/products/{$parent->get_id()}?_wpnonce=" . $nonce( 'wp_rest' ), array( 'stock_quantity' => 3 ) );
$check();
check( 'recurring check after a no: nobody told', array( 0, 1, 1, 1, 'instock' ), array( $sent(), $count( $items[0] ), $count( $items[1] ), $count( $items[2] ), reload_product( $items[2] )->get_stock_status() ) );
check( 'asked about the variation without an answer', true, $asked( $items[2] ) );
$click( $items[2], 'yes' );
check( 'and told', 1, $sent() );
$option( 'update_stock_third_party', null );

// Queue Recovery: sold out again before the mails were sent, and nobody is lost.
$option( 'enable_queue_recovery', '1' );
$option( 'queue_recovery_final_status', 'cwg_subscribed' );
$item   = $simple();
$people = $sign_up( $item, 2 );
$save( $item, 1, 'yes' );
$save( $item, 0 );
check( 'sold out before the queue ran: no mails, and they are not waiting', array( 0, 0 ), array( $sent(), $count( $item ) ) );
for ( $i = 0; $i < 3; $i++ ) {
	foreach ( $people as $id ) {
		$wpdb->query( "UPDATE $wpdb->posts SET post_modified_gmt = DATE_SUB( post_modified_gmt, INTERVAL 2 HOUR ) WHERE ID = $id" );
		$wpdb->query( "UPDATE $wpdb->postmeta SET meta_value = DATE_SUB( meta_value, INTERVAL 2 HOUR ) WHERE post_id = $id AND meta_key = 'cwginstock_recovery_last_gmt'" );
	}
	WP_CLI::runcommand( "eval 'do_action( \"cwginstock_recover_queued\" );'" );
}
check( 'recovery gave up: they wait again', array( 0, 2 ), array( $sent(), $count( $item ) ) );
$save( $item, 5 );
check( 'new units: asked again', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'yes' );
check( 'and told once', array( 2, 0, 0 ), array( $sent(), $count( $item ), $sent() ) );
$option( 'enable_queue_recovery', null );
$option( 'queue_recovery_final_status', null );

/* ---- People the notifier cannot tell ---- */
// Waiting for a variable product as a whole, without "any variation".
foreach ( array( 'variations' => array( array(), array( 'manage_stock' => true, 'stock_quantity' => 0 ) ), 'product' => array( array( 'manage_stock' => true, 'stock_quantity' => 0 ), array() ) ) as $where => $props ) {
	list( $parent, $all ) = variable_product( $props[0], array( '1 m', '2 m' ), $props[1] );
	$sign_up( $all[0], 2, true );
	$merchant->post( '/wp-json/wc/v3/products/' . ( 'product' === $where ? $parent->get_id() : "{$parent->get_id()}/variations/{$all[0]->get_id()}" ) . '?_wpnonce=' . $nonce( 'wp_rest' ), array( 'stock_quantity' => 3 ) );
	check( "waiting for the whole product, stock of the $where: no question, no error", array( 'instock', 0, false, false ), array( reload_product( $parent )->get_stock_status(), $count( $parent ), $asked( $parent ), str_contains( $page(), $error ) ) );
}
// With it, they belong to the variation.
$option( 'variable_any_variation_backinstock', '1' );
list( $parent, $all ) = variable_product( array(), array( '1 m', '2 m' ), array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
$sign_up( $all[0], 2, true );
$save( $all[0], 3 );
check( 'any variation: asked about the variation, not about the product too', array( 0, true, false ), array( $sent(), $asked( $all[0] ), $asked( $parent ) ) );
$click( $all[0], 'yes' );
check( 'any variation: told, no error', array( 2, false ), array( $sent(), str_contains( $page(), $error ) ) );
$option( 'variable_any_variation_backinstock', null );

// A scheduled product gets units and goes live later.
$option( 'update_stock_third_party', '1' );
$item = $simple();
$sign_up( $item, 2 );
$check = static fn() => WP_CLI::runcommand( "eval 'do_action( \"cwg_backward_stock_check\", array( {$item->get_id()} ) );'", array( 'return' => 'all' ) );
$check();
$merchant->post( "/wp-json/wc/v3/products/{$item->get_id()}?_wpnonce=" . $nonce( 'wp_rest' ), array( 'status' => 'future', 'date_created' => '2030-01-01T00:00:00', 'stock_quantity' => 4 ) );
$check();
wp_cache_flush();
check( 'scheduled: nobody told', array( 'future', 0, false ), array( get_post_status( $item->get_id() ), $sent(), $asked( $item ) ) );
WP_CLI::runcommand( "eval 'wp_publish_post( {$item->get_id()} );'" );
$check();
check( 'live: asked, nobody told', array( 0, true ), array( $sent(), $asked( $item ) ) );
$click( $item, 'yes' );
check( 'live: yes', 2, $sent() );
$option( 'update_stock_third_party', null );

// Deleted products.
$gone = array( $simple(), $variation() );
array_map( static fn( $one ) => $sign_up( $one, 2 ), $gone );
$merchant->post( "/wp-json/wc/v3/products/{$gone[0]->get_id()}?_wpnonce=" . $nonce( 'wp_rest' ), array( 'stock_quantity' => 3 ) );
check( 'before the product is deleted: asked', true, $asked( $gone[0] ) );
rest_api( $key, 'DELETE', "products/{$gone[0]->get_id()}?force=true", array() );
rest_api( $key, 'DELETE', "products/{$gone[1]->get_parent_id()}?force=true", array() );
wp_cache_flush();
do_action( 'cwcc_tell_waiting_customers', $gone[0]->get_id() );
check( 'deleted: not counted, no question, no error, no mail', array( false, 0, 0, false, false, 0 ), array( wc_get_product( $gone[1]->get_id() ), $count( $gone[0] ), $count( $gone[1] ), str_contains( $list(), 'cwcc-waiting' ), str_contains( $page(), $error ), $sent() ) );

/* ---- CraftClock is activated: items that became available meanwhile ---- */
$on_screen  = static fn( string $plugin ) => $merchant->get( '/wp-admin/plugins.php?action=activate&plugin=' . rawurlencode( $plugin ) . '&_wpnonce=' . $nonce( "activate-plugin_$plugin" ) );
$in_bulk    = static fn( string ...$files ) => $merchant->post( '/wp-admin/plugins.php', array( 'action' => 'activate-selected', 'checked' => $files, '_wpnonce' => $nonce( 'bulk-plugins' ) ) );
$in_cli     = static fn( string ...$files ) => WP_CLI::runcommand( 'plugin activate ' . implode( ' ', array_map( 'dirname', $files ) ) . ' --quiet' );
$activation = array(
	'on the Plugins screen'            => array( array( 'craftclock' ), static fn() => $on_screen( $plugins['craftclock'] ) ),
	'in bulk'                          => array( array( 'craftclock' ), static fn() => $in_bulk( $plugins['craftclock'] ) ),
	'with WP-CLI'                      => array( array( 'craftclock' ), static fn() => $in_cli( $plugins['craftclock'] ) ),
	'in bulk, the notifier last'       => array( array( 'craftclock', 'notifier' ), static fn() => $in_bulk( $plugins['craftclock'], $plugins['notifier'] ) ),
	'after an update of an old version' => array( array( 'craftclock' ), static function () use ( $plugins ) { // Files are replaced while it is active: no activation.
		wp_cache_flush();
		update_option( 'active_plugins', array( ...get_option( 'active_plugins' ), $plugins['craftclock'] ) );
		delete_option( 'cwcc_supported' );
	} ),
) + ( $has_add_on ? array(
	'before the add-on'                => array( array( 'craftclock', 'add-on' ), static fn() => $in_bulk( $plugins['craftclock'], $plugins['add-on'] ) ),
	'after the add-on'                 => array( array( 'craftclock', 'add-on' ), static function () use ( $on_screen, $plugins ) { $on_screen( $plugins['add-on'] ); $on_screen( $plugins['craftclock'] ); } ),
) : array() );
foreach ( $activation as $how => list( $off, $activate ) ) {
	foreach ( array( 'the merchant', 'a visitor' ) as $who ) {
		$item = reload_product( $simple() );
		Stock::set_availability( $item, 'buckets', 5 );
		$item->save();
		WP_CLI::runcommand( 'plugin deactivate ' . implode( ' ', array_map( static fn( $one ) => dirname( $plugins[ $one ] ), $off ) ) . ' --quiet' );
		rest_api( $key, 'PUT', "products/{$item->get_id()}", array( 'name' => 'Saved while it was off' ) );
		$sign_up( $item, 3 );
		$former = reload_product( $item )->get_stock_status();
		$activate();
		for ( $i = 0; $i < 10 && 'yes' !== get_option( 'cwcc_supported' ); $i++ ) { // The repair takes one request or more.
			'a visitor' === $who ? ( new Shopper() )->get( '/' ) : $page();
			wp_cache_flush();
		}
		$sent_now = $sent();
		wp_cache_flush();
		check( "activated $how, then $who: asked, no mail", array( 'outofstock', 'instock', 0, true ), array( $former, reload_product( $item )->get_stock_status(), $sent_now, $asked( $item ) ) );
		$click( $item, 'yes' );
		check( "activated $how, then $who: yes", 3, $sent() );
	}
}

/* ---- One of the plugins is missing or different ---- */
$run = static fn( string $code, string $flags = '' ): string => trim( (string) WP_CLI::runcommand( 'eval ' . escapeshellarg( $code ) . " $flags", array( 'return' => 'all', 'exit_error' => false ) )->stdout );
$without = static fn( string $plugin ): string => $run( 'echo has_filter( "cwcc_waiting_customers" ) ? "connected" : "off";', "--skip-plugins=$plugin" );
check( 'both there', 'connected', $without( 'none' ) );
WP_CLI::runcommand( 'plugin deactivate casoware-craftclock --quiet' );
$item = $simple();
$sign_up( $item );
$save( $item, 2 );
check( 'without CraftClock: as always, no notice', array( 1, false ), array( $sent(), str_contains( $page(), $error ) ) );
WP_CLI::runcommand( 'plugin activate casoware-craftclock --quiet' );
WP_CLI::runcommand( 'plugin deactivate back-in-stock-notifier-for-woocommerce --quiet' );
$item = $simple();
$save( $item, 2 );
check( 'without the notifier: no tab, no notice', array( 2, false, false ), array( (int) reload_product( $item )->get_stock_quantity(), str_contains( $page(), $error ), str_contains( $list(), 'Restock emails' ) ) );
WP_CLI::runcommand( 'plugin activate back-in-stock-notifier-for-woocommerce --quiet' );

// A notifier that changed: its hooks are gone, or it does not ask any more.
$change = static function ( string $code ): void {
	array_map( 'unlink', glob( WPMU_PLUGIN_DIR . '/changed-notifier-*.php' ) );
	if ( '' !== $code ) { // In a new file, because PHP keeps the compiled code of a file for some seconds.
		file_put_contents( WPMU_PLUGIN_DIR . '/changed-notifier-' . wp_generate_uuid4() . '.php', "<?php\n$code" );
	}
};
$change( 'add_action( "plugins_loaded", function () { remove_all_filters( "cwg_before_process_instock_email" ); }, 98 );' );
check( 'filter gone: notice', true, str_contains( $page(), 'It no longer has: cwg_before_process_instock_email' ) );
$change( 'add_action( "init", function () { foreach ( array( "product", "variation" ) as $t ) { remove_all_filters( "woocommerce_{$t}_set_stock_status", 999 ); } } );' );
$item = $simple();
$save( $item, 2 );
check( 'does not ask: notice', true, str_contains( $page(), 'did not ask before it told customers' ) );
$change( 'add_action( "init", function () { remove_all_filters( "cwginstock_trigger_status", 999 ); } );' );
$item = $simple();
$sign_up( $item );
$save( $item, 2, 'yes' );
$told = $page();
check( 'does not start: notice', true, str_contains( $told, 'did not start the emails' ) );
$change( '' );
$save( $simple(), 2, 'no' );
check( 'a save without a yes does not prove that it works again', true, str_contains( $page(), 'did not start the emails' ) );
$item = $simple();
$sign_up( $item );
$save( $item, 2, 'yes' );
check( 'works again: no notice', false, str_contains( $page(), $error ) );

unlink( WPMU_PLUGIN_DIR . '/craftclock-notifier-queue.php' );
if ( $has_add_on ) {
	WP_CLI::runcommand( 'plugin deactivate casoware-restock-notices --quiet' );
}
