<?php
/**
 * The test store is what the other cases expect.
 */

defined( 'ABSPATH' ) || exit;

check( 'PHP is at least 8.3', true, version_compare( PHP_VERSION, '8.3', '>=' ) );
check( 'WooCommerce version', getenv( 'WC_VERSION' ), WC_VERSION );
check( 'HPOS is on', true, Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
check( 'stock management is on', 'yes', get_option( 'woocommerce_manage_stock' ) );
check( 'the checkout page uses the block', true, has_block( 'woocommerce/checkout', wc_get_page_id( 'checkout' ) ) );
check( 'the cart page uses the block', true, has_block( 'woocommerce/cart', wc_get_page_id( 'cart' ) ) );
check( 'plugin is active', true, is_plugin_active( 'casoware-craftclock/casoware-craftclock.php' ) );

wp_mail( 'someone@example.com', 'Hello', 'Body' );
check( 'mail is captured', array( 'Hello' ), array_column( mails(), 'subject' ) );
