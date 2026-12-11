<?php
/**
 * Builds WhatsApp template variables from an order (configurable token mapping).
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Template_Manager {

	/** Plain-text money using store currency + WooCommerce formatting. */
	protected static function money( $amount, $order ) {
		// wc_price() puts a non-breaking space between symbol and number; WhatsApp variables want plain spaces.
		return str_replace( "\xC2\xA0", ' ', html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/** Available variable tokens for the template mapping settings. */
	public static function tokens() {
		return array( 'first_name', 'last_name', 'store_name', 'order_number', 'items', 'subtotal', 'shipping', 'discount', 'total', 'totals', 'address', 'payment_method', 'order_date' );
	}

	public static function token_value( $token, $order ) {
		switch ( $token ) {
			case 'first_name':
				return $order->get_billing_first_name() ? $order->get_billing_first_name() : OrderCanon_Settings::get( 'fallback_name' );
			case 'last_name':
				return $order->get_billing_last_name();
			case 'store_name':
				return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			case 'order_number':
				return $order->get_order_number();
			case 'items':
				// Template variables cannot contain line breaks, so lines are joined with " | ".
				$lines = array();
				foreach ( $order->get_items() as $item ) {
					$lines[] = sprintf(
						'%d × %s – %s',
						$item->get_quantity(),
						mb_substr( $item->get_name(), 0, 60 ),
						self::money( $order->get_line_total( $item, true, true ), $order )
					);
				}
				return implode( ' | ', $lines );
			case 'subtotal':
				return self::money( $order->get_subtotal(), $order );
			case 'shipping':
				$ship = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
				return $ship > 0 ? self::money( $ship, $order ) : __( 'Free', 'ordercanon' );
			case 'discount':
				return $order->get_total_discount() > 0 ? '-' . self::money( $order->get_total_discount(), $order ) : '';
			case 'total':
				return self::money( $order->get_total(), $order );
			case 'totals':
				$parts   = array();
				$parts[] = __( 'Subtotal', 'ordercanon' ) . ': ' . self::token_value( 'subtotal', $order );
				if ( $order->get_total_discount() > 0 ) {
					$parts[] = __( 'Discount', 'ordercanon' ) . ': ' . self::token_value( 'discount', $order );
				}
				$parts[] = __( 'Delivery', 'ordercanon' ) . ': ' . self::token_value( 'shipping', $order );
				$parts[] = __( 'Total', 'ordercanon' ) . ': ' . self::token_value( 'total', $order );
				return implode( ' | ', $parts );
			case 'address':
				$addr = $order->get_formatted_shipping_address();
				if ( ! $addr ) {
					$addr = $order->get_formatted_billing_address();
				}
				$addr = str_replace( array( '<br/>', '<br>', '<br />' ), ', ', (string) $addr );
				return html_entity_decode( wp_strip_all_tags( $addr ), ENT_QUOTES, 'UTF-8' );
			case 'payment_method':
				return $order->get_payment_method_title();
			case 'order_date':
				return wc_format_datetime( $order->get_date_created() );
		}
		return '';
	}

	/** Build template body variables from a comma separated token list. */
	public static function build_vars( $order, $mapping ) {
		$vars = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $mapping ) ) ) as $token ) {
			$v      = self::token_value( $token, $order );
			$vars[] = '' === trim( (string) $v ) ? '-' : $v; // Meta rejects empty variables.
		}
		return $vars;
	}
}
