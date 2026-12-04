<?php
/**
 * The HTTP client — the only place the plugin talks to GoRoute.
 *
 * Every carrier call goes through GoRoute's /shipping routes, the same ones
 * the GoRoute dashboard and the Wix app use; Australia Post is never called
 * from here. Each method returns a decoded array or a WP_Error whose message a
 * shop owner can read, with the HTTP status, GoRoute's code and whether a
 * retry may help in its data.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Api {

	/** The GoRoute cell that serves Australia (aws-prod). A test install may point elsewhere with GR_SHIP_API_BASE. */
	const DEFAULT_BASE = 'https://app.goroute.ai/peppol-api/api/v1';

	/** Checkout rates wait at most this long: a slow answer falls back to the zone's other rates. */
	const RATE_TIMEOUT = 6;

	const TIMEOUT = 30;

	public static function base(): string {
		$base = defined( 'GR_SHIP_API_BASE' ) ? (string) GR_SHIP_API_BASE : self::DEFAULT_BASE;
		return rtrim( (string) apply_filters( 'gr_ship_api_base', $base ), '/' );
	}

	/** The portal that goes with the API address (its consent page connects the store). */
	public static function portal_base(): string {
		$host = (string) wp_parse_url( self::base(), PHP_URL_HOST );
		$host = preg_replace( '/^peppol-api-([a-z0-9-]+)\./', 'app-$1.', $host );
		$host = preg_replace( '/^peppol-api\./', 'app.', $host );
		return 'https://' . $host;
	}

	private static function key(): string {
		return trim( (string) get_option( 'gr_ship_api_key', '' ) );
	}

	public static function is_configured(): bool {
		return '' !== self::key();
	}

	// ── connection ────────────────────────────────────────────────────────

	/** POST /connect/exchange: the store's half of the one-button connection; the one-time code is the credential. */
	public static function connect_exchange( string $code, string $store_url ) {
		return self::request(
			'POST',
			'/connect/exchange',
			array(
				'code'      => $code,
				'store_url' => $store_url,
			),
			array( 'auth' => false )
		);
	}

	/** GET /shipping/oauth/auspost/start: Australia Post's own sign-in, returning to $return_to (this store's admin). */
	public static function oauth_start( string $return_to, string $display_name = '' ) {
		$q = array( 'return_to' => $return_to );
		if ( '' !== $display_name ) {
			$q['display_name'] = substr( $display_name, 0, 120 );
		}
		return self::request( 'GET', '/shipping/oauth/auspost/start?' . http_build_query( $q ) );
	}

	public static function carrier_accounts() {
		return self::request( 'GET', '/shipping/carrier-accounts' );
	}

	public static function verify_account( string $id ) {
		return self::request( 'POST', '/shipping/carrier-accounts/' . rawurlencode( $id ) . '/verify', array() );
	}

	// ── rates and addresses ───────────────────────────────────────────────

	public static function validate_address( string $account_id, string $suburb, string $state, string $postcode ) {
		return self::request(
			'GET',
			'/shipping/address/validate?' . http_build_query(
				array(
					'carrier_account_id' => $account_id,
					'suburb'             => $suburb,
					'state'              => $state,
					'postcode'           => $postcode,
				)
			),
			null,
			array( 'timeout' => 15 )
		);
	}

	public static function quotes( array $body ) {
		return self::request( 'POST', '/shipping/quotes', $body, array( 'timeout' => self::RATE_TIMEOUT ) );
	}

	// ── shipments, orders, labels ─────────────────────────────────────────

	public static function create_shipment( array $body ) {
		return self::request( 'POST', '/shipping/shipments', $body );
	}

	public static function get_shipment( string $id ) {
		return self::request( 'GET', '/shipping/shipments/' . rawurlencode( $id ) );
	}

	/** DELETE /shipping/shipments/{id}: cancel a shipment not yet paid for. */
	public static function delete_shipment( string $id ) {
		return self::request( 'DELETE', '/shipping/shipments/' . rawurlencode( $id ) );
	}

	public static function track( string $id ) {
		return self::request( 'POST', '/shipping/shipments/' . rawurlencode( $id ) . '/track', array() );
	}

	/** POST /shipping/orders: pays for the shipments (on the Free plan, GoRoute answers 402 SHIPPING_LABEL_LIMIT past ten a month). */
	public static function create_order( array $body ) {
		return self::request( 'POST', '/shipping/orders', $body );
	}

	public static function pay_order( string $id ) {
		return self::request( 'POST', '/shipping/orders/' . rawurlencode( $id ) . '/pay', array() );
	}

	public static function create_labels( string $order_id ) {
		return self::request( 'POST', '/shipping/orders/' . rawurlencode( $order_id ) . '/labels', array( 'wait_for_url' => true ), array( 'timeout' => 60 ) );
	}

	public static function refresh_label( string $id ) {
		return self::request( 'POST', '/shipping/labels/' . rawurlencode( $id ) . '/refresh', array() );
	}

	/** The label PDF's bytes, or a WP_Error. */
	public static function label_pdf( string $id ) {
		return self::request(
			'GET',
			'/shipping/labels/' . rawurlencode( $id ) . '/download',
			null,
			array(
				'accept'  => 'application/pdf',
				'timeout' => 60,
			)
		);
	}

	// ── pickups ────────────────────────────────────────────────────────────

	public static function pickup_products( string $account_id, array $address ) {
		return self::request(
			'POST',
			'/shipping/pickups/products',
			array(
				'carrier_account_id' => $account_id,
				'address'            => $address,
			)
		);
	}

	public static function pickup_prices( string $account_id, array $product_ids ) {
		return self::request(
			'POST',
			'/shipping/pickups/prices',
			array(
				'carrier_account_id' => $account_id,
				'product_ids'        => array_values( $product_ids ),
			)
		);
	}

	public static function book_pickups( array $body ) {
		return self::request( 'POST', '/shipping/pickups', $body );
	}

	public static function pay_pickups( array $body ) {
		return self::request( 'POST', '/shipping/pickups/order', $body );
	}

	// ── plan ───────────────────────────────────────────────────────────────

	public static function plan() {
		return self::request( 'GET', '/shipping/plan' );
	}

	/** Stripe Checkout for Unlimited (US$7 a month), returning to this store's Plan page. */
	public static function checkout_session( string $return_url ) {
		return self::request( 'POST', '/shipping/plan/checkout-session', array( 'return_url' => $return_url ) );
	}

	/** Stripe's own page for the card, receipts and cancelling. */
	public static function portal_session( string $return_url ) {
		return self::request( 'POST', '/shipping/plan/portal-session', array( 'return_url' => $return_url ) );
	}

	// ── transport ──────────────────────────────────────────────────────────

	/**
	 * One call. A body of null sends none; an empty array sends "{}".
	 *
	 * @param array $opts timeout (s), accept, auth (false: no key, for the exchange).
	 */
	private static function request( string $method, string $path, $body = null, array $opts = array() ) {
		$auth = $opts['auth'] ?? true;
		if ( $auth && ! self::is_configured() ) {
			return new WP_Error(
				'gr_ship_unconfigured',
				__( 'GoRoute is not connected yet. Open WooCommerce → GoRoute Shipping and press Connect.', 'goroute-shipping-for-australia-post' ),
				array(
					'status'    => 0,
					'retryable' => false,
				)
			);
		}
		$accept  = $opts['accept'] ?? 'application/json';
		$headers = array(
			'Accept'     => $accept,
			'User-Agent' => 'goroute-shipping-for-australia-post/' . GR_SHIP_VERSION,
		);
		if ( $auth ) {
			$headers['X-API-Key'] = self::key();
		}
		$args = array(
			'method'  => $method,
			'timeout' => (int) ( $opts['timeout'] ?? self::TIMEOUT ),
			'headers' => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body ? $body : new stdClass() );
		}
		$res = wp_remote_request( self::base() . $path, $args );
		// For the log: the path without its query (a return address there can carry a nonce).
		$where = (string) strtok( $path, '?' );
		if ( is_wp_error( $res ) ) {
			GR_Ship_Log::warning( sprintf( 'GoRoute %s %s could not be reached: %s', $method, $where, $res->get_error_message() ) );
			$e = GR_Ship_Rules::error_message( 0, null );
			return new WP_Error(
				'gr_ship_unreachable',
				$e['message'],
				array(
					'status'    => 0,
					'retryable' => true,
				)
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		$raw    = (string) wp_remote_retrieve_body( $res );
		if ( $status >= 200 && $status < 300 ) {
			if ( 'application/json' !== $accept ) {
				return $raw;
			}
			if ( '' === $raw ) {
				return array();
			}
			$json = json_decode( $raw, true );
			if ( ! is_array( $json ) ) {
				GR_Ship_Log::warning( sprintf( 'GoRoute %s %s answered %d with a body that is not JSON.', $method, $where, $status ) );
			}
			return is_array( $json ) ? $json : new WP_Error(
				'gr_ship_bad_json',
				__( 'Unexpected reply from GoRoute.', 'goroute-shipping-for-australia-post' ),
				array(
					'status'    => $status,
					'retryable' => true,
				)
			);
		}
		$json = json_decode( $raw, true );
		$e    = GR_Ship_Rules::error_message( $status, is_array( $json ) ? $json : null );
		GR_Ship_Log::warning( sprintf( 'GoRoute %s %s answered %d%s: %s', $method, $where, $status, $e['code'] ? ' ' . $e['code'] : '', $e['message'] ) );
		return new WP_Error(
			'gr_ship_http_' . $status,
			$e['message'],
			array(
				'status'    => $status,
				'code'      => $e['code'],
				'field'     => $e['field'],
				'retryable' => $e['retryable'],
				'limit'     => $e['limit'],
			)
		);
	}
}
