<?php
/**
 * The plan: Free gives 10 labels a month; Unlimited is US$7 a month, billed by
 * GoRoute through Stripe (the same plan and price as GoRoute Shipping
 * everywhere else). The allowance is GoRoute's: past ten labels a month on Free
 * GoRoute answers 402 SHIPPING_LABEL_LIMIT, and nothing in this plugin is
 * locked. Postage is always paid on the merchant's own MyPost Business account.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Plan {

	const FREE_LABELS   = 10;
	const UNLIMITED_USD = 7;
	const CACHE         = 'gr_ship_plan';

	public static function init(): void {
		add_action( 'admin_post_gr_ship_upgrade', array( __CLASS__, 'upgrade' ) );
		add_action( 'admin_post_gr_ship_manage_plan', array( __CLASS__, 'manage' ) );
	}

	/** GET /shipping/plan, kept five minutes; null when GoRoute cannot be asked. */
	public static function current( bool $fresh = false ): ?array {
		if ( ! GR_Ship_Api::is_configured() ) {
			return null;
		}
		$cached = $fresh ? false : get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$r = GR_Ship_Api::plan();
		if ( is_wp_error( $r ) ) {
			return null;
		}
		set_transient( self::CACHE, $r, 5 * MINUTE_IN_SECONDS );
		return $r;
	}

	public static function limit_message( string $from_api = '' ): string {
		delete_transient( self::CACHE );
		return '' !== $from_api ? $from_api : sprintf(
			/* translators: 1: free labels a month, 2: Unlimited price in USD */
			__( 'Your Free plan includes %1$d labels a month and this month\'s are used. Upgrade to Unlimited (US$%2$d a month) on GoRoute Shipping → Plan, or the next label waits for the 1st.', 'goroute-shipping-for-australia-post' ),
			self::FREE_LABELS,
			self::UNLIMITED_USD
		);
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'goroute-shipping-for-australia-post' ) );
		}
		check_admin_referer( $action );
	}

	/** Stripe Checkout for Unlimited, returning to this Plan page. */
	public static function upgrade(): void {
		self::guard( 'gr_ship_upgrade' );
		$r = GR_Ship_Api::checkout_session( GR_Ship_Admin::signed_page_url( 'plan', 'gr_ship_plan_return' ) );
		if ( is_wp_error( $r ) || empty( $r['url'] ) ) {
			GR_Ship_Admin::bounce( is_wp_error( $r ) ? $r->get_error_message() : __( 'Checkout could not be started. Try again.', 'goroute-shipping-for-australia-post' ), 'error', 'plan' );
		}
		delete_transient( self::CACHE );
		wp_redirect( (string) $r['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Stripe Checkout, from GoRoute.
		exit;
	}

	/** Stripe's own page for the card, receipts and cancelling. */
	public static function manage(): void {
		self::guard( 'gr_ship_manage_plan' );
		$r = GR_Ship_Api::portal_session( GR_Ship_Admin::signed_page_url( 'plan', 'gr_ship_plan_return' ) );
		if ( is_wp_error( $r ) || empty( $r['url'] ) ) {
			GR_Ship_Admin::bounce( is_wp_error( $r ) ? $r->get_error_message() : __( 'Billing could not be opened. Try again.', 'goroute-shipping-for-australia-post' ), 'error', 'plan' );
		}
		delete_transient( self::CACHE );
		wp_redirect( (string) $r['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Stripe's billing portal, from GoRoute.
		exit;
	}

	public static function render(): void {
		if ( isset( $_GET['subscribed'] ) && GR_Ship_Admin::returned_ok( 'gr_ship_plan_return' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- returned_ok() verifies the nonce.
			delete_transient( self::CACHE );
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Thank you: Unlimited is active. It can take a minute to show here.', 'goroute-shipping-for-australia-post' ) . '</p></div>';
		}
		$p = self::current( true );
		echo '<h2>' . esc_html__( 'Plan', 'goroute-shipping-for-australia-post' ) . '</h2>';
		if ( ! $p ) {
			echo '<p>' . esc_html__( 'Connect your GoRoute account to see your plan.', 'goroute-shipping-for-australia-post' ) . '</p>';
			return;
		}
		$unlimited = 'unlimited' === ( $p['plan'] ?? '' );
		echo '<table class="widefat striped gr-ship-plan"><tbody>';
		echo '<tr><th>' . esc_html__( 'Your plan', 'goroute-shipping-for-australia-post' ) . '</th><td><strong>' . esc_html( (string) ( $p['plan_name'] ?? ( $unlimited ? 'Unlimited' : 'Free' ) ) ) . '</strong></td></tr>';
		echo '<tr><th>' . esc_html__( 'Labels this month', 'goroute-shipping-for-australia-post' ) . '</th><td>' . esc_html(
			$unlimited
			? (string) (int) ( $p['used'] ?? 0 )
			/* translators: 1: labels used, 2: labels included */
			: sprintf( __( '%1$d of %2$d', 'goroute-shipping-for-australia-post' ), (int) ( $p['used'] ?? 0 ), (int) ( $p['limit'] ?? self::FREE_LABELS ) )
		) . '</td></tr>';
		echo '</tbody></table>';
		echo '<p>' . esc_html(
			sprintf(
			/* translators: 1: free labels, 2: price */
				__( 'Free includes %1$d labels a month with every feature. Unlimited is US$%2$d a month for as many labels as you ship. Postage is paid on your own MyPost Business account, never through GoRoute.', 'goroute-shipping-for-australia-post' ),
				self::FREE_LABELS,
				self::UNLIMITED_USD
			)
		) . '</p>';
		if ( ! $unlimited && ! empty( $p['checkout_available'] ) ) {
			echo '<p><a class="button button-primary" href="' . esc_url( GR_Ship_Connect::action_url( 'gr_ship_upgrade' ) ) . '">' . esc_html(
				sprintf(
				/* translators: %d: price in USD */
					__( 'Upgrade to Unlimited (US$%d a month)', 'goroute-shipping-for-australia-post' ),
					self::UNLIMITED_USD
				)
			) . '</a></p>';
		}
		if ( ! empty( $p['portal_available'] ) ) {
			echo '<p><a class="button" href="' . esc_url( GR_Ship_Connect::action_url( 'gr_ship_manage_plan' ) ) . '">' . esc_html__( 'Manage billing', 'goroute-shipping-for-australia-post' ) . '</a></p>';
		}
	}
}
