<?php
/**
 * Admin actions: send/resend, manual confirm/decline of unreachable orders (nonce + capability + state checks).
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

class OrderCanon_Admin_Actions {

	const CAP = 'edit_shop_orders';

	public static function init() {
		add_action( 'admin_post_ordercanon_action', array( __CLASS__, 'handle_single' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	public static function action_link( $order_id, $do, $label, $class = '' ) {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'ordercanon_action',
					'order_id' => (int) $order_id,
					'do'       => $do,
				),
				admin_url( 'admin-post.php' )
			),
			'ordercanon_' . $do . '_' . $order_id
		);
		$confirm = '';
		if ( in_array( $do, array( 'confirm', 'decline' ), true ) ) {
			$msg     = 'confirm' === $do ? __( 'Confirm this order?', 'ordercanon' ) : __( 'Decline and cancel this order?', 'ordercanon' );
			$confirm = ' onclick="return confirm(\'' . esc_js( $msg ) . '\');"';
		}
		return '<a' . ( $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . ' href="' . esc_url( $url ) . '"' . $confirm . '>' . esc_html( $label ) . '</a>';
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 0 !== strpos( $action, 'ordercanon_' ) ) {
			return $redirect;
		}
		if ( ! current_user_can( self::CAP ) ) {
			return $redirect;
		}
		$do   = 'send' === substr( $action, strlen( 'ordercanon_' ) ) ? 'send' : '';
		if ( ! $do ) {
			return $redirect;
		}
		$ok   = 0;
		$fail = 0;
		foreach ( (array) $ids as $id ) {
			$r = self::apply( absint( $id ), $do );
			if ( true === $r ) {
				$ok++;
			} else {
				$fail++;
			}
		}
		/* translators: 1: success count, 2: failure count */
		$msg = sprintf( __( 'OrderCanon: %1$d order(s) updated, %2$d failed.', 'ordercanon' ), $ok, $fail );
		return add_query_arg(
			array(
				'oc_msg'  => rawurlencode( $msg ),
				'oc_type' => $fail ? 'warning' : 'success',
			),
			$redirect
		);
	}

	/**
	 * Shared executor. Validates the order and its current confirmation state server-side, so a
	 * crafted request cannot confirm/decline an order that is not "Couldn't Reach on WhatsApp".
	 *
	 * @return true|WP_Error
	 */
	public static function apply( $order_id, $do ) {
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'ordercanon_order', __( 'Order not found.', 'ordercanon' ) );
		}
		$state = OrderCanon_Confirmation_Manager::get_status( $order );

		switch ( $do ) {
			case 'send':
				if ( ! in_array( $state, array( '', 'pending', 'unreachable' ), true ) ) {
					return new WP_Error( 'ordercanon_final', __( 'This order already has a final decision.', 'ordercanon' ) );
				}
				return OrderCanon_Order_Handler::send_request( $order_id, true );
			case 'confirm':
			case 'decline':
				if ( 'unreachable' !== $state ) {
					return new WP_Error( 'ordercanon_state', __( 'Manual confirm/decline is only available for orders marked "Couldn\'t Reach on WhatsApp".', 'ordercanon' ) );
				}
				return OrderCanon_Confirmation_Manager::decide(
					$order_id,
					'confirm' === $do ? 'confirmed' : 'declined',
					'admin',
					array( 'unreachable' ),
					wp_get_current_user()->user_login
				);
		}
		return new WP_Error( 'ordercanon_action', __( 'Invalid action.', 'ordercanon' ) );
	}

	public static function handle_single() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$do       = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

		if ( ! in_array( $do, array( 'send', 'confirm', 'decline' ), true ) ) {
			wp_die( esc_html__( 'Invalid action.', 'ordercanon' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'ordercanon_' . $do . '_' . $order_id );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'ordercanon' ), '', array( 'response' => 403 ) );
		}

		$r = self::apply( $order_id, $do );
		if ( is_wp_error( $r ) ) {
			$msg  = $r->get_error_message();
			$type = 'error';
		} else {
			$msg  = __( 'OrderCanon: done.', 'ordercanon' );
			$type = 'success';
		}

		$back = wp_get_referer();
		if ( ! $back ) {
			$back = admin_url( 'admin.php?page=wc-orders' );
		}
		wp_safe_redirect( add_query_arg( array( 'oc_msg' => rawurlencode( $msg ), 'oc_type' => $type ), remove_query_arg( array( 'oc_msg', 'oc_type' ), $back ) ) );
		exit;
	}

	public static function notices() {
		if ( empty( $_GET['oc_msg'] ) || ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$type = isset( $_GET['oc_type'] ) ? sanitize_key( wp_unslash( $_GET['oc_type'] ) ) : 'info'; // phpcs:ignore WordPress.Security.NonceVerification
		$type = in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info';
		$msg  = sanitize_text_field( rawurldecode( wp_unslash( $_GET['oc_msg'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
	}
}
