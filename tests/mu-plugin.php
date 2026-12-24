<?php
/**
 * Test store only: outgoing mail is written to files instead of being sent, and items can have an extra option.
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

// "engraving" with an item makes a cart line of its own, as plugins for extra options do.
add_filter(
	'woocommerce_add_cart_item_data',
	static fn( array $data ): array => isset( $_REQUEST['engraving'] ) ? $data + array( 'engraving' => sanitize_text_field( wp_unslash( $_REQUEST['engraving'] ) ) ) : $data
);
