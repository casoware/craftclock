<?php
/**
 * WooCommerce Cart/Checkout Blocks frontend integration.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

final class Blocks_Integration implements IntegrationInterface {
	/**
	 * Integration namespace.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'casoware-craftclock';
	}

	/**
	 * Register the assets used by the Cart and Checkout Blocks.
	 */
	public function initialize() {
		$script_path       = 'assets/js/blocks.js';
		$script_asset_path = CWCC_PATH . 'assets/js/blocks.asset.php';
		$script_asset      = file_exists( $script_asset_path )
			? require $script_asset_path
			: array(
				'dependencies' => array( 'wc-blocks-checkout', 'wp-data', 'wp-element', 'wp-plugins' ),
				'version'      => CWCC_VERSION,
			);

		wp_register_script(
			'cwcc-blocks',
			CWCC_URL . $script_path,
			$script_asset['dependencies'],
			$script_asset['version'],
			true
		);

		wp_enqueue_style(
			'cwcc-blocks',
			CWCC_URL . 'assets/css/blocks.css',
			array(),
			CWCC_VERSION
		);
	}

	/**
	 * Frontend script handles.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( 'cwcc-blocks' );
	}

	/**
	 * No editor-side rendering is required.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array();
	}

	/**
	 * Static script settings. Dynamic cart state comes through Store API extensions.
	 *
	 * @return array
	 */
	public function get_script_data() {
		return array();
	}
}
