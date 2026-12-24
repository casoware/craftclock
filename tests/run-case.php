<?php
/**
 * Run one case: wp eval-file run-case.php <name>. Ends with "@@ <passed> <failed>".
 */

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/helpers.php';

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
