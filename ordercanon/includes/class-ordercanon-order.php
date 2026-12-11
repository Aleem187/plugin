<?php
/**
 * Order-level logic: sending requests, confirmation status, payload signing, phone handling.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Order {

	const META_STATUS = '_ordercanon_status';
	const META_SENT   = '_ordercanon_sent_at';
	const META_WAMID  = '_ordercanon_wamid';
	const META_ANSWER = '_ordercanon_answered_at';
	const ACTION_SEND = 'ordercanon_send_confirmation';

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_queue' ), 20, 3 );
		add_action( self::ACTION_SEND, array( __CLASS__, 'send_request' ), 10, 1 );
	}

	/** Status slug => label. '' means nothing was ever sent. */
	public static function statuses() {
		return array(
			'pending'   => __( 'Awaiting reply', 'ordercanon' ),
			'confirmed' => __( 'Confirmed', 'ordercanon' ),
			'cancelled' => __( 'Cancelled', 'ordercanon' ),
			'failed'    => __( 'Failed', 'ordercanon' ),
		);
	}

	public static function get_status( $order ) {
		$s = (string) $order->get_meta( self::META_STATUS, true );
		return isset( self::statuses()[ $s ] ) ? $s : '';
	}

	/* ---------------------------------------------------------------- Sending */

	public static function maybe_queue( $order_id, $from, $to ) {
		if ( ! OrderCanon_Settings::is_enabled() ) {
			return;
		}
		if ( ! in_array( $to, (array) OrderCanon_Settings::get( 'trigger_statuses' ), true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order instanceof WC_Order_Refund || $order->get_meta( self::META_SENT, true ) ) {
			return;
		}
		self::queue( $order_id );
	}

	public static function queue( $order_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION_SEND, array( (int) $order_id ), 'ordercanon', true );
		} else {
			self::send_request( $order_id );
		}
	}

	/**
	 * Send the confirmation template. Returns true or WP_Error.
	 */
	public static function send_request( $order_id, $force = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'ordercanon_order', __( 'Order not found.', 'ordercanon' ) );
		}
		if ( ! $force && $order->get_meta( self::META_SENT, true ) ) {
			return true;
		}
		if ( ! OrderCanon_Settings::is_enabled() && ! $force ) {
			return new WP_Error( 'ordercanon_disabled', __( 'OrderCanon is not enabled.', 'ordercanon' ) );
		}

		$to = self::order_phone( $order );
		if ( ! $to ) {
			self::mark_failed( $order, __( 'No valid phone number on the order.', 'ordercanon' ) );
			return new WP_Error( 'ordercanon_phone', __( 'No valid phone number on the order.', 'ordercanon' ) );
		}

		$vars = array(
			$order->get_billing_first_name() ? $order->get_billing_first_name() : __( 'there', 'ordercanon' ),
			$order->get_order_number(),
			html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
		);

		$res = OrderCanon_API::send_template(
			$to,
			$vars,
			self::build_payload( 'confirm', $order->get_id() ),
			self::build_payload( 'cancel', $order->get_id() )
		);

		if ( is_wp_error( $res ) ) {
			self::mark_failed( $order, $res->get_error_message() );
			return $res;
		}

		$order->update_meta_data( self::META_STATUS, 'pending' );
		$order->update_meta_data( self::META_SENT, time() );
		$order->update_meta_data( self::META_WAMID, $res['id'] );
		$order->delete_meta_data( self::META_ANSWER );
		$order->add_order_note( __( 'OrderCanon: WhatsApp confirmation request sent.', 'ordercanon' ) );
		$order->save();
		return true;
	}

	protected static function mark_failed( $order, $reason ) {
		$order->update_meta_data( self::META_STATUS, 'failed' );
		/* translators: %s: error message */
		$order->add_order_note( sprintf( __( 'OrderCanon: WhatsApp message failed – %s', 'ordercanon' ), $reason ) );
		$order->save();
	}

	/* --------------------------------------------------------- Status changes */

	/**
	 * Record a confirmation decision.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status confirmed|cancelled|pending|failed or '' to reset.
	 * @param string   $source Human description (e.g. "customer via WhatsApp", "admin: jane").
	 * @param bool     $side_effects Apply configured order status changes.
	 */
	public static function set_status( $order, $status, $source, $side_effects = true ) {
		$valid = array_keys( self::statuses() );
		if ( '' !== $status && ! in_array( $status, $valid, true ) ) {
			return false;
		}

		if ( '' === $status ) {
			$order->delete_meta_data( self::META_STATUS );
			$order->delete_meta_data( self::META_SENT );
			$order->delete_meta_data( self::META_WAMID );
			$order->delete_meta_data( self::META_ANSWER );
			$order->add_order_note( sprintf( /* translators: %s: source */ __( 'OrderCanon: confirmation status reset (%s).', 'ordercanon' ), $source ) );
			$order->save();
			return true;
		}

		$order->update_meta_data( self::META_STATUS, $status );
		if ( in_array( $status, array( 'confirmed', 'cancelled' ), true ) ) {
			$order->update_meta_data( self::META_ANSWER, time() );
		}
		$labels = self::statuses();
		$order->add_order_note(
			sprintf(
				/* translators: 1: status label, 2: source */
				__( 'OrderCanon: marked "%1$s" (%2$s).', 'ordercanon' ),
				$labels[ $status ],
				$source
			)
		);
		$order->save();

		if ( $side_effects ) {
			if ( 'confirmed' === $status ) {
				$target = OrderCanon_Settings::get( 'confirm_status' );
				if ( $target && $order->get_status() !== $target ) {
					$order->update_status( $target, __( 'OrderCanon: customer confirmed.', 'ordercanon' ) );
				}
			} elseif ( 'cancelled' === $status && 'yes' === OrderCanon_Settings::get( 'cancel_order' ) && 'cancelled' !== $order->get_status() ) {
				$order->update_status( 'cancelled', __( 'OrderCanon: customer cancelled.', 'ordercanon' ) );
			}
		}
		return true;
	}

	/* ------------------------------------------------------ Payload signing */

	public static function build_payload( $action, $order_id ) {
		return sprintf( 'oc1|%s|%d|%s', $action, $order_id, self::sign( $action, $order_id ) );
	}

	protected static function sign( $action, $order_id ) {
		return substr( hash_hmac( 'sha256', $action . '|' . $order_id, wp_salt( 'auth' ) ), 0, 12 );
	}

	/** @return array|false array( action, order_id ) */
	public static function parse_payload( $payload ) {
		$parts = explode( '|', (string) $payload );
		if ( 4 !== count( $parts ) || 'oc1' !== $parts[0] || ! in_array( $parts[1], array( 'confirm', 'cancel' ), true ) ) {
			return false;
		}
		$order_id = absint( $parts[2] );
		if ( ! $order_id || ! hash_equals( self::sign( $parts[1], $order_id ), $parts[3] ) ) {
			return false;
		}
		return array( $parts[1], $order_id );
	}

	/* ------------------------------------------------------------------ Phone */

	/** Return digits-only international number or ''. */
	public static function order_phone( $order ) {
		$raw     = $order->get_billing_phone();
		$country = $order->get_billing_country();
		if ( ! $raw ) {
			$raw     = $order->get_shipping_phone();
			$country = $order->get_shipping_country() ? $order->get_shipping_country() : $country;
		}
		return self::normalize_phone( $raw, $country );
	}

	public static function normalize_phone( $raw, $country = '' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		$international = ( 0 === strpos( $raw, '+' ) || 0 === strpos( $raw, '00' ) );
		$digits        = preg_replace( '/\D/', '', $raw );
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}

		if ( ! $international ) {
			$country = $country ? $country : OrderCanon_Settings::get( 'default_country' );
			$code    = '';
			if ( $country && function_exists( 'WC' ) && WC()->countries ) {
				$c    = WC()->countries->get_country_calling_code( $country );
				$c    = is_array( $c ) ? reset( $c ) : $c;
				$code = preg_replace( '/\D/', '', (string) $c );
			}
			if ( $code ) {
				if ( 0 === strpos( $digits, '0' ) ) {
					$digits = $code . ltrim( $digits, '0' );
				} elseif ( 0 !== strpos( $digits, $code ) || strlen( $digits ) < 11 ) {
					$digits = $code . $digits;
				}
			}
		}
		return ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? $digits : '';
	}

	/** Loose comparison of the sender with the order phone (last 8 digits). */
	public static function phones_match( $a, $b ) {
		$a = preg_replace( '/\D/', '', (string) $a );
		$b = preg_replace( '/\D/', '', (string) $b );
		return strlen( $a ) >= 8 && strlen( $b ) >= 8 && substr( $a, -8 ) === substr( $b, -8 );
	}
}
