<?php
/**
 * WP-CLI: `wp qgb tick`, `wp qgb jobs`, `wp qgb reconcile`.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

use QboGcalBooking\Google\Calendar_Sync;

defined( 'ABSPATH' ) || exit;

class Cli {
	/**
	 * Run the minutely tick (expire holds, schedule reconciliation, run jobs). Use from system cron.
	 *
	 * @return void
	 */
	public function tick(): void {
		Plugin::tick();
		\WP_CLI::success( 'Tick complete.' );
	}

	/**
	 * Run due jobs.
	 *
	 * ## OPTIONS
	 * [--limit=<n>]
	 * : Max jobs. Default 50.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc.
	 * @return void
	 */
	public function jobs( array $args, array $assoc ): void {
		$n = Jobs::run( (int) ( $assoc['limit'] ?? 50 ), 300 );
		\WP_CLI::success( "Processed $n job(s)." );
	}

	/**
	 * Reconcile QuickBooks and Google now.
	 *
	 * @return void
	 */
	public function reconcile(): void {
		Plugin::reconcile_qbo();
		( new Calendar_Sync() )->sync_all();
		( new Calendar_Sync() )->renew_channels();
		\WP_CLI::success( 'Reconciled.' );
	}
}
