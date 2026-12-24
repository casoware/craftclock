<?php
/**
 * Test store only: outgoing mail is written to files instead of being sent.
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_wp_mail',
	static function ( $sent, array $mail ): bool {
		$dir = WP_CONTENT_DIR . '/uploads/test-mail';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . hrtime( true ) . '-' . wp_generate_password( 6, false ) . '.json', wp_json_encode( $mail ) );
		return true;
	},
	10,
	2
);
