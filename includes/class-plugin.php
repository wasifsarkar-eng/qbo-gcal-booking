<?php
/**
 * Plugin bootstrap: hooks, job handlers and recurring maintenance.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

use QboGcalBooking\Admin\Admin;
use QboGcalBooking\Google\Calendar_Sync;
use QboGcalBooking\Quickbooks\Qbo_Client;
use QboGcalBooking\Quickbooks\Qbo_Invoices;
use QboGcalBooking\Quickbooks\Qbo_Sync;

defined( 'ABSPATH' ) || exit;

class Plugin {
	public const CAP = 'qgb_manage_bookings';

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Singleton.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Init.
	 *
	 * @return void
	 */
	public function init(): void {
		load_plugin_textdomain( 'qbo-gcal-booking', false, dirname( plugin_basename( QGB_FILE ) ) . '/languages' );

		if ( get_option( 'qgb_db_version' ) !== QGB_DB_VERSION ) {
			Schema::install();
		}

		self::register_jobs();
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( Jobs::CRON_HOOK, array( __CLASS__, 'tick' ) );
		if ( ! wp_next_scheduled( Jobs::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'qgb_minute', Jobs::CRON_HOOK );
		}

		( new Rest_Api() )->register();
		( new Frontend() )->register();
		if ( is_admin() ) {
			( new Admin() )->register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'qgb', Cli::class );
		}
	}

	/**
	 * Cron schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function cron_schedules( array $schedules ): array {
		$schedules['qgb_minute'] = array(
			'interval' => 60,
			'display'  => 'Every minute (Booking Sync)',
		);
		return $schedules;
	}

	/**
	 * Job handlers.
	 *
	 * @return void
	 */
	public static function register_jobs(): void {
		Jobs::register( 'qbo_entity', static fn( $p ) => ( new Qbo_Sync() )->process_entity( (string) $p['entity'], (string) $p['id'] ) );
		Jobs::register(
			'qbo_ensure_invoice',
			static function ( $p ) {
				$booking = Bookings::get( (int) $p['booking_id'] );
				if ( ! $booking || 'cancelled' === $booking['status'] ) {
					return;
				}
				$row = ( new Qbo_Invoices() )->ensure_invoice( (int) $p['booking_id'], (string) $p['kind'] );
				if ( $row['online_payable'] && empty( $row['invoice_link'] ) ) {
					( new Qbo_Invoices() )->refresh_link( (int) $row['id'] );
				}
				Qbo_Sync::recompute_booking( (int) $p['booking_id'] );
			}
		);
		Jobs::register( 'qbo_balance_invoice', static fn( $p ) => Booking_Manager::create_balance_invoice( (int) $p['booking_id'] ) );
		Jobs::register( 'qbo_void_unpaid', static fn( $p ) => Booking_Manager::void_unpaid( (int) $p['booking_id'] ) );
		Jobs::register(
			'qbo_apply_charge',
			static function ( $p ) {
				( new Qbo_Invoices() )->apply_charge( (int) $p['invoice_row_id'], (string) $p['charge_id'], (float) $p['amount'] );
				$row = Qbo_Invoices::row( (int) $p['invoice_row_id'] );
				Qbo_Sync::recompute_booking( (int) $row['booking_id'] );
			}
		);
		Jobs::register( 'qbo_reconcile', static fn() => self::reconcile_qbo() );
		Jobs::register( 'gcal_upsert', static fn( $p ) => ( new Calendar_Sync() )->upsert_booking_event( (int) $p['booking_id'] ) );
		Jobs::register( 'gcal_delete', static fn( $p ) => ( new Calendar_Sync() )->delete_booking_event( (int) $p['booking_id'] ) );
		Jobs::register( 'gcal_sync', static fn( $p ) => ( new Calendar_Sync() )->sync_calendar( (string) $p['calendar_id'] ) );
		Jobs::register( 'gcal_reconcile', static fn( $p ) => ( new Calendar_Sync() )->sync_all( ! empty( $p['full'] ) ) );
		Jobs::register( 'gcal_renew_channels', static fn() => ( new Calendar_Sync() )->renew_channels() );
	}

	/**
	 * Minutely tick: schedule periodic work, expire holds, run jobs.
	 *
	 * @return void
	 */
	public static function tick(): void {
		self::schedule_periodic();
		try {
			Booking_Manager::expire_holds();
		} catch ( \Throwable $e ) {
			Logger::error( 'jobs', 'Hold expiry failed: ' . $e->getMessage() );
		}
		Jobs::run();
		update_option( 'qgb_last_tick', Clock::mysql(), false );
	}

	/**
	 * Enqueue periodic reconciliation jobs when due.
	 *
	 * @return void
	 */
	public static function schedule_periodic(): void {
		$last = get_option( 'qgb_periodic', array() );
		$last = is_array( $last ) ? $last : array();
		$now  = Clock::now()->getTimestamp();
		$plan = array(
			'qbo_reconcile'       => array( 15 * MINUTE_IN_SECONDS, array() ),
			'gcal_reconcile'      => array( 15 * MINUTE_IN_SECONDS, array() ),
			'gcal_full'           => array( DAY_IN_SECONDS, array( 'full' => true ) ),
			'gcal_renew_channels' => array( HOUR_IN_SECONDS, array() ),
		);
		foreach ( $plan as $key => $def ) {
			if ( $now - (int) ( $last[ $key ] ?? 0 ) < $def[0] ) {
				continue;
			}
			$type = 'gcal_full' === $key ? 'gcal_reconcile' : $key;
			Jobs::enqueue( $type, $def[1], 'periodic:' . $key, 0, 3 );
			$last[ $key ] = $now;
		}
		update_option( 'qgb_periodic', $last, false );
		if ( wp_rand( 1, 500 ) === 1 ) {
			Jobs::purge();
		}
	}

	/**
	 * QuickBooks reconciliation: CDC for missed webhooks + sweep of open invoices.
	 *
	 * @return void
	 */
	public static function reconcile_qbo(): void {
		if ( ! Qbo_Client::is_connected() ) {
			return;
		}
		$sync = new Qbo_Sync();
		$sync->cdc();
		$sync->sweep();
	}
}
