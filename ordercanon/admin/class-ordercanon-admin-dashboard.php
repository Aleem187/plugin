<?php
/**
 * Dashboard data: state counters, setup checklist and the unreachable-orders work list.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Admin_Dashboard {

	/** Orders in a confirmation state (works for HPOS and legacy storage through the WooCommerce CRUD query). */
	public static function count( $state, $overdue_only = false ) {
		$args = array(
			'limit'    => 1,
			'paginate' => true,
			'return'   => 'ids',
			'status'   => array_keys( wc_get_order_statuses() ),
		);
		if ( $overdue_only ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array( 'key' => OrderCanon_Confirmation_Manager::META_STATUS, 'value' => 'pending' ),
				array( 'key' => OrderCanon_Confirmation_Manager::META_TIMEOUT, 'compare' => 'EXISTS' ),
			);
		} else {
			$args['meta_key']   = OrderCanon_Confirmation_Manager::META_STATUS; // phpcs:ignore WordPress.DB.SlowDBQuery
			$args['meta_value'] = $state; // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$res = wc_get_orders( $args );
		return is_object( $res ) && isset( $res->total ) ? (int) $res->total : 0;
	}

	/** Latest orders that need a manual decision. */
	public static function unreachable_orders( $limit = 10 ) {
		return wc_get_orders(
			array(
				'limit'      => $limit,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'status'     => array( 'wc-on-hold', 'wc-pending', 'wc-processing' ),
				'meta_key'   => OrderCanon_Confirmation_Manager::META_STATUS, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => 'unreachable', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
	}

	/** Plain-language setup checklist: array( array( ok, label, hint ) ). */
	public static function checklist() {
		$s = OrderCanon_Settings::all();
		return array(
			array( OrderCanon_Settings::has_secret( 'access_token' ) && $s['phone_number_id'], __( 'WhatsApp credentials entered', 'ordercanon' ), __( 'Settings → WhatsApp Configuration', 'ordercanon' ) ),
			array( OrderCanon_Settings::has_secret( 'app_secret' ), __( 'App secret saved (needed to accept customer replies)', 'ordercanon' ), __( 'Settings → WhatsApp Configuration', 'ordercanon' ) ),
			array( $s['details_template'] && $s['confirm_template'], __( 'Both message templates named', 'ordercanon' ), __( 'Settings → Message Configuration', 'ordercanon' ) ),
			array( 'yes' === $s['enabled'], __( 'Automation switched on', 'ordercanon' ), __( 'Settings → WhatsApp Configuration', 'ordercanon' ) ),
			array( count( OrderCanon_Logger::get_events() ) > 0, __( 'Webhook has received at least one event from Meta', 'ordercanon' ), __( 'Diagnostics → Webhook endpoint', 'ordercanon' ) ),
		);
	}
}
