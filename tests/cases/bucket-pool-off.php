<?php
/**
 * Products whose variations share one number of units that can be made, after the plugin was off. WooCommerce gave the
 * variations a stock status of its own then.
 */
defined( 'ABSPATH' ) || exit;

global $wpdb;
list( $some, $lengths ) = pool_product( 6, array( 'a' => null, 'b' => 0, 'c' => 2 ) );
list( $none, $others )  = pool_product( 0, array( 'a' => null, 'b' => 3 ) );
list( $fine )           = pool_product( -4, array( 'a' => null, 'b' => 1 ) );
$items                  = array( $some, ...array_values( $lengths ), $none, ...array_values( $others ), $fine );
$state                  = static fn(): array => array_map( static fn( WC_Product $item ): array => array( reload_product( $item )->get_stock_status(), get_post_meta( $item->get_id(), '_stock', true ), get_post_meta( $item->get_id(), '_manage_stock', true ) ), $items );
$before                 = $state();
check( 'before', array( 'instock', 'instock', 'instock', 'instock', 'instock', 'outofstock', 'instock', 'instock' ), array_column( $before, 0 ) );

$ids = static fn( WC_Product ...$list ): string => implode( ', ', array_map( static fn( $item ) => $item->get_id(), $list ) );
without_plugin( "foreach ( array( {$ids( $lengths['a'], $lengths['b'], $none, $others['a'], $some )} ) as \$id ) { wc_get_product( \$id )->save(); }" );
check( 'off: sold out for WooCommerce', array( 'outofstock', 'outofstock' ), array( $state()[2][0], $state()[4][0] ) );

$modified = static fn(): string => $wpdb->get_var( "SELECT MAX( post_modified_gmt ) FROM {$wpdb->posts} WHERE ID = {$fine->get_id()}" );
$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $fine->get_id() ) );
update_option( 'cwcc_supported', 'no' );
( new Shopper() )->get( '/' );
check( 'on: as before, and no number changed', $before, $state() );
check( 'a product that was right is not saved', '2020-01-01 00:00:00', $modified() );
