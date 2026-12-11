<?php
/**
 * WooCommerce Orders screen integration (HPOS and legacy): column, filter, bulk + row actions, meta box.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

class OrderCanon_Admin {

	const CAP = 'edit_shop_orders';

	public static function init() {
		// Column.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'hpos_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'legacy_column' ), 10, 2 );

		// Filter dropdown + query.
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'filter_dropdown' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'legacy_filter_dropdown' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'hpos_filter_query' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'legacy_filter_query' ) );

		// Bulk actions.
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk' ), 10, 3 );

		// Single actions + meta box.
		add_action( 'admin_post_ordercanon_action', array( __CLASS__, 'handle_single' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );

		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function assets() {
		wp_enqueue_style( 'ordercanon-admin', ORDERCANON_URL . 'assets/admin.css', array(), ORDERCANON_VERSION );
	}

	/* ----------------------------------------------------------------- Column */

	public static function add_column( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new['ordercanon'] = esc_html__( 'WhatsApp', 'ordercanon' );
			}
		}
		if ( ! isset( $new['ordercanon'] ) ) {
			$new['ordercanon'] = esc_html__( 'WhatsApp', 'ordercanon' );
		}
		return $new;
	}

	public static function hpos_column( $column, $order ) {
		if ( 'ordercanon' === $column ) {
			self::render_cell( $order );
		}
	}

	public static function legacy_column( $column, $post_id ) {
		if ( 'ordercanon' === $column ) {
			self::render_cell( wc_get_order( $post_id ) );
		}
	}

	protected static function badge( $status ) {
		$labels = OrderCanon_Order::statuses();
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : __( 'No request sent', 'ordercanon' );
		$class  = $status ? $status : 'none';
		return '<span class="ordercanon-badge ordercanon-' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	protected static function render_cell( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$status = OrderCanon_Order::get_status( $order );
		echo self::badge( $status ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge().
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( 'pending' === $status && $order->get_meta( OrderCanon_Order::META_TIMEOUT, true ) ) {
			echo '<div class="ordercanon-note">' . esc_html__( 'No response yet', 'ordercanon' ) . '</div>';
		}
		$id    = $order->get_id();
		$links = array();
		if ( 'unreachable' === $status ) { // Manual decision is only offered for orders we couldn't reach.
			$links[] = self::action_link( $id, 'confirm', __( 'Confirm Order', 'ordercanon' ) );
			$links[] = self::action_link( $id, 'decline', __( 'Decline Order', 'ordercanon' ) );
		}
		if ( in_array( $status, array( '', 'pending', 'unreachable' ), true ) ) {
			$links[] = self::action_link( $id, 'send', $status ? __( 'Resend', 'ordercanon' ) : __( 'Send', 'ordercanon' ) );
		}
		if ( $links ) {
			echo '<div class="ordercanon-actions">' . implode( ' | ', $links ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- links escaped.
		}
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

	/* ----------------------------------------------------------------- Filter */

	protected static function dropdown() {
		$current = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<select name="oc_status"><option value="">' . esc_html__( 'All confirmation states', 'ordercanon' ) . '</option>';
		echo '<option value="overdue"' . selected( $current, 'overdue', false ) . '>' . esc_html__( 'Order Pending – no response', 'ordercanon' ) . '</option>';
		echo '<option value="none"' . selected( $current, 'none', false ) . '>' . esc_html__( 'No request sent', 'ordercanon' ) . '</option>';
		foreach ( OrderCanon_Order::statuses() as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( $current, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	public static function filter_dropdown() {
		self::dropdown();
	}

	public static function legacy_filter_dropdown( $post_type ) {
		if ( 'shop_order' === $post_type ) {
			self::dropdown();
		}
	}

	protected static function meta_query_for( $value ) {
		if ( 'none' === $value ) {
			return array( 'key' => OrderCanon_Order::META_STATUS, 'compare' => 'NOT EXISTS' );
		}
		if ( 'overdue' === $value ) {
			return array(
				'relation' => 'AND',
				array( 'key' => OrderCanon_Order::META_STATUS, 'value' => 'pending' ),
				array( 'key' => OrderCanon_Order::META_TIMEOUT, 'compare' => 'EXISTS' ),
			);
		}
		if ( isset( OrderCanon_Order::statuses()[ $value ] ) ) {
			return array( 'key' => OrderCanon_Order::META_STATUS, 'value' => $value );
		}
		return null;
	}

	public static function hpos_filter_query( $args ) {
		$value = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$mq    = self::meta_query_for( $value );
		if ( $mq ) {
			$args['meta_query']   = isset( $args['meta_query'] ) ? $args['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery
			$args['meta_query'][] = $mq;
		}
		return $args;
	}

	public static function legacy_filter_query( $query ) {
		global $pagenow;
		if ( ! is_admin() || ! $query->is_main_query() || 'edit.php' !== $pagenow || 'shop_order' !== $query->get( 'post_type' ) ) {
			return;
		}
		$value = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$mq    = self::meta_query_for( $value );
		if ( $mq ) {
			$existing   = (array) $query->get( 'meta_query' );
			$existing[] = $mq;
			$query->set( 'meta_query', $existing );
		}
	}

	/* ------------------------------------------------------------ Bulk actions */

	public static function bulk_actions( $actions ) {
		$actions['ordercanon_send']    = __( 'WhatsApp: (re)send confirmation request', 'ordercanon' );
		return $actions;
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

	/* ---------------------------------------------------------- Single actions */

	/**
	 * Shared executor. Validates the order and its current confirmation state server-side, so a
	 * crafted request cannot confirm/decline an order that is not "Couldn't Reach on WhatsApp".
	 *
	 * @return true|WP_Error
	 */
	protected static function apply( $order_id, $do ) {
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'ordercanon_order', __( 'Order not found.', 'ordercanon' ) );
		}
		$state = OrderCanon_Order::get_status( $order );

		switch ( $do ) {
			case 'send':
				if ( ! in_array( $state, array( '', 'pending', 'unreachable' ), true ) ) {
					return new WP_Error( 'ordercanon_final', __( 'This order already has a final decision.', 'ordercanon' ) );
				}
				return OrderCanon_Order::send_request( $order_id, true );
			case 'confirm':
			case 'decline':
				if ( 'unreachable' !== $state ) {
					return new WP_Error( 'ordercanon_state', __( 'Manual confirm/decline is only available for orders marked "Couldn\'t Reach on WhatsApp".', 'ordercanon' ) );
				}
				return OrderCanon_Order::decide(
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

	/* ---------------------------------------------------------------- Meta box */

	public static function add_meta_box() {
		$screen = ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() )
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';
		add_meta_box( 'ordercanon_box', __( 'WhatsApp confirmation', 'ordercanon' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'high' );
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$status = OrderCanon_Order::get_status( $order );
		$sent   = (int) $order->get_meta( OrderCanon_Order::META_SENT, true );
		$ans    = (int) $order->get_meta( OrderCanon_Order::META_ANSWER, true );
		$phone  = OrderCanon_Order::order_phone( $order );

		echo '<p>' . self::badge( $status ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p class="description">' . esc_html( $phone ? '+' . $phone : __( 'No valid phone number.', 'ordercanon' ) ) . '</p>';
		if ( $sent ) {
			/* translators: %s: date */
			echo '<p class="description">' . esc_html( sprintf( __( 'Sent: %s', 'ordercanon' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $sent ) ) ) . '</p>';
		}
		if ( $ans ) {
			/* translators: %s: date */
			echo '<p class="description">' . esc_html( sprintf( __( 'Answered: %s', 'ordercanon' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ans ) ) ) . '</p>';
		}
		$msgs = (array) $order->get_meta( OrderCanon_Order::META_MSGS, true );
		foreach ( $msgs as $m ) {
			if ( ! is_array( $m ) || empty( $m['type'] ) ) {
				continue;
			}
			$line = ( 'confirm' === $m['type'] ? __( 'Confirmation request', 'ordercanon' ) : __( 'Order details', 'ordercanon' ) ) . ': ' . $m['status'] . ( ! empty( $m['unknown'] ) && in_array( $m['status'], array( 'accepted', 'sent' ), true ) ? ' (' . __( 'no receipt yet – outcome unknown', 'ordercanon' ) . ')' : '' );
			echo '<p class="description">' . esc_html( $line . ( ! empty( $m['error'] ) ? ' – ' . $m['error'] : '' ) ) . '</p>';
		}
		$src = (string) $order->get_meta( OrderCanon_Order::META_SOURCE, true );
		if ( $src ) {
			$actor = (string) $order->get_meta( OrderCanon_Order::META_ACTOR, true );
			/* translators: %s: source */
			echo '<p class="description">' . esc_html( sprintf( __( 'Decided by: %s', 'ordercanon' ), 'admin' === $src ? 'Admin' . ( $actor ? ' (' . $actor . ')' : '' ) : 'WhatsApp' ) ) . '</p>';
		}
		if ( 'pending' === $status && $order->get_meta( OrderCanon_Order::META_TIMEOUT, true ) ) {
			echo '<p class="description">' . esc_html__( 'No response within the confirmation timeout.', 'ordercanon' ) . '</p>';
		}
		if ( current_user_can( self::CAP ) ) {
			$id = $order->get_id();
			echo '<p class="ordercanon-buttons">';
			if ( 'unreachable' === $status ) {
				echo self::action_link( $id, 'confirm', __( 'Confirm Order', 'ordercanon' ), 'button button-primary' ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput
				echo self::action_link( $id, 'decline', __( 'Decline Order', 'ordercanon' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</p>';
			if ( in_array( $status, array( '', 'pending', 'unreachable' ), true ) ) {
				echo '<p class="ordercanon-actions">' . self::action_link( $id, 'send', $status ? __( 'Resend WhatsApp request', 'ordercanon' ) : __( 'Send WhatsApp request', 'ordercanon' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
	}
}
