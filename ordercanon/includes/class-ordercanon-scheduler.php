<?php
/**
 * Locks and scheduled tasks (Action Scheduler with WP-Cron fallback).
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Scheduler {
	const ACTION_SEND = 'ordercanon_send_confirmation';
	const ACTION_CHECK = 'ordercanon_check_delivery';
	const ACTION_TIMEOUT = 'ordercanon_confirmation_timeout';

	/** Atomic lock: add_option() fails if the option row already exists (unique option_name). */
	public static function acquire_lock( $key, $ttl = 60 ) {
		$name = 'ordercanon_lock_' . md5( $key );
		if ( add_option( $name, time() + $ttl, '', 'no' ) ) {
			return true;
		}
		if ( (int) get_option( $name ) < time() ) { // Stale lock from a crashed request.
			delete_option( $name );
			return (bool) add_option( $name, time() + $ttl, '', 'no' );
		}
		return false;
	}

	public static function release_lock( $key ) {
		delete_option( 'ordercanon_lock_' . md5( $key ) );
	}

	/** Schedule via Action Scheduler when available, else WP-Cron. */
	public static function schedule( $when, $hook, $order_id ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, $hook, array( (int) $order_id ), 'ordercanon' );
		} else {
			wp_schedule_single_event( $when, $hook, array( (int) $order_id ) );
		}
	}

	/** Remove pending scheduled tasks for an order (all OrderCanon hooks unless a list is given). */
	public static function cancel_scheduled( $order_id, $hooks = null ) {
		$hooks = $hooks ? $hooks : array( self::ACTION_SEND, self::ACTION_CHECK, self::ACTION_TIMEOUT );
		foreach ( $hooks as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array( (int) $order_id ), 'ordercanon' );
			}
			wp_clear_scheduled_hook( $hook, array( (int) $order_id ) );
		}
	}
}
