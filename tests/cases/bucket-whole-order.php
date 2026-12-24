<?php
/**
 * An order ships as a whole: what makes it a made-to-order one, and that all its items that can be made switch then, not
 * only one of them. The units on the shelf stay for shoppers who buy only those.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Stock;

$made_only = simple_product( array( 'name' => 'Made only' ) );
Stock::set_availability( $made_only, 'made_to_order', null );
$made_only->save();
$tagged = simple_product( array( 'name' => 'Tagged', 'tagged' => true ) );

/** What the cart says under each line, by name: "In Stock", or the note of a made-to-order line, or "Made to Order". */
$shown = static function ( Shopper $shopper ): array {
	$lines = array();
	foreach ( $shopper->cart()['items'] as $item ) {
		$data                       = array_column( $item['item_data'], 'value', 'key' );
		$lines[ $item['name'] ][] = isset( $data['Made to Order'] ) ? ( $data['Note'] ?? 'Made to Order' ) : ( $data['Availability'] ?? '' );
	}
	return $lines;
};
$switched = 'Made to order because this order contains other made-to-order items';

foreach ( array( 'classic', 'blocks' ) as $path ) {
	foreach ( array( 'made-to-order item', 'tagged item', 'more than is ready', 'two lines of one item' ) as $trigger ) {
		$cable = bucket_product( 2, 5, array( 'name' => 'Patch Cable' ) );
		$table = bucket_product( 3, 4, array( 'name' => 'Oak Side Table' ) );
		$shelf = bucket_product( 4, 0, array( 'name' => 'Ceramic Mug' ) );
		$other = bucket_product( 3, 6, array( 'name' => 'Trigger' ) );
		$ready = simple_product( array( 'name' => 'Ready only', 'manage_stock' => true, 'stock_quantity' => 5 ) );
		Stock::set_availability( $ready, 'ready', null );
		$ready->save();

		$shopper = new Shopper();
		$add     = static fn( WC_Product $product, int $quantity ) => 'classic' === $path ? $shopper->classic_add( $product, $quantity ) : $shopper->add( $product, $quantity );
		$pull    = static function () use ( $trigger, $add, $shopper, $made_only, $tagged, $other ): void {
			if ( 'made-to-order item' === $trigger ) {
				$add( $made_only, 1 );
			} elseif ( 'tagged item' === $trigger ) {
				$add( $tagged, 1 );
			} elseif ( 'more than is ready' === $trigger ) {
				$add( $other, 4 );
			} else {
				$add( $other, 2 );
				$shopper->get( '/?add-to-cart=' . $other->get_id() . '&quantity=2&engraving=Sam' );
			}
		};
		$names   = array( 'made-to-order item' => 'Made only', 'tagged item' => 'Tagged' );
		$name    = $names[ $trigger ] ?? 'Trigger';
		$note    = isset( $names[ $trigger ] ) ? 'Made to Order' : 'Only 3 available to ship immediately';
		$lines   = 'two lines of one item' === $trigger ? 2 : 1;

		$add( $cable, 1 );
		$add( $table, 3 );
		$add( $shelf, 1 );
		$add( $ready, 1 );
		$all_ready = array( 'Patch Cable' => array( 'In Stock' ), 'Oak Side Table' => array( 'In Stock' ), 'Ceramic Mug' => array( 'In Stock' ), 'Ready only' => array( 'In Stock' ) );
		check( "$path: ready without it", $all_ready, $shown( $shopper ) );

		$pull();
		$want = array( 'Patch Cable' => array( $switched ), 'Oak Side Table' => array( $switched ), 'Ceramic Mug' => array( 'In Stock' ), 'Ready only' => array( 'In Stock' ), $name => array_fill( 0, $lines, $note ) );
		check( "$path, $trigger: every item that can be made switches", $want, $shown( $shopper ) );

		foreach ( $shopper->cart()['items'] as $item ) {
			$name === $item['name'] && $shopper->remove( $item['key'] );
		}
		check( "$path, $trigger: removed, and all switch back", $all_ready, $shown( $shopper ) );

		$pull();
		$shopper->cart(); // What the checkout page shows now.
		$order = Shopper::order_from( 'classic' === $path ? $shopper->classic_checkout() : $shopper->checkout() );
		$told  = array();
		foreach ( $order ? line_meta( $order ) : array() as $i => $meta ) {
			$told[ array_values( $order->get_items() )[ $i ]->get_name() ][] = $meta['Availability'];
		}
		check( "$path, $trigger: on the order", array( 'Patch Cable' => array( 'Made to Order' ), 'Oak Side Table' => array( 'Made to Order' ), 'Ceramic Mug' => array( 'In Stock' ), 'Ready only' => array( 'In Stock' ), $name => array_fill( 0, $lines, 'Made to Order' ) ), $told );
		$stock = static fn(): array => array( buckets( $cable ), buckets( $table ), buckets( $shelf ), buckets( $other ), reload_product( $ready )->get_stock_quantity() );
		check( "$path, $trigger: the shelf keeps its units", array( array( 2, 4 ), array( 3, 1 ), array( 3, 0 ), isset( $names[ $trigger ] ) ? array( 3, 6 ) : array( 3, 2 ), 4 ), $stock() );
		$order?->update_status( 'cancelled' );
		check( "$path, $trigger: cancelled", array( array( 2, 5 ), array( 3, 4 ), array( 4, 0 ), array( 3, 6 ), 5 ), $stock() );
	}
}
