<?php
/**
 * Deleting the plugin removes its settings, its GoRoute key (the key stays
 * valid at GoRoute until revoked in the dashboard), its cached prices and its
 * scheduled jobs. The order meta stays: it records shipments that happened,
 * with their tracking numbers.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'gr_ship_settings', 'gr_ship_api_key', 'gr_ship_key_id', 'gr_ship_org_name', 'gr_ship_rate_problem' ) as $gr_ship_option ) {
	delete_option( $gr_ship_option );
}
delete_transient( 'gr_ship_plan' );

global $wpdb;
// The rate cache (transients named gr_ship_rate_<md5>): no API lists transients by prefix.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_gr\\_ship\\_rate\\_%' OR option_name LIKE '\\_transient\\_timeout\\_gr\\_ship\\_rate\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall clean-up of this plugin's own transients.

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'gr_ship_label', 'gr_ship_bulk', 'gr_ship_track_refresh' ) as $gr_ship_hook ) {
		as_unschedule_all_actions( $gr_ship_hook, array(), 'gr-ship' );
	}
}
