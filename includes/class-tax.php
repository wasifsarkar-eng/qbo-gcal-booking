<?php
/**
 * Tax rate resolution from configured QuickBooks tax settings.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

use QboGcalBooking\Quickbooks\Qbo_Client;

defined( 'ABSPATH' ) || exit;

class Tax {
	/**
	 * Effective rate as a fraction.
	 *
	 * @return float
	 */
	public static function rate(): float {
		$mode = (string) Settings::get( 'tax_mode', 'none' );
		if ( 'fixed_rate' === $mode ) {
			return max( 0.0, (float) Settings::get( 'fixed_tax_rate', 0 ) ) / 100;
		}
		if ( 'qbo_tax_code' !== $mode ) {
			return 0.0;
		}

		$code_id = (string) Settings::get( 'qbo_tax_code_id', '' );
		if ( '' === $code_id ) {
			return 0.0;
		}
		$cache_key = 'qgb_tax_rate_' . md5( $code_id );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return (float) $cached;
		}

		$rate = self::fetch_rate( $code_id );
		set_transient( $cache_key, (string) $rate, 6 * HOUR_IN_SECONDS );
		return $rate;
	}

	/**
	 * Sum the TaxRate values of a QBO TaxCode's sales tax rate list.
	 *
	 * @param string $code_id TaxCode Id.
	 * @return float
	 * @throws Api_Exception When QuickBooks fails (pricing must not silently drop tax).
	 */
	public static function fetch_rate( string $code_id ): float {
		$client = new Qbo_Client();
		$code   = $client->get( 'taxcode/' . rawurlencode( $code_id ) )['TaxCode'] ?? array();
		$total  = 0.0;
		foreach ( $code['SalesTaxRateList']['TaxRateDetail'] ?? array() as $detail ) {
			$rate_id = $detail['TaxRateRef']['value'] ?? '';
			if ( '' === $rate_id ) {
				continue;
			}
			$rate   = $client->get( 'taxrate/' . rawurlencode( $rate_id ) )['TaxRate'] ?? array();
			$total += (float) ( $rate['RateValue'] ?? 0 );
		}
		return $total / 100;
	}
}
