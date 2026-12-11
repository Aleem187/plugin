<?php
/**
 * WhatsApp Business Cloud API service (Meta Graph API). The only place that talks to Meta.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_API {

	/** Graph error codes that mean "slow down" (throttling / pair rate limit / spam rate limit). */
	const RATE_LIMIT_CODES = array( 4, 17, 32, 613, 80007, 130429, 131048, 131056 );

	/**
	 * Graph error codes that can be attributed to the recipient being unreachable.
	 * 131026 = "Message undeliverable" (number not on WhatsApp, or user cannot receive the message).
	 * Deliberately NOT included: 131030 (number not in test allow-list), 131021 (sender = recipient),
	 * 131047 (24h window) and 133010 (our own number unregistered) – those are setup problems – and
	 * 131049 / 130472 (Meta chose not to deliver), which are ambiguous.
	 */
	const RECIPIENT_CODES = array( 131026 );

	const NETWORK_CODES = array( 1, 2, 131000, 131016 );

	/* ------------------------------------------------------------ Transport */

	protected static function url( $path ) {
		return sprintf( 'https://graph.facebook.com/%s/%s', rawurlencode( OrderCanon_Settings::get( 'api_version' ) ), ltrim( $path, '/' ) );
	}

	/**
	 * Central request method.
	 *
	 * @param string     $method GET|POST.
	 * @param string     $path   Graph path (without version).
	 * @param array|null $body   JSON body for POST.
	 * @param array      $query  Query args.
	 * @return array|WP_Error Decoded JSON response.
	 *
	 * Error data keys: code (Graph error code), http (HTTP status), retry_after (seconds, rate limits),
	 * transient (true for network/timeouts/5xx worth retrying).
	 */
	public static function request( $method, $path, $body = null, array $query = array() ) {
		$token = OrderCanon_Settings::get( 'access_token' );
		if ( ! $token ) {
			return new WP_Error( 'ordercanon_config', __( 'WhatsApp access token is not configured.', 'ordercanon' ) );
		}

		$url = self::url( $path );
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}
		$args = array(
			'timeout'     => (int) apply_filters( 'ordercanon_api_timeout', 20 ),
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);

		if ( 'GET' === $method ) {
			$res = wp_remote_get( $url, $args );
		} else {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$res                             = wp_remote_post( $url, $args );
		}

		if ( is_wp_error( $res ) ) {
			OrderCanon_Logger::log( sprintf( '%s %s – transport error: %s', $method, $path, $res->get_error_message() ), 'error' );
			OrderCanon_Logger::error( 'network', $res->get_error_message() );
			OrderCanon_Logger::set_api_status( false, $res->get_error_message() );
			return new WP_Error(
				'ordercanon_http',
				/* translators: %s: transport error */
				sprintf( __( 'Could not reach the WhatsApp API (%s).', 'ordercanon' ), $res->get_error_message() ),
				array( 'transient' => true )
			);
		}

		$http = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$data = is_array( $data ) ? $data : array();
		OrderCanon_Logger::log( sprintf( '%s %s → HTTP %d %s', $method, $path, $http, wp_json_encode( $data ) ) );

		if ( $http >= 200 && $http < 300 && empty( $data['error'] ) ) {
			OrderCanon_Logger::set_api_status( true );
			return $data;
		}

		$err_code = isset( $data['error']['code'] ) ? (int) $data['error']['code'] : 0;
		$msg      = isset( $data['error']['message'] ) ? sanitize_text_field( $data['error']['message'] ) : sprintf( 'HTTP %d', $http );
		$info     = array(
			'code'    => $err_code,
			'subcode' => isset( $data['error']['error_subcode'] ) ? (int) $data['error']['error_subcode'] : 0,
			'http'    => $http,
		);

		if ( 429 === $http || in_array( $err_code, self::RATE_LIMIT_CODES, true ) ) {
			$retry               = (int) wp_remote_retrieve_header( $res, 'retry-after' );
			$info['retry_after'] = $retry > 0 ? min( $retry, HOUR_IN_SECONDS ) : 60;
			$info['transient']   = true;
			OrderCanon_Logger::log( sprintf( 'Rate limited (code %d). Retry after %ds.', $err_code, $info['retry_after'] ), 'warning' );
			OrderCanon_Logger::error( 'rate_limit', $msg );
			OrderCanon_Logger::set_api_status( false, $msg );
			return new WP_Error( 'ordercanon_rate_limited', $msg, $info );
		}
		if ( $http >= 500 ) {
			$info['transient'] = true;
		}
		OrderCanon_Logger::log( sprintf( '%s %s failed: HTTP %d, code %d – %s', $method, $path, $http, $err_code, $msg ), 'error' );
		$category = self::classify_code( $err_code, $http, ! empty( $info['transient'] ), $info['subcode'] );
		OrderCanon_Logger::error( $category, $msg );
		// Recipient / template / parameter errors prove the API itself is reachable and authorised.
		OrderCanon_Logger::set_api_status( ! in_array( $category, array( 'network', 'auth', 'credentials' ), true ), $msg );
		return new WP_Error( 'ordercanon_api', $msg, $info );
	}

	/* ------------------------------------------------------------- Messages */

	/** POST /{phone-number-id}/messages. Returns array( 'id' => wamid ) or WP_Error. */
	protected static function post_message( array $payload ) {
		$pid = OrderCanon_Settings::get( 'phone_number_id' );
		if ( ! $pid ) {
			return new WP_Error( 'ordercanon_config', __( 'WhatsApp Phone Number ID is not configured.', 'ordercanon' ) );
		}
		$data = self::request( 'POST', $pid . '/messages', array_merge( array( 'messaging_product' => 'whatsapp' ), $payload ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		// HTTP 200 only means "accepted for processing"; delivery is tracked through status webhooks.
		if ( empty( $data['messages'][0]['id'] ) ) {
			return new WP_Error( 'ordercanon_api', __( 'WhatsApp API accepted the request but returned no message ID.', 'ordercanon' ) );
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

	/* --------------------------------------------------------- Error helpers */

	protected static function error_info( $err, $key ) {
		if ( ! is_wp_error( $err ) ) {
			return 0;
		}
		$data = $err->get_error_data();
		return is_array( $data ) && isset( $data[ $key ] ) ? $data[ $key ] : 0;
	}

	/**
	 * Classify a failure into one category:
	 * recipient | network | auth | credentials | rate_limit | template | other.
	 * Only "recipient" may ever produce the "Couldn't Reach on WhatsApp" state.
	 */
	public static function classify( $err ) {
		if ( ! is_wp_error( $err ) ) {
			return 'other';
		}
		if ( 'ordercanon_config' === $err->get_error_code() ) {
			return 'credentials';
		}
		if ( 'ordercanon_rate_limited' === $err->get_error_code() ) {
			return 'rate_limit';
		}
		return self::classify_code(
			(int) self::error_info( $err, 'code' ),
			(int) self::error_info( $err, 'http' ),
			(bool) self::error_info( $err, 'transient' ),
			(int) self::error_info( $err, 'subcode' )
		);
	}

	/** Classify from raw Graph/webhook values (webhook status errors only carry a code). */
	public static function classify_code( $code, $http = 0, $transient = false, $subcode = 0 ) {
		if ( 429 === $http || in_array( $code, self::RATE_LIMIT_CODES, true ) ) {
			return 'rate_limit';
		}
		if ( in_array( $code, self::RECIPIENT_CODES, true ) ) {
			return 'recipient';
		}
		if ( in_array( $http, array( 401, 403 ), true ) || in_array( $code, array( 190, 10, 102, 131005, 131031 ), true ) || ( $code >= 200 && $code <= 299 ) ) {
			return 'auth';
		}
		if ( $code >= 132000 && $code <= 132099 ) {
			return 'template';
		}
		if ( ( 100 === $code && 33 === $subcode ) || 404 === $http ) {
			return 'credentials';
		}
		if ( $transient || $http >= 500 || in_array( $code, self::NETWORK_CODES, true ) ) {
			return 'network';
		}
		return 'other';
	}

	public static function category_label( $category ) {
		$labels = array(
			'recipient'   => __( 'recipient unavailable', 'ordercanon' ),
			'network'     => __( 'temporary network/service failure', 'ordercanon' ),
			'auth'        => __( 'authentication failure (token invalid, expired or lacking permission)', 'ordercanon' ),
			'credentials' => __( 'invalid or missing API credentials / IDs', 'ordercanon' ),
			'rate_limit'  => __( 'rate limited', 'ordercanon' ),
			'template'    => __( 'template problem (missing, rejected, paused or wrong variables)', 'ordercanon' ),
			'other'       => __( 'other API error', 'ordercanon' ),
		);
		return isset( $labels[ $category ] ) ? $labels[ $category ] : $labels['other'];
	}

	/** Safe to retry automatically? Only temporary conditions; fixes to credentials/templates need a human. */
	public static function is_retryable( $category ) {
		return in_array( $category, array( 'network', 'rate_limit' ), true );
	}

	/** Recipient-attributable failure (only this may mark the order unreachable). */
	public static function is_recipient_error( $err ) {
		return 'recipient' === self::classify( $err );
	}

	public static function is_rate_limited( $err ) {
		return is_wp_error( $err ) && 'ordercanon_rate_limited' === $err->get_error_code();
	}

	public static function retry_after( $err ) {
		return (int) self::error_info( $err, 'retry_after' );
	}

	/* -------------------------------------------------------- Connection test */

	/**
	 * Verify credentials, phone number, template approval and webhook prerequisites.
	 *
	 * @return array[] List of array( 'ok' => bool, 'text' => string ). Never contains secrets.
	 */
	public static function test_connection() {
		$lines = array();
		$pid   = OrderCanon_Settings::get( 'phone_number_id' );

		if ( ! $pid || ! OrderCanon_Settings::get( 'access_token' ) ) {
			return array( array( 'ok' => false, 'text' => __( 'Phone Number ID and access token are required.', 'ordercanon' ) ) );
		}

		$info = self::request( 'GET', $pid, null, array( 'fields' => 'display_phone_number,verified_name,quality_rating' ) );
		if ( is_wp_error( $info ) ) {
			$lines[] = array( 'ok' => false, 'text' => sprintf( /* translators: %s: error */ __( 'Phone number lookup failed: %s', 'ordercanon' ), $info->get_error_message() ) );
			return $lines;
		}
		$lines[] = array(
			'ok'   => true,
			'text' => sprintf(
				/* translators: 1: number, 2: verified name, 3: quality */
				__( 'Connected. Number %1$s – %2$s (quality: %3$s).', 'ordercanon' ),
				isset( $info['display_phone_number'] ) ? sanitize_text_field( $info['display_phone_number'] ) : '?',
				isset( $info['verified_name'] ) ? sanitize_text_field( $info['verified_name'] ) : '?',
				isset( $info['quality_rating'] ) ? sanitize_text_field( $info['quality_rating'] ) : '?'
			),
		);

		$waba = OrderCanon_Settings::get( 'waba_id' );
		if ( $waba ) {
			foreach ( array( 'details_template', 'confirm_template' ) as $key ) {
				$name = OrderCanon_Settings::get( $key );
				if ( ! $name ) {
					$lines[] = array( 'ok' => false, 'text' => sprintf( /* translators: %s: setting */ __( 'Template not configured: %s', 'ordercanon' ), $key ) );
					continue;
				}
				$tpl = self::request( 'GET', $waba . '/message_templates', null, array( 'name' => $name, 'fields' => 'name,status,language', 'limit' => '25' ) );
				if ( is_wp_error( $tpl ) ) {
					$lines[] = array( 'ok' => false, 'text' => sprintf( /* translators: 1: template, 2: error */ __( 'Template "%1$s" lookup failed: %2$s', 'ordercanon' ), $name, $tpl->get_error_message() ) );
					continue;
				}
				$lang   = OrderCanon_Settings::get( 'template_language' );
				$status = '';
				foreach ( (array) ( isset( $tpl['data'] ) ? $tpl['data'] : array() ) as $row ) {
					if ( isset( $row['name'], $row['language'] ) && $row['name'] === $name && $row['language'] === $lang ) {
						$status = strtoupper( (string) $row['status'] );
					}
				}
				$lines[] = array(
					'ok'   => 'APPROVED' === $status,
					'text' => '' === $status
						? sprintf( /* translators: 1: template, 2: language */ __( 'Template "%1$s" (%2$s) not found.', 'ordercanon' ), $name, $lang )
						: sprintf( /* translators: 1: template, 2: status */ __( 'Template "%1$s" status: %2$s.', 'ordercanon' ), $name, $status ),
				);
			}
		} else {
			$lines[] = array( 'ok' => true, 'text' => __( 'Business Account ID not set – template approval was not checked.', 'ordercanon' ) );
		}

		$lines[] = array(
			'ok'   => (bool) OrderCanon_Settings::get( 'app_secret' ),
			'text' => OrderCanon_Settings::get( 'app_secret' )
				? __( 'App secret is set (webhook signatures can be verified).', 'ordercanon' )
				: __( 'App secret missing: incoming webhooks will be rejected.', 'ordercanon' ),
		);
		return $lines;
	}
}
