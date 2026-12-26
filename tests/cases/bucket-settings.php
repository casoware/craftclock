<?php
/**
 * The settings for items with a mode.
 */

defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Settings;

$clean = Settings::sanitize_settings( array() );
check( 'defaults', array( '{in_stock_value}', '{made_to_order_label}{lead_time_suffix}', 'Only {ready_quantity} available to ship immediately', 'made_to_order' ), array( $clean['ready_text'], $clean['made_to_order_text'], $clean['limited_text'], $clean['restock_made_to_order_to'] ) );
$clean = Settings::sanitize_settings( array( 'ready_text' => '', 'mixed_text' => "One\n<i>Two</i>", 'switched_text' => '', 'made_to_order_text' => '<b>Soon</b>', 'restock_made_to_order_to' => 'nowhere' ) );
check( 'sanitized', array( '', "One\nTwo", '', 'Soon', 'made_to_order' ), array( $clean['ready_text'], $clean['mixed_text'], $clean['switched_text'], $clean['made_to_order_text'], $clean['restock_made_to_order_to'] ) );
check( 'other choice', 'ready', Settings::sanitize_settings( array( 'restock_made_to_order_to' => 'ready' ) )['restock_made_to_order_to'] );

wp_set_current_user( 1 );
$_GET['tab'] = 'availability';
$screen = capture( array( Settings::class, 'render_settings_page' ) );
foreach ( array( 'ready_text', 'made_to_order_text', 'limited_text', 'switched_text', 'mixed_text', 'restock_made_to_order_to' ) as $key ) {
	check( "field $key", true, str_contains( $screen, "name=\"cwcc_settings[$key]\"" ) );
}
