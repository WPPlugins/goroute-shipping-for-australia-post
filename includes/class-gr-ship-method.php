<?php
/**
 * The shipping method: live Australia Post rates at checkout, priced on the
 * merchant's own MyPost Business account. Added to a shipping zone like any
 * WooCommerce method; works with the classic and the block checkout.
 *
 * It never blocks a checkout: when Australia Post is slow (6 s), refuses, or the
 * cart has no weight, it offers no rate and the zone's other methods (the
 * merchant's flat rate, say) are what the buyer sees. Why is kept for the
 * merchant on the plugin's Set-up page.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Method extends WC_Shipping_Method {

	const ID = 'gr_ship_auspost';

	/** How long one parcel's prices are reused (WooCommerce asks again on every cart or address change). */
	const RATE_TTL = 10 * MINUTE_IN_SECONDS;

	public function __construct( $instance_id = 0 ) {
		$this->id                   = self::ID;
		$this->instance_id          = absint( $instance_id );
		$this->method_title         = __( 'Australia Post (GoRoute Shipping)', 'goroute-shipping-for-australia-post' );
		$this->method_description   = __( 'Live MyPost Business rates for Parcel Post and Express Post. Services, packaging and handling fee are set in WooCommerce → GoRoute Shipping.', 'goroute-shipping-for-australia-post' );
		$this->supports             = array( 'shipping-zones', 'instance-settings' );
		$this->instance_form_fields = array(
			'title_note' => array(
				'title'       => __( 'Settings', 'goroute-shipping-for-australia-post' ),
				'type'        => 'title',
				'description' => __( 'This method shows the services chosen in WooCommerce → GoRoute Shipping → Set-up, at your own MyPost Business prices. Add another method to this zone (a flat rate) as the fallback shown when Australia Post cannot price a cart.', 'goroute-shipping-for-australia-post' ),
			),
		);
		$this->title                = __( 'Australia Post', 'goroute-shipping-for-australia-post' );
		$this->enabled              = 'yes';
		$this->init_settings();
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/** @param array $package WooCommerce's shipping package for the cart. */
	public function calculate_shipping( $package = array() ) {
		try {
			$rates = self::rates_for_package( $package );
		} catch ( \Throwable $t ) {
			// A checkout is never stopped by this method: no rate, the zone's other methods, and the reason logged.
			GR_Ship_Log::error( sprintf( 'Checkout rates failed and were skipped: %s in %s:%d', $t->getMessage(), basename( $t->getFile() ), $t->getLine() ) );
			return;
		}
		foreach ( $rates as $r ) {
			$this->add_rate(
				array(
					'id'        => $this->get_rate_id( $r['service'] ),
					'label'     => $r['title'],
					'cost'      => $r['cost'],
					// Australia Post prices include GST: the price is what the buyer pays, never taxed again.
					'taxes'     => false,
					'package'   => $package,
					'meta_data' => array(
						'gr_ship_service' => $r['service'],
						'gr_ship_eta'     => $r['delivery_time'],
					),
				)
			);
		}
	}

	/** The rates for a WooCommerce package, or none (never an error). */
	public static function rates_for_package( array $package ): array {
		$s       = GR_Ship_Settings::all();
		$offered = GR_Ship_Settings::services();
		$sender  = GR_Ship_Settings::sender();
		if ( ! GR_Ship_Api::is_configured() || '' === (string) $s['carrier_account_id'] || '' === $sender['postcode'] || ! $offered ) {
			return array();
		}
		if ( 'AUD' !== strtoupper( (string) get_woocommerce_currency() ) ) {
			self::problem( __( 'Australia Post prices in Australian dollars only: no rate is shown while the store\'s currency is not AUD.', 'goroute-shipping-for-australia-post' ) );
			return array();
		}
		$dest     = (array) ( $package['destination'] ?? array() );
		$country  = strtoupper( (string) ( $dest['country'] ?? '' ) );
		$postcode = trim( (string) ( $dest['postcode'] ?? '' ) );
		if ( 'AU' !== $country || '' === $postcode ) {
			return array(); // International is phase 2; a cart without a postcode is not priced yet.
		}
		$lines = array();
		foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product || ! is_object( $product ) ) {
				continue;
			}
			$lines[] = array(
				'weight'   => (float) $product->get_weight(),
				'quantity' => (int) ( $item['quantity'] ?? 1 ),
				'virtual'  => $product->is_virtual(),
				// A variation set to "Same as parent" reads its parent's class here.
				'class_id' => (int) $product->get_shipping_class_id(),
			);
		}
		// A product in a "Parcel Post only" class (loose lithium batteries, say) never travels by Express Post.
		if ( GR_Ship_Rules::has_road_only( $lines, GR_Ship_Settings::road_only_classes() ) ) {
			$offered = GR_Ship_Rules::services_for( $offered, true );
			if ( ! $offered ) {
				self::problem( __( 'A cart held a Parcel Post-only product, and Parcel Post is not one of your checkout services, so checkout showed your other rates. Tick Parcel Post under Services at checkout in Set-up.', 'goroute-shipping-for-australia-post' ) );
				return array();
			}
		}
		$unit   = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		$weight = GR_Ship_Rules::order_weight_kg( $lines, $unit, 0, $s['default_weight'] );
		$pkg    = GR_Ship_Rules::package_for_order( GR_Ship_Rules::package_of( $s['package'] ), $weight );
		$box    = GR_Ship_Settings::box();
		if ( ! GR_Ship_Rules::is_flat_rate( $pkg ) ) {
			if ( $weight <= 0 ) {
				self::problem( __( 'A cart had no weight: its products have no weight in WooCommerce. Set a default parcel weight in Set-up, or add weights to the products.', 'goroute-shipping-for-australia-post' ) );
				return array();
			}
			if ( $weight > GR_Ship_Rules::MAX_PARCEL_KG ) {
				self::problem(
					sprintf(
					/* translators: 1: weight in kg, 2: maximum kg */
						__( 'A cart weighed %1$s kg, more than the %2$s kg Australia Post carries in one parcel, so checkout showed your other rates.', 'goroute-shipping-for-australia-post' ),
						$weight,
						GR_Ship_Rules::MAX_PARCEL_KG
					)
				);
				return array();
			}
		}
		$key    = GR_Ship_Rules::rate_cache_key( (string) $s['carrier_account_id'], $sender['postcode'], $postcode, $weight, $box, $pkg, $offered );
		$quotes = get_transient( $key );
		if ( ! is_array( $quotes ) ) {
			$parcels = GR_Ship_Rules::is_flat_rate( $pkg )
				? array_map(
					function ( $k, $i ) use ( $pkg, $weight ) {
						return array(
							'item_reference' => 'item-' . ( $i + 1 ),
							'product_id'     => GR_Ship_Rules::flat_product( $k, $pkg ),
							'weight_kg'      => $weight > 0 ? $weight : 0,
						);
					},
					$offered,
					array_keys( $offered )
				)
				: array(
					array(
						'product_id' => '',
						'weight_kg'  => $weight,
						'length_cm'  => $box['length'],
						'width_cm'   => $box['width'],
						'height_cm'  => $box['height'],
					),
				);
			$r       = GR_Ship_Api::quotes(
				array(
					'carrier_account_id' => (string) $s['carrier_account_id'],
					'from_postcode'      => $sender['postcode'],
					'to_postcode'        => $postcode,
					'to_country'         => 'AU',
					'parcels'            => $parcels,
				)
			);
			if ( is_wp_error( $r ) ) {
				$d = (array) $r->get_error_data();
				// A timeout is Australia Post being slow, not the set-up: only a refusal is worth showing the merchant.
				if ( empty( $d['retryable'] ) ) {
					self::problem(
						sprintf(
						/* translators: 1: postcode, 2: the reason */
							__( 'Australia Post did not price a cart to %1$s: %2$s', 'goroute-shipping-for-australia-post' ),
							$postcode,
							$r->get_error_message()
						)
					);
				}
				return array();
			}
			$quotes = (array) ( $r['quotes'] ?? array() );
			set_transient( $key, $quotes, self::RATE_TTL );
			GR_Ship_Log::info( GR_Ship_Rules::priced_message( $quotes, $weight, $postcode ) );
		}
		$rates = GR_Ship_Rules::rates_from( $quotes, $offered, (float) $s['handling_fee'], $pkg );
		self::problem(
			$rates ? null : sprintf(
			/* translators: 1: weight in kg, 2: postcode */
				__( 'Australia Post offered none of your checkout services for a %1$s kg parcel to %2$s.', 'goroute-shipping-for-australia-post' ),
				$weight,
				$postcode
			)
		);
		return $rates;
	}

	/** Why the last cart got no Australia Post rate (shown on Set-up); null clears it. */
	public static function problem( ?string $message ): void {
		if ( null === $message ) {
			if ( get_option( 'gr_ship_rate_problem' ) ) {
				delete_option( 'gr_ship_rate_problem' );
			}
			return;
		}
		// Checkout asks again on every cart or address change: log a reason once, then again only after ten minutes.
		$last = get_option( 'gr_ship_rate_problem' );
		if ( ! is_array( $last ) || ( $last['message'] ?? '' ) !== substr( $message, 0, 300 ) || time() - (int) ( $last['at'] ?? 0 ) >= self::RATE_TTL ) {
			GR_Ship_Log::warning( 'No Australia Post rate at checkout: ' . $message );
		}
		update_option(
			'gr_ship_rate_problem',
			array(
				'at'      => time(),
				'message' => substr( $message, 0, 300 ),
			),
			false
		);
	}
}
