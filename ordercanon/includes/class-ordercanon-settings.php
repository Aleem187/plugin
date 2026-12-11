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
		add_filter( 'plugin_action_links_' . plugin_basename( ORDERCANON_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function defaults() {
		return array(
			'enabled'            => 'no',
			'phone_number_id'    => '',
			'access_token'       => '',
			'app_secret'         => '',
			'verify_token'       => '',
			'api_version'        => 'v21.0',
			'template_name'      => '',
			'template_language'  => 'en',
			'default_country'    => '',
			'trigger_statuses'   => array( 'processing', 'on-hold' ),
			'confirm_status'     => '',
			'cancel_order'       => 'yes',
			'reply_confirmed'    => 'Thank you! Your order #{order_number} is confirmed.',
			'reply_cancelled'    => 'Your order #{order_number} has been cancelled as requested.',
			'reply_already'      => 'We have already recorded your answer for order #{order_number}.',
			'debug'              => 'no',
		);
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

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function is_enabled() {
		return 'yes' === self::get( 'enabled' )
			&& self::get( 'phone_number_id' )
			&& self::get( 'access_token' )
			&& self::get( 'template_name' );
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
		$out['cancel_order']      = ( isset( $input['cancel_order'] ) && 'yes' === $input['cancel_order'] ) ? 'yes' : 'no';
		$out['debug']             = ( isset( $input['debug'] ) && 'yes' === $input['debug'] ) ? 'yes' : 'no';
		$out['phone_number_id']   = preg_replace( '/\D/', '', isset( $input['phone_number_id'] ) ? $input['phone_number_id'] : '' );
		$out['api_version']       = preg_match( '/^v\d+\.\d+$/', isset( $input['api_version'] ) ? trim( $input['api_version'] ) : '' ) ? trim( $input['api_version'] ) : 'v21.0';
		$out['template_name']     = preg_replace( '/[^a-z0-9_]/', '', strtolower( isset( $input['template_name'] ) ? $input['template_name'] : '' ) );
		$out['template_language'] = preg_replace( '/[^A-Za-z_]/', '', isset( $input['template_language'] ) ? $input['template_language'] : 'en' );
		$out['default_country']   = strtoupper( preg_replace( '/[^A-Za-z]/', '', isset( $input['default_country'] ) ? $input['default_country'] : '' ) );

		// Secrets: blank keeps the stored value.
		foreach ( array( 'access_token', 'app_secret' ) as $secret ) {
			$val = isset( $input[ $secret ] ) ? trim( $input[ $secret ] ) : '';
			if ( '' !== $val ) {
				$out[ $secret ] = sanitize_text_field( $val );
			}
		}
		$verify = isset( $input['verify_token'] ) ? sanitize_text_field( trim( $input['verify_token'] ) ) : '';
		$out['verify_token'] = '' !== $verify ? $verify : ( $old['verify_token'] ? $old['verify_token'] : wp_generate_password( 32, false ) );

		$valid                    = array_keys( wc_get_order_statuses() );
		$valid                    = array_map( static function ( $s ) { return preg_replace( '/^wc-/', '', $s ); }, $valid );
		$triggers                 = isset( $input['trigger_statuses'] ) && is_array( $input['trigger_statuses'] ) ? $input['trigger_statuses'] : array();
		$out['trigger_statuses']  = array_values( array_intersect( array_map( 'sanitize_key', $triggers ), $valid ) );

		$cs                       = isset( $input['confirm_status'] ) ? sanitize_key( $input['confirm_status'] ) : '';
		$out['confirm_status']    = in_array( $cs, $valid, true ) ? $cs : '';

		foreach ( array( 'reply_confirmed', 'reply_cancelled', 'reply_already' ) as $k ) {
			$out[ $k ] = isset( $input[ $k ] ) ? sanitize_textarea_field( $input[ $k ] ) : $old[ $k ];
		}
		return $out;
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
						<th scope="row"><?php esc_html_e( 'Send when order becomes', 'ordercanon' ); ?></th>
						<td>
							<?php foreach ( $statuses as $slug => $label ) : $s = preg_replace( '/^wc-/', '', $slug ); ?>
								<label style="display:inline-block;margin-right:14px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[trigger_statuses][]" value="<?php echo esc_attr( $s ); ?>" <?php checked( in_array( $s, (array) $o['trigger_statuses'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Each order is messaged once automatically. You can resend manually from the Orders screen.', 'ordercanon' ); ?></p>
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
						<th scope="row"><label for="oc_token"><?php esc_html_e( 'Permanent access token', 'ordercanon' ); ?></label></th>
						<td><input id="oc_token" type="password" class="regular-text" name="<?php echo esc_attr( $name ); ?>[access_token]" value="" autocomplete="new-password" placeholder="<?php echo $o['access_token'] ? esc_attr__( '•••••• saved – leave blank to keep', 'ordercanon' ) : ''; ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_secret"><?php esc_html_e( 'App secret', 'ordercanon' ); ?></label></th>
						<td><input id="oc_secret" type="password" class="regular-text" name="<?php echo esc_attr( $name ); ?>[app_secret]" value="" autocomplete="new-password" placeholder="<?php echo $o['app_secret'] ? esc_attr__( '•••••• saved – leave blank to keep', 'ordercanon' ) : ''; ?>">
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

				<h2><?php esc_html_e( 'Message template', 'ordercanon' ); ?></h2>
				<p><?php esc_html_e( 'Create and get approval for a UTILITY template in Meta Business Manager with three body variables and two Quick Reply buttons (first = Confirm, second = Cancel):', 'ordercanon' ); ?></p>
				<pre style="background:#fff;border:1px solid #ccd0d4;padding:10px;max-width:760px;white-space:pre-wrap">Hi {{1}}, thanks for your order #{{2}} totalling {{3}}. Please confirm your order.
[ Confirm order ]   [ Cancel order ]</pre>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oc_tpl"><?php esc_html_e( 'Template name', 'ordercanon' ); ?></label></th>
						<td><input id="oc_tpl" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[template_name]" value="<?php echo esc_attr( $o['template_name'] ); ?>" placeholder="order_confirmation"></td>
					</tr>
					<tr>
						<th scope="row"><label for="oc_lang"><?php esc_html_e( 'Template language code', 'ordercanon' ); ?></label></th>
						<td><input id="oc_lang" type="text" class="small-text" name="<?php echo esc_attr( $name ); ?>[template_language]" value="<?php echo esc_attr( $o['template_language'] ); ?>" placeholder="en"></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Customer replies and order handling', 'ordercanon' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oc_cs"><?php esc_html_e( 'When customer confirms', 'ordercanon' ); ?></label></th>
						<td><select id="oc_cs" name="<?php echo esc_attr( $name ); ?>[confirm_status]">
							<option value=""><?php esc_html_e( '— Keep current order status —', 'ordercanon' ); ?></option>
							<?php foreach ( $statuses as $slug => $label ) : $s = preg_replace( '/^wc-/', '', $slug ); ?>
								<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $o['confirm_status'], $s ); ?>><?php echo esc_html( sprintf( /* translators: %s: status */ __( 'Change to %s', 'ordercanon' ), $label ) ); ?></option>
							<?php endforeach; ?>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'When customer cancels', 'ordercanon' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[cancel_order]" value="yes" <?php checked( $o['cancel_order'], 'yes' ); ?>> <?php esc_html_e( 'Set the WooCommerce order to Cancelled', 'ordercanon' ); ?></label></td>
					</tr>
					<?php
					$replies = array(
						'reply_confirmed' => __( 'Reply after confirm', 'ordercanon' ),
						'reply_cancelled' => __( 'Reply after cancel', 'ordercanon' ),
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
		</div>
		<?php
	}
}
