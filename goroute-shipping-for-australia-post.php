<?php
/**
 * Plugin Name:       GoRoute Shipping for Australia Post
 * Plugin URI:        https://goroute.ai/australia-post-shipping.html
 * Description:       Australia Post for WooCommerce: live MyPost Business rates at checkout, labels for every order (one click, in bulk or automatically), tracking on the order and in the customer's email, and pickups. Labels are bought on your own MyPost Business account. Requires a GoRoute account (Free: 10 labels a month).
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            GoRoute
 * Author URI:        https://goroute.ai/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       goroute-shipping-for-australia-post
 * WC requires at least: 8.0
 *
 * A courier, not a carrier integration: every Australia Post call goes through
 * GoRoute's shipping service (the same one the GoRoute dashboard and its Wix
 * app use), so when Australia Post changes its API every store is current the
 * same day with no plugin update.
 */

defined( 'ABSPATH' ) || exit;

define( 'GR_SHIP_VERSION', '1.0.2' );
define( 'GR_SHIP_PLUGIN_FILE', __FILE__ );
define( 'GR_SHIP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-rules.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-log.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-api.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-settings.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-connect.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-admin.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-wizard.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-labels.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-queue.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-tracking.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-pickups.php';
require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-plan.php';

/**
 * HPOS (High-Performance Order Storage): orders are only ever touched through
 * the CRUD API. The cart and checkout blocks: a shipping method needs no block
 * code of its own.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>'
					. esc_html__( 'GoRoute Shipping for Australia Post requires WooCommerce to be installed and active.', 'goroute-shipping-for-australia-post' )
					. '</p></div>';
				}
			);
			return;
		}
		GR_Ship_Connect::init();
		GR_Ship_Admin::init();
		GR_Ship_Wizard::init();
		GR_Ship_Labels::init();
		GR_Ship_Queue::init();
		GR_Ship_Tracking::init();
		GR_Ship_Pickups::init();
		GR_Ship_Plan::init();

		add_action(
			'woocommerce_shipping_init',
			function () {
				require_once GR_SHIP_PLUGIN_DIR . 'includes/class-gr-ship-method.php';
			}
		);
		add_filter(
			'woocommerce_shipping_methods',
			function ( $methods ) {
				$methods['gr_ship_auspost'] = 'GR_Ship_Method';
				return $methods;
			}
		);
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		if ( class_exists( 'GR_Ship_Queue' ) ) {
			GR_Ship_Queue::unschedule_all();
		}
	}
);
