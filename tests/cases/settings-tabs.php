<?php
/** Each tab of the settings screen saves its own settings and none of the others, in a browser's way: the form as the page has it. */
defined( 'ABSPATH' ) || exit;

use Casoware\CraftClock\Settings;

$login = 'manager-' . wp_rand();
wp_insert_user( array( 'user_login' => $login, 'user_pass' => $login, 'role' => 'shop_manager' ) );
$manager = Shopper::admin( $login, $login );

/* Open a tab, change some fields (null clears a checkbox) and submit the form. Returns the page after it. */
$save = static function ( string $tab, array $changes ) use ( $manager ): array {
	$page = $manager->get( "/wp-admin/admin.php?page=casoware-craftclock&tab=$tab" );
	$html = new DOMDocument();
	$html->loadHTML( '<?xml encoding="utf-8"?>' . $page['body'], LIBXML_NOERROR );
	$xpath  = new DOMXPath( $html );
	$fields = array();
	foreach ( $xpath->query( '//form[@action="options.php"]//*[@name]' ) as $field ) {
		$type = $field->getAttribute( 'type' );
		if ( 'submit' === $type || ( in_array( $type, array( 'radio', 'checkbox' ), true ) && ! $field->hasAttribute( 'checked' ) ) ) {
			continue;
		}
		$fields[ $field->getAttribute( 'name' ) ] = match ( $field->nodeName ) {
			'textarea' => $field->textContent,
			'select'   => $xpath->query( './/option[@selected]', $field )->item( 0 )->getAttribute( 'value' ),
			default    => $field->getAttribute( 'value' ),
		};
	}
	foreach ( $changes as $name => $value ) {
		$fields[ "cwcc_settings$name" ] = $value;
	}
	$response = $manager->post( '/wp-admin/options.php', array_filter( $fields, static fn( $value ): bool => null !== $value ) );
	wp_cache_flush();
	return array( $response['status'], $response['headers']['location'] ?? '' );
};
$stored = static fn(): array => (array) get_option( 'cwcc_settings', array() );

// First save on a new store. WordPress sanitizes a new option twice.
delete_option( 'cwcc_settings' );
list( $status, $location ) = $save( 'general', array( '[lead_time]' => '4 Weeks' ) );
check( 'first save', array_replace( Settings::defaults(), array( 'lead_time' => '4 Weeks' ) ), $stored() );
check( 'back on the same tab', array( 302, true, true ), array( $status, str_contains( $location, 'tab=general' ), str_contains( $location, 'settings-updated=true' ) ) );

// Every setting differs from its default, so that nothing can come from there unnoticed.
$style = array( 'background_color' => '#111111', 'accent_color' => '#222222', 'text_color' => '#333333', 'accent_width' => 1, 'border_radius' => 2, 'padding_vertical' => 3, 'padding_horizontal' => 4, 'margin_top' => 5, 'margin_bottom' => 6, 'font_size' => 1.25, 'line_height' => 2.5 );
$all   = array(
	'tag_slug'                  => 'other-tag',
	'lead_time'                 => '9 Days',
	'made_to_order_label'       => 'Label',
	'show_in_stock'             => false,
	'availability_label'        => 'When',
	'in_stock_value'            => 'Here',
	'global_title'              => 'Global title',
	'global_text'               => "Global\ntext",
	'global_style'              => $style,
	'areas'                     => array(
		'cart'     => array( 'mode' => 'custom', 'style_mode' => 'global', 'title' => 'Cart title', 'text' => 'Cart text', 'style' => $style ),
		'checkout' => array( 'mode' => 'global', 'style_mode' => 'custom', 'title' => 'Kept title', 'text' => 'Kept text', 'style' => $style ),
		'order'    => array( 'mode' => 'disabled', 'style_mode' => 'custom', 'title' => 'Kept', 'text' => 'Kept', 'style' => $style ),
		'email'    => array( 'mode' => 'custom', 'style_mode' => 'custom', 'title' => 'Mail', 'text' => 'Mail', 'style' => $style ),
	),
	'admin_summary_enabled'     => false,
	'admin_summary_text'        => 'Summary',
	'ready_text'                => 'A',
	'made_to_order_text'        => 'B',
	'limited_text'              => 'C',
	'switched_text'             => 'D',
	'mixed_text'                => 'E',
	'restock_made_to_order_to'  => 'ready',
	'banner_in_stock_icon'      => 'F',
	'banner_in_stock_text'      => 'G',
	'banner_made_to_order_icon' => 'H',
	'banner_made_to_order_text' => 'I',
	'banner_lead_time_text'     => 'J',
	'banner_mixed_icon'         => 'K',
	'banner_mixed_text'         => 'L',
	'banner_out_of_stock_icon'  => 'M',
	'banner_out_of_stock_text'  => 'N',
	'banner_style_mode'         => 'global',
	'banner_style'              => $style,
	'hide_stock_line'           => false,
	'option_status'             => false,
	'restock_emails'            => 'send',
);
check( 'the list is complete', array(), array_diff_key( Settings::defaults(), $all ) );

update_option( 'cwcc_test_integration', 'yes' ); // The tab "restock" is there only with it.
foreach ( array(
	// Tab, changes in the form, what differs afterwards.
	'general, nothing changed'      => array( 'general', array(), array() ),
	'availability, nothing changed' => array( 'availability', array(), array() ),
	'product, nothing changed'      => array( 'product', array(), array() ),
	'notice, nothing changed'       => array( 'notice', array(), array() ),
	'placements, nothing changed'   => array( 'placements', array(), array() ),
	'restock, nothing changed'      => array( 'restock', array(), array() ),
	'restock'                       => array( 'restock', array( '[restock_emails]' => 'ask' ), array( 'restock_emails' => 'ask' ) ),
	'general'                       => array( 'general', array( '[lead_time]' => '3 Days', '[show_in_stock]' => '1' ), array( 'lead_time' => '3 Days', 'show_in_stock' => true ) ),
	'availability'                  => array( 'availability', array( '[ready_text]' => '' ), array( 'ready_text' => '' ) ),
	'product'                       => array( 'product', array( '[banner_mixed_text]' => '', '[banner_style_mode]' => 'custom', '[hide_stock_line]' => '1' ), array( 'banner_mixed_text' => '', 'banner_style_mode' => 'custom', 'hide_stock_line' => true ) ),
	'notice, number out of range'   => array( 'notice', array( '[global_style][border_radius]' => '99' ), array( 'global_style' => array( 'border_radius' => 50 ) + $style ) ),
	'placements'                    => array( 'placements', array( '[admin_summary_enabled]' => '1', '[areas][cart][mode]' => 'global' ), array( 'admin_summary_enabled' => true, 'areas' => array_replace( $all['areas'], array( 'cart' => array( 'mode' => 'global' ) + $all['areas']['cart'] ) ) ) ),
) as $name => list( $tab, $changes, $expected ) ) {
	update_option( 'cwcc_settings', $all );
	list( , $location ) = $save( $tab, $changes );
	check( $name, true, array_replace( $all, $expected ) == $stored() ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- The order of the keys does not matter.
	check( "$name: same tab", true, str_contains( $location, "tab=$tab" ) );
}

delete_option( 'cwcc_test_integration' );
check( 'no plugin that keeps customers: no tab', false, str_contains( $manager->get( '/wp-admin/admin.php?page=casoware-craftclock&tab=restock' )['body'], 'Restock emails' ) );
update_option( 'cwcc_settings', array( 'show_in_stock' => true ) + $all );
$save( 'general', array( '[show_in_stock]' => null ) );
check( 'a checkbox can be cleared', false, $stored()['show_in_stock'] );

// Saved before the product page had settings: they start with their defaults, and saving another tab keeps those.
update_option( 'cwcc_settings', array_filter( $all, static fn( string $key ): bool => ! preg_match( '/^(banner_|hide_stock_line|option_status)/', $key ), ARRAY_FILTER_USE_KEY ) );
$save( 'general', array() );
check( 'older settings', array( '🚚', 5, true, true ), array( $stored()['banner_in_stock_icon'], $stored()['banner_style']['padding_vertical'], $stored()['hide_stock_line'], $stored()['option_status'] ) );

// From code, without a tab: the whole option, as before there were tabs.
$whole = Settings::sanitize_settings( array( 'lead_time' => '5 Days' ) );
check( 'without a tab', array( '5 Days', false, 'made-to-order' ), array( $whole['lead_time'], $whole['show_in_stock'], $whole['tag_slug'] ) );
check( 'nothing is left of the tab', false, array_key_exists( 'tab', Settings::sanitize_settings( array( 'tab' => 'general' ) ) ) );
