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

	const META_INIT   = '_ordercanon_initialised';

	public static function init() {
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_new_order' ), 20, 1 );
		add_action( self::ACTION_SEND, array( __CLASS__, 'send_request' ), 10, 1 );
	}

	/** The four confirmation states (internal id => label). */
	public static function statuses() {
		return array(
			'confirmed'   => __( 'Order Confirmed', 'ordercanon' ),
			'pending'     => __( 'Order Pending', 'ordercanon' ),
			'declined'    => __( 'Order Declined', 'ordercanon' ),
			'unreachable' => __( "Couldn't Reach on WhatsApp", 'ordercanon' ),
		);
	}

	public static function get_status( $order ) {
		$s = (string) $order->get_meta( self::META_STATUS, true );
		return isset( self::statuses()[ $s ] ) ? $s : '';
	}

	/* ---------------------------------------------------------------- Sending */

	public static function on_checkout( $order_id, $posted = null, $order = null ) {
		self::handle_new_order( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/** New storefront order: hold it, then queue the two WhatsApp messages. */
	public static function handle_new_order( $order ) {
		if ( ! $order instanceof WC_Order || ! OrderCanon_Settings::is_enabled() || $order->get_meta( self::META_INIT, true ) ) {
			return;
		}
		$order->update_meta_data( self::META_INIT, time() );
		$order->save();

		if ( 'yes' === OrderCanon_Settings::get( 'hold_new_orders' ) && ! $order->has_status( 'on-hold' ) ) {
			$order->update_status( 'on-hold', __( 'OrderCanon: awaiting WhatsApp confirmation.', 'ordercanon' ) );
		}
		self::queue( $order->get_id() );
	}

	public static function queue( $order_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION_SEND, array( (int) $order_id ), 'ordercanon', true );
		} else {
			self::send_request( $order_id );
		}
	}

	/** Human readable order summary for the details message. */
	protected static function items_summary( $order ) {
		$parts = array();
		foreach ( $order->get_items() as $item ) {
			$parts[] = $item->get_quantity() . ' x ' . $item->get_name();
		}
		return implode( ', ', $parts );
	}

	/**
	 * Send message 1 (order details) and message 2 (YES / NO buttons).
	 * Returns true or WP_Error.
	 */
	public static function send_request( $order_id, $force = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'ordercanon_order', __( 'Order not found.', 'ordercanon' ) );
		}
		if ( ! $force && $order->get_meta( self::META_SENT, true ) ) {
			return true;
		}
		if ( ! OrderCanon_Settings::is_enabled() ) {
			$err = new WP_Error( 'ordercanon_disabled', __( 'OrderCanon is not enabled or not fully configured.', 'ordercanon' ) );
			$order->add_order_note( 'OrderCanon: ' . $err->get_error_message() );
			return $err;
		}

		$to = self::order_phone( $order );
		if ( ! $to ) {
			self::mark_unreachable( $order, __( 'no valid phone number on the order', 'ordercanon' ) );
			return new WP_Error( 'ordercanon_phone', __( 'No valid phone number on the order.', 'ordercanon' ) );
		}

		$name = $order->get_billing_first_name() ? $order->get_billing_first_name() : __( 'there', 'ordercanon' );
		$num  = $order->get_order_number();

		$order->delete_meta_data( self::META_WAMID );

		// Message 1: order details.
		$res1 = OrderCanon_API::send_template(
			$to,
			OrderCanon_Settings::get( 'details_template' ),
			array(
				$name,
				$num,
				self::items_summary( $order ),
				html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ),
			)
		);
		if ( is_wp_error( $res1 ) ) {
			return self::handle_send_error( $order, $res1 );
		}
		$order->add_meta_data( self::META_WAMID, $res1['id'] );

		// Message 2: confirmation question with YES / NO quick replies.
		$res2 = OrderCanon_API::send_template(
			$to,
			OrderCanon_Settings::get( 'confirm_template' ),
			array( $num ),
			array( self::build_payload( 'confirm', $order->get_id() ), self::build_payload( 'decline', $order->get_id() ) )
		);
		if ( is_wp_error( $res2 ) ) {
			return self::handle_send_error( $order, $res2 );
		}
		$order->add_meta_data( self::META_WAMID, $res2['id'] );

		$order->update_meta_data( self::META_STATUS, 'pending' );
		$order->update_meta_data( self::META_SENT, time() );
		$order->delete_meta_data( self::META_ANSWER );
		$order->add_order_note( __( 'OrderCanon: order details and confirmation request sent on WhatsApp.', 'ordercanon' ) );
		$order->save();
		return true;
	}

	/** Recipient problems => Couldn't Reach; setup problems are only noted so nothing is mislabelled. */
	protected static function handle_send_error( $order, $err ) {
		if ( OrderCanon_API::is_recipient_error( $err ) ) {
			self::mark_unreachable( $order, $err->get_error_message() );
		} else {
			/* translators: %s: error message */
			$order->add_order_note( sprintf( __( 'OrderCanon: WhatsApp send error – %s. Use Resend once fixed.', 'ordercanon' ), $err->get_error_message() ) );
			$order->save();
		}
		return $err;
	}

	public static function mark_unreachable( $order, $reason ) {
		$order->update_meta_data( self::META_STATUS, 'unreachable' );
		$order->update_meta_data( self::META_SENT, time() );
		/* translators: %s: reason */
		$order->add_order_note( sprintf( __( "OrderCanon: couldn't reach customer on WhatsApp – %s. Please handle this order manually.", 'ordercanon' ), $reason ) );
		$order->save();
	}

	/* --------------------------------------------------------- Status changes */

	/**
	 * Record a confirmation decision.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status confirmed|pending|declined|unreachable or '' to reset.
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
			$order->delete_meta_data( self::META_INIT );
			$order->delete_meta_data( self::META_SENT );
			$order->delete_meta_data( self::META_WAMID );
			$order->delete_meta_data( self::META_ANSWER );
			$order->add_order_note( sprintf( /* translators: %s: source */ __( 'OrderCanon: confirmation status reset (%s).', 'ordercanon' ), $source ) );
			$order->save();
			return true;
		}

		$order->update_meta_data( self::META_STATUS, $status );
		if ( in_array( $status, array( 'confirmed', 'declined' ), true ) ) {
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
			} elseif ( 'declined' === $status ) {
				$target = OrderCanon_Settings::get( 'decline_status' );
				if ( $target && $order->get_status() !== $target ) {
					$order->update_status( $target, __( 'OrderCanon: order declined.', 'ordercanon' ) );
				}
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
		if ( 4 !== count( $parts ) || 'oc1' !== $parts[0] || ! in_array( $parts[1], array( 'confirm', 'decline' ), true ) ) {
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
