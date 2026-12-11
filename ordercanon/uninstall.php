<?php
/**
 * Uninstall: remove OrderCanon options and locks. Order meta and notes are kept as an audit trail.
 *
 * @package OrderCanon
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'ordercanon_settings', 'ordercanon_recent_errors', 'ordercanon_recent_events', 'ordercanon_api_status', 'ordercanon_last_test' ) as $option ) {
	delete_option( $option );
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ordercanon_lock_' ) . '%' ) );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'ordercanon_send_confirmation', 'ordercanon_check_delivery', 'ordercanon_confirmation_timeout' ) as $hook ) {
		as_unschedule_all_actions( $hook );
	}
}
