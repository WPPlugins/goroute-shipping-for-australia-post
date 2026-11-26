<?php
/**
 * Pickups: the labelled parcels waiting to be collected, the price of a pickup
 * today (PU1, booked before 1 pm) or the next business day (PU3) at the sender
 * address, and the booking, paid with the label payment method. Australia Post
 * numbers a pickup when it is paid, so the number shown is the paid order's.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Pickups {

	const PRODUCTS = array( 'PU1', 'PU3' );

	public static function init(): void {
		add_action( 'admin_post_gr_ship_book_pickup', array( __CLASS__, 'book' ) );
	}

	/** Labelled parcels not yet in a pickup, from the last 30 days. */
	public static function waiting(): array {
		$orders = wc_get_orders(
			array(
				'limit'        => 200,
				'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
				'orderby'      => 'date',
				'order'        => 'ASC',
			)
		);
		$out    = array();
		foreach ( $orders as $o ) {
			$pickup = $o->get_meta( GR_Ship_Labels::M_PICKUP );
			if ( '' !== (string) $o->get_meta( GR_Ship_Labels::M_LABEL ) && 'labelled' === (string) $o->get_meta( GR_Ship_Labels::M_STATE ) && empty( $pickup['id'] ) ) {
				$out[] = $o;
			}
		}
		return $out;
	}

	/** The pickups Australia Post offers at the sender address, with their prices. */
	public static function options(): array {
		$s = GR_Ship_Settings::all();
		if ( ! GR_Ship_Settings::ready() ) {
			return array( array(), __( 'Finish the set-up first.', 'goroute-shipping-for-australia-post' ) );
		}
		$avail = GR_Ship_Api::pickup_products( (string) $s['carrier_account_id'], GR_Ship_Settings::sender() );
		if ( is_wp_error( $avail ) ) {
			return array( array(), $avail->get_error_message() );
		}
		$ids = array();
		foreach ( (array) ( $avail['products'] ?? array() ) as $p ) {
			if ( in_array( (string) ( $p['product_id'] ?? '' ), self::PRODUCTS, true ) ) {
				$ids[] = (string) $p['product_id'];
			}
		}
		if ( ! $ids ) {
			return array( array(), __( 'Australia Post offers no pickup at your sender address. Take the parcels to a Post Office.', 'goroute-shipping-for-australia-post' ) );
		}
		$prices = GR_Ship_Api::pickup_prices( (string) $s['carrier_account_id'], $ids );
		$price  = array();
		if ( ! is_wp_error( $prices ) ) {
			foreach ( (array) ( $prices['prices'] ?? array() ) as $q ) {
				$price[ (string) ( $q['product_id'] ?? '' ) ] = $q['price_inc_tax'] ?? null;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'id'    => $id,
				'label' => 'PU1' === $id ? __( 'Today (book before 1 pm)', 'goroute-shipping-for-australia-post' ) : __( 'The next business day', 'goroute-shipping-for-australia-post' ),
				'price' => $price[ $id ] ?? null,
			);
		}
		return array( $out, '' );
	}

	public static function book(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'goroute-shipping-for-australia-post' ) );
		}
		check_admin_referer( 'gr_ship_book_pickup' );
		$product = sanitize_text_field( wp_unslash( $_POST['product'] ?? '' ) );
		$ids     = array_map( 'absint', (array) wp_unslash( $_POST['orders'] ?? array() ) );
		if ( ! in_array( $product, self::PRODUCTS, true ) ) {
			GR_Ship_Admin::bounce( __( 'Choose today or the next business day.', 'goroute-shipping-for-australia-post' ), 'error', 'pickups' );
		}
		$orders = array();
		foreach ( self::waiting() as $o ) {
			if ( in_array( $o->get_id(), $ids, true ) ) {
				$orders[] = $o;
			}
		}
		if ( ! $orders ) {
			GR_Ship_Admin::bounce( __( 'Tick the parcels the driver should collect.', 'goroute-shipping-for-australia-post' ), 'error', 'pickups' );
		}
		$s      = GR_Ship_Settings::all();
		$charge = 'CHARGE_TO_ACCOUNT' === $s['payment_method'];
		$ref    = 'WC-PICKUP-' . gmdate( 'Y-m-d' );
		$booked = GR_Ship_Api::book_pickups(
			array(
				'carrier_account_id' => (string) $s['carrier_account_id'],
				'pickups'            => array(
					array(
						'reference'          => $ref,
						'product_id'         => $product,
						'estimated_quantity' => count( $orders ),
						'address'            => GR_Ship_Settings::sender(),
						'shipment_ids'       => array_map(
							function ( $o ) {
								return (string) $o->get_meta( GR_Ship_Labels::M_SHIPMENT );
							},
							$orders
						),
					),
				),
			)
		);
		if ( is_wp_error( $booked ) ) {
			GR_Ship_Admin::bounce( $booked->get_error_message(), 'error', 'pickups' );
		}
		$pickup = $booked['pickups'][0] ?? null;
		if ( empty( $pickup['id'] ) ) {
			GR_Ship_Admin::bounce( __( 'Australia Post did not confirm the pickup.', 'goroute-shipping-for-australia-post' ), 'error', 'pickups' );
		}
		$paid = GR_Ship_Api::pay_pickups(
			array(
				'pickup_ids'         => array( (string) $pickup['id'] ),
				'reference'          => (string) ( $pickup['reference'] ?? $ref ),
				'payment_method'     => $charge ? 'CHARGE_TO_ACCOUNT' : 'STORED_PAYMENT',
				'charge_account_ref' => $charge ? (string) $s['charge_account'] : null,
			)
		);
		if ( is_wp_error( $paid ) ) {
			GR_Ship_Admin::bounce( $paid->get_error_message(), 'error', 'pickups' );
		}
		$done = $pickup;
		foreach ( (array) ( $paid['pickups'] ?? array() ) as $x ) {
			if ( ( $x['id'] ?? '' ) === $pickup['id'] ) {
				$done = $x;
			}
		}
		// Never carrier_ref in place of the number: that is Australia Post's internal id, not one a merchant can quote.
		$number = (string) ( $done['pickup_number'] ?? $pickup['pickup_number'] ?? '' );
		$date   = (string) ( $done['pickup_date'] ?? $pickup['pickup_date'] ?? '' );
		foreach ( $orders as $o ) {
			$o->update_meta_data(
				GR_Ship_Labels::M_PICKUP,
				array(
					'id'     => (string) $pickup['id'],
					'number' => $number,
					'date'   => $date,
				)
			);
			$o->save();
		}
		GR_Ship_Admin::bounce(
			sprintf(
			/* translators: 1: number of parcels, 2: date, 3: pickup number */
				_n( 'Pickup booked for %1$d parcel on %2$s (number %3$s). Leave it ready between 9 am and 4 pm.', 'Pickup booked for %1$d parcels on %2$s (number %3$s). Leave them ready between 9 am and 4 pm.', count( $orders ), 'goroute-shipping-for-australia-post' ),
				count( $orders ),
				$date,
				$number
			),
			'success',
			'pickups'
		);
	}

	public static function render(): void {
		echo '<h2>' . esc_html__( 'Pickups', 'goroute-shipping-for-australia-post' ) . '</h2>';
		$waiting = self::waiting();
		if ( ! $waiting ) {
			echo '<p>' . esc_html__( 'No labelled parcels are waiting for a pickup.', 'goroute-shipping-for-australia-post' ) . '</p>';
			return;
		}
		list( $options, $error ) = self::options();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'gr_ship_book_pickup' );
		echo '<input type="hidden" name="action" value="gr_ship_book_pickup">';
		echo '<table class="widefat striped"><thead><tr><th></th><th>' . esc_html__( 'Order', 'goroute-shipping-for-australia-post' ) . '</th><th>' . esc_html__( 'Tracking', 'goroute-shipping-for-australia-post' ) . '</th><th>' . esc_html__( 'Customer', 'goroute-shipping-for-australia-post' ) . '</th></tr></thead><tbody>';
		foreach ( $waiting as $o ) {
			echo '<tr><td><input type="checkbox" name="orders[]" value="' . esc_attr( (string) $o->get_id() ) . '" checked></td>';
			echo '<td><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . esc_html( (string) $o->get_order_number() ) . '</a></td>';
			echo '<td>' . esc_html( (string) $o->get_meta( GR_Ship_Labels::M_TRACKING ) ) . '</td>';
			echo '<td>' . esc_html( trim( $o->get_shipping_first_name() . ' ' . $o->get_shipping_last_name() ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( '' !== $error ) {
			echo '<p class="gr-ship-error">' . esc_html( $error ) . '</p></form>';
			return;
		}
		echo '<p>';
		foreach ( $options as $i => $opt ) {
			$price = null !== $opt['price'] ? ' — A$' . number_format( (float) $opt['price'], 2 ) : '';
			echo '<label style="margin-right:1.5em"><input type="radio" name="product" value="' . esc_attr( $opt['id'] ) . '"' . checked( 0, $i, false ) . '> ' . esc_html( $opt['label'] . $price ) . '</label>';
		}
		echo '</p><p><button class="button button-primary">' . esc_html__( 'Book and pay for the pickup', 'goroute-shipping-for-australia-post' ) . '</button></p></form>';
	}
}
