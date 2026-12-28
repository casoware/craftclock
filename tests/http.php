<?php
/**
 * Shoppers who use the store over HTTP: Store API (blocks) and the classic AJAX checkout.
 */

defined( 'ABSPATH' ) || exit;

const SHOPPER_ADDRESS = array(
	'first_name' => 'Sam',
	'last_name'  => 'Shopper',
	'address_1'  => '1 Example Road',
	'city'       => 'Springfield',
	'state'      => 'IL',
	'postcode'   => '62701',
	'country'    => 'US',
);

/**
 * One visitor with their own cookies and nonce. Every response is
 * array{status: int, body: string, json: ?array, headers: array}.
 */
final class Shopper {
	private array $cookies = array();
	private string $nonce  = '';
	private string $form   = '';
	/** What the Checkout block shows, from the last cart it got. Empty when the store has nothing to say about it. */
	private array $shown = array();

	/** Load a page. $path is a path on the store or a full store URL. */
	public function get( string $path ): array {
		return self::send( array( array( $this, 'GET', $path, null, array() ) ) )[0];
	}

	/** Submit a form. $path as in get(). */
	public function post( string $path, array $fields ): array {
		return self::send( array( array( $this, 'POST', $path, http_build_query( $fields ), array() ) ) )[0];
	}

	/** A second tab of the same visitor: the same session, but what this one shows stays as it is. */
	public function open_tab(): self {
		return clone $this;
	}

	/** The store's administrator, logged in, or another user. */
	public static function admin( string $login = 'admin', string $password = 'admin' ): self {
		$admin = new self();
		$admin->get( '/wp-login.php' );
		$admin->post( '/wp-login.php', array( 'log' => $login, 'pwd' => $password, 'testcookie' => 1 ) );
		return $admin;
	}

	/** Call a Store API route such as "cart" or "checkout". */
	public function store_api( string $method, string $route, ?array $data = null ): array {
		return self::send( array( $this->store_api_request( $method, $route, $data ) ) )[0];
	}

	/** Add to the cart through the Store API. A variation is added by its own ID. */
	public function add( WC_Product $product, int $quantity = 1 ): array {
		return $this->store_api( 'POST', 'cart/add-item', array( 'id' => $product->get_id(), 'quantity' => $quantity ) );
	}

	/** The Store API cart. */
	public function cart(): array {
		return $this->store_api( 'GET', 'cart' )['json'];
	}

	/** Remove a line from the cart. */
	public function remove( string $key ): array {
		return $this->store_api( 'POST', 'cart/remove-item', array( 'key' => $key ) );
	}

	/** Place the order as the Checkout block does. $data replaces parts of the request: array( 'extensions' => array() ) for other clients. */
	public function checkout( array $data = array() ): array {
		return self::send( array( $this->checkout_request( $data ) ) )[0];
	}

	/** Pay an order on its pay page. */
	public function pay( string $url ): array {
		if ( ! preg_match( '/name="woocommerce-pay-nonce" value="([^"]+)"/', $this->get( $url )['body'], $match ) ) {
			throw new RuntimeException( 'No payment form.' );
		}
		return $this->post( $url, array( 'woocommerce_pay' => 1, 'payment_method' => 'cod', 'woocommerce-pay-nonce' => $match[1] ) );
	}

	/** Add to the cart as the classic shop does. */
	public function classic_add( WC_Product $product, int $quantity = 1 ): array {
		return $this->post( '/?wc-ajax=add_to_cart', array( 'product_id' => $product->get_id(), 'quantity' => $quantity ) );
	}

	/** Load the classic checkout page now, for a form that is submitted later with classic_checkout(). */
	public function open_classic_checkout(): string {
		$this->form = $this->get( '/classic-checkout/' )['body'];
		return $this->form;
	}

	/** Submit the classic checkout form. $fields replaces form fields. */
	public function classic_checkout( array $fields = array() ): array {
		return self::send( array( $this->classic_checkout_request( $fields ) ) )[0];
	}

	/**
	 * Place the orders of several shoppers, who already have full carts, at the same moment.
	 *
	 * @param Shopper[] $shoppers    Shoppers.
	 * @param bool      $classic     Classic checkout form instead of the Store API.
	 * @param string    $credentials From api_key(), for $requests.
	 * @param array     $requests    REST requests to send at the same moment, as for rest_together().
	 * @return array Responses in the order of the shoppers, then those of the REST requests.
	 */
	public static function checkout_together( array $shoppers, bool $classic = false, string $credentials = '', array $requests = array() ): array {
		$checkouts = array_map( static fn( Shopper $shopper ): array => $classic ? $shopper->classic_checkout_request() : $shopper->checkout_request(), array_values( $shoppers ) );
		return self::send( array_merge( $checkouts, self::rest_requests( $credentials, $requests ) ) );
	}

	/**
	 * Call routes below /wc/v3/, or whole ones that start with a slash, at the same moment.
	 *
	 * @param string $credentials From api_key().
	 * @param array  $requests    List of array( method, route, data, more headers ).
	 * @return array Responses in the same order.
	 */
	public static function rest_together( string $credentials, array $requests ): array {
		return self::send( self::rest_requests( $credentials, $requests ) );
	}

	private static function rest_requests( string $credentials, array $requests ): array {
		$headers = array( 'Authorization: Basic ' . base64_encode( $credentials ), 'Content-Type: application/json', 'X-Forwarded-Proto: https' );
		return array_map(
			static fn( array $request ): array => array( new self(), $request[0], '/wp-json' . ( str_starts_with( $request[1], '/' ) ? $request[1] : "/wc/v3/$request[1]" ), wp_json_encode( $request[2] ), array_merge( $headers, $request[3] ?? array() ) ),
			$requests
		);
	}

	/** The order a checkout response created, or null when checkout refused. */
	public static function order_from( array $response ): ?WC_Order {
		$json = $response['json'] ?? array();
		if ( 200 !== $response['status'] || 'failure' === ( $json['result'] ?? '' ) ) {
			return null;
		}
		$id = $json['order_id'] ?? null;
		if ( ! $id && preg_match( '#order-received/(\d+)#', $json['redirect'] ?? '', $match ) ) {
			$id = $match[1];
		}
		return $id ? reload_order( (int) $id ) : null;
	}

	private function store_api_request( string $method, string $route, ?array $data ): array {
		if ( '' === $this->nonce && 'GET' !== $method ) {
			$this->store_api( 'GET', 'cart' ); // The response carries the nonce.
		}
		$headers = array( 'Content-Type: application/json', 'Nonce: ' . $this->nonce );
		return array( $this, $method, "/wp-json/wc/store/v1/$route", null === $data ? null : wp_json_encode( $data ), $headers );
	}

	private function checkout_request( array $data = array() ): array {
		$data += array(
			'billing_address'  => SHOPPER_ADDRESS + array( 'email' => 'shopper@example.com' ),
			'shipping_address' => SHOPPER_ADDRESS,
			'payment_method'   => 'cod',
			'extensions'       => $this->shown ? array( 'casoware-craftclock' => $this->shown ) : array(),
		);
		return $this->store_api_request( 'POST', 'checkout', $data );
	}

	private function classic_checkout_request( array $fields = array() ): array {
		$page       = '' === $this->form ? $this->open_classic_checkout() : $this->form;
		$this->form = '';
		if ( ! preg_match( '/name="woocommerce-process-checkout-nonce" value="([^"]+)"/', $page, $match ) ) {
			throw new RuntimeException( 'No checkout form. Is the cart empty?' );
		}
		foreach ( SHOPPER_ADDRESS as $key => $value ) {
			$fields += array( "billing_$key" => $value );
		}
		$fields += array(
			'billing_email'                      => 'shopper@example.com',
			'shipping_method'                    => array( $this->first_shipping_method( $page ) ),
			'payment_method'                     => 'cod',
			'woocommerce-process-checkout-nonce' => $match[1],
			'cwcc_made_to_order_units'           => preg_match( '/name="cwcc_made_to_order_units" value="([^"]*)"/', $page, $match ) ? $match[1] : null,
			'cwcc_lead_time'                     => preg_match( '/name="cwcc_lead_time" value="([^"]*)"/', $page, $match ) ? html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5 ) : null,
		);
		return array( $this, 'POST', '/?wc-ajax=checkout', http_build_query( $fields ), array() );
	}

	private function first_shipping_method( string $page ): string {
		return preg_match( '/name="shipping_method\[0\]"[^>]*value="([^"]+)"/', $page, $match ) ? $match[1] : '';
	}

	/**
	 * Send requests in parallel.
	 *
	 * @param array $requests List of array( shopper, method, path, body, headers ).
	 */
	private static function send( array $requests ): array {
		$multi   = curl_multi_init();
		$handles = array();
		$headers = array();

		foreach ( $requests as $i => list( $shopper, $method, $path, $body, $send ) ) {
			$headers[ $i ] = array();
			$handle        = curl_init( str_starts_with( $path, 'http' ) ? $path : home_url( $path ) );
			curl_setopt_array(
				$handle,
				array(
					CURLOPT_CUSTOMREQUEST  => $method,
					CURLOPT_HTTPHEADER     => $send,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 60,
					CURLOPT_COOKIE         => http_build_query( $shopper->cookies, '', '; ', PHP_QUERY_RFC3986 ),
					CURLOPT_HEADERFUNCTION => static function ( $handle, string $line ) use ( $shopper, $i, &$headers ): int {
						list( $name, $value ) = array_pad( explode( ':', trim( $line ), 2 ), 2, '' );
						$name                 = strtolower( $name );
						$value                = trim( $value );
						$headers[ $i ][ $name ] = $value;
						if ( 'nonce' === $name ) {
							$shopper->nonce = $value;
						}
						if ( 'set-cookie' === $name ) {
							list( $cookie, $content ) = array_pad( explode( '=', strtok( $value, ';' ), 2 ), 2, '' );
							$shopper->cookies[ $cookie ] = rawurldecode( $content );
						}
						return strlen( $line );
					},
				)
			);
			if ( null !== $body ) {
				curl_setopt( $handle, CURLOPT_POSTFIELDS, $body );
			}
			curl_multi_add_handle( $multi, $handle );
			$handles[ $i ] = $handle;
		}

		do {
			curl_multi_exec( $multi, $running );
			if ( $running ) {
				curl_multi_select( $multi );
			}
		} while ( $running );

		$responses = array();
		foreach ( $handles as $i => $handle ) {
			$status = curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
			if ( 0 === $status ) {
				throw new RuntimeException( 'Request failed: ' . curl_error( $handle ) );
			}
			$body            = (string) curl_multi_getcontent( $handle );
			$json            = json_decode( $body, true );
			$responses[ $i ] = array(
				'status'  => $status,
				'body'    => $body,
				'json'    => is_array( $json ) ? $json : null,
				'headers' => $headers[ $i ],
			);
			curl_multi_remove_handle( $multi, $handle );

			$cart = $json['data']['cart'] ?? $json; // An error can have the new cart with it.
			if ( isset( $cart['items'] ) ) {
				$requests[ $i ][0]->shown = array_intersect_key( $cart['extensions']['casoware-craftclock'] ?? array(), array( 'made_to_order_units' => 0, 'lead_time' => 0 ) );
			}
		}

		return $responses;
	}
}
