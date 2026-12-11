<?php
/**
 * WooCommerce Orders list + order screen integration (HPOS and legacy): badges, filter, bulk resend, meta box.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

class OrderCanon_Orders_Table {

	const CAP = 'edit_shop_orders';

	public static function init() {
		// Column.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'hpos_column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'legacy_column' ), 10, 2 );

		// Filter dropdown + query (HPOS and legacy).
		add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'filter_dropdown' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'legacy_filter_dropdown' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'hpos_filter_query' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'legacy_filter_query' ) );

		// Bulk resend.
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( 'OrderCanon_Admin_Actions', 'handle_bulk' ), 10, 3 );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( 'OrderCanon_Admin_Actions', 'handle_bulk' ), 10, 3 );

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
	}

	/** URL of the WooCommerce Orders list filtered to one confirmation state (HPOS or legacy). */
	public static function list_url( $state ) {
		$hpos = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
		$base = $hpos ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' );
		return add_query_arg( 'oc_status', $state, $base );
	}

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

	public static function badge( $status ) {
		$labels = OrderCanon_Confirmation_Manager::statuses();
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : __( 'No request sent', 'ordercanon' );
		$class  = $status ? $status : 'none';
		return '<span class="ordercanon-badge ordercanon-' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	protected static function render_cell( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$status = OrderCanon_Confirmation_Manager::get_status( $order );
		echo self::badge( $status ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge().
		if ( ! current_user_can( OrderCanon_Admin_Actions::CAP ) ) {
			return;
		}
		if ( 'pending' === $status && $order->get_meta( OrderCanon_Confirmation_Manager::META_TIMEOUT, true ) ) {
			echo '<div class="ordercanon-note">' . esc_html__( 'No response yet', 'ordercanon' ) . '</div>';
		}
		$id    = $order->get_id();
		$links = array();
		if ( 'unreachable' === $status ) { // Manual decision is only offered for orders we couldn't reach.
			$links[] = OrderCanon_Admin_Actions::action_link( $id, 'confirm', __( 'Confirm Order', 'ordercanon' ) );
			$links[] = OrderCanon_Admin_Actions::action_link( $id, 'decline', __( 'Decline Order', 'ordercanon' ) );
		}
		if ( in_array( $status, array( '', 'pending', 'unreachable' ), true ) ) {
			$links[] = OrderCanon_Admin_Actions::action_link( $id, 'send', $status ? __( 'Resend', 'ordercanon' ) : __( 'Send', 'ordercanon' ) );
		}
		if ( $links ) {
			echo '<div class="ordercanon-actions">' . implode( ' | ', $links ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- links escaped.
		}
	}

	protected static function dropdown() {
		$current = isset( $_GET['oc_status'] ) ? sanitize_key( wp_unslash( $_GET['oc_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<select name="oc_status"><option value="">' . esc_html__( 'All confirmation states', 'ordercanon' ) . '</option>';
		echo '<option value="overdue"' . selected( $current, 'overdue', false ) . '>' . esc_html__( 'Order Pending – no response', 'ordercanon' ) . '</option>';
		echo '<option value="none"' . selected( $current, 'none', false ) . '>' . esc_html__( 'No request sent', 'ordercanon' ) . '</option>';
		foreach ( OrderCanon_Confirmation_Manager::statuses() as $slug => $label ) {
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
			return array( 'key' => OrderCanon_Confirmation_Manager::META_STATUS, 'compare' => 'NOT EXISTS' );
		}
		if ( 'overdue' === $value ) {
			return array(
				'relation' => 'AND',
				array( 'key' => OrderCanon_Confirmation_Manager::META_STATUS, 'value' => 'pending' ),
				array( 'key' => OrderCanon_Confirmation_Manager::META_TIMEOUT, 'compare' => 'EXISTS' ),
			);
		}
		if ( isset( OrderCanon_Confirmation_Manager::statuses()[ $value ] ) ) {
			return array( 'key' => OrderCanon_Confirmation_Manager::META_STATUS, 'value' => $value );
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

	public static function bulk_actions( $actions ) {
		$actions['ordercanon_send']    = __( 'WhatsApp: (re)send confirmation request', 'ordercanon' );
		return $actions;
	}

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
		$status = OrderCanon_Confirmation_Manager::get_status( $order );
		$sent   = (int) $order->get_meta( OrderCanon_Confirmation_Manager::META_SENT, true );
		$ans    = (int) $order->get_meta( OrderCanon_Confirmation_Manager::META_ANSWER, true );
		$phone  = OrderCanon_Order_Handler::order_phone( $order );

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
		$msgs = OrderCanon_Confirmation_Manager::meta_array( $order, OrderCanon_Confirmation_Manager::META_MSGS );
		foreach ( $msgs as $m ) {
			if ( ! is_array( $m ) || empty( $m['type'] ) ) {
				continue;
			}
			$line = ( 'confirm' === $m['type'] ? __( 'Confirmation request', 'ordercanon' ) : __( 'Order details', 'ordercanon' ) ) . ': ' . $m['status'] . ( ! empty( $m['unknown'] ) && in_array( $m['status'], array( 'accepted', 'sent' ), true ) ? ' (' . __( 'no receipt yet – outcome unknown', 'ordercanon' ) . ')' : '' );
			echo '<p class="description">' . esc_html( $line . ( ! empty( $m['error'] ) ? ' – ' . $m['error'] : '' ) ) . '</p>';
		}
		$src = (string) $order->get_meta( OrderCanon_Confirmation_Manager::META_SOURCE, true );
		if ( $src ) {
			$actor = (string) $order->get_meta( OrderCanon_Confirmation_Manager::META_ACTOR, true );
			/* translators: %s: source */
			echo '<p class="description">' . esc_html( sprintf( __( 'Decided by: %s', 'ordercanon' ), 'admin' === $src ? 'Admin' . ( $actor ? ' (' . $actor . ')' : '' ) : 'WhatsApp' ) ) . '</p>';
		}
		if ( 'pending' === $status && $order->get_meta( OrderCanon_Confirmation_Manager::META_TIMEOUT, true ) ) {
			echo '<p class="description">' . esc_html__( 'No response within the confirmation timeout.', 'ordercanon' ) . '</p>';
		}
		if ( current_user_can( OrderCanon_Admin_Actions::CAP ) ) {
			$id = $order->get_id();
			echo '<p class="ordercanon-buttons">';
			if ( 'unreachable' === $status ) {
				echo OrderCanon_Admin_Actions::action_link( $id, 'confirm', __( 'Confirm Order', 'ordercanon' ), 'button button-primary' ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput
				echo OrderCanon_Admin_Actions::action_link( $id, 'decline', __( 'Decline Order', 'ordercanon' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</p>';
			if ( in_array( $status, array( '', 'pending', 'unreachable' ), true ) ) {
				echo '<p class="ordercanon-actions">' . OrderCanon_Admin_Actions::action_link( $id, 'send', $status ? __( 'Resend WhatsApp request', 'ordercanon' ) : __( 'Send WhatsApp request', 'ordercanon' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
	}
}
