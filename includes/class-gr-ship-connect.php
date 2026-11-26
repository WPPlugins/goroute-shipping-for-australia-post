<?php
/**
 * Connecting the store, in two steps.
 *
 * 1. GoRoute: the merchant is sent to GoRoute's consent page (connect.html,
 *    source woocommerce_shipping), signs in or creates an account, approves,
 *    and comes back here with a one-time code; the store exchanges it for its
 *    own API key. The same flow as GoRoute E-Invoicing for WooCommerce.
 * 2. MyPost Business: Australia Post's own sign-in, started through GoRoute; it
 *    returns here with connect=ok&account=<id> (or denied / failed).
 *
 * Every entry point is an admin-post action checked for manage_woocommerce and
 * a nonce (the GoRoute round trip uses a ten-minute state transient instead).
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Connect {

	const OPT_ORG   = 'gr_ship_org_name';
	const OPT_KEYID = 'gr_ship_key_id';

	public static function init(): void {
		add_action( 'admin_post_gr_ship_connect_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_gr_ship_connect_return', array( __CLASS__, 'finish' ) );
		add_action( 'admin_post_gr_ship_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_gr_ship_mypost_start', array( __CLASS__, 'mypost_start' ) );
	}

	public static function is_connected(): bool {
		return GR_Ship_Api::is_configured();
	}

	public static function action_url( string $action ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), $action );
	}

	private static function guard( string $nonce_action = '' ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'goroute-shipping-for-australia-post' ) );
		}
		if ( '' !== $nonce_action ) {
			check_admin_referer( $nonce_action );
		}
	}

	/** Step 1a: remember a state for ten minutes and send the merchant to GoRoute's consent page. */
	public static function start(): void {
		self::guard( 'gr_ship_connect_start' );
		$state = wp_generate_password( 32, false, false );
		set_transient( 'gr_ship_connect_' . $state, get_current_user_id(), 10 * MINUTE_IN_SECONDS );
		$url = GR_Ship_Api::portal_base() . '/app/connect.html?' . http_build_query(
			array(
				'source'   => 'woocommerce_shipping',
				'store'    => home_url( '/' ),
				'name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'country'  => 'AU',
				'callback' => add_query_arg( '_wpnonce', wp_create_nonce( 'gr_ship_connect_return' ), admin_url( 'admin-post.php?action=gr_ship_connect_return' ) ),
				'state'    => $state,
			)
		);
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- GoRoute's consent page, derived from the API address.
		exit;
	}

	/** Step 1b: back from GoRoute with a one-time code; exchange it for the store's key. */
	public static function finish(): void {
		self::guard( 'gr_ship_connect_return' );
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() verified the nonce.
		$code  = sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() verified the nonce.
		$err   = sanitize_text_field( wp_unslash( $_GET['error'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() verified the nonce.
		$owner = $state ? get_transient( 'gr_ship_connect_' . $state ) : false;
		if ( false === $owner || (int) $owner !== get_current_user_id() ) {
			GR_Ship_Admin::bounce( __( 'That connection attempt has expired or was not started from this store. Try again.', 'goroute-shipping-for-australia-post' ) );
		}
		delete_transient( 'gr_ship_connect_' . $state );
		if ( 'cancelled' === $err ) {
			GR_Ship_Admin::bounce( __( 'Connection cancelled.', 'goroute-shipping-for-australia-post' ), 'info' );
		}
		if ( '' === $code ) {
			GR_Ship_Admin::bounce( __( 'GoRoute did not return a connection code. Try again.', 'goroute-shipping-for-australia-post' ) );
		}
		$r = GR_Ship_Api::connect_exchange( $code, home_url( '/' ) );
		if ( is_wp_error( $r ) ) {
			GR_Ship_Admin::bounce( $r->get_error_message() );
		}
		update_option( 'gr_ship_api_key', (string) ( $r['api_key'] ?? '' ), false );
		update_option( self::OPT_KEYID, (string) ( $r['key_id'] ?? '' ), false );
		update_option( self::OPT_ORG, (string) ( $r['organization']['name'] ?? '' ), false );
		GR_Ship_Admin::bounce(
			sprintf(
			/* translators: %s: organisation name */
				__( 'Connected to %s. Next, connect your MyPost Business account.', 'goroute-shipping-for-australia-post' ),
				(string) ( $r['organization']['name'] ?? 'GoRoute' )
			),
			'success'
		);
	}

	/** Forget the key and the carrier account. The key itself stays valid until revoked in the GoRoute dashboard. */
	public static function disconnect(): void {
		self::guard( 'gr_ship_disconnect' );
		delete_option( 'gr_ship_api_key' );
		delete_option( self::OPT_KEYID );
		delete_option( self::OPT_ORG );
		GR_Ship_Settings::update(
			array(
				'carrier_account_id' => '',
				'carrier_account'    => '',
			)
		);
		GR_Ship_Admin::bounce( __( 'Disconnected from GoRoute.', 'goroute-shipping-for-australia-post' ), 'info' );
	}

	/** Step 2: Australia Post's sign-in for the merchant's MyPost Business account, returning to the Set-up page. */
	public static function mypost_start(): void {
		self::guard( 'gr_ship_mypost_start' );
		$r = GR_Ship_Api::oauth_start( GR_Ship_Admin::signed_page_url( 'setup', 'gr_ship_mypost_return' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		if ( is_wp_error( $r ) || empty( $r['authorize_url'] ) ) {
			GR_Ship_Admin::bounce( is_wp_error( $r ) ? $r->get_error_message() : __( 'Australia Post sign-in could not be started. Try again.', 'goroute-shipping-for-australia-post' ) );
		}
		wp_redirect( (string) $r['authorize_url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Australia Post's sign-in page, from GoRoute.
		exit;
	}

	/**
	 * Back from Australia Post on the Set-up page: connect=ok&account=<id>, or
	 * denied / failed. GoRoute already holds the account; the store records which
	 * one it uses. Called from the Set-up page load.
	 */
	public static function mypost_returned(): ?array {
		if ( ! isset( $_GET['connect'] ) || ! GR_Ship_Admin::returned_ok( 'gr_ship_mypost_return' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- returned_ok() verifies the nonce.
			return null;
		}
		$result  = sanitize_key( wp_unslash( $_GET['connect'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by returned_ok().
		$account = sanitize_text_field( wp_unslash( $_GET['account'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by returned_ok().
		if ( 'ok' !== $result ) {
			return array(
				'error',
				'denied' === $result
									? __( 'Australia Post sign-in was cancelled. Press Connect MyPost Business to try again.', 'goroute-shipping-for-australia-post' )
									: __( 'Australia Post could not link the account. Try again, or contact GoRoute support.', 'goroute-shipping-for-australia-post' ),
			);
		}
		return self::adopt_account( $account );
	}

	/** Record the MyPost Business account GoRoute holds (the one named, else the newest active one). */
	public static function adopt_account( string $account_id = '' ): array {
		$r = GR_Ship_Api::carrier_accounts();
		if ( is_wp_error( $r ) ) {
			return array( 'error', $r->get_error_message() );
		}
		$chosen = null;
		foreach ( (array) ( $r['carrier_accounts'] ?? array() ) as $a ) {
			if ( 'auspost' !== ( $a['carrier'] ?? '' ) || 'active' !== ( $a['status'] ?? '' ) ) {
				continue;
			}
			$id = (string) ( $a['id'] ?? '' );
			if ( '' !== $account_id && $id === $account_id ) {
				$chosen = $a;
				break;
			}
			if ( null === $chosen ) {
				$chosen = $a;
			}
		}
		if ( ! $chosen ) {
			return array( 'error', __( 'GoRoute holds no active MyPost Business account for this store yet. Press Connect MyPost Business.', 'goroute-shipping-for-australia-post' ) );
		}
		GR_Ship_Settings::update(
			array(
				'carrier_account_id' => (string) $chosen['id'],
				'carrier_account'    => (string) ( $chosen['display_name'] ?? $chosen['external_account_ref'] ?? '' ),
			)
		);
		return array(
			'success',
			sprintf(
			/* translators: %s: the MyPost Business account name */
				__( 'MyPost Business account %s connected.', 'goroute-shipping-for-australia-post' ),
				(string) ( $chosen['display_name'] ?? $chosen['external_account_ref'] ?? '' )
			),
		);
	}
}
