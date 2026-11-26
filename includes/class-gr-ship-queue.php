<?php
/**
 * Background work, on WooCommerce's Action Scheduler: labels for a bulk
 * selection (ten per run, each order's outcome recorded on the order),
 * automatic labels, and the six-hourly tracking refresh.
 */

defined( 'ABSPATH' ) || exit;

class GR_Ship_Queue {

	const GROUP      = 'gr-ship';
	const BATCH      = 10;
	const HOOK_LABEL = 'gr_ship_label';
	const HOOK_BULK  = 'gr_ship_bulk';
	const HOOK_TRACK = 'gr_ship_track_refresh';

	public static function init(): void {
		add_action( self::HOOK_LABEL, array( __CLASS__, 'run_label' ) );
		add_action( self::HOOK_BULK, array( __CLASS__, 'run_bulk' ) );
		add_action( self::HOOK_TRACK, array( 'GR_Ship_Tracking', 'refresh_open' ) );
		add_action( 'init', array( __CLASS__, 'schedule_tracking' ) );
	}

	public static function enqueue_label( int $order_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_LABEL, array( 'order_id' => $order_id ), self::GROUP );
		} else {
			self::run_label( $order_id );
		}
	}

	/** Split a selection into runs of ten; returns how many orders were queued. */
	public static function enqueue_bulk( array $ids ): int {
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		foreach ( array_chunk( $ids, self::BATCH ) as $i => $chunk ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 5 + $i * 30, self::HOOK_BULK, array( 'order_ids' => $chunk ), self::GROUP );
			} else {
				self::run_bulk( $chunk );
			}
		}
		return count( $ids );
	}

	public static function run_label( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( $order ) {
			$r = GR_Ship_Labels::create_label( $order );
			if ( ! $r['ok'] ) {
				$order->add_order_note(
					sprintf(
					/* translators: %s: why the label could not be made */
						__( 'Australia Post label not created: %s', 'goroute-shipping-for-australia-post' ),
						$r['message']
					)
				);
			}
		}
	}

	public static function run_bulk( $order_ids ): void {
		foreach ( array_slice( (array) $order_ids, 0, self::BATCH ) as $id ) {
			self::run_label( $id );
		}
	}

	/** The tracking refresh, every six hours, scheduled once. */
	public static function schedule_tracking(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! GR_Ship_Api::is_configured() ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK_TRACK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS, self::HOOK_TRACK, array(), self::GROUP );
		}
	}

	public static function unschedule_all(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( self::HOOK_LABEL, self::HOOK_BULK, self::HOOK_TRACK ) as $hook ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
		}
	}
}
