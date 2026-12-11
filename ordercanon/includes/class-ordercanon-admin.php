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
		$links = array();
		if ( 'confirmed' !== $status ) {
			$links[] = self::action_link( $order->get_id(), 'confirm', __( 'Confirm', 'ordercanon' ) );
		}
		if ( 'declined' !== $status ) {
			$links[] = self::action_link( $order->get_id(), 'decline', __( 'Decline', 'ordercanon' ) );
		}
		$links[] = self::action_link( $order->get_id(), 'send', $status ? __( 'Resend', 'ordercanon' ) : __( 'Send', 'ordercanon' ) );
		echo '<div class="ordercanon-actions">' . implode( ' | ', $links ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- links escaped.
	}

	public static function action_link( $order_id, $do, $label ) {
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
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/* ----------------------------------------------------------------- Filter */

	protected static function dropdown() {
		$current = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<select name="oc_status"><option value="">' . esc_html__( 'All confirmation states', 'ordercanon' ) . '</option>';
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
		$actions['ordercanon_confirm'] = __( 'WhatsApp: mark as confirmed', 'ordercanon' );
		$actions['ordercanon_decline']  = __( 'WhatsApp: mark as declined', 'ordercanon' );
		return $actions;
	}

	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 0 !== strpos( $action, 'ordercanon_' ) ) {
			return $redirect;
		}
		if ( ! current_user_can( self::CAP ) ) {
			return $redirect;
		}
		$do   = substr( $action, strlen( 'ordercanon_' ) );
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

	/** Shared executor. Returns true or WP_Error/false. */
	protected static function apply( $order_id, $do ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order instanceof WC_Order ) {
			return false;
		}
		$user = wp_get_current_user();
		/* translators: %s: user login */
		$src = sprintf( __( 'admin: %s', 'ordercanon' ), $user->user_login );

		switch ( $do ) {
			case 'send':
				return OrderCanon_Order::send_request( $order_id, true );
			case 'confirm':
				return OrderCanon_Order::set_status( $order, 'confirmed', $src );
			case 'decline':
				return OrderCanon_Order::set_status( $order, 'declined', $src );
			case 'reset':
				return OrderCanon_Order::set_status( $order, '', $src );
		}
		return false;
	}

	public static function handle_single() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$do       = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

		if ( ! in_array( $do, array( 'send', 'confirm', 'decline', 'reset' ), true ) ) {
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
		} elseif ( $r ) {
			$msg  = __( 'OrderCanon: done.', 'ordercanon' );
			$type = 'success';
		} else {
			$msg  = __( 'OrderCanon: action failed.', 'ordercanon' );
			$type = 'error';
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
		if ( current_user_can( self::CAP ) ) {
			$id = $order->get_id();
			echo '<p class="ordercanon-actions">';
			echo self::action_link( $id, 'send', $status ? __( 'Resend request', 'ordercanon' ) : __( 'Send request', 'ordercanon' ) ) . ' | '; // phpcs:ignore WordPress.Security.EscapeOutput
			echo self::action_link( $id, 'confirm', __( 'Mark confirmed', 'ordercanon' ) ) . ' | '; // phpcs:ignore WordPress.Security.EscapeOutput
			echo self::action_link( $id, 'decline', __( 'Mark declined', 'ordercanon' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			if ( $status ) {
				echo ' | ' . self::action_link( $id, 'reset', __( 'Reset', 'ordercanon' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</p>';
		}
	}
}
