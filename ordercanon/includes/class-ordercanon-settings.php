<?php
/**
 * Settings storage and settings page.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Settings {

	const OPTION = 'ordercanon_settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_ordercanon_test_connection', array( __CLASS__, 'handle_test' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ORDERCANON_FILE ), array( __CLASS__, 'action_links' ) );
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
			'payment_methods'    => array( 'cod' ),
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

	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'OrderCanon by ULA', 'ordercanon' ),
			__( 'OrderCanon', 'ordercanon' ),
			'manage_woocommerce',
			'ordercanon',
			array( __CLASS__, 'render' )
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=ordercanon' ) ) . '">' . esc_html__( 'Settings', 'ordercanon' ) . '</a>' );
		return $links;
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

		$out['enabled']           = ( isset( $input['enabled'] ) && 'yes' === $input['enabled'] ) ? 'yes' : 'no';
		$pm                       = isset( $input['payment_methods'] ) && is_array( $input['payment_methods'] ) ? $input['payment_methods'] : array();
		$out['payment_methods']   = array_values( array_unique( array_filter( array_map( 'sanitize_key', $pm ) ) ) );
		foreach ( array( 'details_vars', 'confirm_vars' ) as $vk ) {
			$tokens       = array_filter( array_map( 'trim', explode( ',', isset( $input[ $vk ] ) ? $input[ $vk ] : '' ) ) );
			$tokens       = array_values( array_intersect( $tokens, OrderCanon_Order::tokens() ) );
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

	public static function handle_test() {
		check_admin_referer( 'ordercanon_test_connection' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ordercanon' ), '', array( 'response' => 403 ) );
		}
		set_transient( 'ordercanon_test_' . get_current_user_id(), OrderCanon_API::test_connection(), 120 );
		wp_safe_redirect( admin_url( 'admin.php?page=ordercanon' ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$o        = self::all();
		$name     = self::OPTION;
		$statuses = wc_get_order_statuses();
		?>
		<div class="wrap ordercanon-settings">
			<h1><?php esc_html_e( 'OrderCanon', 'ordercanon' ); ?> <small>v<?php echo esc_html( ORDERCANON_VERSION ); ?></small></h1>
			<?php
			$uri    = ordercanon_get_author_uri();
			$author = esc_html__( 'ULA (Ultimate Leverage Arts)', 'ordercanon' );
			if ( $uri ) {
				$author = '<a href="' . esc_url( $uri ) . '" target="_blank" rel="noopener">' . $author . '</a>';
			}
			?>
			<p class="ordercanon-brand"><?php echo wp_kses_post( sprintf( /* translators: %s: author */ __( 'OrderCanon by %s – automates WooCommerce order confirmation through WhatsApp.', 'ordercanon' ), $author ) ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'ordercanon_group' ); ?>

				<h2><?php esc_html_e( 'General', 'ordercanon' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable', 'ordercanon' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="yes" <?php checked( $o['enabled'], 'yes' ); ?>> <?php esc_html_e( 'Send WhatsApp confirmation requests automatically', 'ordercanon' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Eligible payment methods', 'ordercanon' ); ?></th>
						<td>
							<?php foreach ( WC()->payment_gateways()->payment_gateways() as $gw ) : ?>
								<label style="display:inline-block;margin-right:14px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[payment_methods][]" value="<?php echo esc_attr( $gw->id ); ?>" <?php checked( in_array( $gw->id, (array) $o['payment_methods'], true ) ); ?>> <?php echo esc_html( $gw->get_title() ? $gw->get_title() : $gw->id ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'New orders paid with these methods are placed On hold, marked Order Pending and sent two WhatsApp messages (once). Default: Cash on delivery. Other orders are never touched.', 'ordercanon' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_country"><?php esc_html_e( 'Default country code', 'ordercanon' ); ?></label></th>
						<td><input id="oc_country" type="text" class="small-text" maxlength="2" name="<?php echo esc_attr( $name ); ?>[default_country]" value="<?php echo esc_attr( $o['default_country'] ); ?>" placeholder="PK">
						<p class="description"><?php esc_html_e( 'ISO 2-letter country used for local numbers when the order has no billing country.', 'ordercanon' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'WhatsApp Cloud API', 'ordercanon' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oc_pid"><?php esc_html_e( 'Phone number ID', 'ordercanon' ); ?></label></th>
						<td><input id="oc_pid" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[phone_number_id]" value="<?php echo esc_attr( $o['phone_number_id'] ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_waba"><?php esc_html_e( 'WhatsApp Business Account ID', 'ordercanon' ); ?></label></th>
						<td><input id="oc_waba" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[waba_id]" value="<?php echo esc_attr( $o['waba_id'] ); ?>" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Optional. Lets the connection test confirm your templates are approved.', 'ordercanon' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_token"><?php esc_html_e( 'Permanent access token', 'ordercanon' ); ?></label></th>
						<td><input id="oc_token" type="password" class="regular-text" name="<?php echo esc_attr( $name ); ?>[access_token]" value="" autocomplete="new-password" placeholder="<?php echo self::has_secret( 'access_token' ) ? esc_attr__( '•••••• saved – leave blank to keep', 'ordercanon' ) : ''; ?>" <?php disabled( defined( 'ORDERCANON_ACCESS_TOKEN' ) ); ?>>
						<?php if ( defined( 'ORDERCANON_ACCESS_TOKEN' ) ) : ?><p class="description"><?php esc_html_e( 'Defined in wp-config.php (ORDERCANON_ACCESS_TOKEN).', 'ordercanon' ); ?></p><?php else : ?><p class="description"><?php esc_html_e( 'Stored encrypted. Optionally define ORDERCANON_ACCESS_TOKEN in wp-config.php to keep it out of the database.', 'ordercanon' ); ?></p><?php endif; ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_secret"><?php esc_html_e( 'App secret', 'ordercanon' ); ?></label></th>
						<td><input id="oc_secret" type="password" class="regular-text" name="<?php echo esc_attr( $name ); ?>[app_secret]" value="" autocomplete="new-password" placeholder="<?php echo self::has_secret( 'app_secret' ) ? esc_attr__( '•••••• saved – leave blank to keep', 'ordercanon' ) : ''; ?>" <?php disabled( defined( 'ORDERCANON_APP_SECRET' ) ); ?>>
						<p class="description"><?php esc_html_e( 'Required. Used to verify that webhook calls really come from Meta (X-Hub-Signature-256). Webhook replies are rejected without it.', 'ordercanon' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_api"><?php esc_html_e( 'Graph API version', 'ordercanon' ); ?></label></th>
						<td><input id="oc_api" type="text" class="small-text" name="<?php echo esc_attr( $name ); ?>[api_version]" value="<?php echo esc_attr( $o['api_version'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Webhook callback URL', 'ordercanon' ); ?></th>
						<td><code><?php echo esc_html( self::webhook_url() ); ?></code>
						<p class="description"><?php esc_html_e( 'Paste into Meta App → WhatsApp → Configuration → Webhook, and subscribe to the "messages" field.', 'ordercanon' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_verify"><?php esc_html_e( 'Webhook verify token', 'ordercanon' ); ?></label></th>
						<td><input id="oc_verify" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[verify_token]" value="<?php echo esc_attr( $o['verify_token'] ); ?>"></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Message templates', 'ordercanon' ); ?></h2>
				<p><?php esc_html_e( 'Two approved UTILITY templates are needed, because WhatsApp only allows business-initiated messages as templates:', 'ordercanon' ); ?></p>
				<pre class="ordercanon-pre">1) Order details (default variables: {{1}} name, {{2}} store, {{3}} order no., {{4}} items, {{5}} totals, {{6}} address)
   Assalam-o-Alaikum {{1}}!
   Thank you for placing your order with {{2}}.
   Order #{{3}}
   {{4}}
   {{5}}
   Delivery Address:
   {{6}}
   Please review your order. You will receive a confirmation request shortly.

2) Confirmation (variable {{1}} order number) with two Quick Reply buttons
   Order Confirmation
   Would you like to confirm order #{{1}}?
   Please select one of the options below.
   Buttons (in this order):  [ YES – Confirm Order ]   [ NO – Cancel Order ]

Note: WhatsApp variables cannot contain line breaks, so item lines and totals are joined with " | ".</pre>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oc_tpl1"><?php esc_html_e( 'Order details template', 'ordercanon' ); ?></label></th>
						<td><input id="oc_tpl1" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[details_template]" value="<?php echo esc_attr( $o['details_template'] ); ?>" placeholder="order_details"></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_tpl2"><?php esc_html_e( 'Confirmation template (YES / NO)', 'ordercanon' ); ?></label></th>
						<td><input id="oc_tpl2" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[confirm_template]" value="<?php echo esc_attr( $o['confirm_template'] ); ?>" placeholder="order_confirm_yes_no"></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_lang"><?php esc_html_e( 'Template language code', 'ordercanon' ); ?></label></th>
						<td><input id="oc_lang" type="text" class="small-text" name="<?php echo esc_attr( $name ); ?>[template_language]" value="<?php echo esc_attr( $o['template_language'] ); ?>" placeholder="en"></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_dv"><?php esc_html_e( 'Order details variables', 'ordercanon' ); ?></label></th>
						<td><input id="oc_dv" type="text" class="large-text" name="<?php echo esc_attr( $name ); ?>[details_vars]" value="<?php echo esc_attr( $o['details_vars'] ); ?>">
						<p class="description"><?php echo esc_html( sprintf( /* translators: %s: token list */ __( 'Comma-separated tokens mapped to {{1}}, {{2}}, … in order. Available: %s', 'ordercanon' ), implode( ', ', OrderCanon_Order::tokens() ) ) ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_cv"><?php esc_html_e( 'Confirmation variables', 'ordercanon' ); ?></label></th>
						<td><input id="oc_cv" type="text" class="large-text" name="<?php echo esc_attr( $name ); ?>[confirm_vars]" value="<?php echo esc_attr( $o['confirm_vars'] ); ?>"></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Customer replies and order handling', 'ordercanon' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oc_confirm_status"><?php esc_html_e( 'When customer answers YES', 'ordercanon' ); ?></label></th>
						<td><select id="oc_confirm_status" name="<?php echo esc_attr( $name ); ?>[confirm_status]">
							<option value=""><?php esc_html_e( '— Keep current order status —', 'ordercanon' ); ?></option>
							<?php foreach ( $statuses as $slug => $label ) : $s = preg_replace( '/^wc-/', '', $slug ); ?>
								<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $o['confirm_status'], $s ); ?>><?php echo esc_html( sprintf( /* translators: %s: status */ __( 'Change to %s', 'ordercanon' ), $label ) ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'When customer answers NO', 'ordercanon' ); ?></th>
						<td><?php esc_html_e( 'The order is set to Cancelled (WooCommerce restores stock).', 'ordercanon' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_to"><?php esc_html_e( 'Confirmation timeout', 'ordercanon' ); ?></label></th>
						<td><select id="oc_to" name="<?php echo esc_attr( $name ); ?>[timeout_preset]">
							<option value="30" <?php selected( $o['timeout_preset'], '30' ); ?>><?php esc_html_e( '30 minutes', 'ordercanon' ); ?></option>
							<option value="60" <?php selected( $o['timeout_preset'], '60' ); ?>><?php esc_html_e( '1 hour', 'ordercanon' ); ?></option>
							<option value="1440" <?php selected( $o['timeout_preset'], '1440' ); ?>><?php esc_html_e( '24 hours', 'ordercanon' ); ?></option>
							<option value="custom" <?php selected( $o['timeout_preset'], 'custom' ); ?>><?php esc_html_e( 'Custom…', 'ordercanon' ); ?></option>
						</select>
						<input type="number" min="5" max="43200" class="small-text" name="<?php echo esc_attr( $name ); ?>[timeout_custom]" value="<?php echo esc_attr( $o['timeout_custom'] ); ?>"> <?php esc_html_e( 'minutes (used with Custom)', 'ordercanon' ); ?>
						<p class="description"><?php esc_html_e( 'If the customer has not answered by then, the order is flagged "no response" but stays Order Pending and On hold. It is never confirmed, cancelled or marked unreachable automatically.', 'ordercanon' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_bv"><?php esc_html_e( 'Button validity', 'ordercanon' ); ?></label></th>
						<td><input id="oc_bv" type="number" min="1" max="30" class="small-text" name="<?php echo esc_attr( $name ); ?>[button_validity_days]" value="<?php echo esc_attr( $o['button_validity_days'] ); ?>"> <?php esc_html_e( 'days. After this, YES / NO taps are ignored.', 'ordercanon' ); ?></td>
					</tr>
					<?php
					$replies = array(
						'reply_confirmed' => __( 'Reply after YES', 'ordercanon' ),
						'reply_declined'  => __( 'Reply after NO', 'ordercanon' ),
						'reply_already'   => __( 'Reply if already answered', 'ordercanon' ),
					);
					foreach ( $replies as $key => $label ) :
						?>
						<tr>
							<th scope="row"><label for="oc_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
							<td><textarea id="oc_<?php echo esc_attr( $key ); ?>" class="large-text" rows="2" name="<?php echo esc_attr( $name ); ?>[<?php echo esc_attr( $key ); ?>]"><?php echo esc_textarea( $o[ $key ] ); ?></textarea>
							<?php if ( 'reply_confirmed' === $key ) : ?><p class="description"><?php esc_html_e( 'Placeholders: {order_number}, {customer_name}. Leave empty to send no reply.', 'ordercanon' ); ?></p><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Debug log', 'ordercanon' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[debug]" value="yes" <?php checked( $o['debug'], 'yes' ); ?>> <?php esc_html_e( 'Log API traffic to WooCommerce → Status → Logs (source: ordercanon)', 'ordercanon' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Connection test', 'ordercanon' ); ?></h2>
			<p><?php esc_html_e( 'Checks the saved credentials, phone number, template approval and webhook prerequisites. Save your settings first.', 'ordercanon' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ordercanon_test_connection">
				<?php wp_nonce_field( 'ordercanon_test_connection' ); ?>
				<?php submit_button( __( 'Test connection', 'ordercanon' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php
			$result = get_transient( 'ordercanon_test_' . get_current_user_id() );
			if ( $result ) {
				delete_transient( 'ordercanon_test_' . get_current_user_id() );
				echo '<ul class="ordercanon-test">';
				foreach ( $result as $line ) {
					echo '<li class="' . ( $line['ok'] ? 'ordercanon-ok' : 'ordercanon-fail' ) . '">' . ( $line['ok'] ? '✔ ' : '✖ ' ) . esc_html( $line['text'] ) . '</li>';
				}
				echo '</ul>';
			}
			?>
		</div>
		<?php
	}
}
