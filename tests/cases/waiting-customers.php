<?php
/**
 * Customers who wait for an item are told only with an answer, whatever brings the item back. Without one the item is on
 * the list. Real requests, without the script of the product editor and the order screen unless "answer" says so.
 */
defined( 'ABSPATH' ) || exit;
require_once dirname( __DIR__ ) . '/rest.php';

use Casoware\CraftClock\Stock;

$merchant = Shopper::admin();
/** Sold out, with 12 customers waiting. */
$name     = 'Oak "Shelf" & Bracket ' . wp_rand();
$sold_out = static function ( int $waiting = 12 ) use ( $name ): WC_Product {
	$product = reload_product( simple_product( array( 'name' => $name, 'manage_stock' => true, 'stock_quantity' => 0 ) ) );
	set_waiting( $product, $waiting );
	return $product;
};
$variations = static function ( int $stock = 0 ): array {
	list( $parent, $all ) = variable_product( array( 'name' => 'Rope' ), array( '1 m', '2 m', '3 m' ), array( 'manage_stock' => true, 'stock_quantity' => $stock ) );
	$all                  = array_map( 'reload_product', $all );
	array_map( static fn( $one ) => set_waiting( $one, 5 ), $all );
	return array( $parent, $all );
};
/** Submit the editor's own form with some fields changed. */
$submit = static function ( WC_Product $product, array $changes, ?Shopper $as = null ) use ( $merchant ): array {
	$as     ??= $merchant;
	$page     = $as->get( "/wp-admin/post.php?post={$product->get_id()}&action=edit" )['body'];
	$document = new DOMDocument();
	@$document->loadHTML( '<?xml encoding="utf-8">' . $page );
	$path   = new DOMXPath( $document );
	$fields = array();
	foreach ( $path->query( '//form[@id="post"]//input[@name] | //form[@id="post"]//textarea[@name] | //form[@id="post"]//select[@name]' ) as $field ) {
		$name = $field->getAttribute( 'name' );
		$type = $field->getAttribute( 'type' );
		if ( str_ends_with( $name, ']' ) || $field->hasAttribute( 'disabled' ) || in_array( $type, array( 'submit', 'button' ), true ) || ( in_array( $type, array( 'checkbox', 'radio' ), true ) && ! $field->hasAttribute( 'checked' ) ) ) {
			continue;
		}
		if ( 'select' === $field->nodeName ) {
			$option          = $path->query( './/option[@selected]', $field )->item( 0 ) ?? $path->query( './/option', $field )->item( 0 );
			$fields[ $name ] = $option ? $option->getAttribute( 'value' ) : '';
		} else {
			$fields[ $name ] = 'textarea' === $field->nodeName ? $field->textContent : $field->getAttribute( 'value' );
		}
	}
	return $as->post( '/wp-admin/post.php', array_filter( array_merge( $fields, array( 'save' => 'Update' ), $changes ), static fn( $value ) => null !== $value ) );
};
$answer = static fn( string $answer, WC_Product ...$items ): array => array( 'cwcc_tell_waiting_customers' => $answer, 'cwcc_waiting_items' => implode( ',', array_map( static fn( $item ) => $item->get_id(), $items ) ) );
$screen = '/wp-admin/admin.php?page=casoware-craftclock&tab=restock';
/** Items on the list, its text and its HTML. */
$asked = static function ( ?Shopper $as = null ) use ( $merchant, $screen ): array {
	$page = ( $as ?? $merchant )->get( $screen )['body'];
	return preg_match( '/name="items" value="([\d,]+)".*?<\/form>/s', $page, $match ) ? array( array_map( 'intval', explode( ',', $match[1] ) ), html_entity_decode( visible_text( $match[0] ), ENT_QUOTES ), $match[0] ) : array( array(), '', '' );
};
/** The number next to the menu entry, on another page. */
$menu  = static fn( ?Shopper $as = null ): int => preg_match( '/>CraftClock <span class="awaiting-mod count-(\d+)"/', ( $as ?? $merchant )->get( '/wp-admin/index.php' )['body'], $match ) ? (int) $match[1] : 0;
/** A nonce of the merchant, made with the cookie of the merchant's session. */
$nonce = static function ( string $action ) use ( $merchant ): string {
	$_COOKIE[ LOGGED_IN_COOKIE ] = ( fn() => $this->cookies[ LOGGED_IN_COOKIE ] )->call( $merchant );
	wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
	$nonce = wp_create_nonce( $action );
	wp_set_current_user( 0 );
	return $nonce;
};
$click = static function ( array $answers, string $items = '' ) use ( $merchant, $nonce ): array {
	return $merchant->post( '/wp-admin/admin-post.php', array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => $nonce( 'cwcc_answer_waiting_customers' ), 'answer' => $answers, 'items' => $items ) );
};
/** Requests at the same moment. */
$send = Closure::bind( static fn( array $requests ): array => self::send( $requests ), null, Shopper::class );
told();

/* ---- No plugin counts customers ---- */
$product = simple_product( array( 'manage_stock' => true, 'stock_quantity' => 0 ) );
$page    = $merchant->get( "/wp-admin/post.php?post={$product->get_id()}&action=edit" )['body'];
check( 'no integration: no script', array( false, true ), array( str_contains( $page, 'waiting-customers' ), str_contains( $page, 'id="_stock"' ) ) );
$submit( $product, array( '_stock' => '3' ) );
check( 'no integration: nothing asked', array( array(), array( 3, 0 ) ), array( $asked()[0], buckets( $product ) ) );

/* ---- Nobody waits ---- */
$product = $sold_out( 0 );
check( 'nobody waits: no script', false, str_contains( $merchant->get( "/wp-admin/post.php?post={$product->get_id()}&action=edit" )['body'], 'waiting-customers' ) );
$submit( $product, array( '_stock' => '3' ) );
check( 'nobody waits: nothing asked, nobody told', array( array(), array() ), array( $asked()[0], told() ) );

/* ---- Product form ---- */
$product = $sold_out();
$id      = $product->get_id();
check( 'script for the item', true, str_contains( $merchant->get( "/wp-admin/post.php?post=$id&action=edit" )['body'], '"waiting":12' ) );
$submit( $product, array( 'post_title' => "$name 2" ) );
check( 'unrelated save', array( array(), array(), "$name 2" ), array( $asked()[0], told(), reload_product( $product )->get_name() ) );
$submit( $product, array( '_stock' => '3' ) );
list( $items, $text ) = $asked();
check( 'form without an answer: asked after it', array( array( $id ), array() ), array( $items, told() ) );
check( 'the list: item, people, what it offers', 1, preg_match( '/' . preg_quote( "$name 2", '/' ) . '\s+12\s+In stock: 3\s/', $text ) );
check( 'the menu', 1, $menu() );
check( 'the stock status changed', 'instock', reload_product( $product )->get_stock_status() );
$submit( $product, array( '_stock' => '4', '_original_stock' => '3' ) + $answer( 'no', $product ) );
check( 'more units, no: nobody told, the question before is answered', array( array(), array(), array( 4, 0 ) ), array( $asked()[0], told(), buckets( $product ) ) );
$submit( $product, array() );
check( 'nothing changed: not asked', array( array(), array() ), array( $asked()[0], told() ) );
$submit( $product, array( '_stock' => '5', '_original_stock' => '4' ) );
check( 'more units after a no: asked again', array( array( $id ), array() ), array( $asked()[0], told() ) );
$submit( $product, array( '_stock' => '6', '_original_stock' => '5' ) + $answer( 'yes', $product ) );
check( 'more units, yes: told without a new stock status', array( array(), array( "$id action" ) ), array( $asked()[0], told() ) );
$submit( $product, array( '_stock' => '7', '_original_stock' => '6' ) );
check( 'nobody waits any more', array( array(), array() ), array( $asked()[0], told() ) );

$product = $sold_out();
$submit( $product, array( '_stock' => '3' ) + $answer( 'yes', $product ) );
check( 'sold out, yes: told once, with the stock status', array( array(), array( $product->get_id() . ' status' ) ), array( $asked()[0], told() ) );
$product = $sold_out();
$submit( $product, array( '_stock' => '3' ) + $answer( 'no', $product ) );
check( 'sold out, no', array( array(), array(), 'instock' ), array( $asked()[0], told(), reload_product( $product )->get_stock_status() ) );
$product = $sold_out();
$submit( $product, array( '_stock' => '3' ) + $answer( 'yes', $sold_out( 0 ) ) );
check( 'an answer about another item is none', array( array( $product->get_id() ), array() ), array( $asked()[0], told() ) );
$submit( $product, array( '_stock' => '0', '_original_stock' => '3' ) );
check( 'sold out again: the question is gone', array( array(), array() ), array( $asked()[0], told() ) );
$submit( $product, array( '_stock' => '0' ) + $answer( 'yes', $product ) );
check( 'yes for an item that is still sold out', array(), told() );

// Not public: nobody can buy it. Publishing it makes it available.
$product = $sold_out();
$submit( $product, array( '_stock' => '3', 'post_status' => 'draft' ) + $answer( 'yes', $product ) );
check( 'draft: nobody told, not even with a yes', array( array(), array(), 'draft' ), array( $asked()[0], told(), reload_product( $product )->get_status() ) );
$submit( $product, array( 'post_status' => 'publish', 'publish' => 'Publish', 'save' => null ) );
check( 'published: asked', array( array( $product->get_id() ), array(), 'publish' ), array( $asked()[0], told(), reload_product( $product )->get_status() ) );

/* ---- The list ---- */
check( 'list: not yet', 302, $click( array( $product->get_id() => 'no' ) )['status'] );
check( 'list: a no removes the question only', array( array(), 0, array() ), array( $asked()[0], $menu(), told() ) );
$submit( $product, array( '_stock' => '5', '_original_stock' => '3' ) );
$click( array( $product->get_id() => 'yes' ) );
check( 'list: yes', array( array(), array( $product->get_id() . ' action' ) ), array( $asked()[0], told() ) );
check( 'list: a click on an old page', array( 302, array() ), array( $click( array( $product->get_id() => 'yes' ) )['status'], told() ) );

$first  = $sold_out();
$second = $sold_out();
$third  = $sold_out();
foreach ( array( $first, $second, $third ) as $one ) {
	$submit( $one, array( '_stock' => '3' ) );
}
check( 'list: all of them', array( array( $first->get_id(), $second->get_id(), $third->get_id() ), 3 ), array( $asked()[0], $menu() ) );
// Another one sells out while the page is open.
$gone = reload_product( $second );
$gone->set_stock_quantity( 0 );
$gone->save();
$click( array( 'all' => 'yes' ), "{$first->get_id()},{$second->get_id()}" );
check( 'list: only what was on the page and can be bought', array( array( $third->get_id() ), array( $first->get_id() . ' action' ) ), array( $asked()[0], told() ) );

// People without rights, and without a nonce.
$login = 'editor' . wp_rand();
wp_insert_user( array( 'user_login' => $login, 'user_pass' => 'secret', 'user_email' => "$login@example.com", 'role' => 'author' ) );
$author = new Shopper();
$author->get( '/wp-login.php' );
$author->post( '/wp-login.php', array( 'log' => $login, 'pwd' => 'secret', 'testcookie' => 1 ) );
check( 'another user sees no question', array(), $asked( $author )[0] );
check( 'no nonce', array( 403, array() ), array( $merchant->post( '/wp-admin/admin-post.php', array( 'action' => 'cwcc_answer_waiting_customers', 'answer' => array( $third->get_id() => 'yes' ) ) )['status'], told() ) );
check( 'no rights', array( 403, array() ), array( $author->post( '/wp-admin/admin-post.php', array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => $nonce( 'cwcc_answer_waiting_customers' ), 'answer' => array( $third->get_id() => 'yes' ) ) )['status'], told() ) );
check( 'no login', array( array() ), array( ( new Shopper() )->post( '/wp-admin/admin-post.php', array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => $nonce( 'cwcc_answer_waiting_customers' ), 'answer' => array( $third->get_id() => 'yes' ) ) ) ? told() : null ) );

// The same click ten times at the same moment.
$old  = $asked()[2]; // Still open in another window.
$tabs = array_map( static fn() => array( $merchant->open_tab(), 'POST', '/wp-admin/admin-post.php', http_build_query( array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => $nonce( 'cwcc_answer_waiting_customers' ), 'answer' => array( $third->get_id() => 'yes' ) ) ), array() ), range( 1, 10 ) );
$send( $tabs );
check( 'ten clicks at once: told once', array( $third->get_id() . ' action' ), told() );
set_waiting( $third, 3 );
$click( array( 'all' => 'yes' ), (string) $third->get_id() );
check( 'an old page, and somebody else waits by now: not told without a new question', array( array(), true ), array( told(), str_contains( $old, "answer[{$third->get_id()}]" ) ) );

// Questions of a development version: one row for each user.
add_post_meta( $third->get_id(), '_cwcc_waiting_question', '1' );
add_post_meta( $third->get_id(), '_cwcc_waiting_question', '0' );
check( 'older questions: one entry', array( array( $third->get_id() ), 1 ), array( $asked()[0], $menu() ) );
$click( array( $third->get_id() => 'yes' ) );
check( 'older questions: one answer', array( array(), array( $third->get_id() . ' action' ) ), array( $asked()[0], told() ) );

/* ---- Routes without a question of their own ---- */
$product = $sold_out();
$quick   = array( 'action' => 'inline-save', 'post_type' => 'product', 'post_ID' => $product->get_id(), 'post_title' => 'Quick', 'post_name' => 'quick', '_status' => 'publish', 'mm' => '01', 'jj' => '01', 'aa' => '2026', 'hh' => '00', 'mn' => '00', 'ss' => '00', 'screen' => 'edit-product', 'post_view' => 'list', 'woocommerce_quick_edit' => 1, '_manage_stock' => 'yes', '_stock' => '4', '_regular_price' => '10', '_inline_edit' => $nonce( 'inlineeditnonce' ), 'woocommerce_quick_edit_nonce' => $nonce( 'woocommerce_quick_edit_nonce' ) );
$merchant->post( '/wp-admin/admin-ajax.php', $quick );
check( 'quick edit: asked', array( array( $product->get_id() ), array(), array( 4, 0 ) ), array( $asked()[0], told(), buckets( $product ) ) );
$click( array( $product->get_id() => 'no' ) );
$products = array( $product, $sold_out() );
$bulk     = array( 'post_type' => 'product', 'action' => 'edit', 'bulk_edit' => 'Update', 'post' => array_map( static fn( $one ) => $one->get_id(), $products ), '_status' => -1, 'woocommerce_bulk_edit' => 1, 'change_stock' => 2, '_stock' => '2', '_wpnonce' => $nonce( 'bulk-posts' ), 'woocommerce_quick_edit_nonce' => $nonce( 'woocommerce_quick_edit_nonce' ) );
$merchant->get( '/wp-admin/edit.php?' . http_build_query( $bulk ) );
check( 'bulk edit: asked, also with units before', array( array( $products[0]->get_id(), $products[1]->get_id() ), array(), array( 6, 0 ) ), array( $asked()[0], told(), buckets( $product ) ) );
$click( array( 'all' => 'no' ), implode( ',', $asked()[0] ) );
check( 'no for all', array( array(), array() ), array( $asked()[0], told() ) );

list( $parent, $all ) = $variations();
$merchant->post( '/wp-admin/admin-ajax.php', array( 'action' => 'woocommerce_bulk_edit_variations', 'security' => $nonce( 'bulk-edit-variations' ), 'product_id' => $parent->get_id(), 'product_type' => 'variable', 'bulk_action' => 'variable_stock', 'data' => array( 'value' => '2' ) ) );
check( 'variation bulk action: asked', array( array_map( static fn( $one ) => $one->get_id(), $all ), array() ), array( $asked()[0], told() ) );
$refresh = $merchant->post( '/wp-admin/admin-ajax.php', array( 'action' => 'cwcc_waiting_customers', 'security' => $nonce( 'cwcc_waiting_customers' ), 'product_id' => $parent->get_id() ) );
$refresh = json_decode( $refresh['body'], true )['data'] ?? array();
check( 'the page of the editor hears of it', array( 3, 2 ), array( count( $refresh ), $refresh[ $all[0]->get_id() ]['ready'] ?? null ) );
$click( array( 'all' => 'yes' ), implode( ',', $asked()[0] ) );
check( 'yes for all', array_map( static fn( $one ) => $one->get_id() . ' action', $all ), told() );

// The variation panels save by themselves.
list( $parent, $all ) = $variations();
$panel                = static fn( WC_Product $one, int $stock ): array => array( 'action' => 'woocommerce_save_variations', 'security' => $nonce( 'save-variations' ), 'product_id' => $parent->get_id(), 'product-type' => 'variable', 'variable_post_id' => array( $one->get_id() ), 'variable_enabled' => array( 'on' ), 'variable_regular_price' => array( '10' ), 'variable_manage_stock' => array( 'on' ), 'variable_stock' => array( $stock ), 'variable_original_stock' => array( 0 ), 'variable_backorders' => array( 'no' ) );
$merchant->post( '/wp-admin/admin-ajax.php', $panel( $all[0], 3 ) );
$merchant->post( '/wp-admin/admin-ajax.php', $panel( $all[1], 3 ) + $answer( 'no', $all[1] ) );
$merchant->post( '/wp-admin/admin-ajax.php', $panel( $all[2], 3 ) + $answer( 'yes', $all[2] ) );
check( 'panels: no answer, no, yes', array( array( $all[0]->get_id() ), array( $all[2]->get_id() . ' status' ) ), array( $asked()[0], told() ) );
// "Update" saves changed panels first and then the product, both with the answer.
set_waiting( $all[2], 5 );
$submit( $parent, array( 'product-type' => 'variable' ) + $answer( 'yes', $all[2] ) );
check( 'the product after its panels: not told again', array(), told() );
$click( array( 'all' => 'no' ), implode( ',', $asked()[0] ) );

// Units of the whole product, shared by its variations.
list( $parent, $all ) = variable_product( array( 'name' => 'Shared', 'manage_stock' => true, 'stock_quantity' => 0 ) );
set_waiting( $all[1], 4 );
$submit( $parent, array( '_stock' => '9', 'product-type' => 'variable' ) );
check( 'stock of the product: asked about the variation', array( array( $all[1]->get_id() ), array() ), array( $asked()[0], told() ) );
$click( array( 'all' => 'no' ), implode( ',', $asked()[0] ) );
$submit( $parent, array( '_stock' => '10', '_original_stock' => '9', 'product-type' => 'variable' ) + $answer( 'yes', $all[1] ) );
check( 'stock of the product: yes', array( $all[1]->get_id() . ' action' ), told() );

// CSV import.
$product = $sold_out();
$file    = wp_upload_dir()['basedir'] . '/waiting-' . wp_rand() . '.csv';
file_put_contents( $file, "ID,Stock\n{$product->get_id()},8\n" );
$import = $merchant->post( '/wp-admin/admin-ajax.php', array( 'action' => 'woocommerce_do_ajax_product_import', 'security' => $nonce( 'wc-product-import' ), 'position' => 0, 'mapping' => array( 'from' => array( 'ID', 'Stock' ), 'to' => array( 'id', 'stock_quantity' ) ), 'file' => $file, 'update_existing' => 1, 'delimiter' => ',' ) );
unlink( $file );
check( 'CSV import: asked', array( array( $product->get_id() ), array(), array( 8, 0 ) ), array( $asked()[0], told(), buckets( $product ) ) );
$click( array( $product->get_id() => 'no' ) );

// WooCommerce's own admin pages save products over REST, with the login of the browser.
$product = $sold_out();
$merchant->post( "/wp-json/wc/v3/products/{$product->get_id()}?_wpnonce=" . $nonce( 'wp_rest' ), array( 'stock_quantity' => 4 ) );
check( 'admin page over REST: asked', array( array( $product->get_id() ), array(), array( 4, 0 ) ), array( $asked()[0], told(), buckets( $product ) ) );
$click( array( $product->get_id() => 'no' ) );

// So does anybody who signs in without a WooCommerce API key, for example with a phone app.
$app = WP_Application_Passwords::create_new_application_password( get_user_by( 'login', 'admin' )->ID, array( 'name' => 'Phone ' . wp_rand() ) )[0];
foreach ( array( 'left out' => null, 'false' => false, 'true' => true ) as $name => $value ) {
	$product = $sold_out();
	$done    = rest_api( "admin:$app", 'PUT', "products/{$product->get_id()}", array( 'stock_quantity' => 4 ) + ( null === $value ? array() : array( 'casoware_craftclock' => array( 'tell_waiting_customers' => $value ) ) ) );
	check( "phone app, $name", array( 200, null === $value ? array( $product->get_id() ) : array(), $value ? array( $product->get_id() . ' status' ) : array() ), array( $done['status'], $asked()[0], told() ) );
	$click( array( $product->get_id() => 'no' ) );
}

// A copy of a product does not take the question with it.
$product = $sold_out();
$submit( $product, array( '_stock' => '3' ) );
require_once WC_ABSPATH . 'includes/admin/class-wc-admin-duplicate-product.php';
$copy = ( new WC_Admin_Duplicate_Product() )->product_duplicate( reload_product( $product ) );
check( 'copy of a product', array( 1, array() ), array( count( get_post_meta( $product->get_id(), '_cwcc_waiting_question' ) ), get_post_meta( $copy->get_id(), '_cwcc_waiting_question' ) ) );
$click( array( $product->get_id() => 'no' ) );

/* ---- Orders that return units, and what runs without a merchant ---- */
/** An order that took the last two units, for which six people wait since then. */
$sold = static function () use ( $sold_out ): array {
	$product = $sold_out( 0 );
	wc_update_product_stock( $product, 2 );
	$order = create_order( array( array( reload_product( $product ), 2 ) ) );
	set_waiting( $product, 6 );
	told();
	return array( $product, $order );
};
$refund = static fn( WC_Order $order, array $answer = array() ): array => $merchant->post( '/wp-admin/admin-ajax.php', $answer + array( 'action' => 'woocommerce_refund_line_items', 'security' => $nonce( 'order-item' ), 'order_id' => $order->get_id(), 'refund_amount' => '20', 'refunded_amount' => '0', 'line_item_qtys' => wp_json_encode( array( current( $order->get_items() )->get_id() => 2 ) ), 'line_item_totals' => wp_json_encode( array( current( $order->get_items() )->get_id() => 20 ) ), 'line_item_tax_totals' => '{}', 'api_refund' => 'false', 'restock_refunded_items' => 'true' ) );
$cancel = static fn( WC_Order $order, array $answer = array() ): array => $merchant->post( "/wp-admin/admin.php?page=wc-orders&action=edit&id={$order->get_id()}", $answer + array( 'action' => 'edit_order', '_wpnonce' => $nonce( "update-order_{$order->get_id()}" ), 'woocommerce_meta_nonce' => $nonce( 'woocommerce_save_data' ), 'post_ID' => $order->get_id(), '_payment_method' => '', 'order_status' => 'wc-cancelled', 'customer_user' => '0', 'order_date' => '2026-01-01', 'order_date_hour' => '10', 'order_date_minute' => '00', 'order_date_second' => '00' ) );
$ways   = array(
	'cancelled in the list'      => static fn( WC_Order $order ) => $merchant->get( '/wp-admin/admin-ajax.php?' . http_build_query( array( 'action' => 'woocommerce_mark_order_status', 'status' => 'cancelled', 'order_id' => $order->get_id(), '_wpnonce' => $nonce( 'woocommerce-mark-order-status' ) ) ) ),
	'cancelled by a bulk action' => static fn( WC_Order $order ) => $merchant->get( '/wp-admin/admin.php?' . http_build_query( array( 'page' => 'wc-orders', 'action' => 'mark_cancelled', 'id' => array( $order->get_id() ), '_wpnonce' => $nonce( 'bulk-orders' ) ) ) ),
	'cancelled with a phone app' => static fn( WC_Order $order ) => rest_api( "admin:$app", 'PUT', "orders/{$order->get_id()}", array( 'status' => 'cancelled' ) ),
	'cancelled by a job'         => static fn( WC_Order $order ) => $order->update_status( 'cancelled' ),
	'refunded'                   => $refund,
	'cancelled on its screen'    => $cancel,
);
foreach ( $ways as $how => $do ) {
	list( $product, $order ) = $sold();
	$do( $order );
	list( $items, $text ) = $asked();
	check( "order $how: held back, on the list with the order", array( array( 2, 0 ), array(), array( $product->get_id() ), true ), array( buckets( $product ), told(), $items, str_contains( $text, "Order #{$order->get_id()}" ) ) );
	$click( array( $product->get_id() => 'no' ) );
}
foreach ( array( 'refund' => $refund, 'cancel' => $cancel ) as $how => $do ) {
	foreach ( array( 'yes' => 1, 'no' => 0 ) as $value => $mails ) {
		list( $product, $order ) = $sold();
		$do( $order, $answer( $value, $product ) );
		check( "$how, $value: units back, not on the list", array( array( 2, 0 ), $mails, array() ), array( buckets( $product ), count( told() ), $asked()[0] ) );
	}
}
list( $product, $order ) = $sold();
$page = $merchant->get( "/wp-admin/admin.php?page=wc-orders&action=edit&id={$order->get_id()}" )['body'];
check( 'order screen: script with the line', true, str_contains( $page, '{"lines":{"' . current( $order->get_items() )->get_id() . '":[{"id":' . $product->get_id() . ',' ) );
wc_update_product_stock( reload_product( $product ), 1 );
check( 'order screen, item for sale: no script', false, str_contains( $merchant->get( "/wp-admin/admin.php?page=wc-orders&action=edit&id={$order->get_id()}" )['body'], 'cwccWaitingCustomers' ) );
$click( array( $product->get_id() => 'no' ) );
$product = $sold_out();
wc_update_product_stock( $product, 3 );
check( 'by other code: held back, on the list', array( array(), array( $product->get_id() ) ), array( told(), $asked()[0] ) );
wc_update_product_stock( $product, 0 );
check( 'sold out: not on the list, and no question is left', array( array(), 0, array() ), array( $asked()[0], $menu(), get_post_meta( $product->get_id(), '_cwcc_waiting_question' ) ) );

/* ---- The setting: send as the notifier does ---- */
set_settings( array( 'restock_emails' => 'send' ) );
$product = $sold_out();
check( 'send: no script', false, str_contains( $merchant->get( "/wp-admin/post.php?post={$product->get_id()}&action=edit" )['body'], 'cwccWaitingCustomers' ) );
$submit( $product, array( '_stock' => '3' ) );
check( 'send: told, no list', array( array( $product->get_id() . ' status' ), array() ), array( told(), $asked()[0] ) );
list( $product, $order ) = $sold();
$cancel( $order );
check( 'send: told after a cancelled order', array( $product->get_id() . ' status' ), told() );
$product = $sold_out();
rest_api( "admin:$app", 'PUT', "products/{$product->get_id()}", array( 'stock_quantity' => 4, 'casoware_craftclock' => array( 'tell_waiting_customers' => false ) ) );
check( 'send: an answer over REST counts', array( array(), array() ), array( told(), get_post_meta( $product->get_id(), '_cwcc_waiting_question' ) ) );
set_settings( array( 'restock_emails' => 'ask' ) );

/* ---- From backorder to in stock, without counts ---- */
foreach ( array( '' => array(), 'yes' => array( 'action' ), 'no' => array() ) as $value => $why ) {
	$product = simple_product( array( 'stock_status' => 'onbackorder' ) );
	set_waiting( $product, 3 );
	$submit( $product, array( '_stock_status' => 'instock' ) + ( $value ? $answer( $value, $product ) : array() ) );
	check( "backorder to in stock, answer '$value'", array( $value ? array() : array( $product->get_id() ), count( $why ) ), array( $asked()[0], count( told() ) ) );
	$click( array( $product->get_id() => 'no' ) );
}

/* ---- WooCommerce refuses the change, because the item was sold since the page was opened ---- */
$product = $sold_out();
wc_update_product_stock( $product, 3 );
set_waiting( $product, 6 );
told();
$click( array( $product->get_id() => 'no' ) );
$submit( $product, array( '_stock' => '9', '_original_stock' => '5' ) + $answer( 'yes', $product ) );
$text = visible_text( $merchant->get( "/wp-admin/post.php?post={$product->get_id()}&action=edit" )['body'] );
check( 'refused: nobody told, and the merchant hears it', array( array( 3, 0 ), array(), true ), array( buckets( $product ), told(), str_contains( html_entity_decode( $text, ENT_QUOTES ), "nobody was told about: " . html_entity_decode( $product->get_name(), ENT_QUOTES ) . '.' ) ) );
list( $parent, $all ) = $variations( 3 );
$fields = array_merge( $panel( $all[1], 9 ), array( 'product_id' => $parent->get_id(), 'variable_original_stock' => array( 7 ), 'attribute_length' => array( '2 m' ) ), $answer( 'yes', $all[1] ) );
$text   = visible_text( $merchant->post( '/wp-admin/admin-ajax.php', $fields )['body'] );
check( 'refused in a panel', array( 3, array(), true ), array( reload_product( $all[1] )->get_stock_quantity(), told(), str_contains( $text, 'nobody was told about: Rope - 2 m.' ) ) );

/* ---- A scheduled product goes live ---- */
$product = $sold_out();
$submit( $product, array( '_stock' => '4', 'aa' => '2030' ) + $answer( 'yes', $product ) );
check( 'scheduled: nobody told, not on the list', array( 'future', array(), array(), 0 ), array( reload_product( $product )->get_status(), told(), $asked()[0], $menu() ) );
WP_CLI::runcommand( "eval 'cwcc_test_waiting_customers(); wp_publish_post( {$product->get_id()} );'" );
wp_cache_flush();
check( 'live: on the list', array( 'publish', array(), array( $product->get_id() ) ), array( get_post_status( $product->get_id() ), told(), $asked()[0] ) );
$click( array( $product->get_id() => 'no' ) );

// With an API key: a yes counts. The message was held back when the units came, so without a yes the question is still open.
$key  = api_key( 'administrator' );
$soon = static function () use ( $sold_out, $merchant, $nonce ): WC_Product {
	$product = $sold_out();
	$merchant->post( "/wp-json/wc/v3/products/{$product->get_id()}?_wpnonce=" . $nonce( 'wp_rest' ), array( 'status' => 'future', 'date_created' => '2030-01-01T00:00:00', 'stock_quantity' => 4 ) );
	told();
	return $product;
};
foreach ( array( 'no answer' => array( null, 0, true ), 'false' => array( false, 0, true ), 'true' => array( true, 1, false ) ) as $which => list( $value, $mails, $is_asked ) ) {
	$product = $soon();
	rest_api( $key, 'PUT', "products/{$product->get_id()}", array( 'status' => 'publish', 'date_created' => '2026-01-01T00:00:00' ) + ( null === $value ? array() : array( 'casoware_craftclock' => array( 'tell_waiting_customers' => $value ) ) ) );
	wp_cache_flush();
	check( "published with an API key, $which", array( 'publish', $mails, $is_asked ), array( get_post_status( $product->get_id() ), count( told() ), (bool) $asked()[0] ) );
	$click( array( $product->get_id() => 'no' ) );
}
$product = $soon();
rest_api( "admin:$app", 'PUT', "products/{$product->get_id()}", array( 'status' => 'publish', 'date_created' => '2026-01-01T00:00:00', 'casoware_craftclock' => array( 'tell_waiting_customers' => false ) ) );
check( 'published with a phone app, false', array( array(), array() ), array( told(), $asked()[0] ) );

// By other code, while a merchant opens a page.
$product = $soon();
$file    = WPMU_PLUGIN_DIR . '/craftclock-publish-' . wp_rand() . '.php';
file_put_contents( $file, "<?php\nadd_action( 'admin_init', function () { if ( 'future' === get_post_status( {$product->get_id()} ) ) { wp_publish_post( {$product->get_id()} ); } } );" );
$merchant->get( '/wp-admin/index.php' );
unlink( $file );
wp_cache_flush();
check( 'published by other code on a page of a merchant: asked', array( 'publish', array(), array( $product->get_id() ) ), array( get_post_status( $product->get_id() ), told(), $asked()[0] ) );
$click( array( $product->get_id() => 'no' ) );

/* ---- Names tell variations apart ---- */
$attributes = array();
foreach ( array( 'Length', 'Color', 'Plug' ) as $one ) {
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( $one );
	$attribute->set_options( array( 'A', 'B' ) );
	$attribute->set_variation( true );
	$attributes[] = $attribute;
}
$cable = save_product( new WC_Product_Variable(), array( 'name' => 'Cable', 'attributes' => $attributes ) );
$plugs = array();
foreach ( array( array( 'A', 'A', 'B' ), array( 'A', 'B', '' ), array( '', '', '' ), array( '', '', '' ) ) as $values ) {
	$one = new WC_Product_Variation();
	$one->set_parent_id( $cable->get_id() );
	$one->set_attributes( array_combine( array( 'length', 'color', 'plug' ), $values ) );
	$plugs[] = save_product( $one, array( 'regular_price' => '10', 'manage_stock' => true, 'stock_quantity' => 0 ) );
	set_waiting( $one, 2 );
}
$editor = $merchant->get( "/wp-admin/post.php?post={$cable->get_id()}&action=edit" )['body'];
$rest   = "/wp-json/wc/v3/products/{$cable->get_id()}/variations/batch?_wpnonce=" . $nonce( 'wp_rest' );
$merchant->post( $rest, array( 'update' => array_map( static fn( $one ) => array( 'id' => $one->get_id(), 'stock_quantity' => 1 ), $plugs ) ) );
$text = $asked()[1];
$any  = 'Cable - Any Length, Any Color, Any Plug';
foreach ( array( 'Cable - A, A, B', 'Cable - A, B, Any Plug', "$any (#{$plugs[2]->get_id()})", "$any (#{$plugs[3]->get_id()})" ) as $label ) {
	check( "name: $label", array( true, true ), array( str_contains( $editor, "\"name\":\"$label\"" ), (bool) preg_match( '/' . preg_quote( $label, '/' ) . '\s+2\s+In stock: 1\s/', $text ) ) );
}
$click( array( 'all' => 'no' ), implode( ',', $asked()[0] ) );

/* ---- Two merchants ---- */
$login = 'manager' . wp_rand();
wp_insert_user( array( 'user_login' => $login, 'user_pass' => 'secret', 'user_email' => "$login@example.com", 'role' => 'shop_manager' ) );
$other = new Shopper();
$other->get( '/wp-login.php' );
$other->post( '/wp-login.php', array( 'log' => $login, 'pwd' => 'secret', 'testcookie' => 1 ) );
$product = $sold_out();
$submit( $product, array( '_stock' => '3' ) );
check( 'everybody who may edit products sees it', array( array( $product->get_id() ), array( $product->get_id() ), 1 ), array( $asked()[0], $asked( $other )[0], $menu( $other ) ) );
$click( array( $product->get_id() => 'no' ) );
check( 'one answer is enough', array( array(), array(), array() ), array( $asked()[0], $asked( $other )[0], told() ) );
$submit( $product, array( '_stock' => '7', '_original_stock' => '3' ) );
$forms = array_map(
	static fn( Shopper $who ): array => array( $who, 'POST', '/wp-admin/admin-post.php', http_build_query( array( 'action' => 'cwcc_answer_waiting_customers', '_wpnonce' => preg_match( '/name="_wpnonce" value="(\w+)"/', $asked( $who )[2], $match ) ? $match[1] : '', 'answer' => array( $product->get_id() => 'yes' ) ) ), array() ),
	array( $merchant, $other )
);
$send( $forms );
check( 'both say yes at once: told once', array( array( $product->get_id() . ' action' ), array(), array() ), array( told(), $asked()[0], $asked( $other )[0] ) );

/* ---- Repair at activation: nobody is told, and the question is on the list ---- */
if ( supports_modes() ) {
	$product = $sold_out();
	Stock::set_availability( $product, 'buckets', 5 );
	$product->save();
	told();
	set_waiting( $product, 9 );
	// Another plugin wrote the counts while this one was off.
	update_post_meta( $product->get_id(), '_stock_status', 'outofstock' );
	wc_update_product_lookup_tables_column( 'stock_status' );
	wp_cache_flush();
	repair_all();
	check( 'repair: made available, nobody told', array( 'instock', array() ), array( reload_product( $product )->get_stock_status(), told() ) );
	check( 'repair: on the list, made to order', array( array( $product->get_id() ), true ), array( $asked()[0], str_contains( $asked()[1], 'Made to order: 5' ) ) );
	$click( array( $product->get_id() => 'no' ) );
}
