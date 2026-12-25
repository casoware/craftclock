<?php
/**
 * The items of an order or a form are being changed by somebody else, or the database did not save a change. Nothing was
 * changed.
 *
 * WooCommerce's REST API and order screen turn its exceptions into an answer.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

final class Busy extends \WC_Data_Exception {
	public function __construct() {
		parent::__construct( 'casoware_craftclock_busy', __( 'These items are being changed right now. Please try again in a moment.', 'casoware-craftclock' ), 503 );
	}
}
