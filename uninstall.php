<?php
/**
 * Uninstall. Booking/payment/audit data is removed only if "Delete data on uninstall" is on.
 *
 * @package QboGcalBooking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$qgb_settings = get_option( 'qgb_settings', array() );
wp_clear_scheduled_hook( 'qgb_run_jobs' );
delete_option( 'qgb_tokens_qbo' );
delete_option( 'qgb_tokens_google' );

if ( is_array( $qgb_settings ) && ! empty( $qgb_settings['delete_data_on_uninstall'] ) ) {
	define( 'QGB_PATH', plugin_dir_path( __FILE__ ) );
	require_once QGB_PATH . 'includes/class-autoloader.php';
	\QboGcalBooking\Autoloader::register();
	\QboGcalBooking\Schema::drop();
	foreach ( array( 'qgb_settings', 'qgb_db_version', 'qgb_gcal_state', 'qgb_periodic', 'qgb_qbo_cdc_since', 'qgb_qbo_last_reconcile', 'qgb_qbo_last_webhook', 'qgb_gcal_last_push', 'qgb_last_tick', 'qgb_qbo_invoice_link_status', 'qgb_gcal_push_unavailable', 'qgb_qbo_reauth_required', 'qgb_google_reauth_required' ) as $qgb_option ) {
		delete_option( $qgb_option );
	}
}
