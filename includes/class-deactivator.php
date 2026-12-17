<?php
/**
 * Deactivation. Data is kept; see uninstall.php.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Deactivator {
	/**
	 * Deactivate.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Jobs::CRON_HOOK );
	}
}
