<?php
/**
 * Dashboard tab.
 *
 * @package OrderCanon
 * @var string $tab
 */

defined( 'ABSPATH' ) || exit;

$states   = OrderCanon_Confirmation_Manager::statuses();
$no_reply = OrderCanon_Admin_Dashboard::count( 'pending', true );
$checks   = OrderCanon_Admin_Dashboard::checklist();
$all_ok   = ! in_array( false, array_map( 'boolval', wp_list_pluck( $checks, 0 ) ), true );
?>
<h2 class="screen-reader-text"><?php esc_html_e( 'Dashboard', 'ordercanon' ); ?></h2>

<div class="ordercanon-counters">
	<?php foreach ( array( 'confirmed', 'pending', 'declined', 'unreachable' ) as $state ) : ?>
		<a class="ordercanon-counter ordercanon-counter-<?php echo esc_attr( $state ); ?>" href="<?php echo esc_url( OrderCanon_Orders_Table::list_url( $state ) ); ?>">
			<span class="ordercanon-counter-number"><?php echo esc_html( number_format_i18n( OrderCanon_Admin_Dashboard::count( $state ) ) ); ?></span>
			<?php echo OrderCanon_Orders_Table::badge( $state ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in badge(). ?>
		</a>
	<?php endforeach; ?>
</div>
<?php if ( $no_reply ) : ?>
	<p>
		<?php
		printf(
			/* translators: 1: link open, 2: count, 3: link close */
			esc_html__( '%1$s%2$d pending order(s) have had no response%3$s within the confirmation timeout.', 'ordercanon' ),
			'<a href="' . esc_url( OrderCanon_Orders_Table::list_url( 'overdue' ) ) . '">',
			(int) $no_reply,
			'</a>'
		);
		?>
	</p>
<?php endif; ?>

<?php if ( ! $all_ok ) : ?>
	<div class="ordercanon-card">
		<h2><?php esc_html_e( 'Setup checklist', 'ordercanon' ); ?></h2>
		<ul class="ordercanon-checklist">
			<?php foreach ( $checks as $c ) : ?>
				<li class="<?php echo $c[0] ? 'ordercanon-ok' : 'ordercanon-fail'; ?>">
					<?php echo $c[0] ? '✔' : '✖'; ?> <?php echo esc_html( $c[1] ); ?>
					<?php if ( ! $c[0] ) : ?><span class="description"> – <?php echo esc_html( $c[2] ); ?></span><?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<p><a class="button button-primary" href="<?php echo esc_url( OrderCanon_Admin_Settings::page_url( 'settings' ) ); ?>"><?php esc_html_e( 'Open settings', 'ordercanon' ); ?></a></p>
	</div>
<?php endif; ?>

<div class="ordercanon-card">
	<h2><?php echo esc_html( $states['unreachable'] ); ?></h2>
	<?php $orders = OrderCanon_Admin_Dashboard::unreachable_orders( 10 ); ?>
	<?php if ( ! $orders ) : ?>
		<p><?php esc_html_e( 'Nothing needs your attention.', 'ordercanon' ); ?></p>
	<?php else : ?>
		<p class="description"><?php esc_html_e( 'These customers could not be reached on WhatsApp. They stay On hold until you decide.', 'ordercanon' ); ?></p>
		<table class="widefat striped ordercanon-table">
			<thead><tr><th><?php esc_html_e( 'Order', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Customer', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Total', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Actions', 'ordercanon' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $orders as $order ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></td>
					<td><?php echo esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ); ?> <span class="description"><?php echo esc_html( $order->get_billing_phone() ); ?></span></td>
					<td><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></td>
					<td>
						<?php echo OrderCanon_Admin_Actions::action_link( $order->get_id(), 'confirm', __( 'Confirm Order', 'ordercanon' ), 'button button-small button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<?php echo OrderCanon_Admin_Actions::action_link( $order->get_id(), 'decline', __( 'Decline Order', 'ordercanon' ), 'button button-small' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
