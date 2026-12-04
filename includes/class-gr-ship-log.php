<?php
/**
 * Lines in WooCommerce → Status → Logs, source "goroute-shipping": where a
 * merchant looks first when checkout shows no Australia Post rate or a label
 * fails. Never the API key, never an address or a customer's details: the
 * call, its status and GoRoute's reason only.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Log {

	const SOURCE = 'goroute-shipping';

	public static function info( string $message ): void {
		self::write( 'info', $message );
	}

	public static function warning( string $message ): void {
		self::write( 'warning', $message );
	}

	public static function error( string $message ): void {
		self::write( 'error', $message );
	}

	private static function write( string $level, string $message ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );
	}
}
