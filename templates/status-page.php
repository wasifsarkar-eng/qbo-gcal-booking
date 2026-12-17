<?php
/**
 * Booking status page (customer). Polls the server; never treats a checkout return as payment.
 *
 * @package QboGcalBooking
 * @var array $status
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="qgb-booking qgb-status" data-qgb-status data-state="<?php echo esc_attr( $status['status'] ); ?>">
	<h3><?php echo esc_html( sprintf( __( 'Booking %s', 'qbo-gcal-booking' ), $status['reference'] ) ); ?></h3>
	<p class="qgb-status-msg" data-msg><?php echo esc_html( $status['message'] ); ?></p>
	<table class="qgb-table">
		<tr><th><?php esc_html_e( 'Service', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $status['service'] ); ?></td></tr>
		<tr><th><?php esc_html_e( 'When', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $status['when'] ); ?></td></tr>
		<tr><th><?php esc_html_e( 'Payment', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $status['payment_option'] ); ?></td></tr>
		<tr><th><?php esc_html_e( 'Total', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $status['total'] ); ?></td></tr>
		<tr><th><?php esc_html_e( 'Paid', 'qbo-gcal-booking' ); ?></th><td data-paid><?php echo esc_html( $status['paid'] ); ?></td></tr>
		<tr><th><?php echo esc_html( $status['balance_onsite'] ? __( 'Due on-site', 'qbo-gcal-booking' ) : __( 'Balance', 'qbo-gcal-booking' ) ); ?></th><td data-balance><?php echo esc_html( $status['balance'] ); ?></td></tr>
	</table>
	<div data-checkout <?php echo $status['checkout_url'] ? '' : 'hidden'; ?>>
		<p><a class="qgb-btn" data-checkout-link target="_blank" rel="noopener" href="<?php echo esc_url( (string) $status['checkout_url'] ); ?>"><?php echo esc_html( sprintf( __( 'Pay %s securely with QuickBooks', 'qbo-gcal-booking' ), $status['due_now'] ) ); ?></a></p>
		<p class="qgb-muted"><?php esc_html_e( 'Payment opens in a new tab. Keep this page open — it confirms automatically once QuickBooks verifies your payment.', 'qbo-gcal-booking' ); ?></p>
	</div>
	<p class="qgb-muted" data-preparing <?php echo ( 'pending_payment' === $status['status'] && ! $status['checkout_url'] ) ? '' : 'hidden'; ?>><?php esc_html_e( 'Preparing your secure invoice…', 'qbo-gcal-booking' ); ?></p>
</div>
