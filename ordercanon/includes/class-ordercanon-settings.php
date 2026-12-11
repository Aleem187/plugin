<?php
/**
 * Settings storage: defaults, sanitisation (Settings API callback) and encrypted secrets.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Settings {

	const OPTION = 'ordercanon_settings';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function defaults() {
		return array(
			'enabled'            => 'no',
			'phone_number_id'    => '',
			'waba_id'            => '',
			'access_token'       => '',
			'app_secret'         => '',
			'verify_token'       => '',
			'api_version'        => 'v21.0',
			'details_template'   => '',
			'confirm_template'   => '',
			'template_language'  => 'en',
			'default_country'    => '',
			'cod_only'           => 'yes',
			'payment_methods'    => array( 'cod' ),
			'fallback_name'      => 'there',
			'details_vars'       => 'first_name,store_name,order_number,items,totals,address',
			'confirm_vars'       => 'order_number',
			'confirm_status'     => 'processing',
			'timeout_preset'     => '1440',
			'timeout_custom'     => 120,
			'button_validity_days' => 7,
			'reply_confirmed'    => 'Thank you! Your order #{order_number} is confirmed.',
			'reply_declined'     => 'Your order #{order_number} has been declined and will not be processed.',
			'reply_already'      => 'We have already recorded your answer for order #{order_number}.',
			'debug'              => 'no',
		);
	}

	/** Confirmation timeout in seconds (preset or custom minutes). */
	public static function timeout_seconds() {
		$o = self::all();
		$m = 'custom' === $o['timeout_preset'] ? (int) $o['timeout_custom'] : (int) $o['timeout_preset'];
		return max( 5, $m ) * MINUTE_IN_SECONDS;
	}

	public static function ensure_defaults() {
		$opts = get_option( self::OPTION, array() );
		$opts = wp_parse_args( is_array( $opts ) ? $opts : array(), self::defaults() );
		if ( '' === $opts['verify_token'] ) {
			$opts['verify_token'] = wp_generate_password( 32, false );
		}
		update_option( self::OPTION, $opts, false );
	}

	public static function all() {
		$opts = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $opts ) ? $opts : array(), self::defaults() );
	}

	const SECRETS = array( 'access_token' => 'ORDERCANON_ACCESS_TOKEN', 'app_secret' => 'ORDERCANON_APP_SECRET' );

	public static function get( $key ) {
		if ( isset( self::SECRETS[ $key ] ) ) {
			// A wp-config.php constant wins, keeping the secret out of the database entirely.
			if ( defined( self::SECRETS[ $key ] ) && constant( self::SECRETS[ $key ] ) ) {
				return (string) constant( self::SECRETS[ $key ] );
			}
			$all = self::all();
			return self::decrypt( isset( $all[ $key ] ) ? $all[ $key ] : '' );
		}
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** True when a secret is available (constant or stored); never reveals the value. */
	public static function has_secret( $key ) {
		return '' !== (string) self::get( $key );
	}

	/* -- Encryption at rest (libsodium secretbox, key derived from the site's secret salts) -- */

	protected static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) . 'ordercanon', true );
	}

	public static function encrypt( $plain ) {
		if ( '' === $plain || 0 === strpos( $plain, 'enc1:' ) ) {
			return $plain;
		}
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain; // Extremely rare; WordPress bundles a sodium polyfill.
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return 'enc1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( 0 !== strpos( $stored, 'enc1:' ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, 5 ), true );
		if ( false === $raw || ! function_exists( 'sodium_crypto_secretbox_open' ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		return false === $plain ? '' : $plain;
	}

	public static function is_enabled() {
		return 'yes' === self::get( 'enabled' )
			&& self::get( 'phone_number_id' )
			&& self::get( 'access_token' )
			&& self::get( 'details_template' )
			&& self::get( 'confirm_template' );
	}

	public static function webhook_url() {
		return rest_url( 'ordercanon/v1/webhook' );
	}

	public static function register() {
		register_setting(
			'ordercanon_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function sanitize( $input ) {
		$old   = self::all();
		$input = is_array( $input ) ? $input : array(); // options.php already unslashes.
		$out   = $old;

		$out['cod_only']          = ( isset( $input['cod_only'] ) && 'yes' === $input['cod_only'] ) ? 'yes' : 'no';
		$out['fallback_name']     = isset( $input['fallback_name'] ) && '' !== trim( $input['fallback_name'] ) ? mb_substr( sanitize_text_field( $input['fallback_name'] ), 0, 40 ) : 'there';
		$out['enabled']           = ( isset( $input['enabled'] ) && 'yes' === $input['enabled'] ) ? 'yes' : 'no';
		$pm                       = isset( $input['payment_methods'] ) && is_array( $input['payment_methods'] ) ? $input['payment_methods'] : array();
		$out['payment_methods']   = array_values( array_unique( array_filter( array_map( 'sanitize_key', $pm ) ) ) );
		foreach ( array( 'details_vars', 'confirm_vars' ) as $vk ) {
			$tokens       = array_filter( array_map( 'trim', explode( ',', isset( $input[ $vk ] ) ? $input[ $vk ] : '' ) ) );
			$tokens       = array_values( array_intersect( $tokens, OrderCanon_Template_Manager::tokens() ) );
			$out[ $vk ]   = $tokens ? implode( ',', $tokens ) : $old[ $vk ];
		}
		$out['debug']             = ( isset( $input['debug'] ) && 'yes' === $input['debug'] ) ? 'yes' : 'no';
		$out['phone_number_id']   = preg_replace( '/\D/', '', isset( $input['phone_number_id'] ) ? $input['phone_number_id'] : '' );
		$out['waba_id']           = preg_replace( '/\D/', '', isset( $input['waba_id'] ) ? $input['waba_id'] : '' );
		$out['api_version']       = preg_match( '/^v\d+\.\d+$/', isset( $input['api_version'] ) ? trim( $input['api_version'] ) : '' ) ? trim( $input['api_version'] ) : 'v21.0';
		$preset                   = isset( $input['timeout_preset'] ) ? (string) $input['timeout_preset'] : '1440';
		$out['timeout_preset']    = in_array( $preset, array( '30', '60', '1440', 'custom' ), true ) ? $preset : '1440';
		$out['timeout_custom']    = max( 5, min( 43200, absint( isset( $input['timeout_custom'] ) ? $input['timeout_custom'] : 120 ) ) );
		$out['button_validity_days'] = max( 1, min( 30, absint( isset( $input['button_validity_days'] ) ? $input['button_validity_days'] : 7 ) ) );
		foreach ( array( 'details_template', 'confirm_template' ) as $tk ) {
			$out[ $tk ] = preg_replace( '/[^a-z0-9_]/', '', strtolower( isset( $input[ $tk ] ) ? $input[ $tk ] : '' ) );
		}
		$out['template_language'] = preg_replace( '/[^A-Za-z_]/', '', isset( $input['template_language'] ) ? $input['template_language'] : 'en' );
		$out['default_country']   = strtoupper( preg_replace( '/[^A-Za-z]/', '', isset( $input['default_country'] ) ? $input['default_country'] : '' ) );

		// Secrets: blank keeps the stored value.
		foreach ( array( 'access_token', 'app_secret' ) as $secret ) {
			$val = isset( $input[ $secret ] ) ? trim( $input[ $secret ] ) : '';
			if ( '' !== $val ) {
				$out[ $secret ] = self::encrypt( sanitize_text_field( $val ) );
			}
		}
		$verify = isset( $input['verify_token'] ) ? sanitize_text_field( trim( $input['verify_token'] ) ) : '';
		$out['verify_token'] = '' !== $verify ? $verify : ( $old['verify_token'] ? $old['verify_token'] : wp_generate_password( 32, false ) );

		$valid                    = array_keys( wc_get_order_statuses() );
		$valid                    = array_map( static function ( $s ) { return preg_replace( '/^wc-/', '', $s ); }, $valid );
		foreach ( array( 'confirm_status' ) as $sk ) {
			$v          = isset( $input[ $sk ] ) ? sanitize_key( $input[ $sk ] ) : '';
			$out[ $sk ] = in_array( $v, $valid, true ) ? $v : '';
		}

		foreach ( array( 'reply_confirmed', 'reply_declined', 'reply_already' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? sanitize_textarea_field( $input[ $k ] ) : $old[ $k ];
		}
		return $out;
	}
}
