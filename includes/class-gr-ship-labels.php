<?php
/**
 * A label for an order, step by step: the GoRoute shipment (Australia Post
 * assigns the tracking number), the order that pays for it, the label PDF,
 * then the tracking number on the WooCommerce order. Every step is saved on
 * the order as it completes, so a retry resumes where the last attempt stopped
 * and never buys a second label; an order already paid for always finishes.
 *
 * The same sequence as the Wix app's createLabel
 * (docker/goroute-wix/app/goroute/shipping.server.ts).
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Labels {

	// Order meta: what has been done for this order. Kept after uninstall: it records shipments that happened.
	const M_STATE    = '_gr_ship_state';     // created | ordered | labelled | in_transit | delivered | failed | cancelled
	const M_SHIPMENT = '_gr_ship_shipment_id';
	const M_ORDER    = '_gr_ship_order_id';
	const M_LABEL    = '_gr_ship_label_id';
	const M_TRACKING = '_gr_ship_tracking';
	const M_SERVICE  = '_gr_ship_service';
	const M_PRODUCT  = '_gr_ship_product';
	const M_PRICE    = '_gr_ship_price';
	const M_ERROR    = '_gr_ship_error';
	const M_WEIGHT   = '_gr_ship_weight';    // the weight the merchant typed for this order (kg)
	const M_PACKAGE  = '_gr_ship_package';   // the packaging the merchant chose for this order
	const M_PICKUP   = '_gr_ship_pickup';    // The pickup booked: its id, number and date.
	const M_TRACKED  = '_gr_ship_tracked_at';

	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'from_order_save' ), 60, 1 );
		add_action( 'admin_post_gr_ship_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_gr_ship_pdf', array( __CLASS__, 'handle_pdf' ) );
		add_action( 'admin_post_gr_ship_refresh', array( __CLASS__, 'handle_refresh' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ) );
		add_action( 'woocommerce_order_action_gr_ship_create_label', array( __CLASS__, 'order_action' ) );
		// Bulk action on the Orders list, the legacy screen and HPOS's.
		foreach ( array( 'bulk_actions-edit-shop_order', 'bulk_actions-woocommerce_page_wc-orders' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'bulk_action' ) );
		}
		foreach ( array( 'handle_bulk_actions-edit-shop_order', 'handle_bulk_actions-woocommerce_page_wc-orders' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'handle_bulk' ), 10, 3 );
		}
		// Automatic labels: only when the merchant has switched them on (off by default).
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'maybe_auto_label' ), 20 );
	}

	// ── the sequence ───────────────────────────────────────────────────────

	/** Is this an order to ship with Australia Post: paid, physical, to Australia? */
	public static function is_to_ship( WC_Order $order ): bool {
		if ( ! $order->is_paid() || ! $order->needs_shipping_address() ) {
			return false;
		}
		$country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		return 'AU' === strtoupper( (string) $country );
	}

	/** The order's lines as the rules weigh them. */
	private static function lines( WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			$lines[] = array(
				'weight'   => $product ? (float) $product->get_weight() : 0,
				'quantity' => (int) $item->get_quantity(),
				'virtual'  => $product ? $product->is_virtual() : false,
				'class_id' => $product ? (int) $product->get_shipping_class_id() : 0,
			);
		}
		return $lines;
	}

	/** The receiver from the order's shipping address (billing where the shipping one is empty). */
	private static function receiver( WC_Order $order ): array {
		$ship  = '' !== (string) $order->get_shipping_address_1();
		$get   = function ( $field ) use ( $order, $ship ) {
			$m = ( $ship ? 'get_shipping_' : 'get_billing_' ) . $field;
			return is_callable( array( $order, $m ) ) ? (string) $order->$m() : '';
		};
		$phone = $ship && is_callable( array( $order, 'get_shipping_phone' ) ) && $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
		return GR_Ship_Rules::receiver_of(
			array(
				'name'      => trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ),
				'company'   => $get( 'company' ),
				'address_1' => $get( 'address_1' ),
				'address_2' => $get( 'address_2' ),
				'city'      => $get( 'city' ),
				'state'     => $get( 'state' ),
				'postcode'  => $get( 'postcode' ),
				'country'   => $get( 'country' ),
				'phone'     => (string) $phone,
				'email'     => (string) $order->get_billing_email(),
			)
		);
	}

	/** The service the buyer chose at checkout (on the shipping line), else the store's default. */
	private static function service( WC_Order $order ): string {
		foreach ( $order->get_shipping_methods() as $line ) {
			$svc = (string) $line->get_meta( 'gr_ship_service' );
			if ( isset( GR_Ship_Rules::SERVICES[ $svc ] ) ) {
				return $svc;
			}
		}
		$def = (string) GR_Ship_Settings::get( 'default_service' );
		return isset( GR_Ship_Rules::SERVICES[ $def ] ) ? $def : 'parcel';
	}

	private static function fail( WC_Order $order, string $message, string $state = 'failed' ): array {
		$order->update_meta_data( self::M_ERROR, $message );
		$order->update_meta_data( self::M_STATE, $state );
		$order->save();
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	/**
	 * Buy and print the label for one order.
	 *
	 * @return array ok (bool), message (string).
	 */
	public static function create_label( WC_Order $order ): array {
		$number = $order->get_order_number();
		if ( ! GR_Ship_Api::is_configured() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Connect your GoRoute account first (GoRoute Shipping → Set-up).', 'goroute-shipping-for-australia-post' ),
			);
		}
		$s = GR_Ship_Settings::all();
		if ( '' === (string) $s['carrier_account_id'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'Connect your MyPost Business account first (GoRoute Shipping → Set-up).', 'goroute-shipping-for-australia-post' ),
			);
		}
		$sender = GR_Ship_Settings::sender();
		if ( '' === $sender['postcode'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter the address you send from first (GoRoute Shipping → Set-up).', 'goroute-shipping-for-australia-post' ),
			);
		}
		if ( in_array( (string) $order->get_meta( self::M_STATE ), array( 'labelled', 'in_transit', 'delivered' ), true ) ) {
			return array(
				'ok'      => true,
				'message' => sprintf(
					/* translators: 1: order number, 2: tracking number */
					__( 'Order %1$s already has its label (%2$s).', 'goroute-shipping-for-australia-post' ),
					$number,
					(string) $order->get_meta( self::M_TRACKING )
				),
			);
		}
		if ( ! self::is_to_ship( $order ) ) {
			return array(
				'ok'      => false,
				'message' => sprintf(
					/* translators: %s: order number */
					__( 'Order %s is not a paid order to an Australian address.', 'goroute-shipping-for-australia-post' ),
					$number
				),
			);
		}
		// The Free plan's allowance, checked before anything is created at Australia Post (as the Wix app
		// does): read fresh when this order has no shipment yet, since a bulk run uses the allowance up
		// faster than the five-minute cache (an 11th label once left an unpaid shipment behind). An order
		// already paid for always finishes.
		if ( '' === (string) $order->get_meta( self::M_ORDER ) ) {
			$plan = GR_Ship_Plan::current( '' === (string) $order->get_meta( self::M_SHIPMENT ) );
			if ( is_array( $plan ) && 'free' === ( $plan['plan'] ?? '' ) && isset( $plan['left'] ) && 0 === (int) $plan['left'] ) {
				return self::fail( $order, GR_Ship_Plan::limit_message(), (string) $order->get_meta( self::M_STATE ) ? (string) $order->get_meta( self::M_STATE ) : 'failed' );
			}
		}

		// 1. The shipment: Australia Post assigns the tracking number.
		if ( '' === (string) $order->get_meta( self::M_SHIPMENT ) ) {
			$lines   = self::lines( $order );
			$asked   = self::service( $order );
			$service = GR_Ship_Rules::label_service( $asked, GR_Ship_Rules::has_road_only( $lines, GR_Ship_Settings::road_only_classes() ) );
			if ( $service !== $asked ) {
				// Placed before the setting, or Express Post as the store's default: the label still goes by road.
				$order->add_order_note( __( 'Label bought as Parcel Post, not Express Post: this order holds a product in a "Parcel Post only" shipping class (GoRoute Shipping → Set-up).', 'goroute-shipping-for-australia-post' ) );
			}
			$weight  = GR_Ship_Rules::order_weight_kg(
				$lines,
				(string) get_option( 'woocommerce_weight_unit', 'kg' ),
				$order->get_meta( self::M_WEIGHT ),
				$s['default_weight']
			);
			$chosen  = (string) $order->get_meta( self::M_PACKAGE );
			$pkg     = GR_Ship_Rules::package_for_order( GR_Ship_Rules::package_of( $s['package'] ), $weight, '' !== $chosen ? $chosen : null );
			$box     = GR_Ship_Settings::box();
			if ( GR_Ship_Rules::is_flat_rate( $pkg ) && $weight > GR_Ship_Rules::FLAT_RATE_MAX_KG ) {
				return self::fail( $order, GR_Ship_Rules::too_heavy_for_flat_message( $number, $weight, $pkg ) );
			}
			if ( ! GR_Ship_Rules::is_flat_rate( $pkg ) && $weight <= 0 ) {
				return self::fail( $order, GR_Ship_Rules::no_weight_message( $number ) );
			}
			if ( $weight > GR_Ship_Rules::MAX_PARCEL_KG ) {
				return self::fail( $order, GR_Ship_Rules::too_heavy_message( $number, $weight ) );
			}
			$product = GR_Ship_Rules::product_for( $service, $weight, $box, $pkg );
			$parcel  = array(
				'item_reference' => GR_Ship_Rules::reference( $number ),
				'product_id'     => $product,
				'weight_kg'      => $weight,
			);
			if ( ! GR_Ship_Rules::is_flat_rate( $pkg ) ) {
				$parcel += array(
					'length_cm' => $box['length'],
					'width_cm'  => $box['width'],
					'height_cm' => $box['height'],
				);
			}
			$sh = GR_Ship_Api::create_shipment(
				array(
					'carrier_account_id' => (string) $s['carrier_account_id'],
					'reference'          => GR_Ship_Rules::reference( $number ),
					'order_reference'    => substr( (string) $number, 0, 50 ),
					'channel'            => 'woocommerce',
					'channel_ref'        => GR_Ship_Rules::channel_ref( home_url( '/' ), $order->get_id() ),
					'sender'             => $sender,
					'receiver'           => self::receiver( $order ),
					'parcel'             => $parcel,
				)
			);
			if ( is_wp_error( $sh ) ) {
				return self::fail( $order, $sh->get_error_message() );
			}
			$order->update_meta_data( self::M_SHIPMENT, (string) $sh['id'] );
			$order->update_meta_data( self::M_SERVICE, $service );
			$order->update_meta_data( self::M_PRODUCT, $product );
			$order->update_meta_data( self::M_TRACKING, (string) ( $sh['tracking_ids'][0] ?? '' ) );
			$order->update_meta_data( self::M_PRICE, null !== ( $sh['price_inc_tax'] ?? null ) ? (string) $sh['price_inc_tax'] : '' );
			$order->update_meta_data( self::M_STATE, 'created' );
			$order->delete_meta_data( self::M_ERROR );
			$order->save();
		}

		// 2. The order that pays for it (on the stored card, or the charge account).
		if ( '' === (string) $order->get_meta( self::M_ORDER ) ) {
			$charge = 'CHARGE_TO_ACCOUNT' === $s['payment_method'];
			$o      = GR_Ship_Api::create_order(
				array(
					'shipment_ids'       => array( (string) $order->get_meta( self::M_SHIPMENT ) ),
					'reference'          => GR_Ship_Rules::reference( $number ),
					'payment_method'     => $charge ? 'CHARGE_TO_ACCOUNT' : 'STORED_PAYMENT',
					'charge_account_ref' => $charge ? (string) $s['charge_account'] : null,
				)
			);
			if ( is_wp_error( $o ) ) {
				$d = (array) $o->get_error_data();
				return self::fail( $order, ! empty( $d['limit'] ) ? GR_Ship_Plan::limit_message() : $o->get_error_message(), 'created' );
			}
			$order->update_meta_data( self::M_ORDER, (string) $o['id'] );
			$order->update_meta_data( self::M_STATE, 'ordered' );
			$order->delete_meta_data( self::M_ERROR );
			$order->save();
			if ( $charge && empty( $o['paid_at'] ) ) {
				$paid = GR_Ship_Api::pay_order( (string) $o['id'] );
				if ( is_wp_error( $paid ) ) {
					return self::fail( $order, $paid->get_error_message(), 'ordered' );
				}
			}
		}

		// 3. The label PDF.
		if ( '' === (string) $order->get_meta( self::M_LABEL ) ) {
			$label = GR_Ship_Api::create_labels( (string) $order->get_meta( self::M_ORDER ) );
			if ( is_wp_error( $label ) ) {
				return self::fail( $order, $label->get_error_message(), 'ordered' );
			}
			if ( 'ready' !== ( $label['status'] ?? '' ) && empty( $label['byte_size'] ) ) {
				$again = GR_Ship_Api::refresh_label( (string) $label['id'] );
				if ( ! is_wp_error( $again ) ) {
					$label = $again;
				}
			}
			$order->update_meta_data( self::M_LABEL, (string) $label['id'] );
			$order->update_meta_data( self::M_STATE, 'labelled' );
			$order->delete_meta_data( self::M_ERROR );
			$order->save();
		}

		// 4. The tracking number on the order.
		$tracking = (string) $order->get_meta( self::M_TRACKING );
		GR_Ship_Tracking::write_back( $order, $tracking );
		if ( GR_Ship_Settings::get( 'complete_on_label' ) && $order->has_status( 'processing' ) ) {
			$order->update_status( 'completed', __( 'Australia Post label created (GoRoute Shipping).', 'goroute-shipping-for-australia-post' ) );
		}
		return array(
			'ok'      => true,
			'message' => '' !== $tracking
							/* translators: 1: order number, 2: tracking number */
							? sprintf( __( 'Label ready for order %1$s, tracking %2$s.', 'goroute-shipping-for-australia-post' ), $number, $tracking )
							/* translators: %s: order number */
							: sprintf( __( 'Label ready for order %s.', 'goroute-shipping-for-australia-post' ), $number ),
		);
	}

	/** Automatic labels (Processing = paid). Off by default; every outcome lands on the order. */
	public static function maybe_auto_label( $order_id ): void {
		if ( ! GR_Ship_Settings::get( 'auto_label' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order && self::is_to_ship( $order ) && '' === (string) $order->get_meta( self::M_LABEL ) ) {
			GR_Ship_Queue::enqueue_label( (int) $order_id );
		}
	}

	/** Cancel a shipment not yet paid for (Australia Post refuses after payment: void it in MyPost Business). */
	public static function cancel( WC_Order $order ): array {
		$id = (string) $order->get_meta( self::M_SHIPMENT );
		if ( '' === $id ) {
			return array(
				'ok'      => false,
				'message' => __( 'This order has no shipment to cancel.', 'goroute-shipping-for-australia-post' ),
			);
		}
		if ( '' !== (string) $order->get_meta( self::M_ORDER ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'This label is paid for. Void it in MyPost Business; Australia Post refunds unused labels there.', 'goroute-shipping-for-australia-post' ),
			);
		}
		$r = GR_Ship_Api::delete_shipment( $id );
		if ( is_wp_error( $r ) ) {
			return array(
				'ok'      => false,
				'message' => $r->get_error_message(),
			);
		}
		foreach ( array( self::M_SHIPMENT, self::M_SERVICE, self::M_PRODUCT, self::M_TRACKING, self::M_PRICE, self::M_ERROR ) as $k ) {
			$order->delete_meta_data( $k );
		}
		$order->update_meta_data( self::M_STATE, 'cancelled' );
		$order->save();
		return array(
			'ok'      => true,
			'message' => __( 'Shipment cancelled.', 'goroute-shipping-for-australia-post' ),
		);
	}

	// ── the order screen ───────────────────────────────────────────────────

	public static function meta_box(): void {
		$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& function_exists( 'wc_get_container' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'gr-ship-label', __( 'Australia Post', 'goroute-shipping-for-australia-post' ), array( __CLASS__, 'render_box' ), $screen, 'side', 'default' );
	}

	public static function render_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$state    = (string) $order->get_meta( self::M_STATE );
		$tracking = (string) $order->get_meta( self::M_TRACKING );
		$error    = (string) $order->get_meta( self::M_ERROR );
		$labelled = '' !== (string) $order->get_meta( self::M_LABEL );
		echo '<div class="gr-ship-box">';
		if ( $labelled ) {
			echo '<p><strong>' . esc_html( GR_Ship_Admin::state_label( $state ) ) . '</strong></p>';
			if ( '' !== $tracking ) {
				echo '<p>' . esc_html__( 'Tracking:', 'goroute-shipping-for-australia-post' ) . ' <a href="' . esc_url( GR_Ship_Rules::tracking_link( $tracking ) ) . '" target="_blank" rel="noopener">' . esc_html( $tracking ) . '</a></p>';
			}
			$pickup = $order->get_meta( self::M_PICKUP );
			if ( is_array( $pickup ) && ! empty( $pickup['date'] ) ) {
				/* translators: 1: pickup date, 2: pickup number */
				echo '<p>' . esc_html( sprintf( __( 'Pickup %1$s (%2$s)', 'goroute-shipping-for-australia-post' ), $pickup['date'], $pickup['number'] ?? '' ) ) . '</p>';
			}
			echo '<p><a class="button" target="_blank" href="' . esc_url( self::url( 'gr_ship_pdf', $order->get_id() ) ) . '">' . esc_html__( 'Label PDF', 'goroute-shipping-for-australia-post' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( self::url( 'gr_ship_refresh', $order->get_id() ) ) . '">' . esc_html__( 'Refresh tracking', 'goroute-shipping-for-australia-post' ) . '</a></p>';
		} else {
			if ( '' !== $error ) {
				echo '<p class="gr-ship-error">' . esc_html( $error ) . '</p>';
			}
			if ( ! GR_Ship_Settings::ready() ) {
				echo '<p>' . esc_html__( 'GoRoute Shipping is not set up yet, so no label can be made.', 'goroute-shipping-for-australia-post' )
					. ' <a href="' . esc_url( GR_Ship_Admin::page_url( 'setup' ) ) . '">' . esc_html__( 'Finish the set-up', 'goroute-shipping-for-australia-post' ) . '</a></p>';
			} elseif ( ! self::is_to_ship( $order ) ) {
				echo '<p>' . esc_html__( 'Labels are for paid orders to an Australian address.', 'goroute-shipping-for-australia-post' ) . '</p>';
			} else {
				$s = GR_Ship_Settings::all();
				// No <form> of its own: this box sits inside WooCommerce's order form, and a browser ignores a
				// nested form, so a form here would have submitted (and its _wpnonce and action clashed with) the
				// order's. The button saves the order as WooCommerce does, under a name of its own, and
				// from_order_save() creates the label from WooCommerce's save hook.
				wp_nonce_field( 'gr_ship_label_' . $order->get_id(), 'gr_ship_nonce', false );
				echo '<p><label>' . esc_html__( 'Parcel weight (kg, optional)', 'goroute-shipping-for-australia-post' ) . '<br><input type="text" inputmode="decimal" name="gr_ship_weight" class="small-text" value="' . esc_attr( (string) $order->get_meta( self::M_WEIGHT ) ) . '"></label></p>';
				echo '<p><label>' . esc_html__( 'Packaging', 'goroute-shipping-for-australia-post' ) . '<br><select name="gr_ship_package">';
				$current = (string) $order->get_meta( self::M_PACKAGE );
				echo '<option value="">' . esc_html(
					sprintf(
					/* translators: %s: the store's packaging */
						__( 'Store default (%s)', 'goroute-shipping-for-australia-post' ),
						GR_Ship_Rules::package_label( GR_Ship_Rules::package_of( $s['package'] ) )
					)
				) . '</option>';
				foreach ( array_keys( GR_Ship_Rules::PACKAGES ) as $k ) {
					echo '<option value="' . esc_attr( $k ) . '"' . selected( $current, $k, false ) . '>' . esc_html( GR_Ship_Rules::package_label( $k ) ) . '</option>';
				}
				echo '</select></label></p>';
				echo '<p><button type="submit" class="button button-primary" name="gr_ship_create_label" value="1">' . esc_html__( 'Create label', 'goroute-shipping-for-australia-post' ) . '</button></p>';
				if ( '' !== (string) $order->get_meta( self::M_SHIPMENT ) && '' === (string) $order->get_meta( self::M_ORDER ) ) {
					echo '<p><a href="' . esc_url( self::url( 'gr_ship_cancel', $order->get_id() ) ) . '">' . esc_html__( 'Cancel the unpaid shipment', 'goroute-shipping-for-australia-post' ) . '</a></p>';
				}
			}
		}
		echo '</div>';
	}

	private static function url( string $action, int $order_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action . '&order_id=' . $order_id ), $action . '_' . $order_id );
	}

	private static function order_from_request( string $action, string $nonce_name = '_wpnonce' ): WC_Order {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'goroute-shipping-for-australia-post' ) );
		}
		// The order id from the URL: the label button posts WooCommerce's whole order form along.
		$id = absint( $_GET['order_id'] ?? ( $_REQUEST['order_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked on the next line.
		check_admin_referer( $action . '_' . $id, $nonce_name );
		$order = wc_get_order( $id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'goroute-shipping-for-australia-post' ) );
		}
		return $order;
	}

	private static function back( WC_Order $order, array $r ): void {
		GR_Ship_Admin::flash( $r['ok'] ? 'success' : 'error', $r['message'] );
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * "Create label" on the order screen: the order form was saved with the box's button, which
	 * WooCommerce reports through its save hook (the HPOS and the classic order screens alike). The
	 * box's own nonce is checked; WooCommerce has checked the order form's.
	 *
	 * @param int $order_id The order being saved.
	 */
	public static function from_order_save( $order_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified just below.
		if ( empty( $_POST['gr_ship_create_label'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['gr_ship_nonce'] ?? '' ) );
		if ( ! wp_verify_nonce( $nonce, 'gr_ship_label_' . absint( $order_id ) ) ) {
			GR_Ship_Admin::flash( 'error', __( 'That label request has expired. Reload the order and press Create label again.', 'goroute-shipping-for-australia-post' ) );
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order ) {
			return;
		}
		$weight = GR_Ship_Rules::weight_input( sanitize_text_field( wp_unslash( $_POST['gr_ship_weight'] ?? '' ) ) );
		$pkg    = sanitize_text_field( wp_unslash( $_POST['gr_ship_package'] ?? '' ) );
		// phpcs:enable
		$weight > 0 ? $order->update_meta_data( self::M_WEIGHT, $weight ) : $order->delete_meta_data( self::M_WEIGHT );
		'' !== $pkg && isset( GR_Ship_Rules::PACKAGES[ $pkg ] ) ? $order->update_meta_data( self::M_PACKAGE, $pkg ) : $order->delete_meta_data( self::M_PACKAGE );
		$order->save();
		$r = self::create_label( $order );
		GR_Ship_Admin::flash( $r['ok'] ? 'success' : 'error', $r['message'] );
	}

	public static function handle_cancel(): void {
		$order = self::order_from_request( 'gr_ship_cancel' );
		self::back( $order, self::cancel( $order ) );
	}

	public static function handle_refresh(): void {
		$order = self::order_from_request( 'gr_ship_refresh' );
		self::back( $order, GR_Ship_Tracking::refresh( $order ) );
	}

	/** The label PDF, streamed from GoRoute (the merchant never needs to sign in to MyPost Business to reprint). */
	public static function handle_pdf(): void {
		$order = self::order_from_request( 'gr_ship_pdf' );
		$id    = (string) $order->get_meta( self::M_LABEL );
		$pdf   = '' !== $id ? GR_Ship_Api::label_pdf( $id ) : new WP_Error( 'gr_ship_no_label', __( 'This order has no label yet.', 'goroute-shipping-for-australia-post' ) );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="auspost-label-' . sanitize_file_name( (string) $order->get_order_number() ) . '.pdf"' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF bytes, not HTML.
		exit;
	}

	// ── order actions and bulk ─────────────────────────────────────────────

	public static function order_actions( array $actions ): array {
		$actions['gr_ship_create_label'] = __( 'Create Australia Post label', 'goroute-shipping-for-australia-post' );
		return $actions;
	}

	public static function order_action( WC_Order $order ): void {
		$r = self::create_label( $order );
		GR_Ship_Admin::flash( $r['ok'] ? 'success' : 'error', $r['message'] );
	}

	public static function bulk_action( array $actions ): array {
		$actions['gr_ship_bulk_labels'] = __( 'Create Australia Post labels', 'goroute-shipping-for-australia-post' );
		return $actions;
	}

	/** Bulk: the labels are made in the background, ten at a time, each one recorded on its order. */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'gr_ship_bulk_labels' !== $action || ! current_user_can( 'manage_woocommerce' ) ) {
			return $redirect;
		}
		$n = GR_Ship_Queue::enqueue_bulk( array_map( 'absint', (array) $ids ) );
		GR_Ship_Admin::flash(
			'success',
			sprintf(
			/* translators: %d: number of orders */
				_n( 'Creating the label for %d order in the background; it shows on the order when it is ready.', 'Creating labels for %d orders in the background; each shows on its order when it is ready.', $n, 'goroute-shipping-for-australia-post' ),
				$n
			)
		);
		return $redirect;
	}
}
