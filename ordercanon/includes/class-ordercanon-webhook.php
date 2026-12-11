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
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo preg_replace( '/[^A-Za-z0-9_\-]/', '', $challenge ); // phpcs:ignore WordPress.Security.EscapeOutput
			exit;
		}
		return new WP_REST_Response( 'Forbidden', 403 );
	}

	/** POST: events from Meta. */
	public static function receive( WP_REST_Request $request ) {
		$secret = (string) OrderCanon_Settings::get( 'app_secret' );
		$raw    = $request->get_body();
		$sig    = (string) $request->get_header( 'x_hub_signature_256' );

		if ( '' === $secret || 0 !== strpos( $sig, 'sha256=' ) || ! hash_equals( 'sha256=' . hash_hmac( 'sha256', $raw, $secret ), $sig ) ) {
			OrderCanon_API::log( 'Webhook rejected: bad or missing signature.', 'error' );
			return new WP_REST_Response( 'Invalid signature', 403 );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || empty( $data['entry'] ) ) {
			return new WP_REST_Response( 'ok', 200 );
		}
		OrderCanon_API::log( 'Webhook: ' . $raw );

		$pid = (string) OrderCanon_Settings::get( 'phone_number_id' );
		foreach ( (array) $data['entry'] as $entry ) {
			foreach ( (array) ( isset( $entry['changes'] ) ? $entry['changes'] : array() ) as $change ) {
				$value = isset( $change['value'] ) ? $change['value'] : array();
				if ( isset( $value['metadata']['phone_number_id'] ) && (string) $value['metadata']['phone_number_id'] !== $pid ) {
					continue;
				}
				foreach ( (array) ( isset( $value['messages'] ) ? $value['messages'] : array() ) as $msg ) {
					self::handle_message( $msg );
				}
				foreach ( (array) ( isset( $value['statuses'] ) ? $value['statuses'] : array() ) as $st ) {
					self::handle_delivery_status( $st );
				}
			}
		}
		return new WP_REST_Response( 'ok', 200 ); // Always 200 so Meta does not retry.
	}

	protected static function handle_message( $msg ) {
		$payload = '';
		if ( isset( $msg['button']['payload'] ) ) {
			$payload = $msg['button']['payload'];
		} elseif ( isset( $msg['interactive']['button_reply']['id'] ) ) {
			$payload = $msg['interactive']['button_reply']['id'];
		}
		$parsed = OrderCanon_Order::parse_payload( $payload );
		if ( ! $parsed ) {
			return;
		}
		list( $action, $order_id ) = $parsed;

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$from = isset( $msg['from'] ) ? $msg['from'] : '';
		if ( ! OrderCanon_Order::phones_match( $from, OrderCanon_Order::order_phone( $order ) ) ) {
			OrderCanon_API::log( sprintf( 'Reply for order %d ignored: sender does not match order phone.', $order_id ), 'error' );
			return;
		}

		$current = OrderCanon_Order::get_status( $order );
		if ( 'pending' !== $current && 'failed' !== $current ) {
			self::reply( $order, $from, 'reply_already' );
			return;
		}

		$status = 'confirm' === $action ? 'confirmed' : 'cancelled';
		OrderCanon_Order::set_status( $order, $status, __( 'customer via WhatsApp', 'ordercanon' ) );
		self::reply( $order, $from, 'confirmed' === $status ? 'reply_confirmed' : 'reply_cancelled' );
	}

	protected static function handle_delivery_status( $st ) {
		if ( empty( $st['id'] ) || empty( $st['status'] ) || 'failed' !== $st['status'] ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => OrderCanon_Order::META_WAMID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => sanitize_text_field( $st['id'] ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		if ( empty( $orders ) || 'pending' !== OrderCanon_Order::get_status( $orders[0] ) ) {
			return;
		}
		$err = isset( $st['errors'][0]['title'] ) ? sanitize_text_field( $st['errors'][0]['title'] ) : __( 'delivery failed', 'ordercanon' );
		$orders[0]->update_meta_data( OrderCanon_Order::META_STATUS, 'failed' );
		/* translators: %s: error */
		$orders[0]->add_order_note( sprintf( __( 'OrderCanon: WhatsApp delivery failed – %s', 'ordercanon' ), $err ) );
		$orders[0]->save();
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
