<?php
/**
 * Plugin bootstrap: dependency check and module wiring.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

final class OrderCanon_Plugin {

	public static function boot() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_hpos_compatibility' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'init' ), 20 );
	}

	public static function declare_hpos_compatibility() {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ORDERCANON_FILE, true );
		}
	}

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			// WooCommerce missing or deactivated: load nothing that touches WooCommerce APIs.
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}

		foreach ( array( 'logger', 'settings', 'scheduler', 'template-manager', 'api', 'confirmation-manager', 'order-handler', 'webhook', 'admin-actions' ) as $file ) {
			require_once ORDERCANON_PATH . 'includes/class-ordercanon-' . $file . '.php';
		}
		OrderCanon_Settings::init();
		OrderCanon_Order_Handler::init();
		OrderCanon_Webhook::init();

		if ( is_admin() ) {
			foreach ( array( 'admin-dashboard', 'admin-settings', 'orders-table' ) as $file ) {
				require_once ORDERCANON_PATH . 'admin/class-ordercanon-' . $file . '.php';
			}
			OrderCanon_Admin_Settings::init();
			OrderCanon_Orders_Table::init();
			OrderCanon_Admin_Actions::init();
		}
	}

	public static function missing_woocommerce_notice() {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'OrderCanon requires WooCommerce to be installed and active. It is paused until WooCommerce is available; no orders are affected.', 'ordercanon' ) . '</p></div>';
		}
	}
}
