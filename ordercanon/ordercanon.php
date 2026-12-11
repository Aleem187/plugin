<?php
/**
 * Plugin Name:       OrderCanon
 * Description:       Automates WooCommerce order confirmation through WhatsApp.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            ULA (Ultimate Leverage Arts)
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ordercanon
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:   9.4
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

define( 'ORDERCANON_VERSION', '1.0.0' );
define( 'ORDERCANON_FILE', __FILE__ );
define( 'ORDERCANON_PATH', plugin_dir_path( __FILE__ ) );
define( 'ORDERCANON_URL', plugin_dir_url( __FILE__ ) );

/**
 * Author URI is intentionally not hard-coded: override it with the
 * `ordercanon_author_uri` filter (or leave empty to show no link).
 *
 * @return string
 */
function ordercanon_get_author_uri() {
	return esc_url_raw( (string) apply_filters( 'ordercanon_author_uri', '' ) );
}

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ORDERCANON_FILE, true );
		}
	}
);

register_activation_hook(
	__FILE__,
	static function () {
		require_once ORDERCANON_PATH . 'includes/class-ordercanon-settings.php';
		OrderCanon_Settings::ensure_defaults();
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' . esc_html__( 'OrderCanon requires WooCommerce to be installed and active.', 'ordercanon' ) . '</p></div>';
					}
				}
			);
			return;
		}

		require_once ORDERCANON_PATH . 'includes/class-ordercanon-settings.php';
		require_once ORDERCANON_PATH . 'includes/class-ordercanon-api.php';
		require_once ORDERCANON_PATH . 'includes/class-ordercanon-order.php';
		require_once ORDERCANON_PATH . 'includes/class-ordercanon-webhook.php';
		require_once ORDERCANON_PATH . 'includes/class-ordercanon-admin.php';

		OrderCanon_Settings::init();
		OrderCanon_Order::init();
		OrderCanon_Webhook::init();
		OrderCanon_Admin::init();
	},
	20
);
