<?php
/**
 * Variation that uses stock buckets.
 *
 * @package Casoware\CraftClock
 */

namespace Casoware\CraftClock;

defined( 'ABSPATH' ) || exit;

/** WooCommerce has no filter for has_enough_stock(), which limits what can be added to the classic cart. */
final class Sellable_Variation extends \WC_Product_Variation {
	/** @param mixed $quantity Quantity to add. */
	public function has_enough_stock( $quantity ) {
		return parent::has_enough_stock( $quantity ) || Stock::covers( $this, $quantity );
	}
}
