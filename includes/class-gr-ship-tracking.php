<?php
/**
 * The tracking number, where the customer looks for it: a note on the order
 * (sent to the customer), the Completed email and their My Account page.
 * Refreshed from Australia Post every six hours until delivered.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Tracking {

	public static function init(): void {
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'email_block' ), 20, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'account_block' ) );
	}

	/** Once per label: a customer note with the tracking link. */
	public static function write_back( WC_Order $order, string $tracking ): void {
		if ( '' === $tracking || $order->get_meta( '_gr_ship_noted' ) === $tracking ) {
			return;
		}
		$order->add_order_note(
			sprintf(
			/* translators: 1: tracking number, 2: tracking link */
				__( 'Your order is on its way with Australia Post. Tracking number %1$s: %2$s', 'goroute-shipping-for-australia-post' ),
				$tracking,
				GR_Ship_Rules::tracking_link( $tracking )
			),
			true
		);
		$order->update_meta_data( '_gr_ship_noted', $tracking );
		$order->save();
	}

	private static function tracking_of( $order ): string {
		return $order instanceof WC_Order ? (string) $order->get_meta( GR_Ship_Labels::M_TRACKING ) : '';
	}

	private static function labelled( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( GR_Ship_Labels::M_LABEL );
	}

	/** The Completed (and other customer) emails: the tracking link, once a label exists. */
	public static function email_block( $order, $sent_to_admin, $plain_text ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order || ! self::labelled( $order ) ) {
			return;
		}
		$t = self::tracking_of( $order );
		if ( '' === $t ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Australia Post tracking', 'goroute-shipping-for-australia-post' ) . ': ' . esc_html( $t ) . ' — ' . esc_url( GR_Ship_Rules::tracking_link( $t ) ) . "\n";
			return;
		}
		echo '<h2>' . esc_html__( 'Australia Post tracking', 'goroute-shipping-for-australia-post' ) . '</h2>';
		echo '<p><a href="' . esc_url( GR_Ship_Rules::tracking_link( $t ) ) . '">' . esc_html( $t ) . '</a></p>';
	}

	/** My Account → Orders → the order. */
	public static function account_block( $order ): void {
		if ( ! $order instanceof WC_Order || ! self::labelled( $order ) ) {
			return;
		}
		$t = self::tracking_of( $order );
		if ( '' === $t ) {
			return;
		}
		echo '<section class="gr-ship-tracking"><h2>' . esc_html__( 'Australia Post tracking', 'goroute-shipping-for-australia-post' ) . '</h2>';
		echo '<p>' . esc_html( GR_Ship_Admin::state_label( (string) $order->get_meta( GR_Ship_Labels::M_STATE ) ) ) . ' · <a href="' . esc_url( GR_Ship_Rules::tracking_link( $t ) ) . '" target="_blank" rel="noopener">' . esc_html( $t ) . '</a></p></section>';
	}

	/** Ask GoRoute (and through it Australia Post) where one parcel is. */
	public static function refresh( WC_Order $order ): array {
		$id = (string) $order->get_meta( GR_Ship_Labels::M_SHIPMENT );
		if ( '' === $id || ! self::labelled( $order ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'This order has no label to track yet.', 'goroute-shipping-for-australia-post' ),
			);
		}
		$r = GR_Ship_Api::track( $id );
		if ( is_wp_error( $r ) ) {
			return array(
				'ok'      => false,
				'message' => $r->get_error_message(),
			);
		}
		$status = (string) ( $r['shipment']['status'] ?? '' );
		$before = (string) $order->get_meta( GR_Ship_Labels::M_STATE );
		if ( in_array( $status, array( 'in_transit', 'delivered' ), true ) && $status !== $before ) {
			$order->update_meta_data( GR_Ship_Labels::M_STATE, $status );
			if ( 'delivered' === $status ) {
				$order->add_order_note( __( 'Australia Post: delivered.', 'goroute-shipping-for-australia-post' ) );
			}
		}
		$order->update_meta_data( GR_Ship_Labels::M_TRACKED, time() );
		$order->save();
		return array(
			'ok'      => true,
			'message' => GR_Ship_Admin::state_label( (string) $order->get_meta( GR_Ship_Labels::M_STATE ) ),
		);
	}

	/**
	 * The six-hourly run: every labelled, undelivered order of the last 60 days,
	 * at most 100 per run (the oldest-tracked first).
	 */
	public static function refresh_open(): void {
		if ( ! GR_Ship_Api::is_configured() ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'limit'        => 300,
				'status'       => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'date_created' => '>' . ( time() - 60 * DAY_IN_SECONDS ),
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		$open   = array();
		foreach ( $orders as $o ) {
			if ( self::labelled( $o ) && in_array( (string) $o->get_meta( GR_Ship_Labels::M_STATE ), array( 'labelled', 'in_transit' ), true ) ) {
				$open[] = $o;
			}
		}
		usort(
			$open,
			function ( $a, $b ) {
				return (int) $a->get_meta( GR_Ship_Labels::M_TRACKED ) <=> (int) $b->get_meta( GR_Ship_Labels::M_TRACKED );
			}
		);
		foreach ( array_slice( $open, 0, 100 ) as $o ) {
			self::refresh( $o );
		}
	}
}
