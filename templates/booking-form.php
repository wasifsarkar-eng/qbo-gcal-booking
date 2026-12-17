<?php
/**
 * Booking form markup. Override: yourtheme/qbo-gcal-booking/booking-form.php.
 *
 * @package QboGcalBooking
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="qgb-booking" data-qgb-booking>
	<ol class="qgb-steps" aria-label="<?php esc_attr_e( 'Booking steps', 'qbo-gcal-booking' ); ?>">
		<li data-step-label="1" class="is-active"><?php esc_html_e( 'Service', 'qbo-gcal-booking' ); ?></li>
		<li data-step-label="2"><?php esc_html_e( 'Date & time', 'qbo-gcal-booking' ); ?></li>
		<li data-step-label="3"><?php esc_html_e( 'Your details', 'qbo-gcal-booking' ); ?></li>
		<li data-step-label="4"><?php esc_html_e( 'Payment', 'qbo-gcal-booking' ); ?></li>
	</ol>

	<div class="qgb-alert" role="alert" hidden></div>

	<section class="qgb-step" data-step="1">
		<h3><?php esc_html_e( 'Choose a service', 'qbo-gcal-booking' ); ?></h3>
		<div class="qgb-services" data-services><p class="qgb-muted"><?php esc_html_e( 'Loading…', 'qbo-gcal-booking' ); ?></p></div>
	</section>

	<section class="qgb-step" data-step="2" hidden>
		<h3><?php esc_html_e( 'Choose a date and time', 'qbo-gcal-booking' ); ?></h3>
		<p class="qgb-muted" data-tz-note></p>
		<div class="qgb-calendar">
			<div class="qgb-cal-head">
				<button type="button" class="qgb-link" data-cal-prev aria-label="<?php esc_attr_e( 'Previous month', 'qbo-gcal-booking' ); ?>">‹</button>
				<strong data-cal-title></strong>
				<button type="button" class="qgb-link" data-cal-next aria-label="<?php esc_attr_e( 'Next month', 'qbo-gcal-booking' ); ?>">›</button>
			</div>
			<div class="qgb-cal-grid" data-cal-grid></div>
		</div>
		<div class="qgb-slots" data-slots></div>
		<div class="qgb-nav"><button type="button" class="qgb-btn qgb-btn-secondary" data-back><?php esc_html_e( 'Back', 'qbo-gcal-booking' ); ?></button></div>
	</section>

	<section class="qgb-step" data-step="3" hidden>
		<h3><?php esc_html_e( 'Your details', 'qbo-gcal-booking' ); ?></h3>
		<form data-details novalidate>
			<label><?php esc_html_e( 'Full name', 'qbo-gcal-booking' ); ?> *<input type="text" name="name" required autocomplete="name"></label>
			<label><?php esc_html_e( 'Email', 'qbo-gcal-booking' ); ?> *<input type="email" name="email" required autocomplete="email"></label>
			<label><?php esc_html_e( 'Phone', 'qbo-gcal-booking' ); ?><input type="tel" name="phone" autocomplete="tel"></label>
			<label><?php esc_html_e( 'Notes', 'qbo-gcal-booking' ); ?><textarea name="notes" rows="3"></textarea></label>
			<label class="qgb-hp" aria-hidden="true">Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
			<div class="qgb-nav">
				<button type="button" class="qgb-btn qgb-btn-secondary" data-back><?php esc_html_e( 'Back', 'qbo-gcal-booking' ); ?></button>
				<button type="submit" class="qgb-btn"><?php esc_html_e( 'Continue', 'qbo-gcal-booking' ); ?></button>
			</div>
		</form>
	</section>

	<section class="qgb-step" data-step="4" hidden>
		<h3><?php esc_html_e( 'How would you like to pay?', 'qbo-gcal-booking' ); ?></h3>
		<div class="qgb-summary" data-summary></div>
		<fieldset class="qgb-options" data-options></fieldset>
		<div class="qgb-quote" data-quote aria-live="polite"></div>
		<div class="qgb-nav">
			<button type="button" class="qgb-btn qgb-btn-secondary" data-back><?php esc_html_e( 'Back', 'qbo-gcal-booking' ); ?></button>
			<button type="button" class="qgb-btn" data-submit disabled><?php esc_html_e( 'Confirm booking', 'qbo-gcal-booking' ); ?></button>
		</div>
	</section>

	<section class="qgb-step" data-step="5" hidden>
		<div data-done></div>
	</section>
</div>
