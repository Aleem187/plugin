<?php
/**
 * Meta WhatsApp webhook: verification + inbound button replies + delivery failures.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Webhook {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'ordercanon/v1',
			'/webhook',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'verify' ),
					'permission_callback' => '__return_true', // Authenticated by verify token.
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'receive' ),
					'permission_callback' => '__return_true', // Authenticated by HMAC signature.
				),
			)
		);
	}

	/** GET: Meta subscription handshake. */
	public static function verify( WP_REST_Request $request ) {
		$mode      = (string) $request->get_param( 'hub.mode' );
		$token     = (string) $request->get_param( 'hub.verify_token' );
		$challenge = (string) $request->get_param( 'hub.challenge' );
		$expected  = (string) OrderCanon_Settings::get( 'verify_token' );

		if ( 'subscribe' === $mode && '' !== $expected && hash_equals( $expected, $token ) ) {
			return self::send_challenge( preg_replace( '/[^A-Za-z0-9_\-]/', '', $challenge ) );
		}
		return new WP_REST_Response( 'Forbidden', 403 );
	}

	/** Meta needs the bare challenge string (not JSON), so the REST response is bypassed. */
	protected static function send_challenge( $challenge ) {
		if ( ! apply_filters( 'ordercanon_exit_after_challenge', true ) ) { // Filter exists for the test-suite.
			return $challenge;
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo $challenge; // phpcs:ignore WordPress.Security.EscapeOutput -- restricted to [A-Za-z0-9_-].
		exit;
	}

	/** POST: events from Meta. */
	public static function receive( WP_REST_Request $request ) {
		$secret = (string) OrderCanon_Settings::get( 'app_secret' );
		$raw    = $request->get_body();
		$sig    = (string) $request->get_header( 'x_hub_signature_256' );

		if ( '' === $secret || 0 !== strpos( $sig, 'sha256=' ) || ! hash_equals( 'sha256=' . hash_hmac( 'sha256', $raw, $secret ), $sig ) ) {
			OrderCanon_Logger::log( 'Webhook rejected: bad or missing signature.', 'error' );
			OrderCanon_Logger::event( 'rejected', __( 'Webhook POST', 'ordercanon' ), __( 'Rejected: invalid or missing signature', 'ordercanon' ) );
			return new WP_REST_Response( 'Invalid signature', 403 );
		}

		if ( strlen( $raw ) > 1048576 ) {
			return new WP_REST_Response( 'Payload too large', 413 );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ( isset( $data['object'] ) && 'whatsapp_business_account' !== $data['object'] ) || empty( $data['entry'] ) || ! is_array( $data['entry'] ) ) {
			return new WP_REST_Response( 'Invalid payload', 400 );
		}
		OrderCanon_Logger::log( 'Webhook: ' . $raw );

		$pid = (string) OrderCanon_Settings::get( 'phone_number_id' );
		foreach ( $data['entry'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			foreach ( (array) ( isset( $entry['changes'] ) ? $entry['changes'] : array() ) as $change ) {
				$value = isset( $change['value'] ) && is_array( $change['value'] ) ? $change['value'] : array();
				if ( isset( $value['metadata']['phone_number_id'] ) && (string) $value['metadata']['phone_number_id'] !== $pid ) {
					continue;
				}
				foreach ( (array) ( isset( $value['messages'] ) ? $value['messages'] : array() ) as $msg ) {
					if ( is_array( $msg ) ) {
						self::handle_message( $msg );
					}
				}
				foreach ( (array) ( isset( $value['statuses'] ) ? $value['statuses'] : array() ) as $st ) {
					if ( is_array( $st ) ) {
						self::handle_delivery_status( $st );
					}
				}
			}
		}
		return new WP_REST_Response( 'ok', 200 ); // Always 200 so Meta does not retry.
	}

	/**
	 * Customer tapped YES / NO. Nothing is trusted from the payload alone: signature, per-request token,
	 * expiry, sender phone and quoted message are all checked before the order is touched.
	 */
	protected static function handle_message( $msg ) {
		$payload = '';
		if ( isset( $msg['button']['payload'] ) ) {          // Template quick-reply button.
			$payload = $msg['button']['payload'];
		} elseif ( isset( $msg['interactive']['button_reply']['id'] ) ) { // Interactive reply button.
			$payload = $msg['interactive']['button_reply']['id'];
		}
		$parsed = OrderCanon_Confirmation_Manager::parse_payload( $payload );
		if ( ! $parsed ) {
			if ( $payload ) {
				OrderCanon_Logger::event( 'reply', __( 'Button reply', 'ordercanon' ), __( 'Ignored: not an OrderCanon button or signature invalid', 'ordercanon' ) );
			}
			return; // Not one of ours / forged / altered.
		}
		list( $action, $order_id, $token ) = $parsed;

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$from    = isset( $msg['from'] ) ? sanitize_text_field( $msg['from'] ) : '';
		$context = isset( $msg['context']['id'] ) ? sanitize_text_field( $msg['context']['id'] ) : '';
		$event   = isset( $msg['id'] ) ? sanitize_text_field( $msg['id'] ) : '';

		$valid = OrderCanon_Confirmation_Manager::validate_response( $order, $token, $context, $from );
		if ( true !== $valid ) {
			OrderCanon_Logger::log( sprintf( 'Reply for order %d rejected: %s.', $order_id, $valid ), 'warning' );
			OrderCanon_Logger::event( 'reply', sprintf( /* translators: 1: YES/NO 2: order */ __( '%1$s reply for order #%2$d', 'ordercanon' ), 'confirm' === $action ? 'YES' : 'NO', $order_id ), __( 'Rejected: ', 'ordercanon' ) . $valid, $order_id );
			return;
		}

		$decision = 'confirm' === $action ? 'confirmed' : 'declined';
		$result   = OrderCanon_Confirmation_Manager::decide( $order_id, $decision, 'whatsapp', array( 'pending', 'unreachable' ), '', $event );
		$label = sprintf( /* translators: 1: YES/NO 2: order */ __( '%1$s reply for order #%2$d', 'ordercanon' ), 'confirm' === $action ? 'YES' : 'NO', $order_id );
		if ( is_wp_error( $result ) ) {
			OrderCanon_Logger::event( 'reply', $label, __( 'No change: ', 'ordercanon' ) . $result->get_error_message(), $order_id );
			if ( 'ordercanon_final' === $result->get_error_code() ) {
				self::reply( $order, $from, 'reply_already' ); // Decision already final; nothing changed.
			}
			return; // Duplicate webhook delivery or busy lock: stay silent.
		}
		OrderCanon_Logger::event( 'reply', $label, 'confirmed' === $decision ? __( 'Order Confirmed', 'ordercanon' ) : __( 'Order Declined', 'ordercanon' ), $order_id );
		self::reply( $order, $from, 'confirmed' === $decision ? 'reply_confirmed' : 'reply_declined' );
	}

	/** Delivery receipts: sent / delivered / read / failed for message IDs we recorded. */
	protected static function handle_delivery_status( $st ) {
		if ( empty( $st['id'] ) || empty( $st['status'] ) ) {
			return;
		}
		$wamid  = sanitize_text_field( $st['id'] );
		$status = sanitize_key( $st['status'] );
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => OrderCanon_Confirmation_Manager::META_WAMID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $wamid, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( empty( $orders ) || ! $orders[0] instanceof WC_Order ) {
			return;
		}
		$order = $orders[0];
		$err   = '';
		$code  = 0;
		if ( 'failed' === $status ) {
			$code = isset( $st['errors'][0]['code'] ) ? (int) $st['errors'][0]['code'] : 0;
			$err  = isset( $st['errors'][0]['title'] ) ? sanitize_text_field( $st['errors'][0]['title'] ) : __( 'delivery failed', 'ordercanon' );
		}
		$changed = OrderCanon_Order_Handler::update_delivery( $order, $wamid, $status, $err );
		OrderCanon_Logger::event( 'status', sprintf( /* translators: 1: order 2: status */ __( 'Order #%1$d message %2$s', 'ordercanon' ), $order->get_id(), $status ), $changed ? __( 'Recorded', 'ordercanon' ) : __( 'Ignored (duplicate or older)', 'ordercanon' ), $order->get_id() );

		// Webhooks can be redelivered: only act on the first time a status is applied.
		if ( $changed && 'failed' === $status ) {
			self::handle_failure( $order, $wamid, $code, $err );
		}
	}

	/**
	 * Asynchronous failure receipt. "Couldn't Reach on WhatsApp" only for recipient-attributable codes AND when
	 * no other message of the order was delivered (which would prove the recipient is reachable).
	 */
	protected static function handle_failure( $order, $wamid, $code, $err ) {
		if ( ! in_array( OrderCanon_Confirmation_Manager::get_status( $order ), array( 'pending' ), true ) ) {
			return;
		}
		$category = OrderCanon_API::classify_code( $code );
		$msgs     = OrderCanon_Confirmation_Manager::meta_array( $order, OrderCanon_Confirmation_Manager::META_MSGS );
		$type     = isset( $msgs[ $wamid ]['type'] ) ? $msgs[ $wamid ]['type'] : 'details';

		if ( 'recipient' === $category ) {
			if ( OrderCanon_Order_Handler::any_delivered( $order ) ) {
				$order->add_order_note( sprintf( /* translators: %s: error */ __( 'OrderCanon: a WhatsApp message failed (%s) but another one was delivered, so the customer is reachable. Order stays Pending / On hold.', 'ordercanon' ), $err ) );
				$order->save();
				return;
			}
			OrderCanon_Order_Handler::mark_unreachable( $order, $err );
			return;
		}

		$label = OrderCanon_API::category_label( $category );
		$next  = __( 'The order stays Pending / On hold.', 'ordercanon' );
		// Confirmation request failed asynchronously after the details were delivered: safe to resend only that message.
		$tries = (int) $order->get_meta( OrderCanon_Confirmation_Manager::META_TRIES, true );
		if ( 'confirm' === $type && ( OrderCanon_API::is_retryable( $category ) || 'other' === $category ) && $tries < 3 && function_exists( 'as_schedule_single_action' ) ) {
			$order->update_meta_data( OrderCanon_Confirmation_Manager::META_TRIES, $tries + 1 );
			$order->delete_meta_data( OrderCanon_Confirmation_Manager::META_SENT ); // Details flag stays, so only the confirmation is resent.
			as_schedule_single_action( time() + 300 * ( $tries + 1 ), OrderCanon_Scheduler::ACTION_SEND, array( (int) $order->get_id() ), 'ordercanon' );
			$next = __( 'The confirmation request will be re-sent automatically; the order stays Pending / On hold.', 'ordercanon' );
		} elseif ( 'details' === $type ) {
			$next = __( 'The order details were not delivered; the confirmation request may still reach the customer. The order stays Pending / On hold.', 'ordercanon' );
		}
		/* translators: 1: message type, 2: category, 3: error code, 4: error title, 5: next step */
		$order->add_order_note( sprintf( __( 'OrderCanon: delivery of the "%1$s" message failed. Cause: %2$s (code %3$d – %4$s). %5$s', 'ordercanon' ), $type, $label, $code, $err, $next ) );
		$order->save();
	}

	protected static function reply( $order, $to, $key ) {
		$tpl = trim( (string) OrderCanon_Settings::get( $key ) );
		if ( '' === $tpl ) {
			return;
		}
		$text = strtr(
			$tpl,
			array(
				'{order_number}'  => $order->get_order_number(),
				'{customer_name}' => $order->get_billing_first_name(),
			)
		);
		OrderCanon_API::send_text( $to, $text );
	}
}
