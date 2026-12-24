<?php
/**
 * REST API requests with a real API key, over HTTP. Cases that need it: require_once dirname( __DIR__ ) . '/rest.php';
 */

defined( 'ABSPATH' ) || exit;

/**
 * Create an API key for a new user.
 *
 * @param string $role        User role.
 * @param string $permissions read, write or read_write.
 * @return string Credentials for rest_api().
 */
function api_key( string $role = 'shop_manager', string $permissions = 'read_write' ): string {
	global $wpdb;
	$key    = 'ck_' . wc_rand_hash();
	$secret = 'cs_' . wc_rand_hash();
	$login  = 'api-' . wp_generate_password( 10, false );
	$user   = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password(),
			'user_email' => "$login@example.com",
			'role'       => $role,
		)
	);
	$wpdb->insert(
		$wpdb->prefix . 'woocommerce_api_keys',
		array(
			'user_id'         => $user,
			'description'     => 'Test',
			'permissions'     => $permissions,
			'consumer_key'    => wc_api_hash( $key ),
			'consumer_secret' => $secret,
			'truncated_key'   => substr( $key, -7 ),
		)
	);
	return "$key:$secret";
}

/** Call a route below /wc/v3/, or a whole one that starts with a slash, without a login if $credentials is empty. Returns array{status: int, json: ?array}. */
function rest_api( string $credentials, string $method, string $route, ?array $data = null ): array {
	$response = wp_remote_request(
		home_url( '/wp-json' . ( str_starts_with( $route, '/' ) ? $route : "/wc/v3/$route" ) ),
		array(
			'method'  => $method,
			'timeout' => 60,
			'headers' => array(
				'Content-Type'      => 'application/json',
				'X-Forwarded-Proto' => 'https', // WooCommerce accepts keys in this header over HTTPS only.
			) + ( '' === $credentials ? array() : array( 'Authorization' => 'Basic ' . base64_encode( $credentials ) ) ),
			'body'    => null === $data ? null : wp_json_encode( $data ),
		)
	);
	if ( is_wp_error( $response ) ) {
		throw new RuntimeException( $response->get_error_message() );
	}
	return array(
		'status' => wp_remote_retrieve_response_code( $response ),
		'json'   => json_decode( wp_remote_retrieve_body( $response ), true ),
	);
}
