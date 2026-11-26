<?php
/**
 * The plugin's admin page (WooCommerce → GoRoute Shipping) with its three tabs
 * — Set-up, Pickups, Plan — and the one-time messages after an action. Notices
 * appear on this plugin's own pages and order screens only, never across the
 * whole admin.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Admin {

	const SLUG = 'gr-ship';

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GR_SHIP_PLUGIN_FILE ), array( __CLASS__, 'plugin_links' ) );
	}

	public static function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'GoRoute Shipping', 'goroute-shipping-for-australia-post' ),
			__( 'GoRoute Shipping', 'goroute-shipping-for-australia-post' ),
			'manage_woocommerce',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	public static function plugin_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::page_url( 'setup' ) ) . '">' . esc_html__( 'Set-up', 'goroute-shipping-for-australia-post' ) . '</a>' );
		return $links;
	}

	public static function page_url( string $tab = 'setup' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $tab );
	}

	/**
	 * A page URL carrying a nonce, for a return from outside the store (GoRoute's consent page,
	 * Australia Post's sign-in, Stripe): nothing such a return asks for is acted on unless
	 * returned_ok() confirms the nonce.
	 */
	public static function signed_page_url( string $tab, string $action ): string {
		return add_query_arg( 'gr_ship_nonce', wp_create_nonce( $action ), self::page_url( $tab ) );
	}

	/** True when the request carries a valid nonce for $action and the user may manage the store. */
	public static function returned_ok( string $action ): bool {
		$nonce = isset( $_GET['gr_ship_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['gr_ship_nonce'] ) ) : '';
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action ) && current_user_can( 'manage_woocommerce' );
	}

	public static function assets( $hook ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = false !== strpos( (string) $hook, self::SLUG ) || ( $screen && in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true ) );
		if ( $ours ) {
			wp_enqueue_style( 'gr-ship-admin', plugins_url( 'assets/admin.css', GR_SHIP_PLUGIN_FILE ), array(), GR_SHIP_VERSION );
		}
	}

	/** A one-time message for the current user, shown on the next screen. */
	public static function flash( string $kind, string $message ): void {
		set_transient( 'gr_ship_flash_' . get_current_user_id(), array( $kind, $message ), 60 );
	}

	/** Leave with a message, back to a tab of the plugin's page. */
	public static function bounce( string $message, string $kind = 'error', string $tab = 'setup' ): void {
		self::flash( $kind, $message );
		wp_safe_redirect( self::page_url( $tab ) );
		exit;
	}

	public static function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$on_ours  = false !== strpos( (string) $screen->id, self::SLUG );
		$on_order = in_array( $screen->id, array( 'shop_order', 'woocommerce_page_wc-orders', 'edit-shop_order' ), true );
		if ( ! $on_ours && ! $on_order ) {
			return;
		}
		$flash = get_transient( 'gr_ship_flash_' . get_current_user_id() );
		if ( is_array( $flash ) ) {
			delete_transient( 'gr_ship_flash_' . get_current_user_id() );
			$class = 'success' === $flash[0] ? 'notice-success' : ( 'info' === $flash[0] ? 'notice-info' : 'notice-error' );
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( (string) $flash[1] ) . '</p></div>';
		}
		// Only the one-off result of an action the merchant just took, on the screen it was taken from.
		// Whether the set-up is finished is said in the plugin's own box on the order and on its own
		// pages, never as a standing notice (Plugin Directory guideline 11).
	}

	/** An order's shipping state in words. */
	public static function state_label( string $state ): string {
		switch ( $state ) {
			case 'created':
				return __( 'Shipment created, not paid for yet', 'goroute-shipping-for-australia-post' );
			case 'ordered':
				return __( 'Paid for, label being made', 'goroute-shipping-for-australia-post' );
			case 'labelled':
				return __( 'Label ready', 'goroute-shipping-for-australia-post' );
			case 'in_transit':
				return __( 'In transit', 'goroute-shipping-for-australia-post' );
			case 'delivered':
				return __( 'Delivered', 'goroute-shipping-for-australia-post' );
			case 'cancelled':
				return __( 'Cancelled', 'goroute-shipping-for-australia-post' );
			case 'failed':
				return __( 'Label not created', 'goroute-shipping-for-australia-post' );
			default:
				return __( 'No label yet', 'goroute-shipping-for-australia-post' );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tabs = array(
			'setup'   => __( 'Set-up', 'goroute-shipping-for-australia-post' ),
			'pickups' => __( 'Pickups', 'goroute-shipping-for-australia-post' ),
			'plan'    => __( 'Plan', 'goroute-shipping-for-australia-post' ),
		);
		$tab  = sanitize_key( wp_unslash( $_GET['tab'] ?? 'setup' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which tab to show.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'setup';
		echo '<div class="wrap gr-ship"><h1>' . esc_html__( 'GoRoute Shipping for Australia Post', 'goroute-shipping-for-australia-post' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::page_url( $k ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'pickups' === $tab ) {
			GR_Ship_Pickups::render();
		} elseif ( 'plan' === $tab ) {
			GR_Ship_Plan::render();
		} else {
			GR_Ship_Wizard::render();
		}
		echo '</div>';
	}
}
