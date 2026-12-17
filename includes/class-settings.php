<?php
/**
 * Settings storage.
 *
 * Credentials can be supplied as wp-config.php constants (preferred, keeps them out of
 * the database and source control) or entered in the admin, where they are encrypted.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Settings {
	public const OPTION_KEY = 'qgb_settings';

	/**
	 * Secret keys => wp-config constant overriding them.
	 */
	public const SECRETS = array(
		'qbo_client_secret'    => 'QGB_QBO_CLIENT_SECRET',
		'qbo_webhook_verifier' => 'QGB_QBO_WEBHOOK_VERIFIER',
		'google_client_secret' => 'QGB_GOOGLE_CLIENT_SECRET',
	);

	/**
	 * Non-secret keys that may be overridden by constants.
	 */
	public const CONSTANTS = array(
		'qbo_client_id'    => 'QGB_QBO_CLIENT_ID',
		'qbo_environment'  => 'QGB_QBO_ENVIRONMENT',
		'google_client_id' => 'QGB_GOOGLE_CLIENT_ID',
	);

	/**
	 * Request cache.
	 *
	 * @var array|null
	 */
	private static ?array $cache = null;

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		$tz = wp_timezone_string();
		if ( ! in_array( $tz, timezone_identifiers_list(), true ) ) {
			$tz = 'America/New_York';
		}

		return array(
			'business_timezone'         => $tz,
			'currency'                  => 'USD',
			'availability_source'       => 'hours', // hours | calendar | both.
			'business_hours'            => array(
				'mon' => array( array( '09:00', '17:00' ) ),
				'tue' => array( array( '09:00', '17:00' ) ),
				'wed' => array( array( '09:00', '17:00' ) ),
				'thu' => array( array( '09:00', '17:00' ) ),
				'fri' => array( array( '09:00', '17:00' ) ),
				'sat' => array(),
				'sun' => array(),
			),
			'slot_interval_min'         => 30,
			'min_notice_hours'          => 12,
			'max_days_ahead'            => 60,
			'hold_minutes'              => 20,
			'unpaid_invoice_void_hours' => 24,
			'onsite_requires_approval'  => false,
			'enabled_payment_options'   => array( 'deposit_online', 'deposit_onsite', 'full_online', 'full_onsite' ),
			'balance_link_ttl_hours'    => 72,
			'balance_payment_mode'      => 'hosted', // hosted | strict_api.
			'deposit_tax_mode'          => 'exclusive', // exclusive | inclusive.
			'tax_mode'                  => 'none', // none | qbo_tax_code | fixed_rate.
			'qbo_tax_code_id'           => '',
			'qbo_tax_region'            => 'us', // us | global.
			'fixed_tax_rate'            => 0.0,
			'qbo_send_invoice_email'    => false,
			'qbo_environment'           => 'sandbox',
			'qbo_client_id'             => '',
			'qbo_client_secret'         => '',
			'qbo_webhook_verifier'      => '',
			'qbo_deposit_account_id'    => '',
			'qbo_onsite_payment_method' => '',
			'google_client_id'          => '',
			'google_client_secret'      => '',
			'google_booking_calendar'   => '',
			'google_conflict_calendars' => array(),
			'google_bookable_calendar'  => '',
			'google_fail_mode'          => 'block', // block | cached.
			'notify_admin_email'        => get_option( 'admin_email' ),
			'email_from_name'           => get_bloginfo( 'name' ),
			'booking_page_id'           => 0,
			'payment_page_id'           => 0,
			'delete_data_on_uninstall'  => false,
		);
	}

	/**
	 * All settings (secrets decrypted, constants applied).
	 *
	 * @return array
	 */
	public static function all(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$stored   = get_option( self::OPTION_KEY, array() );
		$settings = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );

		foreach ( self::SECRETS as $key => $constant ) {
			$settings[ $key ] = defined( $constant ) ? (string) constant( $constant ) : Crypto::decrypt( (string) $settings[ $key ] );
		}
		foreach ( self::CONSTANTS as $key => $constant ) {
			if ( defined( $constant ) ) {
				$settings[ $key ] = (string) constant( $constant );
			}
		}
		self::$cache = $settings;
		return $settings;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::all();
		return $all[ $key ] ?? $default;
	}

	/**
	 * Whether a setting is locked by a wp-config constant.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_constant( string $key ): bool {
		$map = self::SECRETS + self::CONSTANTS;
		return isset( $map[ $key ] ) && defined( $map[ $key ] );
	}

	/**
	 * Persist settings. Secrets passed as '' keep their existing value.
	 *
	 * @param array $values Values to merge.
	 * @return void
	 */
	public static function update( array $values ): void {
		$stored = get_option( self::OPTION_KEY, array() );
		$stored = is_array( $stored ) ? $stored : array();

		foreach ( $values as $key => $value ) {
			if ( isset( self::SECRETS[ $key ] ) ) {
				if ( '' === $value || null === $value ) {
					continue;
				}
				$value = Crypto::encrypt( (string) $value );
			}
			$stored[ $key ] = $value;
		}
		update_option( self::OPTION_KEY, $stored, false );
		self::flush();
	}

	/**
	 * Clear request cache.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Business timezone.
	 *
	 * @return \DateTimeZone
	 */
	public static function timezone(): \DateTimeZone {
		try {
			return new \DateTimeZone( (string) self::get( 'business_timezone' ) );
		} catch ( \Exception $e ) {
			return new \DateTimeZone( 'UTC' );
		}
	}
}
