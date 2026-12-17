<?php
/**
 * Minimal test framework + fixtures.
 *
 * @package QboGcalBooking\Tests
 */

use QboGcalBooking\Bookings;
use QboGcalBooking\Clock;
use QboGcalBooking\Crypto;
use QboGcalBooking\Jobs;
use QboGcalBooking\Plugin;
use QboGcalBooking\Quickbooks\Qbo_Webhooks;
use QboGcalBooking\Schema;
use QboGcalBooking\Services;
use QboGcalBooking\Settings;
use QboGcalBooking\Token_Store;

class Qgb_Test_Failure extends Exception {}

class Qgb_Test {
	public static Fake_Qbo $qbo;
	public static Fake_Google $google;
	public static array $mail     = array();
	public static array $settings = array();
	public static array $tests    = array();
	public static int $assertions = 0;
	public static int $service_id = 0;
	public const NOW      = '2026-11-09 14:00:00'; // Monday 09:00 America/New_York (EST).
	public const VERIFIER = 'test-verifier-token';

	public static function test( string $name, callable $fn ): void {
		self::$tests[ $name ] = $fn;
	}

	public static function now_ts(): int {
		return Clock::now()->getTimestamp();
	}

	public static function setup_suite(): void {
		global $wpdb;
		$GLOBALS['qgb_option_backup'] = $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'qgb\\_%' OR option_name LIKE '\\_transient\\_qgb\\_%' OR option_name LIKE '\\_transient\\_timeout\\_qgb\\_%'", ARRAY_A );
		add_filter( 'pre_option_qgb_settings', static fn() => self::$settings );
		add_filter(
			'pre_wp_mail',
			static function ( $null, $atts ) {
				self::$mail[] = $atts;
				return true;
			},
			10,
			2
		);
		Schema::drop();
		Schema::install();
	}

	public static function teardown_suite(): void {
		global $wpdb;
		Schema::drop();
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'qgb\\_%' OR option_name LIKE '\\_transient\\_qgb\\_%' OR option_name LIKE '\\_transient\\_timeout\\_qgb\\_%'" );
		foreach ( $GLOBALS['qgb_option_backup'] as $row ) {
			$wpdb->insert( $wpdb->options, $row );
		}
		wp_cache_flush();
	}

	public static function reset( array $settings = array() ): void {
		global $wpdb;
		foreach ( Schema::TABLES as $t ) {
			$wpdb->query( 'DELETE FROM ' . Schema::table( $t ) );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Schema::table( 'resources' ) . ' (resource_key, name) VALUES (%s, %s)', 'default', 'Default' ) );
		foreach ( array( 'qgb_gcal_state', 'qgb_periodic', 'qgb_qbo_cdc_since', 'qgb_qbo_last_reconcile', 'qgb_qbo_last_webhook', 'qgb_gcal_last_push', 'qgb_qbo_invoice_link_status', 'qgb_qbo_reauth_required' ) as $o ) {
			delete_option( $o );
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%qgb\\_%'" );
		wp_cache_flush();

		Clock::freeze( self::NOW );
		self::$qbo    = new Fake_Qbo();
		self::$google = new Fake_Google();
		self::$mail   = array();
		self::$settings = array_merge(
			Settings::defaults(),
			array(
				'business_timezone'         => 'America/New_York',
				'min_notice_hours'          => 2,
				'max_days_ahead'            => 60,
				'slot_interval_min'         => 30,
				'hold_minutes'              => 20,
				'qbo_client_id'             => 'test-client',
				'qbo_client_secret'         => Crypto::encrypt( 'test-secret' ),
				'qbo_webhook_verifier'      => Crypto::encrypt( self::VERIFIER ),
				'google_client_id'          => 'g-client',
				'google_client_secret'      => Crypto::encrypt( 'g-secret' ),
				'google_booking_calendar'   => 'bookings@group',
				'google_conflict_calendars' => array( 'primary' ),
				'google_bookable_calendar'  => 'slots@group',
				'notify_admin_email'        => 'staff@example.test',
				'payment_page_id'           => 0,
			),
			$settings
		);
		Settings::flush();
		Token_Store::save( 'qbo', array( 'access_token' => 'qbo-at', 'refresh_token' => 'qbo-rt', 'expires_at' => time() + 86400 * 365, 'realm_id' => self::$qbo->realm ) );
		Token_Store::save( 'google', array( 'access_token' => 'g-at', 'refresh_token' => 'g-rt', 'expires_at' => time() + 86400 * 365 ) );

		self::$service_id = Services::save(
			array(
				'name'              => 'Full Detail',
				'duration_min'      => 60,
				'buffer_before_min' => 0,
				'buffer_after_min'  => 15,
				'price'             => 150,
				'deposit_amount'    => 40,
				'qbo_item_id'       => '1',
				'resource_key'      => 'default',
				'active'            => 1,
			)
		);
	}

	public static function set( array $settings ): void {
		self::$settings = array_merge( self::$settings, $settings );
		Settings::flush();
	}

	public static function advance( string $modifier ): void {
		Clock::freeze( Clock::now()->modify( $modifier ) );
	}

	/** Run due jobs repeatedly (jobs may enqueue jobs). */
	public static function run_jobs(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			if ( 0 === Jobs::run( 100, 60 ) ) {
				return;
			}
		}
	}

	public static function book( string $option, string $start_utc = '2026-11-10T15:00:00Z', array $extra = array() ): array {
		return \QboGcalBooking\Booking_Manager::create(
			array_merge(
				array(
					'service_id'     => self::$service_id,
					'start'          => $start_utc,
					'payment_option' => $option,
					'name'           => 'Jane Customer',
					'email'          => 'jane@example.test',
					'phone'          => '555-0100',
				),
				$extra
			)
		);
	}

	/** Deliver a signed CloudEvents webhook for an entity, then process jobs. */
	public static function webhook( string $entity, string $id, string $op = 'updated', ?string $event_id = null, bool $run = true ): array {
		$payload = wp_json_encode(
			array(
				array(
					'specversion'     => '1.0',
					'id'              => $event_id ?? wp_generate_uuid4(),
					'source'          => 'intuit.test',
					'type'            => 'qbo.' . strtolower( $entity ) . '.' . $op . '.v1',
					'datacontenttype' => 'application/json',
					'time'            => gmdate( 'c', self::now_ts() ),
					'intuitentityid'  => $id,
					'intuitaccountid' => self::$qbo->realm,
				),
			)
		);
		$result = Qbo_Webhooks::handle( $payload, self::sign( $payload ) );
		if ( $run ) {
			self::run_jobs();
		}
		return $result;
	}

	public static function sign( string $payload ): string {
		return base64_encode( hash_hmac( 'sha256', $payload, self::VERIFIER, true ) );
	}

	public static function booking( int $id ): array {
		return Bookings::get( $id );
	}

	public static function invoice( int $booking_id, string $kind ): ?array {
		return Bookings::invoices( $booking_id )[ $kind ] ?? null;
	}

	public static function mails_of( string $subject_part, ?string $to = null ): array {
		return array_values(
			array_filter(
				self::$mail,
				static fn( $m ) => false !== stripos( $m['subject'], $subject_part ) && ( null === $to || $m['to'] === $to )
			)
		);
	}

	/* Assertions */
	public static function ok( $cond, string $msg ): void {
		++self::$assertions;
		if ( ! $cond ) {
			throw new Qgb_Test_Failure( $msg );
		}
	}

	public static function eq( $expected, $actual, string $msg ): void {
		++self::$assertions;
		if ( $expected !== $actual ) {
			throw new Qgb_Test_Failure( $msg . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
		}
	}

	public static function money( $expected, $actual, string $msg ): void {
		self::eq( number_format( (float) $expected, 2 ), number_format( (float) $actual, 2 ), $msg );
	}

	public static function throws( callable $fn, string $code, string $msg ): void {
		++self::$assertions;
		try {
			$fn();
		} catch ( \QboGcalBooking\Booking_Exception $e ) {
			if ( $e->error_code === $code ) {
				return;
			}
			throw new Qgb_Test_Failure( $msg . " — expected $code, got {$e->error_code}" );
		}
		throw new Qgb_Test_Failure( $msg . " — expected exception $code" );
	}

	public static function run( string $filter = '' ): int {
		self::setup_suite();
		$passed = 0;
		$failed = array();
		$start  = microtime( true );
		try {
			foreach ( self::$tests as $name => $fn ) {
				if ( '' !== $filter && false === stripos( $name, $filter ) ) {
					continue;
				}
				self::reset();
				try {
					$fn();
					++$passed;
					echo "  \033[32m✔\033[0m $name\n";
				} catch ( \Throwable $e ) {
					$failed[ $name ] = $e;
					echo "  \033[31m✘ $name\033[0m\n      " . get_class( $e ) . ': ' . $e->getMessage() . "\n      at " . basename( $e->getFile() ) . ':' . $e->getLine() . "\n";
				}
			}
		} finally {
			Clock::freeze( null );
			self::teardown_suite();
		}
		printf( "\n%d passed, %d failed, %d assertions (%.1fs)\n", $passed, count( $failed ), self::$assertions, microtime( true ) - $start );
		return $failed ? 1 : 0;
	}
}
