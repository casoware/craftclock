<?php
/**
 * Run one case: wp eval-file run-case.php <name>. Ends with "@@ <passed> <failed>", or "@@ skip" for a case that is
 * about another range of WooCommerce versions.
 */

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/helpers.php';

// Items have their own availability from a certain WooCommerce version on. These cases are about that, or about its absence.
// Older versions also sell the last units of any item twice by themselves, which is why they are too old.
if ( str_starts_with( $args[0], 'old-woocommerce' ) ? supports_modes() : preg_match( '/^(bucket-|admin-|rest-|last-units$)/', $args[0] ) && ! supports_modes() ) {
	echo "\n@@ skip\n";
	return;
}

( static function ( string $file ): void {
	$report = static function (): void {
		$results = test_results();
		echo "\n@@ {$results['passed']} {$results['failed']}\n";
	};

	// A case that stops the process early has not passed.
	$finished = false;
	register_shutdown_function(
		static function () use ( &$finished, $report ): void {
			if ( ! $finished ) {
				check( 'case ran to the end', true, false );
				$report();
				exit( 1 );
			}
		}
	);

	try {
		reset_store();
		require $file;
	} catch ( Throwable $error ) {
		check( 'no exception', '', get_class( $error ) . ': ' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine() );
	}

	$finished = true;
	$report();
	exit( test_results()['failed'] ? 1 : 0 );
} )( __DIR__ . '/cases/' . $args[0] . '.php' );
