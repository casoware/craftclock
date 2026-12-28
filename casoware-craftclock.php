<?php
/**
 * Plugin Name: Casoware CraftClock
 * Plugin URI: https://github.com/casoware/craftclock
 * Description: Made-to-order lead times for WooCommerce
 * x-release-please-start-version
 * Version: 1.1.0
 * x-release-please-end
 * Author: casoware
 * Author URI: https://github.com/casoware
 * Requires at least: 7.0
 * Requires Plugins: woocommerce
 * Requires PHP: 8.3
 * WC requires at least: 11.3.1
 * Update URI: https://github.com/casoware/craftclock
 * Text Domain: casoware-craftclock
 * License: MIT
 * License URI: https://opensource.org/license/mit
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

define( 'CWCC_VERSION', '1.1.0' ); // x-release-please-version
define( 'CWCC_FILE', __FILE__ );
define( 'CWCC_PATH', plugin_dir_path( __FILE__ ) );
define( 'CWCC_URL', plugin_dir_url( __FILE__ ) );

// Casoware\CraftClock\Some_Class is in includes/class-some-class.php.
spl_autoload_register(
	static function ( string $class_name ): void {
		if ( 0 !== strpos( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$name = substr( $class_name, strlen( __NAMESPACE__ ) + 1 );
		$file = CWCC_PATH . 'includes/class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( CWCC_FILE, array( Stock::class, 'repair_later' ) );

Settings::init();
Stock::init();
Order_Stock::init();
Product_Page::init();
Availability_Banner::init();
Plugin::init();
Admin::init();
Rest::init();
Adjustments::init();
Waiting_Customers::init();
Back_In_Stock_Notifier::init(); // Does nothing unless that plugin is active.

Updater::init(); // GITHUB UPDATER: a WordPress.org build leaves out this line, includes/class-updater.php and the Update URI header.

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CWCC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CWCC_FILE, true );
		}
	}
);
