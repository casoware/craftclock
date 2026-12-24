<?php
/** Links of this plugin on the Plugins screen. */
defined( 'ABSPATH' ) || exit;

$links = apply_filters( 'plugin_row_meta', array( 'Version 1' ), plugin_basename( CWCC_FILE ), array(), 'active' );
check( 'documentation', 1, count( preg_grep( '~^<a href="https://casoware\.github\.io/craftclock/"[^>]*>Docs</a>$~', $links ) ) );
check( 'added to the others', array( 2, 'Version 1' ), array( count( $links ), $links[0] ) );
check( 'other plugins', array( 'Version 1' ), apply_filters( 'plugin_row_meta', array( 'Version 1' ), 'other/other.php', array(), 'active' ) );
$links = apply_filters( 'plugin_action_links_' . plugin_basename( CWCC_FILE ), array( 'Deactivate' ) );
check( 'settings', array( true, 'Deactivate' ), array( str_contains( $links[0], 'page=casoware-craftclock' ), $links[1] ) );
