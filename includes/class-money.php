<?php
/**
 * Integer-cent money helpers (never compare floats directly).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Money {
	/**
	 * To cents.
	 *
	 * @param float|int|string $amount Amount.
	 * @return int
	 */
	public static function cents( $amount ): int {
		return (int) round( (float) $amount * 100, 0, PHP_ROUND_HALF_UP );
	}

	/**
	 * From cents.
	 *
	 * @param int $cents Cents.
	 * @return float
	 */
	public static function amount( int $cents ): float {
		return round( $cents / 100, 2 );
	}

	/**
	 * Normalize to 2dp, non-negative.
	 *
	 * @param mixed $amount Amount.
	 * @return float
	 */
	public static function normalize( $amount ): float {
		return max( 0.0, self::amount( self::cents( is_numeric( $amount ) ? $amount : 0 ) ) );
	}

	/**
	 * Format for display.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function format( float $amount, string $currency = 'USD' ): string {
		$symbol = 'USD' === $currency || 'CAD' === $currency || 'AUD' === $currency ? '$' : ( 'GBP' === $currency ? '£' : $currency . ' ' );
		return $symbol . number_format( $amount, 2 );
	}

	/**
	 * Equal to the cent.
	 *
	 * @param mixed $a A.
	 * @param mixed $b B.
	 * @return bool
	 */
	public static function equals( $a, $b ): bool {
		return self::cents( $a ) === self::cents( $b );
	}
}
