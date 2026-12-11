<?php
/**
 * Confirmation states, finalised decisions and signed button payloads.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Confirmation_Manager {
	const META_STATUS = '_ordercanon_status';
	const META_SENT   = '_ordercanon_sent_at';
	const META_WAMID  = '_ordercanon_wamid';
	const META_ANSWER = '_ordercanon_answered_at';
	const META_QUEUED = '_ordercanon_queued_at';
	const META_INIT   = '_ordercanon_initialised';
	const META_DETAILS = '_ordercanon_details_sent';
	const META_TRIES  = '_ordercanon_attempts';
	const META_MSGS   = '_ordercanon_messages';
	const META_TOKEN  = '_ordercanon_token';       // Per-request secret bound to the buttons.
	const META_EXPIRES = '_ordercanon_expires_at'; // After this the buttons no longer work.
	const META_SOURCE = '_ordercanon_source';      // whatsapp | admin
	const META_ACTOR  = '_ordercanon_actor';
	const META_EVENTS = '_ordercanon_events';      // Processed inbound message IDs (de-duplication).
	const META_TIMEOUT = '_ordercanon_timed_out_at';

	/** Array-valued order meta; WooCommerce returns '' when the key is missing. */
	public static function meta_array( $order, $key ) {
		$v = $order->get_meta( $key, true );
		return is_array( $v ) ? $v : array();
	}

	/** Orders that are over: never change their confirmation state or message them. */
	public static function is_closed( $order ) {
		return $order->has_status( array( 'cancelled', 'refunded', 'failed', 'completed', 'trash' ) );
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

	/** Payment conditions that allow releasing an order to fulfilment. COD is released unpaid by design. */
	public static function payment_allows_release( $order ) {
		$ok = 'cod' === $order->get_payment_method() || (bool) $order->get_date_paid();
		return (bool) apply_filters( 'ordercanon_payment_allows_release', $ok, $order );
	}

	/**
	 * Finalise the confirmation decision (YES/NO from WhatsApp, or an administrator).
	 *
	 * Runs under a per-order lock on a freshly loaded order, so duplicate or racing webhooks cannot
	 * apply twice, and an already-final decision is never changed.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $decision   confirmed|declined.
	 * @param string $source     whatsapp|admin.
	 * @param array  $allowed    States the order may currently be in.
	 * @param string $actor      Admin login (for notes).
	 * @param string $event_id   Inbound WhatsApp message ID for de-duplication.
	 * @return true|WP_Error     Error codes: ordercanon_duplicate, ordercanon_final, ordercanon_invalid, ordercanon_busy.
	 */
	public static function decide( $order_id, $decision, $source, array $allowed, $actor = '', $event_id = '' ) {
		if ( ! in_array( $decision, array( 'confirmed', 'declined' ), true ) ) {
			return new WP_Error( 'ordercanon_invalid', __( 'Invalid decision.', 'ordercanon' ) );
		}
		$lock = 'decide_' . (int) $order_id;
		if ( ! OrderCanon_Scheduler::acquire_lock( $lock, 30 ) ) {
			return new WP_Error( 'ordercanon_busy', __( 'Order is being updated, try again.', 'ordercanon' ) );
		}
		$result = self::decide_locked( (int) $order_id, $decision, $source, $allowed, $actor, $event_id );
		OrderCanon_Scheduler::release_lock( $lock );
		return $result;
	}

	protected static function decide_locked( $order_id, $decision, $source, array $allowed, $actor, $event_id ) {
		$order = wc_get_order( $order_id ); // Fresh read inside the lock.
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'ordercanon_invalid', __( 'Order not found.', 'ordercanon' ) );
		}
		if ( $event_id ) {
			$events = OrderCanon_Confirmation_Manager::meta_array( $order, self::META_EVENTS );
			if ( in_array( $event_id, $events, true ) ) {
				return new WP_Error( 'ordercanon_duplicate', 'duplicate' );
			}
			$events[] = $event_id;
			$order->update_meta_data( self::META_EVENTS, array_slice( $events, -30 ) );
			$order->save();
		}
		if ( self::is_closed( $order ) ) { // Cancelled / refunded / completed / failed / trashed orders are never re-decided.
			return new WP_Error( 'ordercanon_final', __( 'This order is already closed.', 'ordercanon' ) );
		}
		$current = self::get_status( $order );
		if ( ! in_array( $current, $allowed, true ) ) {
			return new WP_Error( 'ordercanon_final', __( 'This order is not awaiting a confirmation decision.', 'ordercanon' ) );
		}

		$labels = self::statuses();
		$order->update_meta_data( self::META_STATUS, $decision );
		$order->update_meta_data( self::META_ANSWER, time() );
		$order->update_meta_data( self::META_SOURCE, $source );
		$order->update_meta_data( self::META_ACTOR, $actor );
		$order->delete_meta_data( self::META_TOKEN ); // Buttons become useless immediately.
		$order->add_order_note(
			sprintf(
				/* translators: 1: state label, 2: source */
				__( 'OrderCanon: %1$s via %2$s.', 'ordercanon' ),
				$labels[ $decision ],
				'admin' === $source ? sprintf( /* translators: %s: login */ __( 'Admin (%s)', 'ordercanon' ), $actor ) : 'WhatsApp'
			)
		);
		$order->save();
		OrderCanon_Scheduler::cancel_scheduled( $order_id );

		if ( 'confirmed' === $decision ) {
			self::apply_confirmed_status( $order );
		} else {
			self::apply_declined_status( $order );
		}
		return true;
	}

	/** Release to the configured status (default Processing) – never marks anything as paid. */
	protected static function apply_confirmed_status( $order ) {
		$target = OrderCanon_Settings::get( 'confirm_status' );
		if ( ! $target ) {
			return;
		}
		// Only act on orders still waiting for us; leave orders another workflow moved on alone.
		if ( ! $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			return;
		}
		if ( ! self::payment_allows_release( $order ) ) {
			$order->add_order_note( __( 'OrderCanon: order confirmed, but payment has not been received, so it stays On hold until payment conditions are met.', 'ordercanon' ) );
			return;
		}
		$order->update_status( $target, __( 'OrderCanon: order confirmed.', 'ordercanon' ) );
	}

	/** Cancel; WooCommerce restores stock on the Cancelled transition. */
	protected static function apply_declined_status( $order ) {
		if ( $order->has_status( array( 'on-hold', 'pending', 'processing' ) ) ) {
			$order->update_status( 'cancelled', __( 'OrderCanon: order declined.', 'ordercanon' ) );
		}
	}

	/** Button payload: oc2|action|order_id|token|signature (well under Meta's 256 char limit). */
	public static function build_payload( $action, $order_id, $token ) {
		return sprintf( 'oc2|%s|%d|%s|%s', $action, $order_id, $token, self::sign( $action, $order_id, $token ) );
	}

	protected static function sign( $action, $order_id, $token ) {
		return substr( hash_hmac( 'sha256', $action . '|' . $order_id . '|' . $token, wp_salt( 'auth' ) ), 0, 16 );
	}

	/** @return array|false array( action, order_id, token ) – structure and signature only. */
	public static function parse_payload( $payload ) {
		$parts = explode( '|', (string) $payload );
		if ( 5 !== count( $parts ) || 'oc2' !== $parts[0] || ! in_array( $parts[1], array( 'confirm', 'decline' ), true ) || ! ctype_alnum( $parts[3] ) ) {
			return false;
		}
		$order_id = absint( $parts[2] );
		if ( ! $order_id || ! hash_equals( self::sign( $parts[1], $order_id, $parts[3] ), $parts[4] ) ) {
			return false;
		}
		return array( $parts[1], $order_id, $parts[3] );
	}

	/**
	 * Authenticity check of a customer reply against the original request.
	 *
	 * @return true|string True when valid, otherwise a reason (for logs only; nothing is changed).
	 */
	public static function validate_response( $order, $token, $context_id, $from ) {
		$stored = (string) $order->get_meta( self::META_TOKEN, true );
		if ( '' === $stored || ! hash_equals( $stored, (string) $token ) ) {
			return 'token does not match the current confirmation request';
		}
		if ( (int) $order->get_meta( self::META_EXPIRES, true ) < time() ) {
			return 'confirmation request expired';
		}
		if ( ! OrderCanon_Order_Handler::phones_match( $from, OrderCanon_Order_Handler::order_phone( $order ) ) ) {
			return 'sender does not match the order phone';
		}
		if ( $context_id ) { // The reply must quote one of OUR confirmation messages for this order.
			$msgs = OrderCanon_Confirmation_Manager::meta_array( $order, self::META_MSGS );
			if ( ! isset( $msgs[ $context_id ] ) || 'confirm' !== $msgs[ $context_id ]['type'] ) {
				return 'reply does not reference this order\'s confirmation message';
			}
		}
		return true;
	}
}
