<?php
/**
 * Assertions and fixtures. run-case.php loads this before each case, so cases call these directly.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/http.php';

/** Record one assertion. Values are compared with ===. */
function check( string $name, mixed $expected, mixed $actual ): void {
	$results = &test_results();
	if ( $expected === $actual ) {
		++$results['passed'];
		return;
	}
	++$results['failed'];
	echo "  FAIL $name\n    expected: " . var_export( $expected, true ) . "\n    actual:   " . var_export( $actual, true ) . "\n";
}

function &test_results(): array {
	static $results = array( 'passed' => 0, 'failed' => 0 );
	return $results;
}

/** Whether the plugin should offer an availability per item with this WooCommerce. */
function supports_modes(): bool {
	return version_compare( WC_VERSION, '11.3.1', '>=' );
}

/** Plugin settings back to the seeded baseline and no captured mail. Runs before each case. */
function reset_store(): void {
	update_option( 'cwcc_settings', array( 'lead_time' => '2-3 Weeks' ) );
	delete_option( 'cwcc_test_integration' );
	delete_option( 'cwcc_test_other_menu' );
	delete_option( 'cwcc_test_hidden_parts' );
	reset_mail();
}

/** Change some plugin settings and keep the rest. */
function set_settings( array $changes ): void {
	update_option( 'cwcc_settings', array_merge( (array) get_option( 'cwcc_settings', array() ), $changes ) );
}

/**
 * Create a simple product. Keys are WC_Product setters without "set_"; "tagged" adds the made-to-order tag.
 * Example: simple_product( array( 'tagged' => true, 'manage_stock' => true, 'stock_quantity' => 5 ) ).
 */
function simple_product( array $props = array() ): WC_Product_Simple {
	return save_product( new WC_Product_Simple(), $props + array( 'name' => 'Simple item', 'regular_price' => '10' ) );
}

/**
 * Create a variable product with one variation per length.
 *
 * @param array $props     For the parent, as in simple_product().
 * @param array $lengths   Values of the "Length" attribute.
 * @param array $variation Setters applied to every variation.
 * @return array{0: WC_Product_Variable, 1: WC_Product_Variation[]}
 */
function variable_product( array $props = array(), array $lengths = array( '1 m', '2 m', '3 m' ), array $variation = array() ): array {
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Length' );
	$attribute->set_options( $lengths );
	$attribute->set_visible( true );
	$attribute->set_variation( true );

	$parent     = save_product( new WC_Product_Variable(), $props + array( 'name' => 'Variable item', 'attributes' => array( $attribute ) ) );
	$variations = array();
	foreach ( $lengths as $length ) {
		$child = new WC_Product_Variation();
		$child->set_parent_id( $parent->get_id() );
		$child->set_attributes( array( 'length' => $length ) );
		$variations[] = save_product( $child, $variation + array( 'regular_price' => '10' ) );
	}

	return array( reload_product( $parent ), $variations );
}

function save_product( WC_Product $product, array $props ): WC_Product {
	$tagged = ! empty( $props['tagged'] );
	unset( $props['tagged'] );
	foreach ( $props as $key => $value ) {
		$product->{"set_$key"}( $value );
	}
	if ( $tagged ) {
		$product->set_tag_ids( array( get_term_by( 'slug', 'made-to-order', 'product_tag' )->term_id ) );
	}
	$product->save();
	return $product;
}

/** Create a simple product in stock buckets: units on the shelf, and units that can still be made. */
function bucket_product( int $ready, int $made_to_order, array $props = array() ): WC_Product {
	$product = simple_product( $props + array( 'manage_stock' => true, 'stock_quantity' => $ready ) );
	set_buckets( $product, $ready, $made_to_order );
	return reload_product( $product );
}

/**
 * Create a variable product whose variations share one number of units that can be made.
 *
 * @param int   $pool  That number: the stock quantity of the product.
 * @param array $ready Units on the shelf by length. Null for a length that is not counted itself.
 * @param array $props For the product, as in simple_product().
 * @return array{0: WC_Product_Variable, 1: array<string,WC_Product_Variation>} The variations by length.
 */
function pool_product( int $pool, array $ready, array $props = array() ): array {
	list( $parent, $variations ) = variable_product( $props + array( 'name' => 'Cable', 'manage_stock' => true, 'stock_quantity' => $pool ), array_map( 'strval', array_keys( $ready ) ) );
	$variations = array_combine( array_keys( $ready ), $variations );
	foreach ( $variations as $length => $variation ) {
		if ( null !== $ready[ $length ] ) {
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $ready[ $length ] );
			$variation->save();
		}
	}
	$parent = reload_product( $parent );
	Casoware\CraftClock\Stock::set_availability( $parent, 'buckets', null );
	$parent->save();
	WC_Post_Data::do_deferred_product_sync();
	return array( reload_product( $parent ), array_map( 'reload_product', $variations ) );
}

/** The pool, and then the units on the shelf of each variation, as stored. Null for a variation that is not counted itself. */
function pool( WC_Product $parent, array $variations ): array {
	$stock = static fn( WC_Product $product ): ?int => true === $product->get_manage_stock() ? (int) $product->get_stock_quantity() : null;
	return array( $stock( reload_product( $parent ) ), ...array_map( static fn( WC_Product $variation ): ?int => $stock( reload_product( $variation ) ), array_values( $variations ) ) );
}

/** Two counts of its own as they are stored, for a variation of a product with a pool: nothing sets them there. */
function store_own_counts( WC_Product $variation, int $made_to_order ): void {
	$variation->update_meta_data( Casoware\CraftClock\Stock::MODE_META, 'buckets' );
	$variation->update_meta_data( Casoware\CraftClock\Stock::QUANTITY_META, $made_to_order );
	$variation->set_manage_stock( true );
	$variation->set_backorders( 'no' );
	$variation->set_stock_quantity( $variation->get_stock_quantity( 'edit' ) ?? 0 );
	$variation->save();
	WC_Post_Data::do_deferred_product_sync();
}

/** Put both counts on a product, as someone editing it would. */
function set_buckets( WC_Product $product, int $ready, int $made_to_order ): void {
	$product = reload_product( $product );
	Casoware\CraftClock\Stock::set_availability( $product, 'buckets', $made_to_order );
	$product->set_stock_quantity( $ready );
	$product->save();
}

/** Units on the shelf and units that can still be made, as stored. */
function buckets( WC_Product|int $product ): array {
	$product = reload_product( $product );
	return array( $product->get_stock_quantity(), (int) $product->get_meta( '_cwcc_made_to_order_quantity' ) );
}

/** Read again from the database, also after an HTTP request changed it. */
function reload_product( WC_Product|int $product ): WC_Product {
	wp_cache_flush();
	return wc_get_product( is_int( $product ) ? $product : $product->get_id() );
}

function reload_order( WC_Order|int $order ): WC_Order {
	wp_cache_flush();
	return wc_get_order( is_int( $order ) ? $order : $order->get_id() );
}

/**
 * Create an order the way the admin or REST API does: no cart, no checkout.
 *
 * @param array  $lines  List of array( product, quantity ).
 * @param string $status Status to move it to after it is saved.
 */
function create_order( array $lines, string $status = 'processing' ): WC_Order {
	$order = wc_create_order();
	foreach ( $lines as list( $product, $quantity ) ) {
		$order->add_product( $product, $quantity );
	}
	$order->set_billing_email( 'shopper@example.com' );
	$order->calculate_totals();
	$order->update_status( $status );
	return reload_order( $order );
}

/**
 * Fill the cart of this PHP process, for the classic cart functions. Over HTTP use Shopper instead.
 *
 * @param array $lines List of array( product, quantity ).
 */
function local_cart( array $lines ): WC_Cart {
	if ( null === WC()->cart ) {
		wc_load_cart();
	}
	WC()->cart->empty_cart();
	foreach ( $lines as list( $product, $quantity ) ) {
		$parent = $product->get_parent_id();
		$added  = WC()->cart->add_to_cart(
			$parent ? $parent : $product->get_id(),
			$quantity,
			$parent ? $product->get_id() : 0,
			$parent ? wc_get_product_variation_attributes( $product->get_id() ) : array()
		);
		if ( ! $added ) {
			throw new RuntimeException( 'Could not add to cart: ' . $product->get_name() );
		}
	}
	return WC()->cart;
}

/** Meta of every line of an order as key => value maps, in line order. */
function line_meta( WC_Order $order ): array {
	$lines = array();
	foreach ( $order->get_items() as $item ) {
		$lines[] = array_column( array_map( static fn( WC_Meta_Data $meta ): array => $meta->get_data(), $item->get_meta_data() ), 'value', 'key' );
	}
	return $lines;
}

/** The text a visitor can read on a page: no tags, scripts or styles. */
function visible_text( string $html ): string {
	return wp_strip_all_tags( $html, true );
}

/** Everything a callback prints. */
function capture( callable $callback ): string {
	ob_start();
	$callback();
	return (string) ob_get_clean();
}

function mail_files(): array {
	return glob( WP_CONTENT_DIR . '/uploads/test-mail/*.json' );
}

/** Forget the mail captured so far. */
function reset_mail(): void {
	array_map( 'unlink', mail_files() );
}

/** Mail captured since the case started or reset_mail(), oldest first, as wp_mail() arguments. */
function mails(): array {
	return array_map( static fn( string $file ): array => json_decode( file_get_contents( $file ), true ), mail_files() );
}

/** Run PHP in a process that does not load the plugin, as if it were switched off. Returns the output. */
function without_plugin( string $php ): string {
	return (string) WP_CLI::runcommand(
		'eval ' . escapeshellarg( $php ),
		array(
			'command_args' => array( '--skip-plugins=casoware-craftclock' ),
			'return'       => true,
		)
	);
}

/** All parts of the repair after an activation, in this process. */
function repair_all(): void {
	Casoware\CraftClock\Stock::repair_later();
	do {
		Casoware\CraftClock\Stock::repair_when_supported();
		wp_cache_flush(); // A request can have finished it.
	} while ( ! in_array( get_option( 'cwcc_supported' ), array( 'yes', 'no' ), true ) );
}

/** Let a number of customers wait for an item. The plugin in mu-plugin.php keeps them, for the rest of the case. */
function set_waiting( WC_Product $product, int $count ): void {
	update_option( 'cwcc_test_integration', 'yes' );
	wp_cache_flush(); // A request may have changed the number.
	update_option( "cwcc_test_waiting_{$product->get_id()}", $count );
	cwcc_test_waiting_customers();
}

/** Whom that plugin told since the last call: "product ID, why" in order. "status" is a change of stock status. */
function told(): array {
	$file = WP_CONTENT_DIR . '/uploads/told.log';
	$told = is_file( $file ) ? file( $file, FILE_IGNORE_NEW_LINES ) : array();
	file_put_contents( $file, '' );
	return $told;
}
