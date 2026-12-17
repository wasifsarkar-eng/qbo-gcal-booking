<?php
/**
 * Plugin Name: Booking Sync for QuickBooks & Google Calendar
 * Plugin URI: https://example.com/
 * Description: Appointment booking with deposits, QuickBooks Online invoices & payments as the source of truth, and two-way Google Calendar sync.
 * Version: 1.0.0
 * Author: Muhammad Wasif
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Text Domain: qbo-gcal-booking
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'QGB_VERSION', '1.0.0' );
define( 'QGB_DB_VERSION', '1.0.0' );
define( 'QGB_FILE', __FILE__ );
define( 'QGB_PATH', plugin_dir_path( __FILE__ ) );
define( 'QGB_URL', plugin_dir_url( __FILE__ ) );

require_once QGB_PATH . 'includes/class-autoloader.php';
\QboGcalBooking\Autoloader::register();

register_activation_hook( __FILE__, array( '\QboGcalBooking\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\QboGcalBooking\Deactivator', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\QboGcalBooking\Plugin::instance()->init();
	}
);
