<?php
/**
 * The pure rules: no WordPress calls beyond translation, no network. How a
 * WooCommerce cart or order becomes a GoRoute shipping request, which checkout
 * rate a quote gives, and what the merchant is told when something is missing.
 *
 * A port of the Wix app's docker/goroute-wix/app/goroute/auspost.ts, so the
 * two channels behave the same. Service names follow Australia Post's
 * eCommerce Partner Brand Guide v2.1 (p.7): "MyPost Business: Parcel Post" /
 * "MyPost Business: Express Post", never shortened.
 *
 * Tested without WordPress: integrations/woocommerce/tests/shipping-rules-test.php.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Rules {

	/** The own-packaging services a merchant may offer at checkout, by service family. */
	const SERVICES = array(
		'parcel'  => array(
			'title'    => 'MyPost Business: Parcel Post',
			'products' => array( 'B30', 'B31' ),
		),
		'express' => array(
			'title'    => 'MyPost Business: Express Post',
			'products' => array( 'B20', 'B21' ),
		),
	);

	/**
	 * The packaging a parcel travels in: the merchant's own box (priced on weight
	 * and size), or one of Australia Post's flat-rate satchels and boxes (one
	 * price per size, up to 5 kg). Parcel Post's flat-rate product is BE1<code>,
	 * Express Post's BE9<code>.
	 */
	const PACKAGES = array(
		'own' => array( 'Your own packaging', '' ),
		'P05' => array( 'Flat Rate Satchel Small', '225 x 355 mm' ),
		'P10' => array( 'Flat Rate Satchel Medium', '270 x 390 mm' ),
		'P30' => array( 'Flat Rate Satchel Large', '315 x 405 mm' ),
		'P50' => array( 'Flat Rate Satchel Extra Large', '440 x 510 mm' ),
		'PM0' => array( 'Flat Rate Satchel Extra Small', '215 x 280 mm' ),
		'PB1' => array( 'Flat Rate Box Small', '220 x 160 x 70 mm' ),
		'PB2' => array( 'Flat Rate Box Medium', '240 x 190 x 120 mm' ),
		'PB3' => array( 'Flat Rate Box Large', '390 x 280 x 140 mm' ),
		'PB4' => array( 'Flat Rate Box Extra Large', '440 x 277 x 168 mm' ),
	);

	const FLAT_PREFIX = array(
		'parcel'  => 'BE1',
		'express' => 'BE9',
	);

	/** What a flat-rate satchel or box carries (Australia Post: 5 kg). */
	const FLAT_RATE_MAX_KG = 5;

	/** Australia Post's heaviest own-packaging parcel (B21 / B31 carry up to 22 kg). */
	const MAX_PARCEL_KG = 22;

	/** The box a parcel is assumed to travel in when the store has not set one (cm). */
	const DEFAULT_BOX = array(
		'length' => 30,
		'width'  => 20,
		'height' => 10,
	);

	const AU_STATES = array( 'ACT', 'NSW', 'NT', 'QLD', 'SA', 'TAS', 'VIC', 'WA' );

	/** Australia Post's field length (MyPost Business guide §8.2.2: refused, never shortened). */
	const MAX_FIELD = 40;

	// ── packaging and services ──────────────────────────────────────────────

	public static function package_of( $v ): string {
		$k = trim( (string) $v );
		return isset( self::PACKAGES[ $k ] ) ? $k : 'own';
	}

	public static function is_flat_rate( string $pkg ): bool {
		return 'own' !== $pkg;
	}

	/** "Flat Rate Satchel Medium (270 x 390 mm)". */
	public static function package_label( string $pkg ): string {
		$p = self::PACKAGES[ self::package_of( $pkg ) ];
		return 'own' === $pkg ? $p[0] : $p[0] . ' (' . $p[1] . ')';
	}

	/** The flat-rate product of a service and package: Parcel Post Flat Rate Satchel Medium = BE1P10. */
	public static function flat_product( string $service, string $pkg ): string {
		return self::FLAT_PREFIX[ $service ] . $pkg;
	}

	/** The service family of an Australia Post product id, or null for one not offered at checkout. */
	public static function service_of( $product_id ): ?string {
		$p = strtoupper( (string) $product_id );
		foreach ( self::SERVICES as $key => $svc ) {
			if ( in_array( $p, $svc['products'], true ) ) {
				return $key;
			}
		}
		foreach ( self::FLAT_PREFIX as $key => $prefix ) {
			foreach ( array_keys( self::PACKAGES ) as $pkg ) {
				if ( 'own' !== $pkg && $prefix . $pkg === $p ) {
					return $key;
				}
			}
		}
		return null;
	}

	/** Only the services we know, in a stable order. */
	public static function services_of( $chosen ): array {
		$out = array();
		foreach ( (array) $chosen as $k ) {
			if ( isset( self::SERVICES[ $k ] ) && ! in_array( $k, $out, true ) ) {
				$out[] = $k;
			}
		}
		return $out;
	}

	/**
	 * The services that may carry goods Australia Post moves by road only (loose
	 * lithium batteries and other dangerous goods it refuses by air): Parcel Post.
	 * Express Post travels by air, so it is never offered or used for them.
	 */
	const ROAD_SERVICES = array( 'parcel' );

	/** Shipping class ids the store marked "Parcel Post only": positive integers, each once. */
	public static function class_ids_of( $chosen ): array {
		$out = array();
		foreach ( (array) $chosen as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** True when a cart or order line (its 'class_id') is in a "Parcel Post only" shipping class. Virtual lines never ship. */
	public static function has_road_only( array $lines, array $road_only_ids ): bool {
		$ids = self::class_ids_of( $road_only_ids );
		if ( ! $ids ) {
			return false;
		}
		foreach ( $lines as $l ) {
			if ( empty( $l['virtual'] ) && in_array( (int) ( $l['class_id'] ?? 0 ), $ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** The services a cart may be offered: all the store offers, or only the road ones when it holds a road-only product. */
	public static function services_for( array $offered, bool $road_only ): array {
		if ( ! $road_only ) {
			return array_values( $offered );
		}
		return array_values( array_intersect( $offered, self::ROAD_SERVICES ) );
	}

	/** The service an order's label is bought on: the chosen one, Parcel Post when the order holds a road-only product. */
	public static function label_service( string $chosen, bool $road_only ): string {
		if ( $road_only && ! in_array( $chosen, self::ROAD_SERVICES, true ) ) {
			return self::ROAD_SERVICES[0];
		}
		return $chosen;
	}

	/**
	 * The packaging one order goes in: the one chosen for it, else the store's.
	 * A store that sends in a flat-rate package sends an order too heavy for one
	 * (over 5 kg) in its own box instead; an order the merchant put in a
	 * flat-rate package by hand is never moved.
	 */
	public static function package_for_order( string $store_pkg, float $weight_kg, ?string $chosen = null ): string {
		if ( $chosen ) {
			return self::package_of( $chosen );
		}
		return self::is_flat_rate( $store_pkg ) && $weight_kg > self::FLAT_RATE_MAX_KG ? 'own' : $store_pkg;
	}

	/**
	 * The product id for a parcel of this service: the ≤ 5 kg band (B30 / B20)
	 * or the 5–22 kg band (B31 / B21), on the chargeable weight — the greater of
	 * actual and cubic (250 kg/m³) once the parcel is over 1 kg.
	 */
	public static function product_for( string $service, float $weight_kg, array $box, string $pkg = 'own' ): string {
		if ( self::is_flat_rate( $pkg ) ) {
			return self::flat_product( $service, $pkg );
		}
		$cubic                 = ( $box['length'] / 100 ) * ( $box['width'] / 100 ) * ( $box['height'] / 100 ) * 250;
		$chargeable            = $weight_kg > 1 ? max( $weight_kg, $cubic ) : $weight_kg;
		list( $light, $heavy ) = self::SERVICES[ $service ]['products'];
		return $chargeable > 5 ? $heavy : $light;
	}

	/** Australia Post's own-packaging box limits: 5 to 105 cm a side, at most 0.25 m³. "" when it fits. */
	public static function box_problem( array $box ): string {
		$sides = array( (float) $box['length'], (float) $box['width'], (float) $box['height'] );
		foreach ( $sides as $n ) {
			if ( $n < 5 || $n > 105 ) {
				return __( 'Each side of the box is 5 to 105 cm (Australia Post\'s limits).', 'goroute-shipping-for-australia-post' );
			}
		}
		$m3 = ( $sides[0] / 100 ) * ( $sides[1] / 100 ) * ( $sides[2] / 100 );
		if ( $m3 > 0.25 ) {
			return sprintf(
				/* translators: %s: the box volume in cubic metres */
				__( 'That box is %s m³; Australia Post carries at most 0.25 m³ in your own packaging. Enter a smaller box.', 'goroute-shipping-for-australia-post' ),
				number_format( $m3, 3 )
			);
		}
		return '';
	}

	// ── weight ─────────────────────────────────────────────────────────────

	/** Kilograms from a WooCommerce weight in the store's unit (kg, g, lbs, oz). */
	public static function to_kg( $weight, string $unit ): float {
		$w = (float) $weight;
		switch ( strtolower( $unit ) ) {
			case 'g':
				return $w / 1000;
			case 'lbs':
			case 'lb':
				return $w * 0.45359237;
			case 'oz':
				return $w * 0.028349523125;
			default:
				return $w;
		}
	}

	/** A weight a merchant typed (kg), or 0 when empty or out of range: three decimals, as Australia Post takes it. */
	public static function weight_input( $v ): float {
		$n = (float) str_replace( ',', '.', trim( (string) $v ) );
		return ( $n > 0 && $n <= self::MAX_PARCEL_KG ) ? ceil( $n * 1000 ) / 1000 : 0.0;
	}

	/**
	 * The parcel's weight from its lines: each shippable line's unit weight
	 * (store unit) times its quantity, rounded up to the gram.
	 *
	 * @param array $lines Each: array( 'weight' => unit weight, 'quantity' => n, 'virtual' => bool ).
	 */
	public static function parcel_weight_kg( array $lines, string $unit ): float {
		$total = 0.0;
		foreach ( $lines as $li ) {
			if ( ! empty( $li['virtual'] ) ) {
				continue;
			}
			$total += self::to_kg( $li['weight'] ?? 0, $unit ) * max( 1, (int) ( $li['quantity'] ?? 1 ) );
		}
		return ceil( $total * 1000 ) / 1000;
	}

	/**
	 * The weight a parcel is sent at: the weight the merchant typed for this
	 * order, else the products' weight, else the store's default parcel weight.
	 * Many stores never fill in a product weight, and Australia Post prices
	 * nothing at 0 kg (the Wix app's first merchant met exactly that).
	 */
	public static function order_weight_kg( array $lines, string $unit, $override_kg = 0, $default_kg = 0 ): float {
		$typed = self::weight_input( $override_kg );
		if ( $typed > 0 ) {
			return $typed;
		}
		$products = self::parcel_weight_kg( $lines, $unit );
		return $products > 0 ? $products : self::weight_input( $default_kg );
	}

	// ── addresses ──────────────────────────────────────────────────────────

	/** The state an Australian postcode belongs to, or "" when it is not one. */
	public static function state_of_postcode( $postcode ): string {
		$p = trim( (string) $postcode );
		if ( ! preg_match( '/^\d{4}$/', $p ) ) {
			return '';
		}
		$n  = (int) $p;
		$in = function ( $a, $b ) use ( $n ) {
			return $n >= $a && $n <= $b;
		};
		if ( $in( 200, 299 ) || $in( 2600, 2618 ) || $in( 2900, 2920 ) ) {
			return 'ACT';
		}
		if ( $in( 1000, 2599 ) || $in( 2619, 2899 ) || $in( 2921, 2999 ) ) {
			return 'NSW';
		}
		if ( $in( 3000, 3999 ) || $in( 8000, 8999 ) ) {
			return 'VIC';
		}
		if ( $in( 4000, 4999 ) || $in( 9000, 9999 ) ) {
			return 'QLD';
		}
		if ( $in( 5000, 5999 ) ) {
			return 'SA';
		}
		if ( $in( 6000, 6999 ) ) {
			return 'WA';
		}
		if ( $in( 7000, 7999 ) ) {
			return 'TAS';
		}
		if ( $in( 800, 999 ) ) {
			return 'NT';
		}
		return '';
	}

	public static function is_au_mobile( $phone ): bool {
		return (bool) preg_match( '/^(?:\+?61|0)4\d{8}$/', preg_replace( '/[\s\-()]/', '', (string) $phone ) );
	}

	/** A phone as Australia Post takes it (digits, spaces, + ( ) -, at most 20), or null. */
	public static function phone_of( $phone ): ?string {
		$p = trim( preg_replace( '/\s+/', ' ', preg_replace( '/[^0-9+()\- ]+/', ' ', (string) $phone ) ) );
		if ( strlen( $p ) > 20 ) {
			$p = preg_replace( '/[\s()\-]/', '', $p );
		}
		return ( '' !== $p && preg_match( '/^[0-9+()\- ]{1,20}$/', $p ) && preg_match( '/\d/', $p ) ) ? $p : null;
	}

	public static function email_ok( $email ): bool {
		$e = trim( (string) $email );
		return '' !== $e && strlen( $e ) <= 50 && (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $e );
	}

	/**
	 * Address lines of at most 40 characters, at most three: a long line is
	 * carried on over the next at a space. Lines that cannot be wrapped come back
	 * as they were, for the API to refuse with the field named.
	 */
	public static function wrap_lines( array $lines, int $max = self::MAX_FIELD, int $max_lines = 3 ): array {
		$out = array();
		foreach ( $lines as $raw ) {
			$rest = trim( preg_replace( '/\s+/', ' ', (string) $raw ) );
			$len  = strlen( $rest );
			while ( $len > $max ) {
				$cut = strrpos( substr( $rest, 0, $max + 1 ), ' ' );
				if ( false === $cut || $cut <= 0 ) {
					return $lines;
				}
				$out[] = rtrim( substr( $rest, 0, $cut ), ',' );
				$rest  = substr( $rest, $cut + 1 );
				$len   = strlen( $rest );
			}
			if ( '' !== $rest ) {
				$out[] = $rest;
			}
		}
		return count( $out ) <= $max_lines ? $out : $lines;
	}

	/**
	 * The receiver of an order, as GoRoute's shipping API takes it (AddressIn).
	 * Nothing is shortened: a value Australia Post would refuse is refused by the
	 * API with the field named, and the merchant fixes the order.
	 *
	 * @param array $a name, company, address_1, address_2, city, state, postcode, country, phone, email.
	 */
	public static function receiver_of( array $a ): array {
		$country  = strtoupper( trim( (string) ( $a['country'] ?? 'AU' ) ) );
		$postcode = trim( (string) ( $a['postcode'] ?? '' ) );
		$given    = strtoupper( trim( (string) ( $a['state'] ?? '' ) ) );
		$state    = $given;
		if ( 'AU' === $country && ! in_array( $given, self::AU_STATES, true ) ) {
			$derived = self::state_of_postcode( $postcode );
			$state   = ( null !== $derived && '' !== $derived ) ? $derived : $given;
		}
		$phone = self::phone_of( $a['phone'] ?? '' );
		$raw   = trim( (string) ( $a['email'] ?? '' ) );
		// Australia Post needs an email or an Australian mobile: an email it would
		// refuse is left out when a mobile is there, rather than refusing the label.
		$email   = ( '' !== $raw && ! self::email_ok( $raw ) && self::is_au_mobile( $phone ) ) ? null : ( '' !== $raw ? $raw : null );
		$company = trim( (string) ( $a['company'] ?? '' ) );
		$lines   = array_values( array_filter( array_map( 'trim', array( (string) ( $a['address_1'] ?? '' ), (string) ( $a['address_2'] ?? '' ) ) ) ) );
		return array(
			'name'          => trim( (string) ( $a['name'] ?? '' ) ),
			'business_name' => '' !== $company ? $company : null,
			'lines'         => self::wrap_lines( $lines ),
			'suburb'        => trim( (string) ( $a['city'] ?? '' ) ),
			'state'         => $state,
			'postcode'      => $postcode,
			'country'       => $country,
			'phone'         => $phone,
			'email'         => $email,
		);
	}

	// ── checkout rates ──────────────────────────────────────────────────────

	/** The checkout rate id for a service family (stable across weight bands). */
	public static function rate_code( string $service ): string {
		return 'auspost-' . $service;
	}

	public static function service_of_rate_code( $code ): ?string {
		return preg_match( '/^auspost-(parcel|express)$/', (string) $code, $m ) ? $m[1] : null;
	}

	/**
	 * The checkout rates: the cheapest quote of each offered service, in the
	 * packaging the store sends in, plus the handling fee. A service Australia
	 * Post did not price for this parcel is simply not offered.
	 *
	 * @return array Each: array( 'service', 'title', 'cost' (float, AUD inc. GST), 'delivery_time' ).
	 */
	public static function rates_from( array $quotes, array $offered, float $handling_fee = 0, string $pkg = 'own' ): array {
		$best = array();
		foreach ( $quotes as $q ) {
			$pid = strtoupper( (string) ( $q['product_id'] ?? '' ) );
			$key = self::service_of( $pid );
			if ( ! $key ) {
				continue;
			}
			// Only the packaging the store sends in: an own-box quote is also
			// answered with flat-rate prices, never offered to a store that does
			// not use them (and the other way round).
			$fits = self::is_flat_rate( $pkg ) ? ( self::flat_product( $key, $pkg ) === $pid ) : in_array( $pid, self::SERVICES[ $key ]['products'], true );
			if ( ! $fits || ! in_array( $key, $offered, true ) || ! is_numeric( $q['price_inc_tax'] ?? null ) ) {
				continue;
			}
			if ( ! isset( $best[ $key ] ) || (float) $q['price_inc_tax'] < (float) $best[ $key ]['price_inc_tax'] ) {
				$best[ $key ] = $q;
			}
		}
		$fee = max( 0.0, $handling_fee );
		$out = array();
		foreach ( $offered as $k ) {
			if ( ! isset( $best[ $k ] ) ) {
				continue;
			}
			$out[] = array(
				'service'       => $k,
				'title'         => self::SERVICES[ $k ]['title'],
				'cost'          => round( (float) $best[ $k ]['price_inc_tax'] + $fee, 2 ),
				'delivery_time' => (string) ( $best[ $k ]['delivery_time'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * The rate cache key: the same parcel to the same postcode is priced once in
	 * ten minutes (WooCommerce asks again whenever the cart or address changes).
	 * The weight is rounded up to 100 g; a flat-rate package needs no weight or box.
	 */
	/** One line for the log: what Australia Post priced for a cart (no address, the postcode only). */
	public static function priced_message( array $quotes, float $weight_kg, string $postcode ): string {
		$parts = array();
		foreach ( $quotes as $q ) {
			if ( isset( $q['product_id'], $q['price_inc_tax'] ) && is_numeric( $q['price_inc_tax'] ) ) {
				$parts[] = sprintf( '%s %s', (string) $q['product_id'], number_format( (float) $q['price_inc_tax'], 2, '.', '' ) );
			}
		}
		return sprintf( 'Australia Post priced a %s kg parcel to %s: %s.', $weight_kg, $postcode, $parts ? implode( ', ', $parts ) : 'no price returned' );
	}

	public static function rate_cache_key( string $account_id, string $from, string $to, float $weight_kg, array $box, string $pkg, array $offered ): string {
		$parts = self::is_flat_rate( $pkg )
			? array( $account_id, $from, $to, $pkg, implode( ',', $offered ) )
			: array( $account_id, $from, $to, ceil( $weight_kg * 10 ) / 10, $box['length'], $box['width'], $box['height'], implode( ',', $offered ) );
		return 'gr_ship_rate_' . md5( implode( '|', $parts ) );
	}

	// ── labels ─────────────────────────────────────────────────────────────

	/** The reference an order's shipment carries (at most 50 characters): WC-<order number>. */
	public static function reference( $order_number ): string {
		return substr( 'WC-' . preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $order_number ), 0, 50 );
	}

	/**
	 * The shipment's channel reference: this site and this order, so a shipment
	 * is never confused between two stores on one GoRoute account.
	 */
	public static function channel_ref( string $site_url, $order_id ): string {
		return substr( substr( md5( strtolower( rtrim( $site_url, '/\\' ) ) ), 0, 12 ) . ':' . (int) $order_id, 0, 100 );
	}

	/** Australia Post's tracking page for an article id. */
	public static function tracking_link( string $tracking_id ): string {
		return 'https://auspost.com.au/mypost/track/details/' . rawurlencode( $tracking_id );
	}

	// ── what the merchant is told ──────────────────────────────────────────

	public static function no_weight_message( $number ): string {
		return sprintf(
			/* translators: %s: order number */
			__( 'Order %s has no weight: its products have no weight in WooCommerce. Enter the parcel\'s weight on the order, choose a flat-rate satchel or box for it (no weight needed), or set a default parcel weight in GoRoute Shipping → Set-up.', 'goroute-shipping-for-australia-post' ),
			$number
		);
	}

	public static function too_heavy_message( $number, float $kg ): string {
		return sprintf(
			/* translators: 1: order number, 2: weight in kg, 3: maximum kg */
			__( 'Order %1$s weighs %2$s kg, more than the %3$s kg Australia Post carries in one parcel. Send it as several parcels from MyPost Business, or enter the weight of the parcel you are sending on the order.', 'goroute-shipping-for-australia-post' ),
			$number,
			$kg,
			self::MAX_PARCEL_KG
		);
	}

	public static function too_heavy_for_flat_message( $number, float $kg, string $pkg ): string {
		return sprintf(
			/* translators: 1: order number, 2: weight in kg, 3: package name, 4: maximum kg */
			__( 'Order %1$s weighs %2$s kg; a %3$s carries at most %4$s kg. Choose your own packaging for this order.', 'goroute-shipping-for-australia-post' ),
			$number,
			$kg,
			self::PACKAGES[ self::package_of( $pkg ) ][0],
			self::FLAT_RATE_MAX_KG
		);
	}

	/**
	 * A GoRoute error answer in words a shop owner can act on: the API's message,
	 * then its "action" when it adds something, then where to fix an address.
	 *
	 * @param int        $status HTTP status (0: not reached).
	 * @param array|null $body   Decoded body: top-level code/message/action, or the same under "detail".
	 */
	public static function error_message( int $status, ?array $body ): array {
		$d       = is_array( $body['detail'] ?? null ) ? $body['detail'] : array();
		$code    = (string) ( $body['code'] ?? $body['error_code'] ?? $d['code'] ?? $d['error_code'] ?? '' );
		$message = (string) ( $body['message'] ?? $d['message'] ?? ( is_string( $body['detail'] ?? null ) ? $body['detail'] : '' ) );
		$action  = trim( (string) ( $body['action'] ?? $d['action'] ?? '' ) );
		$field   = (string) ( $body['details']['field'] ?? $d['details']['field'] ?? '' );
		if ( 0 === $status ) {
			$message = __( 'GoRoute could not be reached. Try again in a moment.', 'goroute-shipping-for-australia-post' );
		} elseif ( '' === $message ) {
			/* translators: %d: HTTP status */
			$message = sprintf( __( 'GoRoute answered HTTP %d.', 'goroute-shipping-for-australia-post' ), $status );
		}
		if ( 'OAUTH_RETURN_NOT_ALLOWED' === $code || 'RETURN_URL_NOT_ALLOWED' === $code ) {
			// GoRoute sends the merchant back only to an https address on this store (never to a page it
			// cannot vouch for). Say what the shop owner can change rather than the rule.
			$message = __( 'Your WordPress admin must use https for this. In Settings → General, make both the WordPress Address and the Site Address start with https://, then try again.', 'goroute-shipping-for-australia-post' );
			$action  = '';
		}
		if ( '' !== $action && false === strpos( $message, $action ) ) {
			$message .= ' ' . $action;
		}
		if ( 0 === strpos( $field, 'receiver' ) ) {
			$message .= ' ' . __( 'Edit the shipping address on the order, then press Create label again.', 'goroute-shipping-for-australia-post' );
		} elseif ( 0 === strpos( $field, 'sender' ) ) {
			$message .= ' ' . __( 'Correct it in GoRoute Shipping → Set-up (sender address).', 'goroute-shipping-for-australia-post' );
		}
		return array(
			'code'      => $code,
			'message'   => trim( $message ),
			'field'     => $field,
			'retryable' => 0 === $status || 429 === $status || $status >= 500,
			'limit'     => 402 === $status && 'SHIPPING_LABEL_LIMIT' === $code,
		);
	}
}
