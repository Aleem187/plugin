<?php
/**
 * Safe logging plus small ring buffers (recent API errors / webhook events) for the Diagnostics screen.
 * Credentials are redacted; customer phone numbers and addresses are never stored here.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Logger {

	const OPT_ERRORS = 'ordercanon_recent_errors';
	const OPT_EVENTS = 'ordercanon_recent_events';
	const OPT_STATUS = 'ordercanon_api_status';
	const OPT_TEST   = 'ordercanon_last_test';
	const MAX_ROWS   = 20;

	/** Write to the WooCommerce log (source "ordercanon"). Info lines only when debug is enabled. */
	public static function log( $message, $level = 'info' ) {
		if ( ! in_array( $level, array( 'error', 'warning' ), true ) && 'yes' !== OrderCanon_Settings::get( 'debug' ) ) {
			return;
		}
		$secrets = array_filter( array( OrderCanon_Settings::get( 'access_token' ), OrderCanon_Settings::get( 'app_secret' ) ) );
		if ( $secrets ) {
			$message = str_replace( $secrets, '[redacted]', (string) $message );
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'ordercanon' ) );
		}
	}

	protected static function push( $option, array $row ) {
		$rows = get_option( $option, array() );
		$rows = is_array( $rows ) ? $rows : array();
		array_unshift( $rows, $row );
		update_option( $option, array_slice( $rows, 0, self::MAX_ROWS ), false );
	}

	/** Remember an API problem for the Diagnostics screen. */
	public static function error( $category, $message, $order_id = 0 ) {
		self::push(
			self::OPT_ERRORS,
			array(
				'time'     => time(),
				'category' => sanitize_key( $category ),
				'message'  => mb_substr( sanitize_text_field( (string) $message ), 0, 200 ),
				'order'    => (int) $order_id,
			)
		);
	}

	/** Remember a webhook event (no personal data): type, short summary, outcome. */
	public static function event( $type, $summary, $outcome, $order_id = 0 ) {
		self::push(
			self::OPT_EVENTS,
			array(
				'time'    => time(),
				'type'    => sanitize_key( $type ),
				'summary' => mb_substr( sanitize_text_field( (string) $summary ), 0, 160 ),
				'outcome' => mb_substr( sanitize_text_field( (string) $outcome ), 0, 160 ),
				'order'   => (int) $order_id,
			)
		);
	}

	public static function get_errors() {
		$rows = get_option( self::OPT_ERRORS, array() );
		return is_array( $rows ) ? $rows : array();
	}

	public static function get_events() {
		$rows = get_option( self::OPT_EVENTS, array() );
		return is_array( $rows ) ? $rows : array();
	}

	/** Result of the most recent real API call (not a guess: set by OrderCanon_API::request()). */
	public static function set_api_status( $ok, $message = '' ) {
		update_option( self::OPT_STATUS, array( 'ok' => (bool) $ok, 'time' => time(), 'message' => mb_substr( sanitize_text_field( (string) $message ), 0, 200 ) ), false );
	}

	public static function get_api_status() {
		$s = get_option( self::OPT_STATUS, array() );
		return is_array( $s ) ? $s : array();
	}

	public static function clear() {
		delete_option( self::OPT_ERRORS );
		delete_option( self::OPT_EVENTS );
	}
}
