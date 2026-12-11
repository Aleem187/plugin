<?php
namespace Automattic\WooCommerce\Utilities;

class OrderUtil {
	public static function custom_orders_table_usage_is_enabled() {
		return ! empty( $GLOBALS['oc']['hpos'] );
	}
}
