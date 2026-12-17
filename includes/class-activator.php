<?php
/**
 * Activation.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Activator {
	/**
	 * Activate.
	 *
	 * @return void
	 */
	public static function activate(): void {
		Schema::install();

		foreach ( array( 'administrator', 'editor' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->add_cap( Plugin::CAP );
			}
		}

		$settings = get_option( Settings::OPTION_KEY, array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( empty( $settings['booking_page_id'] ) || ! get_post( (int) $settings['booking_page_id'] ) ) {
			$settings['booking_page_id'] = wp_insert_post(
				array(
					'post_title'   => __( 'Book an Appointment', 'qbo-gcal-booking' ),
					'post_content' => '<!-- wp:shortcode -->[qgb_booking_form]<!-- /wp:shortcode -->',
					'post_status'  => 'publish',
					'post_type'    => 'page',
				)
			);
		}
		if ( empty( $settings['payment_page_id'] ) || ! get_post( (int) $settings['payment_page_id'] ) ) {
			$settings['payment_page_id'] = wp_insert_post(
				array(
					'post_title'   => __( 'Booking Payment', 'qbo-gcal-booking' ),
					'post_content' => '<!-- wp:shortcode -->[qgb_booking_payment]<!-- /wp:shortcode -->',
					'post_status'  => 'publish',
					'post_type'    => 'page',
				)
			);
		}
		update_option( Settings::OPTION_KEY, $settings, false );
		Settings::flush();

		if ( ! wp_next_scheduled( Jobs::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'qgb_minute', Jobs::CRON_HOOK );
		}
	}
}
