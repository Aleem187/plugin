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

register_activation_hook(
	__FILE__,
	static function () {
		require_once ORDERCANON_PATH . 'includes/class-ordercanon-settings.php';
		OrderCanon_Settings::ensure_defaults();
	}
);

require_once ORDERCANON_PATH . 'includes/class-ordercanon-plugin.php';
OrderCanon_Plugin::boot();
