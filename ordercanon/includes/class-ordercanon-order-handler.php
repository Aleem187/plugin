<?php
/**
 * New-order processing, WhatsApp sending, delivery tracking and phone handling.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Order_Handler {

	public static function init() {
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_new_order' ), 20, 1 );
		add_action( OrderCanon_Scheduler::ACTION_SEND, array( __CLASS__, 'send_request' ), 10, 1 );
		add_action( OrderCanon_Scheduler::ACTION_CHECK, array( __CLASS__, 'check_delivery' ), 10, 1 );
		add_action( OrderCanon_Scheduler::ACTION_TIMEOUT, array( __CLASS__, 'on_timeout' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_settled' ), 5, 3 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_wc_status_changed' ), 10, 3 );
	}

	public static function on_checkout( $order_id, $posted = null, $order = null ) {
		self::handle_new_order( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/** True for orders OrderCanon should manage (payment method + not already handled elsewhere). */
	public static function is_eligible( $order ) {
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return false;
		}
		$methods = 'yes' === OrderCanon_Settings::get( 'cod_only' ) ? array( 'cod' ) : (array) OrderCanon_Settings::get( 'payment_methods' );
		if ( ! in_array( $order->get_payment_method(), $methods, true ) ) {
			return false;
		}
		// Leave orders alone that another workflow already moved on (completed, paid online, failed...).
		return $order->has_status( array( 'pending', 'processing', 'on-hold' ) );
	}

	/**
	 * Checkout event. Claims an eligible new order (state = Order Pending) exactly once.
	 *
	 * Payment gateways set the order's status AFTER the checkout hooks fire (COD moves it to
	 * Processing), so holding the order here would be overwritten. If the status has not been settled yet
	 * the hold + message scheduling happens in on_status_settled(); otherwise it happens right away.
	 */
	public static function handle_new_order( $order ) {
		if ( ! OrderCanon_Settings::is_enabled() || ! self::is_eligible( $order ) || $order->get_meta( OrderCanon_Confirmation_Manager::META_INIT, true ) ) {
			return;
		}
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_INIT, time() ); // Claimed: repeated checkout events do nothing.
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_STATUS, 'pending' );
		$order->save();

		if ( ! $order->has_status( 'pending' ) ) {
			self::release( $order );
		}
	}

	/** The gateway has set the final initial status (e.g. COD → Processing): now hold the order and schedule messages. */
	public static function on_status_settled( $order_id, $from, $to ) {
		if ( ! in_array( $to, array( 'processing', 'on-hold' ), true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->get_meta( OrderCanon_Confirmation_Manager::META_INIT, true ) ) {
			return;
		}
		self::release( $order );
	}

	/** Put the order On hold and queue the WhatsApp messages (once per order). */
	protected static function release( $order ) {
		if ( $order->get_meta( OrderCanon_Confirmation_Manager::META_QUEUED, true ) || 'pending' !== OrderCanon_Confirmation_Manager::get_status( $order ) || ! self::is_eligible( $order ) ) {
			return;
		}
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_QUEUED, time() ); // Set first: update_status() re-enters status hooks.
		$order->save();
		if ( ! $order->has_status( 'on-hold' ) ) {
			$order->update_status( 'on-hold', __( 'OrderCanon: awaiting WhatsApp confirmation.', 'ordercanon' ) );
		}
		$order->add_order_note( __( 'OrderCanon: confirmation state set to Order Pending; WhatsApp messages scheduled.', 'ordercanon' ) );
		self::queue( $order->get_id() );
	}

	public static function queue( $order_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( OrderCanon_Scheduler::ACTION_SEND, array( (int) $order_id ), 'ordercanon', true );
		} else {
			self::send_request( $order_id );
		}
	}

	/**
	 * Send message 1 (order details) and message 2 (YES / NO buttons).
	 * Idempotent: message 1 is never repeated by automatic retries.
	 * Returns true or WP_Error.
	 */
	public static function send_request( $order_id, $force = false ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'ordercanon_order', __( 'Order not found.', 'ordercanon' ) );
		}
		if ( OrderCanon_Confirmation_Manager::is_closed( $order ) ) {
			return new WP_Error( 'ordercanon_closed', __( 'This order is already cancelled, refunded, completed or failed.', 'ordercanon' ) );
		}
		if ( ! $force && $order->get_meta( OrderCanon_Confirmation_Manager::META_SENT, true ) ) {
			return true; // Already delivered once.
		}
		if ( ! OrderCanon_Settings::is_enabled() ) {
			$err = new WP_Error( 'ordercanon_disabled', __( 'OrderCanon is not enabled or not fully configured.', 'ordercanon' ) );
			$order->add_order_note( 'OrderCanon: ' . $err->get_error_message() );
			return $err;
		}
		$lock = 'send_' . $order->get_id();
		if ( ! OrderCanon_Scheduler::acquire_lock( $lock, 60 ) ) {
			return true; // Another request is already sending this order.
		}
		$result = self::do_send( $order, $force );
		OrderCanon_Scheduler::release_lock( $lock );
		return $result;
	}

	protected static function do_send( $order, $force ) {
		$to = self::order_phone( $order );
		if ( ! $to ) {
			self::mark_unreachable( $order, __( 'no valid phone number on the order', 'ordercanon' ) );
			return new WP_Error( 'ordercanon_phone', __( 'No valid phone number on the order.', 'ordercanon' ) );
		}

		if ( $force ) {
			$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_DETAILS );
			$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_TRIES );
			$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_WAMID );
			$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_MSGS );
			$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_TIMEOUT );
		}

		// Message 1: order details (skipped if an earlier attempt already delivered it).
		if ( ! $order->get_meta( OrderCanon_Confirmation_Manager::META_DETAILS, true ) ) {
			$res1 = OrderCanon_API::send_template(
				$to,
				OrderCanon_Settings::get( 'details_template' ),
				OrderCanon_Template_Manager::build_vars( $order, OrderCanon_Settings::get( 'details_vars' ) )
			);
			if ( is_wp_error( $res1 ) ) {
				return self::handle_send_error( $order, $res1, 'details' );
			}
			$order->update_meta_data( OrderCanon_Confirmation_Manager::META_DETAILS, time() );
			self::record_message( $order, $res1['id'], 'details' );
			$order->save();
		}

		// Message 2: confirmation question. A fresh random token binds the buttons to THIS request;
		// re-sending (or finalising) invalidates buttons from earlier requests.
		$token = wp_generate_password( 20, false, false );
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_TOKEN, $token );
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_EXPIRES, time() + max( 1, (int) OrderCanon_Settings::get( 'button_validity_days' ) ) * DAY_IN_SECONDS );
		$res2 = OrderCanon_API::send_template(
			$to,
			OrderCanon_Settings::get( 'confirm_template' ),
			OrderCanon_Template_Manager::build_vars( $order, OrderCanon_Settings::get( 'confirm_vars' ) ),
			array( OrderCanon_Confirmation_Manager::build_payload( 'confirm', $order->get_id(), $token ), OrderCanon_Confirmation_Manager::build_payload( 'decline', $order->get_id(), $token ) )
		);
		if ( is_wp_error( $res2 ) ) {
			return self::handle_send_error( $order, $res2, 'confirm' );
		}
		self::record_message( $order, $res2['id'], 'confirm' );
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_STATUS, 'pending' );
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_SENT, time() );
		$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_ANSWER );
		$order->add_order_note( __( 'OrderCanon: order details and confirmation request accepted by WhatsApp (delivery not yet confirmed).', 'ordercanon' ) );
		$order->save();
		OrderCanon_Scheduler::cancel_scheduled( $order->get_id(), array( OrderCanon_Scheduler::ACTION_CHECK, OrderCanon_Scheduler::ACTION_TIMEOUT ) );
		OrderCanon_Scheduler::schedule( time() + (int) apply_filters( 'ordercanon_delivery_check_delay', 2 * HOUR_IN_SECONDS ), OrderCanon_Scheduler::ACTION_CHECK, $order->get_id() );
		OrderCanon_Scheduler::schedule( time() + OrderCanon_Settings::timeout_seconds(), OrderCanon_Scheduler::ACTION_TIMEOUT, $order->get_id() );
		return true;
	}

	/** Remember an API-accepted message. HTTP 200 only means "accepted"; webhooks report real delivery. */
	public static function record_message( $order, $wamid, $type ) {
		$order->add_meta_data( OrderCanon_Confirmation_Manager::META_WAMID, $wamid ); // Searchable index for status webhooks.
		$msgs          = OrderCanon_Confirmation_Manager::meta_array( $order, OrderCanon_Confirmation_Manager::META_MSGS );
		$msgs[ $wamid ] = array( 'type' => $type, 'status' => 'accepted', 'time' => time() );
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_MSGS, $msgs );
		$order->save();
	}

	public static function delivery_rank( $status ) {
		$ranks = array( 'accepted' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 9 );
		return isset( $ranks[ $status ] ) ? $ranks[ $status ] : -1;
	}

	/** Apply a webhook delivery status without ever moving a message backwards. Returns true if it changed. */
	public static function update_delivery( $order, $wamid, $status, $error = '' ) {
		$msgs = OrderCanon_Confirmation_Manager::meta_array( $order, OrderCanon_Confirmation_Manager::META_MSGS );
		if ( ! isset( $msgs[ $wamid ] ) || self::delivery_rank( $status ) < 0 ) {
			return false;
		}
		if ( self::delivery_rank( $status ) <= self::delivery_rank( $msgs[ $wamid ]['status'] ) ) {
			return false;
		}
		$msgs[ $wamid ]['status'] = $status;
		$msgs[ $wamid ]['time']   = time();
		unset( $msgs[ $wamid ]['unknown'] );
		if ( $error ) {
			$msgs[ $wamid ]['error'] = $error;
		}
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_MSGS, $msgs );
		$order->save();
		return true;
	}

	/**
	 * Handle a synchronous API failure.
	 *
	 * Only a recipient-attributable error on the FIRST message may produce "Couldn't Reach on WhatsApp".
	 * Everything else leaves the order Pending + On hold; temporary problems are retried, the rest wait for
	 * an administrator (fix the cause, then Resend). Orders are never cancelled or approved from here.
	 */
	protected static function handle_send_error( $order, $err, $stage ) {
		$category = OrderCanon_API::classify( $err );
		$label    = OrderCanon_API::category_label( $category );

		if ( 'recipient' === $category && 'details' === $stage ) {
			self::mark_unreachable( $order, $err->get_error_message() );
			return $err;
		}

		$stage_note = 'confirm' === $stage
			? __( 'The order details message was accepted, but the confirmation request failed.', 'ordercanon' )
			: __( 'The first message was not accepted.', 'ordercanon' );

		$next = __( 'The order stays Pending / On hold. Fix the cause and use Resend.', 'ordercanon' );
		if ( OrderCanon_API::is_retryable( $category ) && function_exists( 'as_schedule_single_action' ) ) {
			$limited = 'rate_limit' === $category;
			$tries   = (int) $order->get_meta( OrderCanon_Confirmation_Manager::META_TRIES, true ) + 1;
			$max     = $limited ? 5 : 3;
			$order->update_meta_data( OrderCanon_Confirmation_Manager::META_TRIES, $tries );
			if ( $tries < $max ) {
				$delay = $limited ? max( 60, OrderCanon_API::retry_after( $err ) ) : 300 * $tries;
				as_schedule_single_action( time() + $delay, OrderCanon_Scheduler::ACTION_SEND, array( (int) $order->get_id() ), 'ordercanon' );
				/* translators: 1: attempt, 2: seconds */
				$next = sprintf( __( 'Automatic retry %1$d scheduled in %2$ds; the order stays Pending / On hold.', 'ordercanon' ), $tries, $delay );
			} else {
				$next = __( 'Automatic retries exhausted. The order stays Pending / On hold; use Resend.', 'ordercanon' );
			}
		}
		/* translators: 1: stage note, 2: category, 3: message, 4: next step */
		$order->add_order_note( sprintf( __( 'OrderCanon: %1$s Cause: %2$s – %3$s. %4$s', 'ordercanon' ), $stage_note, $label, $err->get_error_message(), $next ) );
		$order->save();
		return $err;
	}

	/** Did any message of this order reach the customer's phone? */
	public static function any_delivered( $order ) {
		foreach ( OrderCanon_Confirmation_Manager::meta_array( $order, OrderCanon_Confirmation_Manager::META_MSGS ) as $m ) {
			if ( is_array( $m ) && isset( $m['status'] ) && in_array( $m['status'], array( 'delivered', 'read' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Scheduled check: if no delivery receipt arrived the outcome is UNKNOWN. We never guess
	 * "unreachable" from silence (receipts can be delayed, disabled, or never sent by Meta).
	 */
	public static function check_delivery( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'pending' !== OrderCanon_Confirmation_Manager::get_status( $order ) || self::any_delivered( $order ) ) {
			return;
		}
		$msgs = OrderCanon_Confirmation_Manager::meta_array( $order, OrderCanon_Confirmation_Manager::META_MSGS );
		foreach ( $msgs as $id => $m ) {
			if ( is_array( $m ) && in_array( $m['status'], array( 'accepted', 'sent' ), true ) ) {
				$msgs[ $id ]['unknown'] = time();
			}
		}
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_MSGS, $msgs );
		$order->add_order_note( __( "OrderCanon: no WhatsApp delivery receipt yet – delivery outcome unknown. The order stays Pending / On hold; check the customer manually if needed.", 'ordercanon' ) );
		$order->save();
	}

	public static function mark_unreachable( $order, $reason ) {
		if ( 'unreachable' === OrderCanon_Confirmation_Manager::get_status( $order ) ) {
			return;
		}
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_STATUS, 'unreachable' );
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_SENT, time() );
		OrderCanon_Scheduler::cancel_scheduled( $order->get_id(), array( OrderCanon_Scheduler::ACTION_CHECK, OrderCanon_Scheduler::ACTION_TIMEOUT, OrderCanon_Scheduler::ACTION_SEND ) );
		/* translators: %s: reason */
		$order->add_order_note( sprintf( __( "OrderCanon: couldn't reach customer on WhatsApp – %s. Please handle this order manually.", 'ordercanon' ), $reason ) );
		$order->save();
	}

	/** Someone else finished the order (cancelled/completed/refunded/failed): drop our pending tasks. */
	public static function on_wc_status_changed( $order_id, $from, $to ) {
		if ( in_array( $to, array( 'cancelled', 'completed', 'refunded', 'failed' ), true ) ) {
			OrderCanon_Scheduler::cancel_scheduled( $order_id );
		}
	}

	/** No answer in time: nothing changes except a flag + note. Never confirms, cancels or marks unreachable. */
	public static function on_timeout( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'pending' !== OrderCanon_Confirmation_Manager::get_status( $order ) || OrderCanon_Confirmation_Manager::is_closed( $order ) || $order->get_meta( OrderCanon_Confirmation_Manager::META_TIMEOUT, true ) ) {
			return;
		}
		$order->update_meta_data( OrderCanon_Confirmation_Manager::META_TIMEOUT, time() );
		$order->add_order_note( __( 'OrderCanon: no customer response within the confirmation timeout. The order stays Order Pending / On hold for manual review.', 'ordercanon' ) );
		$order->save();
	}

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
