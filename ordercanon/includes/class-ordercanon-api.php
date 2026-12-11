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
			return new WP_Error( 'ordercanon_api', $msg );
		}
		return array( 'id' => sanitize_text_field( $data['messages'][0]['id'] ) );
	}

	/**
	 * Send the approved confirmation template with 3 body variables and 2 quick-reply payloads.
	 */
	public static function send_template( $to, array $vars, $confirm_payload, $cancel_payload ) {
		$params = array();
		foreach ( $vars as $v ) {
			$params[] = array(
				'type' => 'text',
				'text' => mb_substr( preg_replace( '/\s+/', ' ', (string) $v ), 0, 200 ),
			);
		}
		return self::post_message(
			array(
				'to'       => $to,
				'type'     => 'template',
				'template' => array(
					'name'       => OrderCanon_Settings::get( 'template_name' ),
					'language'   => array( 'code' => OrderCanon_Settings::get( 'template_language' ) ),
					'components' => array(
						array( 'type' => 'body', 'parameters' => $params ),
						array(
							'type'       => 'button',
							'sub_type'   => 'quick_reply',
							'index'      => '0',
							'parameters' => array( array( 'type' => 'payload', 'payload' => $confirm_payload ) ),
						),
						array(
							'type'       => 'button',
							'sub_type'   => 'quick_reply',
							'index'      => '1',
							'parameters' => array( array( 'type' => 'payload', 'payload' => $cancel_payload ) ),
						),
					),
				),
			)
		);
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
