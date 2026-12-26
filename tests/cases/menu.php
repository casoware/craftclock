<?php
/** The entry in the Casoware menu, for a shop manager, alone and with another plugin that uses the same menu. */
defined( 'ABSPATH' ) || exit;

$login = 'manager-' . wp_rand();
wp_insert_user( array( 'user_login' => $login, 'user_pass' => $login, 'role' => 'shop_manager' ) );
$manager = Shopper::admin( $login, $login );

$screen = '/wp-admin/admin.php?page=casoware-craftclock';
foreach ( array(
	'alone'                         => array( '', array( 'CraftClock' ) ),
	'other plugin adds the menu'    => array( 'first', array( 'CraftClock', 'Other' ) ),
	'other plugin comes afterwards' => array( 'last', array( 'CraftClock', 'Other' ) ),
) as $name => list( $other, $entries ) ) {
	update_option( 'cwcc_test_other_menu', $other );
	$page = $manager->get( $screen );
	$html = new DOMDocument();
	$html->loadHTML( $page['body'], LIBXML_NOERROR );
	$xpath = new DOMXPath( $html );
	$texts = static fn( string $query ): array => array_map( static fn( DOMNode $node ): string => trim( $node->textContent ), iterator_to_array( $xpath->query( $query ) ) );

	check( "$name: the screen", array( 200, array( 'Casoware CraftClock' ) ), array( $page['status'], $texts( '//div[@id="wpbody-content"]//h1' ) ) );
	check( "$name: one menu, open", 1, $xpath->query( '//ul[@id="adminmenu"]/li[contains(@class, "wp-has-current-submenu")][a[.//div[contains(@class, "wp-menu-name")][normalize-space() = "Casoware"]]]' )->length );
	check( "$name: no second menu", 1, count( preg_grep( '/^Casoware$/', $texts( '//ul[@id="adminmenu"]/li/a//div[contains(@class, "wp-menu-name")]' ) ) ) );
	$menu   = '//ul[@id="adminmenu"]/li[a//div[normalize-space() = "Casoware"]]';
	$listed = $texts( "$menu/ul/li[not(contains(@class, 'wp-submenu-head'))]/a" );
	sort( $listed );
	check( "$name: entries", $entries, $listed );
	check( "$name: this one is current", array( 'CraftClock' ), $texts( "$menu/ul/li[contains(@class, 'current')]/a" ) );
	$first = $xpath->query( "$menu/ul/li[not(contains(@class, 'wp-submenu-head'))]/a" )->item( 0 );
	check( "$name: the menu opens its first entry", $first->getAttribute( 'href' ), $xpath->query( "$menu/a" )->item( 0 )->getAttribute( 'href' ) );
	$below = $xpath->query( "$menu/following-sibling::li[not(contains(@class, 'wp-menu-separator'))]" )->item( 0 );
	check( "$name: above WooCommerce", true, str_contains( $below->getAttribute( 'class' ), 'toplevel_page_woocommerce' ) );
	check( "$name: not below WooCommerce", 0, $xpath->query( './/a[contains(@href, "casoware-craftclock")]', $below )->length );
}

$customer = 'customer-' . wp_rand();
wp_insert_user( array( 'user_login' => $customer, 'user_pass' => $customer, 'role' => 'editor' ) );
$editor = Shopper::admin( $customer, $customer );
$page   = $editor->get( $screen );
check( 'not for an editor', array( 403, false ), array( $page['status'], str_contains( $page['body'], 'Production lead time' ) ) );

// The menu itself is open to everybody, its entries are not.
update_option( 'cwcc_test_other_menu', 'open' );
$has_menu = static fn( Shopper $user ): array => array( str_contains( $body = $user->get( '/wp-admin/profile.php' )['body'], 'id="adminmenu"' ), str_contains( $body, '>Casoware<' ) );
check( 'no menu for a user without entries', array( true, false ), $has_menu( $editor ) );
check( 'the menu for a user with entries', array( true, true ), $has_menu( $manager ) );
delete_option( 'cwcc_test_other_menu' );

// The guard on its own, also when several plugins run it.
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user( get_user_by( 'login', $login )->ID );
foreach ( array( 'without an entry' => false, 'with an entry' => true ) as $name => $has_entry ) {
	$GLOBALS['menu']    = array();
	$GLOBALS['submenu'] = array();
	add_menu_page( 'Other menu', 'Other menu', 'read', 'other-menu' );
	add_menu_page( 'Casoware', 'Casoware', 'read', 'casoware' );
	add_submenu_page( 'casoware', 'Closed', 'Closed', 'manage_options', 'casoware-closed' );
	if ( $has_entry ) {
		add_submenu_page( 'casoware', 'Open', 'Open', 'manage_woocommerce', 'casoware-open' );
	}
	foreach ( array( 'once', 'twice' ) as $times ) {
		Casoware\CraftClock\Settings::remove_empty_menu();
		check( "$name, $times", $has_entry ? array( 'other-menu', 'casoware' ) : array( 'other-menu' ), array_values( array_column( $GLOBALS['menu'], 2 ) ) );
	}
}
