<?php
/**
 * Settings tab: Settings API form + diagnostics.
 *
 * @package OrderCanon
 */

defined( 'ABSPATH' ) || exit;

$status = OrderCanon_Logger::get_api_status();
$test   = get_option( OrderCanon_Logger::OPT_TEST, array() );
$fmt    = static function ( $ts ) {
	return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts ) );
};
?>
<form method="post" action="options.php" class="ordercanon-settings-form">
	<?php
	settings_fields( OrderCanon_Admin_Settings::GROUP );
	do_settings_sections( OrderCanon_Admin_Settings::PAGE );
	submit_button();
	?>
</form>

<hr>
<h2 id="ordercanon-diagnostics"><?php esc_html_e( 'Diagnostics', 'ordercanon' ); ?></h2>

<table class="form-table" role="presentation">
	<tr>
		<th scope="row"><?php esc_html_e( 'Webhook endpoint', 'ordercanon' ); ?></th>
		<td>
			<input type="text" id="oc_webhook_url" class="large-text code" readonly value="<?php echo esc_attr( OrderCanon_Settings::webhook_url() ); ?>">
			<button type="button" class="button" id="oc_copy_webhook"><?php esc_html_e( 'Copy', 'ordercanon' ); ?></button>
			<p class="description"><?php esc_html_e( 'Paste this as the Callback URL in Meta (WhatsApp → Configuration → Webhook), use your Verification Token above, and subscribe to the "messages" field. Your site must be reachable over HTTPS.', 'ordercanon' ); ?></p>
		</td>
	</tr>
	<tr>
		<th scope="row"><?php esc_html_e( 'API connection status', 'ordercanon' ); ?></th>
		<td>
			<?php if ( empty( $status['time'] ) ) : ?>
				<span class="ordercanon-neutral"><?php esc_html_e( 'No API call yet. Use "Test connection".', 'ordercanon' ); ?></span>
			<?php else : ?>
				<span class="<?php echo ! empty( $status['ok'] ) ? 'ordercanon-ok' : 'ordercanon-fail'; ?>">
					<?php echo ! empty( $status['ok'] ) ? '✔ ' . esc_html__( 'Last API call succeeded', 'ordercanon' ) : '✖ ' . esc_html__( 'Last API call failed', 'ordercanon' ); ?>
				</span>
				<span class="description">(<?php echo $fmt( $status['time'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>)<?php echo ! empty( $status['message'] ) ? ' – ' . esc_html( $status['message'] ) : ''; ?></span>
			<?php endif; ?>
		</td>
	</tr>
	<tr>
		<th scope="row"><?php esc_html_e( 'Connection test', 'ordercanon' ); ?></th>
		<td>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ordercanon_test_connection">
				<?php wp_nonce_field( 'ordercanon_test_connection' ); ?>
				<?php submit_button( __( 'Test connection', 'ordercanon' ), 'secondary', 'submit', false ); ?>
				<span class="description"><?php esc_html_e( 'Save your settings first. Checks credentials, number, template approval and the app secret. Sends no message.', 'ordercanon' ); ?></span>
			</form>
			<?php if ( ! empty( $test['lines'] ) ) : ?>
				<ul class="ordercanon-test">
					<?php foreach ( $test['lines'] as $line ) : ?>
						<li class="<?php echo $line['ok'] ? 'ordercanon-ok' : 'ordercanon-fail'; ?>"><?php echo $line['ok'] ? '✔' : '✖'; ?> <?php echo esc_html( $line['text'] ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p class="description"><?php echo esc_html__( 'Last tested:', 'ordercanon' ) . ' ' . $fmt( $test['time'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
			<?php endif; ?>
		</td>
	</tr>
	<tr>
		<th scope="row"><?php esc_html_e( 'Recent API errors', 'ordercanon' ); ?></th>
		<td>
			<?php $errors = OrderCanon_Logger::get_errors(); ?>
			<?php if ( ! $errors ) : ?>
				<span class="description"><?php esc_html_e( 'None recorded.', 'ordercanon' ); ?></span>
			<?php else : ?>
				<table class="widefat striped ordercanon-table">
					<thead><tr><th><?php esc_html_e( 'When', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Cause', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Message', 'ordercanon' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $errors as $e ) : ?>
						<tr><td><?php echo $fmt( $e['time'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td><td><?php echo esc_html( OrderCanon_API::category_label( $e['category'] ) ); ?></td><td><?php echo esc_html( $e['message'] ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</td>
	</tr>
	<tr>
		<th scope="row"><?php esc_html_e( 'Recent webhook events', 'ordercanon' ); ?></th>
		<td>
			<?php $events = OrderCanon_Logger::get_events(); ?>
			<?php if ( ! $events ) : ?>
				<span class="description"><?php esc_html_e( 'No events received yet. After you configure the webhook in Meta, delivery receipts and customer replies appear here.', 'ordercanon' ); ?></span>
			<?php else : ?>
				<table class="widefat striped ordercanon-table">
					<thead><tr><th><?php esc_html_e( 'When', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Event', 'ordercanon' ); ?></th><th><?php esc_html_e( 'Result', 'ordercanon' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $events as $e ) : ?>
						<tr><td><?php echo $fmt( $e['time'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td><td><?php echo esc_html( $e['summary'] ); ?></td><td><?php echo esc_html( $e['outcome'] ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( $errors || $events ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px">
					<input type="hidden" name="action" value="ordercanon_clear_logs">
					<?php wp_nonce_field( 'ordercanon_clear_logs' ); ?>
					<?php submit_button( __( 'Clear', 'ordercanon' ), 'link-delete', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</td>
	</tr>
</table>
