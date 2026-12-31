<?php
/**
 * Removes plugin options on uninstall. WooCommerce orders imported from marketplaces are kept.
 *
 * @package KairoSync_For_Mirakl
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$kairosync_monitor = get_option( 'kairosync_remote_monitor', array() );
if ( is_array( $kairosync_monitor ) && ! empty( $kairosync_monitor['site_id'] ) && ! empty( $kairosync_monitor['site_secret'] ) && function_exists( 'wp_remote_post' ) ) {
	wp_remote_post(
		'https://licenses.kairostudiolab.com/api/monitor/unregister',
		array(
			'timeout' => 8,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'site_id'     => $kairosync_monitor['site_id'],
					'site_secret' => $kairosync_monitor['site_secret'],
				)
			),
		)
	);
}

foreach ( array( 'kairosync_connections', 'kairosync_settings', 'kairosync_usage', 'kairosync_log', 'kairosync_version', 'kairosync_first_success_at', 'kairosync_success_count', 'kairosync_health', 'kairosync_remote_monitor' ) as $kairosync_option ) {
	delete_option( $kairosync_option );
}
if ( function_exists( 'delete_metadata' ) ) {
	delete_metadata( 'user', 0, 'kairosync_review_dismissed', '', true );
	delete_metadata( 'user', 0, 'kairosync_review_later_until', '', true );
}
// Per-connection polling markers.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'kairosync_last_poll_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
// Admin flash notices, dry-run previews and health email locks.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_kairosync_' ) . '%', $wpdb->esc_like( '_transient_timeout_kairosync_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'kairosync_sync_stock', 'kairosync_sync_prices', 'kairosync_check_import', 'kairosync_poll_orders', 'kairosync_push_shipment', 'kairosync_monitor_heartbeat' ) as $kairosync_hook ) {
		as_unschedule_all_actions( $kairosync_hook );
	}
}
