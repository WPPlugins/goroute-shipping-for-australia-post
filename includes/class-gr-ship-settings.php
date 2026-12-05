<?php
/**
 * What the store has set up, in one option (gr_ship_settings), read and written
 * only here. The GoRoute key and the connection details are separate options
 * (not autoloaded), so a settings save can never overwrite them.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Settings {

	const OPT = 'gr_ship_settings';

	/** What a new store starts with. Automatic labels are OFF (Syed, 25 Nov 2026): a WooCommerce store often checks an order by hand first. */
	public static function defaults(): array {
		return array(
			'carrier_account_id' => '',
			'carrier_account'    => '',
			'sender'             => array(
				'name'          => '',
				'business_name' => '',
				'lines'         => array( '', '' ),
				'suburb'        => '',
				'state'         => '',
				'postcode'      => '',
				'phone'         => '',
				'email'         => '',
			),
			'package'            => 'own',
			'box'                => GR_Ship_Rules::DEFAULT_BOX,
			'default_weight'     => 0,
			'services'           => array( 'parcel', 'express' ),
			'default_service'    => 'parcel',
			'road_only_classes'  => array(),
			'handling_fee'       => 0,
			'payment_method'     => 'STORED_PAYMENT',
			'charge_account'     => '',
			'auto_label'         => false,
			'complete_on_label'  => false,
		);
	}

	public static function all(): array {
		$saved       = get_option( self::OPT, array() );
		$s           = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		$s['sender'] = array_merge( self::defaults()['sender'], is_array( $s['sender'] ) ? $s['sender'] : array() );
		$s['box']    = array_merge( GR_Ship_Rules::DEFAULT_BOX, is_array( $s['box'] ) ? $s['box'] : array() );
		return $s;
	}

	public static function get( string $key ) {
		$s = self::all();
		return $s[ $key ] ?? null;
	}

	public static function update( array $changes ): void {
		update_option( self::OPT, array_merge( self::all(), $changes ), false );
	}

	/** The sender as GoRoute's AddressIn takes it. */
	public static function sender(): array {
		$s = self::all()['sender'];
		return array(
			'name'          => (string) $s['name'],
			'business_name' => '' !== trim( (string) $s['business_name'] ) ? (string) $s['business_name'] : null,
			'lines'         => array_values( array_filter( array_map( 'trim', (array) $s['lines'] ) ) ),
			'suburb'        => (string) $s['suburb'],
			'state'         => strtoupper( (string) $s['state'] ),
			'postcode'      => (string) $s['postcode'],
			'country'       => 'AU',
			'phone'         => GR_Ship_Rules::phone_of( $s['phone'] ),
			'email'         => '' !== trim( (string) $s['email'] ) ? trim( (string) $s['email'] ) : null,
		);
	}

	public static function box(): array {
		$b = self::all()['box'];
		$n = function ( $v, $d ) {
			return (float) $v > 0 ? (float) $v : (float) $d;
		};
		return array(
			'length' => $n( $b['length'], GR_Ship_Rules::DEFAULT_BOX['length'] ),
			'width'  => $n( $b['width'], GR_Ship_Rules::DEFAULT_BOX['width'] ),
			'height' => $n( $b['height'], GR_Ship_Rules::DEFAULT_BOX['height'] ),
		);
	}

	public static function services(): array {
		return GR_Ship_Rules::services_of( self::get( 'services' ) );
	}

	/** The shipping classes whose products go by Parcel Post only (never Express Post). */
	public static function road_only_classes(): array {
		return GR_Ship_Rules::class_ids_of( self::get( 'road_only_classes' ) );
	}

	/** What still stands between the store and a working checkout, in the order it must be done. */
	public static function readiness(): array {
		$s      = self::all();
		$sender = self::sender();
		return array(
			'connected' => GR_Ship_Api::is_configured(),
			'carrier'   => '' !== (string) $s['carrier_account_id'],
			'sender'    => '' !== $sender['name'] && ! empty( $sender['lines'] ) && '' !== $sender['suburb'] && '' !== $sender['state'] && '' !== $sender['postcode'],
			'services'  => ! empty( self::services() ),
		);
	}

	public static function ready(): bool {
		return ! in_array( false, self::readiness(), true );
	}
}
