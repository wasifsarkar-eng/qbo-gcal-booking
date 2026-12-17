<?php
/**
 * Balance payment page.
 *
 * @package QboGcalBooking
 * @var array  $view
 * @var string $pay  Token.
 */

defined( 'ABSPATH' ) || exit;

$qgb_booking = $view['booking'] ?? null;
?>
<div class="qgb-booking qgb-balance">
	<?php if ( 'error' === $view['state'] ) : ?>
		<div class="qgb-notice qgb-error"><?php echo esc_html( $view['message'] ); ?></div>
	<?php elseif ( 'paid' === $view['state'] ) : ?>
		<div class="qgb-notice qgb-success">
			<strong><?php esc_html_e( 'Paid in full — thank you!', 'qbo-gcal-booking' ); ?></strong>
			<p><?php echo esc_html( sprintf( __( 'Booking %1$s for %2$s on %3$s has no balance remaining.', 'qbo-gcal-booking' ), $qgb_booking['public_ref'], $view['service']['name'] ?? '', $view['when'] ) ); ?></p>
		</div>
	<?php else : ?>
		<h3><?php esc_html_e( 'Pay your remaining balance', 'qbo-gcal-booking' ); ?></h3>
		<table class="qgb-table">
			<tr><th><?php esc_html_e( 'Booking', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $qgb_booking['public_ref'] ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Service', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $view['service']['name'] ?? '' ); ?></td></tr>
			<tr><th><?php esc_html_e( 'When', 'qbo-gcal-booking' ); ?></th><td><?php echo esc_html( $view['when'] ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Balance due', 'qbo-gcal-booking' ); ?></th><td><strong><?php echo esc_html( \QboGcalBooking\Money::format( $view['balance'], $qgb_booking['currency'] ) ); ?></strong></td></tr>
		</table>

		<?php if ( 'hosted' === $view['mode'] ) : ?>
			<p><a class="qgb-btn" href="<?php echo esc_url( add_query_arg( array( 'qgb_pay' => $pay, 'go' => 1 ) ) ); ?>"><?php esc_html_e( 'Pay securely with QuickBooks', 'qbo-gcal-booking' ); ?></a></p>
		<?php elseif ( 'strict' === $view['mode'] ) : ?>
			<form class="qgb-card-form" data-card-form autocomplete="on">
				<?php /* Card inputs intentionally have no name attributes: they are tokenized in the browser by Intuit and never posted to this site. */ ?>
				<label><?php esc_html_e( 'Name on card', 'qbo-gcal-booking' ); ?><input type="text" data-card="name" autocomplete="cc-name" required></label>
				<label><?php esc_html_e( 'Card number', 'qbo-gcal-booking' ); ?><input type="text" inputmode="numeric" data-card="number" autocomplete="cc-number" required></label>
				<div class="qgb-row">
					<label><?php esc_html_e( 'Exp. month', 'qbo-gcal-booking' ); ?><input type="text" inputmode="numeric" maxlength="2" data-card="expMonth" autocomplete="cc-exp-month" required></label>
					<label><?php esc_html_e( 'Exp. year', 'qbo-gcal-booking' ); ?><input type="text" inputmode="numeric" maxlength="4" data-card="expYear" autocomplete="cc-exp-year" required></label>
					<label><?php esc_html_e( 'CVC', 'qbo-gcal-booking' ); ?><input type="text" inputmode="numeric" maxlength="4" data-card="cvc" autocomplete="cc-csc" required></label>
					<label><?php esc_html_e( 'ZIP', 'qbo-gcal-booking' ); ?><input type="text" data-card="postalCode" autocomplete="postal-code" required></label>
				</div>
				<button type="submit" class="qgb-btn"><?php echo esc_html( sprintf( __( 'Pay %s', 'qbo-gcal-booking' ), \QboGcalBooking\Money::format( $view['balance'], $qgb_booking['currency'] ) ) ); ?></button>
				<div class="qgb-alert" role="alert" hidden></div>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'This balance is payable on-site. Please contact us if you have questions.', 'qbo-gcal-booking' ); ?></p>
		<?php endif; ?>
		<p class="qgb-muted"><?php echo esc_html( sprintf( __( 'This link expires on %s.', 'qbo-gcal-booking' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $view['expires_at'] . ' UTC' ), \QboGcalBooking\Settings::timezone() ) ) ); ?></p>
	<?php endif; ?>
</div>
