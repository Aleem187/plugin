<?php
/**
 * WooCommerce → OrderCanon: menu, tabs (Dashboard / Settings), Settings API fields and diagnostics actions.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Admin_Settings {

	const PAGE  = 'ordercanon';
	const GROUP = 'ordercanon_group';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_fields' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_ordercanon_test_connection', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_ordercanon_clear_logs', array( __CLASS__, 'handle_clear' ) );
		// options.php demands manage_options by default; WooCommerce shop managers only have manage_woocommerce.
		add_filter( 'option_page_capability_' . self::GROUP, static function () {
			return 'manage_woocommerce';
		} );
		add_filter( 'plugin_action_links_' . plugin_basename( ORDERCANON_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'OrderCanon', 'ordercanon' ), __( 'OrderCanon', 'ordercanon' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&tab=settings' ) ) . '">' . esc_html__( 'Settings', 'ordercanon' ) . '</a>' );
		return $links;
	}

	/** Load CSS/JS only where needed: our page and the WooCommerce order screens. */
	public static function enqueue( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? $screen->id : '';
		$ours   = false !== strpos( (string) $hook, self::PAGE ) || in_array( $id, array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' ), true );
		if ( ! $ours ) {
			return;
		}
		wp_enqueue_style( 'ordercanon-admin', ORDERCANON_URL . 'assets/css/admin.css', array(), ORDERCANON_VERSION );
		if ( false !== strpos( (string) $hook, self::PAGE ) ) {
			wp_enqueue_script( 'ordercanon-admin', ORDERCANON_URL . 'assets/js/admin.js', array(), ORDERCANON_VERSION, true );
		}
	}

	public static function page_url( $tab = 'dashboard', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	/* ------------------------------------------------------------ Settings API */

	protected static function fields() {
		$bool = 'checkbox';
		return array(
			'ordercanon_whatsapp' => array(
				'title'  => __( 'WhatsApp Configuration', 'ordercanon' ),
				'intro'  => __( 'Credentials from your Meta developer app (WhatsApp → API Setup). See the README for a step-by-step guide.', 'ordercanon' ),
				'fields' => array(
					array( 'id' => 'enabled', 'label' => __( 'Enable automation', 'ordercanon' ), 'type' => $bool, 'text' => __( 'Send WhatsApp confirmation requests for new eligible orders', 'ordercanon' ), 'desc' => __( 'Turn off to pause messaging. Existing orders and customer replies keep working.', 'ordercanon' ) ),
					array( 'id' => 'phone_number_id', 'label' => __( 'Phone Number ID', 'ordercanon' ), 'type' => 'text', 'desc' => __( 'Numeric ID of your WhatsApp business number (not the phone number itself).', 'ordercanon' ) ),
					array( 'id' => 'waba_id', 'label' => __( 'Business Account ID', 'ordercanon' ), 'type' => 'text', 'desc' => __( 'Optional. Lets the connection test confirm your templates are approved.', 'ordercanon' ) ),
					array( 'id' => 'access_token', 'label' => __( 'Access Token', 'ordercanon' ), 'type' => 'secret', 'constant' => 'ORDERCANON_ACCESS_TOKEN', 'desc' => __( 'Use a permanent System User token. Stored encrypted and never shown again.', 'ordercanon' ) ),
					array( 'id' => 'app_secret', 'label' => __( 'App Secret', 'ordercanon' ), 'type' => 'secret', 'constant' => 'ORDERCANON_APP_SECRET', 'desc' => __( 'Required. Used to check that customer replies really come from Meta.', 'ordercanon' ) ),
					array( 'id' => 'api_version', 'label' => __( 'Graph API Version', 'ordercanon' ), 'type' => 'text', 'small' => true, 'desc' => __( 'For example v21.0. Change only if Meta retires your version.', 'ordercanon' ) ),
					array( 'id' => 'verify_token', 'label' => __( 'Webhook Verification Token', 'ordercanon' ), 'type' => 'text', 'desc' => __( 'Any secret text. Paste the same value into Meta when you set up the webhook.', 'ordercanon' ) ),
					array( 'id' => 'debug', 'label' => __( 'Debug logging', 'ordercanon' ), 'type' => $bool, 'text' => __( 'Write API traffic to WooCommerce → Status → Logs (source: ordercanon)', 'ordercanon' ), 'desc' => __( 'Credentials are never logged. Turn off when finished testing.', 'ordercanon' ) ),
				),
			),
			'ordercanon_message' => array(
				'title'  => __( 'Message Configuration', 'ordercanon' ),
				'intro'  => __( 'WhatsApp only allows business-started chats through pre-approved templates. Create both templates in Meta, then enter their names here.', 'ordercanon' ),
				'fields' => array(
					array( 'id' => 'details_template', 'label' => __( 'Order details template name', 'ordercanon' ), 'type' => 'text', 'placeholder' => 'order_details', 'desc' => __( 'Template that shows the order summary (message 1).', 'ordercanon' ) ),
					array( 'id' => 'confirm_template', 'label' => __( 'Confirmation template name', 'ordercanon' ), 'type' => 'text', 'placeholder' => 'order_confirm_yes_no', 'desc' => __( 'Template with the two Quick Reply buttons YES and NO (message 2).', 'ordercanon' ) ),
					array( 'id' => 'template_language', 'label' => __( 'Template language code', 'ordercanon' ), 'type' => 'text', 'small' => true, 'placeholder' => 'en', 'desc' => __( 'The language code the templates were approved in, e.g. en, en_US, ur.', 'ordercanon' ) ),
					array( 'id' => 'details_vars', 'label' => __( 'Order details variables', 'ordercanon' ), 'type' => 'text', 'wide' => true, 'desc' => '' ),
					array( 'id' => 'confirm_vars', 'label' => __( 'Confirmation variables', 'ordercanon' ), 'type' => 'text', 'wide' => true, 'desc' => __( 'Which order values fill {{1}}, {{2}}… in each template, in order.', 'ordercanon' ) ),
					array( 'id' => 'fallback_name', 'label' => __( 'Name if customer has none', 'ordercanon' ), 'type' => 'text', 'small' => true, 'desc' => __( 'Used for the {{first_name}} variable when the order has no first name.', 'ordercanon' ) ),
					array( 'id' => 'default_country', 'label' => __( 'Default country', 'ordercanon' ), 'type' => 'text', 'small' => true, 'placeholder' => 'PK', 'desc' => __( 'Two-letter country code used to complete local phone numbers when the order has no billing country.', 'ordercanon' ) ),
					array( 'id' => 'reply_confirmed', 'label' => __( 'Reply after YES', 'ordercanon' ), 'type' => 'textarea', 'desc' => __( 'Placeholders: {order_number}, {customer_name}. Leave empty to send no reply.', 'ordercanon' ) ),
					array( 'id' => 'reply_declined', 'label' => __( 'Reply after NO', 'ordercanon' ), 'type' => 'textarea', 'desc' => '' ),
					array( 'id' => 'reply_already', 'label' => __( 'Reply if already answered', 'ordercanon' ), 'type' => 'textarea', 'desc' => '' ),
				),
			),
			'ordercanon_order' => array(
				'title'  => __( 'Order Configuration', 'ordercanon' ),
				'intro'  => __( 'Which orders are checked, and what happens after the customer answers.', 'ordercanon' ),
				'fields' => array(
					array( 'id' => 'cod_only', 'label' => __( 'COD-only mode', 'ordercanon' ), 'type' => $bool, 'text' => __( 'Only handle Cash on Delivery orders', 'ordercanon' ), 'desc' => __( 'Recommended. Untick to choose other payment methods below.', 'ordercanon' ) ),
					array( 'id' => 'payment_methods', 'label' => __( 'Eligible payment methods', 'ordercanon' ), 'type' => 'payment_methods', 'desc' => __( 'Used when COD-only mode is off. Unpaid prepaid orders are never marked as paid; they stay On hold after YES until payment is received.', 'ordercanon' ) ),
					array( 'id' => 'timeout', 'label' => __( 'Confirmation timeout', 'ordercanon' ), 'type' => 'timeout', 'desc' => __( 'After this time without an answer the order is flagged "No response yet". It stays Pending and On hold; nothing is cancelled or approved automatically.', 'ordercanon' ) ),
					array( 'id' => 'button_validity_days', 'label' => __( 'YES / NO buttons valid for', 'ordercanon' ), 'type' => 'number', 'small' => true, 'min' => 1, 'max' => 30, 'suffix' => __( 'days', 'ordercanon' ), 'desc' => __( 'Later taps are ignored.', 'ordercanon' ) ),
					array( 'id' => 'confirm_status', 'label' => __( 'After YES, set order to', 'ordercanon' ), 'type' => 'status_select', 'desc' => __( 'Applied only to On hold orders whose payment conditions allow it. Answering NO always sets the order to Cancelled.', 'ordercanon' ) ),
				),
			),
		);
	}

	public static function register_fields() {
		foreach ( self::fields() as $section => $def ) {
			add_settings_section(
				$section,
				$def['title'],
				static function () use ( $def ) {
					echo '<p>' . esc_html( $def['intro'] ) . '</p>';
				},
				self::PAGE
			);
			foreach ( $def['fields'] as $field ) {
				add_settings_field( 'ordercanon_' . $field['id'], $field['label'], array( __CLASS__, 'render_field' ), self::PAGE, $section, $field + array( 'label_for' => 'oc_' . $field['id'] ) );
			}
		}
	}

	public static function render_field( $f ) {
		$o    = OrderCanon_Settings::all();
		$id   = $f['id'];
		$name = OrderCanon_Settings::OPTION . '[' . $id . ']';
		$dom  = 'oc_' . $id;
		$cls  = ! empty( $f['wide'] ) ? 'large-text' : ( ! empty( $f['small'] ) ? 'small-text' : 'regular-text' );

		switch ( $f['type'] ) {
			case 'checkbox':
				printf( '<label><input type="checkbox" id="%1$s" name="%2$s" value="yes" %3$s> %4$s</label>', esc_attr( $dom ), esc_attr( $name ), checked( 'yes', $o[ $id ], false ), esc_html( isset( $f['text'] ) ? $f['text'] : '' ) );
				break;
			case 'secret':
				$const = isset( $f['constant'] ) ? $f['constant'] : '';
				if ( $const && defined( $const ) ) {
					echo '<em>' . esc_html( sprintf( /* translators: %s: constant */ __( 'Defined in wp-config.php (%s).', 'ordercanon' ), $const ) ) . '</em>';
					break;
				}
				printf( '<input type="password" id="%1$s" name="%2$s" class="regular-text" value="" autocomplete="new-password" placeholder="%3$s">', esc_attr( $dom ), esc_attr( $name ), OrderCanon_Settings::has_secret( $id ) ? esc_attr__( '•••••• saved – leave blank to keep', 'ordercanon' ) : '' );
				break;
			case 'textarea':
				printf( '<textarea id="%1$s" name="%2$s" class="large-text" rows="2">%3$s</textarea>', esc_attr( $dom ), esc_attr( $name ), esc_textarea( $o[ $id ] ) );
				break;
			case 'number':
				printf( '<input type="number" id="%1$s" name="%2$s" class="%3$s" min="%4$d" max="%5$d" value="%6$s"> %7$s', esc_attr( $dom ), esc_attr( $name ), esc_attr( $cls ), (int) $f['min'], (int) $f['max'], esc_attr( $o[ $id ] ), esc_html( isset( $f['suffix'] ) ? $f['suffix'] : '' ) );
				break;
			case 'payment_methods':
				echo '<div id="oc_methods">';
				foreach ( WC()->payment_gateways()->payment_gateways() as $gw ) {
					printf( '<label class="ordercanon-inline"><input type="checkbox" name="%1$s[]" value="%2$s" %3$s> %4$s</label> ', esc_attr( $name ), esc_attr( $gw->id ), checked( in_array( $gw->id, (array) $o['payment_methods'], true ), true, false ), esc_html( $gw->get_title() ? $gw->get_title() : $gw->id ) );
				}
				echo '</div>';
				break;
			case 'timeout':
				echo '<select id="oc_timeout_preset" name="' . esc_attr( OrderCanon_Settings::OPTION ) . '[timeout_preset]">';
				foreach ( array( '30' => __( '30 minutes', 'ordercanon' ), '60' => __( '1 hour', 'ordercanon' ), '1440' => __( '24 hours', 'ordercanon' ), 'custom' => __( 'Custom…', 'ordercanon' ) ) as $val => $label ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( $val ), selected( $o['timeout_preset'], (string) $val, false ), esc_html( $label ) );
				}
				echo '</select> <span id="oc_timeout_custom_wrap"><input type="number" id="oc_timeout_custom" min="5" max="43200" class="small-text" name="' . esc_attr( OrderCanon_Settings::OPTION ) . '[timeout_custom]" value="' . esc_attr( $o['timeout_custom'] ) . '"> ' . esc_html__( 'minutes', 'ordercanon' ) . '</span>';
				break;
			case 'status_select':
				echo '<select id="' . esc_attr( $dom ) . '" name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( '— Keep current status —', 'ordercanon' ) . '</option>';
				foreach ( wc_get_order_statuses() as $slug => $label ) {
					$s = preg_replace( '/^wc-/', '', $slug );
					printf( '<option value="%s" %s>%s</option>', esc_attr( $s ), selected( $o[ $id ], $s, false ), esc_html( $label ) );
				}
				echo '</select>';
				break;
			default:
				printf( '<input type="text" id="%1$s" name="%2$s" class="%3$s" value="%4$s" placeholder="%5$s" autocomplete="off">', esc_attr( $dom ), esc_attr( $name ), esc_attr( $cls ), esc_attr( $o[ $id ] ), esc_attr( isset( $f['placeholder'] ) ? $f['placeholder'] : '' ) );
		}

		$desc = isset( $f['desc'] ) ? $f['desc'] : '';
		if ( in_array( $id, array( 'details_vars' ), true ) ) {
			/* translators: %s: token list */
			$desc = sprintf( __( 'Comma-separated order values filling {{1}}, {{2}}… in order. Available: %s', 'ordercanon' ), implode( ', ', OrderCanon_Template_Manager::tokens() ) );
		}
		if ( $desc ) {
			echo '<p class="description">' . esc_html( $desc ) . '</p>';
		}
	}

	/* --------------------------------------------------------------- Page */

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'ordercanon' ), '', array( 'response' => 403 ) );
		}
		$tab = isset( $_GET['tab'] ) && 'settings' === $_GET['tab'] ? 'settings' : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification
		$uri = ordercanon_get_author_uri();
		echo '<div class="wrap ordercanon-wrap"><h1>' . esc_html__( 'OrderCanon', 'ordercanon' ) . ' <span class="ordercanon-version">v' . esc_html( ORDERCANON_VERSION ) . '</span></h1>';
		$author = esc_html__( 'ULA (Ultimate Leverage Arts)', 'ordercanon' );
		if ( $uri ) {
			$author = '<a href="' . esc_url( $uri ) . '" target="_blank" rel="noopener">' . $author . '</a>';
		}
		/* translators: %s: author */
		echo '<p class="description">' . wp_kses_post( sprintf( __( 'OrderCanon by %s – automates WooCommerce order confirmation through WhatsApp.', 'ordercanon' ), $author ) ) . '</p>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array( 'dashboard' => __( 'Dashboard', 'ordercanon' ), 'settings' => __( 'Settings', 'ordercanon' ) ) as $key => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::page_url( $key ) ), $tab === $key ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		settings_errors();
		include ORDERCANON_PATH . 'admin/views/' . $tab . '.php';
		echo '</div>';
	}

	/* ---------------------------------------------------- Diagnostics actions */

	public static function handle_test() {
		check_admin_referer( 'ordercanon_test_connection' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ordercanon' ), '', array( 'response' => 403 ) );
		}
		update_option( OrderCanon_Logger::OPT_TEST, array( 'time' => time(), 'lines' => OrderCanon_API::test_connection() ), false );
		wp_safe_redirect( self::page_url( 'settings' ) . '#ordercanon-diagnostics' );
		exit;
	}

	public static function handle_clear() {
		check_admin_referer( 'ordercanon_clear_logs' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ordercanon' ), '', array( 'response' => 403 ) );
		}
		OrderCanon_Logger::clear();
		wp_safe_redirect( self::page_url( 'settings' ) . '#ordercanon-diagnostics' );
		exit;
	}
}
