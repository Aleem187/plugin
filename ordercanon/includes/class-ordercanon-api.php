<?php
/**
 * Thin client for the Meta WhatsApp Business Cloud API.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_API {

	/**
	 * POST a message payload. Returns array( 'id' => wamid ) or WP_Error.
	 */
	protected static function post_message( array $payload ) {
		$pid   = OrderCanon_Settings::get( 'phone_number_id' );
		$token = OrderCanon_Settings::get( 'access_token' );
		if ( ! $pid || ! $token ) {
			return new WP_Error( 'ordercanon_config', __( 'WhatsApp API credentials are not configured.', 'ordercanon' ) );
		}

		$url  = sprintf( 'https://graph.facebook.com/%s/%s/messages', rawurlencode( OrderCanon_Settings::get( 'api_version' ) ), rawurlencode( $pid ) );
		$body = array_merge( array( 'messaging_product' => 'whatsapp' ), $payload );

		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $res ) ) {
			self::log( 'HTTP error: ' . $res->get_error_message(), 'error' );
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		self::log( 'POST messages → ' . $code . ' ' . wp_json_encode( $data ) );

		if ( $code < 200 || $code >= 300 || empty( $data['messages'][0]['id'] ) ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : sprintf( 'HTTP %d', $code );
			$err_code = isset( $data['error']['code'] ) ? (int) $data['error']['code'] : 0;
			return new WP_Error( 'ordercanon_api', $msg, array( 'code' => $err_code ) );
		}
		return array( 'id' => sanitize_text_field( $data['messages'][0]['id'] ) );
	}

	/**
	 * Send an approved template. $payloads (optional) adds quick-reply buttons in order (YES, NO).
	 */
	public static function send_template( $to, $template, array $vars, array $payloads = array() ) {
		$params = array();
		foreach ( $vars as $v ) {
			// Template variables may not contain newlines, tabs or long runs of spaces.
			$params[] = array(
				'type' => 'text',
				'text' => mb_substr( trim( preg_replace( '/\s+/', ' ', (string) $v ) ), 0, 1000 ),
			);
		}
		$components = array();
		if ( $params ) {
			$components[] = array( 'type' => 'body', 'parameters' => $params );
		}
		foreach ( array_values( $payloads ) as $i => $payload ) {
			$components[] = array(
				'type'       => 'button',
				'sub_type'   => 'quick_reply',
				'index'      => (string) $i,
				'parameters' => array( array( 'type' => 'payload', 'payload' => $payload ) ),
			);
		}
		return self::post_message(
			array(
				'to'       => $to,
				'type'     => 'template',
				'template' => array(
					'name'       => $template,
					'language'   => array( 'code' => OrderCanon_Settings::get( 'template_language' ) ),
					'components' => $components,
				),
			)
		);
	}

	/**
	 * True when the API error means the recipient cannot receive WhatsApp messages
	 * (as opposed to a configuration, token or rate-limit problem on our side).
	 */
	public static function is_recipient_error( $err ) {
		if ( ! is_wp_error( $err ) ) {
			return false;
		}
		$data = $err->get_error_data();
		$code = is_array( $data ) && isset( $data['code'] ) ? (int) $data['code'] : 0;
		return in_array( $code, array( 131026, 131021, 131030, 131047, 133010 ), true );
	}

	/** Free-form text (only deliverable inside the 24h customer-service window). */
	public static function send_text( $to, $text ) {
		return self::post_message(
			array(
				'to'   => $to,
				'type' => 'text',
				'text' => array( 'body' => $text, 'preview_url' => false ),
			)
		);
	}

	public static function log( $message, $level = 'info' ) {
		if ( 'error' !== $level && 'yes' !== OrderCanon_Settings::get( 'debug' ) ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'ordercanon' ) );
		}
	}
}
