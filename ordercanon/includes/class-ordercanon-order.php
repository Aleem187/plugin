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
	const ACTION_CHECK = 'ordercanon_check_delivery';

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
	const ACTION_TIMEOUT = 'ordercanon_confirmation_timeout';

	public static function init() {
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_checkout' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'handle_new_order' ), 20, 1 );
		add_action( self::ACTION_SEND, array( __CLASS__, 'send_request' ), 10, 1 );
		add_action( self::ACTION_CHECK, array( __CLASS__, 'check_delivery' ), 10, 1 );
		add_action( self::ACTION_TIMEOUT, array( __CLASS__, 'on_timeout' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_wc_status_changed' ), 10, 3 );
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

	/** True for orders OrderCanon should manage (payment method + not already handled elsewhere). */
	public static function is_eligible( $order ) {
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return false;
		}
		$methods = (array) OrderCanon_Settings::get( 'payment_methods' );
		if ( ! in_array( $order->get_payment_method(), $methods, true ) ) {
			return false;
		}
		// Leave orders alone that another workflow already moved on (completed, paid online, failed...).
		return $order->has_status( array( 'pending', 'processing', 'on-hold' ) );
	}

	/** New storefront order: hold it, mark Pending, then schedule the two WhatsApp messages (once). */
	public static function handle_new_order( $order ) {
		if ( ! OrderCanon_Settings::is_enabled() || ! self::is_eligible( $order ) || $order->get_meta( self::META_INIT, true ) ) {
			return;
		}
		// Mark as processed first so repeated checkout events do nothing.
		$order->update_meta_data( self::META_INIT, time() );
		$order->update_meta_data( self::META_STATUS, 'pending' );
		$order->save();

		if ( ! $order->has_status( 'on-hold' ) ) {
			$order->update_status( 'on-hold', __( 'OrderCanon: awaiting WhatsApp confirmation.', 'ordercanon' ) );
		}
		$order->add_order_note( __( 'OrderCanon: confirmation state set to Order Pending; WhatsApp messages scheduled.', 'ordercanon' ) );
		self::queue( $order->get_id() );
	}

	public static function queue( $order_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION_SEND, array( (int) $order_id ), 'ordercanon', true );
		} else {
			self::send_request( $order_id );
		}
	}

	/* ------------------------------------------------------ Message variables */

	/** Plain-text money using store currency + WooCommerce formatting. */
	protected static function money( $amount, $order ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** Available variable tokens for the template mapping settings. */
	public static function tokens() {
		return array( 'first_name', 'last_name', 'store_name', 'order_number', 'items', 'subtotal', 'shipping', 'discount', 'total', 'totals', 'address', 'payment_method', 'order_date' );
	}

	public static function token_value( $token, $order ) {
		switch ( $token ) {
			case 'first_name':
				return $order->get_billing_first_name() ? $order->get_billing_first_name() : __( 'there', 'ordercanon' );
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

	/* ----------------------------------------------------------------- Sending */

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
		if ( ! $force && $order->get_meta( self::META_SENT, true ) ) {
			return true; // Already delivered once.
		}
		if ( ! OrderCanon_Settings::is_enabled() ) {
			$err = new WP_Error( 'ordercanon_disabled', __( 'OrderCanon is not enabled or not fully configured.', 'ordercanon' ) );
			$order->add_order_note( 'OrderCanon: ' . $err->get_error_message() );
			return $err;
		}
		$lock = 'send_' . $order->get_id();
		if ( ! self::acquire_lock( $lock, 60 ) ) {
			return true; // Another request is already sending this order.
		}
		$result = self::do_send( $order, $force );
		self::release_lock( $lock );
		return $result;
	}

	protected static function do_send( $order, $force ) {
		$to = self::order_phone( $order );
		if ( ! $to ) {
			self::mark_unreachable( $order, __( 'no valid phone number on the order', 'ordercanon' ) );
			return new WP_Error( 'ordercanon_phone', __( 'No valid phone number on the order.', 'ordercanon' ) );
		}

		if ( $force ) {
			$order->delete_meta_data( self::META_DETAILS );
			$order->delete_meta_data( self::META_TRIES );
			$order->delete_meta_data( self::META_WAMID );
			$order->delete_meta_data( self::META_MSGS );
			$order->delete_meta_data( self::META_TIMEOUT );
		}

		// Message 1: order details (skipped if an earlier attempt already delivered it).
		if ( ! $order->get_meta( self::META_DETAILS, true ) ) {
			$res1 = OrderCanon_API::send_template(
				$to,
				OrderCanon_Settings::get( 'details_template' ),
				self::build_vars( $order, OrderCanon_Settings::get( 'details_vars' ) )
			);
			if ( is_wp_error( $res1 ) ) {
				return self::handle_send_error( $order, $res1, 'details' );
			}
			$order->update_meta_data( self::META_DETAILS, time() );
			self::record_message( $order, $res1['id'], 'details' );
			$order->save();
		}

		// Message 2: confirmation question. A fresh random token binds the buttons to THIS request;
		// re-sending (or finalising) invalidates buttons from earlier requests.
		$token = wp_generate_password( 20, false, false );
		$order->update_meta_data( self::META_TOKEN, $token );
		$order->update_meta_data( self::META_EXPIRES, time() + max( 1, (int) OrderCanon_Settings::get( 'button_validity_days' ) ) * DAY_IN_SECONDS );
		$res2 = OrderCanon_API::send_template(
			$to,
			OrderCanon_Settings::get( 'confirm_template' ),
			self::build_vars( $order, OrderCanon_Settings::get( 'confirm_vars' ) ),
			array( self::build_payload( 'confirm', $order->get_id(), $token ), self::build_payload( 'decline', $order->get_id(), $token ) )
		);
		if ( is_wp_error( $res2 ) ) {
			return self::handle_send_error( $order, $res2, 'confirm' );
		}
		self::record_message( $order, $res2['id'], 'confirm' );
		$order->update_meta_data( self::META_STATUS, 'pending' );
		$order->update_meta_data( self::META_SENT, time() );
		$order->delete_meta_data( self::META_ANSWER );
		$order->add_order_note( __( 'OrderCanon: order details and confirmation request accepted by WhatsApp (delivery not yet confirmed).', 'ordercanon' ) );
		$order->save();
		self::cancel_scheduled( $order->get_id(), array( self::ACTION_CHECK, self::ACTION_TIMEOUT ) );
		self::schedule( time() + (int) apply_filters( 'ordercanon_delivery_check_delay', 2 * HOUR_IN_SECONDS ), self::ACTION_CHECK, $order->get_id() );
		self::schedule( time() + OrderCanon_Settings::timeout_seconds(), self::ACTION_TIMEOUT, $order->get_id() );
		return true;
	}

	/* ------------------------------------------------- Message ID / delivery tracking */

	/** Remember an API-accepted message. HTTP 200 only means "accepted"; webhooks report real delivery. */
	public static function record_message( $order, $wamid, $type ) {
		$order->add_meta_data( self::META_WAMID, $wamid ); // Searchable index for status webhooks.
		$msgs          = (array) $order->get_meta( self::META_MSGS, true );
		$msgs[ $wamid ] = array( 'type' => $type, 'status' => 'accepted', 'time' => time() );
		$order->update_meta_data( self::META_MSGS, $msgs );
		$order->save();
	}

	public static function delivery_rank( $status ) {
		$ranks = array( 'accepted' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 9 );
		return isset( $ranks[ $status ] ) ? $ranks[ $status ] : -1;
	}

	/** Apply a webhook delivery status without ever moving a message backwards. Returns true if it changed. */
	public static function update_delivery( $order, $wamid, $status, $error = '' ) {
		$msgs = (array) $order->get_meta( self::META_MSGS, true );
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
		$order->update_meta_data( self::META_MSGS, $msgs );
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
			$tries   = (int) $order->get_meta( self::META_TRIES, true ) + 1;
			$max     = $limited ? 5 : 3;
			$order->update_meta_data( self::META_TRIES, $tries );
			if ( $tries < $max ) {
				$delay = $limited ? max( 60, OrderCanon_API::retry_after( $err ) ) : 300 * $tries;
				as_schedule_single_action( time() + $delay, self::ACTION_SEND, array( (int) $order->get_id() ), 'ordercanon' );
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
		foreach ( (array) $order->get_meta( self::META_MSGS, true ) as $m ) {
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
		if ( ! $order instanceof WC_Order || 'pending' !== self::get_status( $order ) || self::any_delivered( $order ) ) {
			return;
		}
		$msgs = (array) $order->get_meta( self::META_MSGS, true );
		foreach ( $msgs as $id => $m ) {
			if ( is_array( $m ) && in_array( $m['status'], array( 'accepted', 'sent' ), true ) ) {
				$msgs[ $id ]['unknown'] = time();
			}
		}
		$order->update_meta_data( self::META_MSGS, $msgs );
		$order->add_order_note( __( "OrderCanon: no WhatsApp delivery receipt yet – delivery outcome unknown. The order stays Pending / On hold; check the customer manually if needed.", 'ordercanon' ) );
		$order->save();
	}

	public static function mark_unreachable( $order, $reason ) {
		if ( 'unreachable' === self::get_status( $order ) ) {
			return;
		}
		$order->update_meta_data( self::META_STATUS, 'unreachable' );
		$order->update_meta_data( self::META_SENT, time() );
		self::cancel_scheduled( $order->get_id(), array( self::ACTION_CHECK, self::ACTION_TIMEOUT, self::ACTION_SEND ) );
		/* translators: %s: reason */
		$order->add_order_note( sprintf( __( "OrderCanon: couldn't reach customer on WhatsApp – %s. Please handle this order manually.", 'ordercanon' ), $reason ) );
		$order->save();
	}

	/* ------------------------------------------------------------- Locks / scheduling */

	/** Atomic lock: add_option() fails if the option row already exists (unique option_name). */
	public static function acquire_lock( $key, $ttl = 60 ) {
		$name = 'ordercanon_lock_' . md5( $key );
		if ( add_option( $name, time() + $ttl, '', 'no' ) ) {
			return true;
		}
		if ( (int) get_option( $name ) < time() ) { // Stale lock from a crashed request.
			delete_option( $name );
			return (bool) add_option( $name, time() + $ttl, '', 'no' );
		}
		return false;
	}

	public static function release_lock( $key ) {
		delete_option( 'ordercanon_lock_' . md5( $key ) );
	}

	/** Schedule via Action Scheduler when available, else WP-Cron. */
	protected static function schedule( $when, $hook, $order_id ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, $hook, array( (int) $order_id ), 'ordercanon' );
		} else {
			wp_schedule_single_event( $when, $hook, array( (int) $order_id ) );
		}
	}

	/** Remove pending scheduled tasks for an order (all OrderCanon hooks unless a list is given). */
	public static function cancel_scheduled( $order_id, $hooks = null ) {
		$hooks = $hooks ? $hooks : array( self::ACTION_SEND, self::ACTION_CHECK, self::ACTION_TIMEOUT );
		foreach ( $hooks as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array( (int) $order_id ), 'ordercanon' );
			}
			wp_clear_scheduled_hook( $hook, array( (int) $order_id ) );
		}
	}

	/** Someone else finished the order (cancelled/completed/refunded/failed): drop our pending tasks. */
	public static function on_wc_status_changed( $order_id, $from, $to ) {
		if ( in_array( $to, array( 'cancelled', 'completed', 'refunded', 'failed' ), true ) ) {
			self::cancel_scheduled( $order_id );
		}
	}

	/** No answer in time: nothing changes except a flag + note. Never confirms, cancels or marks unreachable. */
	public static function on_timeout( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'pending' !== self::get_status( $order ) || $order->get_meta( self::META_TIMEOUT, true ) ) {
			return;
		}
		$order->update_meta_data( self::META_TIMEOUT, time() );
		$order->add_order_note( __( 'OrderCanon: no customer response within the confirmation timeout. The order stays Order Pending / On hold for manual review.', 'ordercanon' ) );
		$order->save();
	}

	/* --------------------------------------------------------- Decisions */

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
		if ( ! self::acquire_lock( $lock, 30 ) ) {
			return new WP_Error( 'ordercanon_busy', __( 'Order is being updated, try again.', 'ordercanon' ) );
		}
		$result = self::decide_locked( (int) $order_id, $decision, $source, $allowed, $actor, $event_id );
		self::release_lock( $lock );
		return $result;
	}

	protected static function decide_locked( $order_id, $decision, $source, array $allowed, $actor, $event_id ) {
		$order = wc_get_order( $order_id ); // Fresh read inside the lock.
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'ordercanon_invalid', __( 'Order not found.', 'ordercanon' ) );
		}
		if ( $event_id ) {
			$events = (array) $order->get_meta( self::META_EVENTS, true );
			if ( in_array( $event_id, $events, true ) ) {
				return new WP_Error( 'ordercanon_duplicate', 'duplicate' );
			}
			$events[] = $event_id;
			$order->update_meta_data( self::META_EVENTS, array_slice( $events, -30 ) );
			$order->save();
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
		self::cancel_scheduled( $order_id );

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

	/* ------------------------------------------------------ Payload signing */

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
		if ( ! self::phones_match( $from, self::order_phone( $order ) ) ) {
			return 'sender does not match the order phone';
		}
		if ( $context_id ) { // The reply must quote one of OUR confirmation messages for this order.
			$msgs = (array) $order->get_meta( self::META_MSGS, true );
			if ( ! isset( $msgs[ $context_id ] ) || 'confirm' !== $msgs[ $context_id ]['type'] ) {
				return 'reply does not reference this order\'s confirmation message';
			}
		}
		return true;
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
