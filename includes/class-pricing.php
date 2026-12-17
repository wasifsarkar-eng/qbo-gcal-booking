<?php
/**
 * Server-side pricing, tax and deposit/balance split.
 *
 * Accounting assumptions (see docs/ACCOUNTING.md):
 *  - The service price comes from the linked QuickBooks Item's UnitPrice and is tax-exclusive.
 *  - Tax for the whole booking is computed once on the full price and then allocated between
 *    the deposit and balance invoices, so deposit tax + balance tax == single-invoice tax to the cent.
 *  - 'exclusive' deposit mode: the configured deposit ($40) is the pre-tax portion; tax is added.
 *  - 'inclusive' deposit mode: the configured deposit is the total charged now, tax included.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Pricing {
	public const OPTIONS = array( 'deposit_online', 'deposit_onsite', 'full_online', 'full_onsite' );

	/**
	 * Is a deposit option.
	 *
	 * @param string $option Option.
	 * @return bool
	 */
	public static function is_deposit( string $option ): bool {
		return 0 === strpos( $option, 'deposit_' );
	}

	/**
	 * Quote for a service using configured tax settings.
	 *
	 * @param array  $service Service row.
	 * @param string $option  Payment option.
	 * @return array
	 * @throws Booking_Exception When the option is invalid for the service.
	 */
	public static function for_service( array $service, string $option ): array {
		$rate = $service['taxable'] ? Tax::rate() : 0.0;
		return self::quote( (float) $service['price'], (float) $service['deposit_amount'], $option, $rate, (string) Settings::get( 'deposit_tax_mode', 'exclusive' ), (string) Settings::get( 'currency', 'USD' ) );
	}

	/**
	 * Pure quote calculation.
	 *
	 * @param float  $price        Tax-exclusive price.
	 * @param float  $deposit      Configured deposit.
	 * @param string $option       Payment option.
	 * @param float  $rate         Tax rate as a fraction (0.0825).
	 * @param string $deposit_mode exclusive|inclusive.
	 * @param string $currency     Currency.
	 * @return array
	 * @throws Booking_Exception When the option is invalid.
	 */
	public static function quote( float $price, float $deposit, string $option, float $rate, string $deposit_mode = 'exclusive', string $currency = 'USD' ): array {
		if ( ! in_array( $option, self::OPTIONS, true ) ) {
			throw new Booking_Exception( 'invalid_option', __( 'Please choose a valid payment option.', 'qbo-gcal-booking' ) );
		}

		$price_c = Money::cents( $price );
		$tax_c   = (int) round( $price_c * $rate, 0, PHP_ROUND_HALF_UP );
		$total_c = $price_c + $tax_c;

		$parts = array();
		if ( self::is_deposit( $option ) ) {
			$deposit_c = Money::cents( $deposit );
			if ( $deposit_c <= 0 || $deposit_c >= ( 'inclusive' === $deposit_mode ? $total_c : $price_c ) ) {
				throw new Booking_Exception( 'deposit_not_available', __( 'A deposit is not available for this service. Please choose a full payment option.', 'qbo-gcal-booking' ) );
			}

			if ( 'inclusive' === $deposit_mode ) {
				$dep_tax_c = (int) round( $deposit_c * $rate / ( 1 + $rate ), 0, PHP_ROUND_HALF_UP );
				$dep_net_c = $deposit_c - $dep_tax_c;
			} else {
				$dep_net_c = $deposit_c;
				$dep_tax_c = (int) round( $deposit_c * $rate, 0, PHP_ROUND_HALF_UP );
			}
			$bal_net_c = $price_c - $dep_net_c;
			$bal_tax_c = $tax_c - $dep_tax_c;

			$parts['deposit'] = self::part( $dep_net_c, $dep_tax_c );
			$parts['balance'] = self::part( $bal_net_c, $bal_tax_c );
			$due_now_c        = $dep_net_c + $dep_tax_c;
		} else {
			$parts['full'] = self::part( $price_c, $tax_c );
			$due_now_c     = 'full_online' === $option ? $total_c : 0;
		}

		return array(
			'option'       => $option,
			'currency'     => $currency,
			'tax_rate'     => $rate,
			'deposit_mode' => $deposit_mode,
			'price_net'    => Money::amount( $price_c ),
			'tax_total'    => Money::amount( $tax_c ),
			'total'        => Money::amount( $total_c ),
			'due_now'      => Money::amount( $due_now_c ),
			'due_later'    => Money::amount( $total_c - $due_now_c ),
			'due_later_on' => in_array( $option, array( 'deposit_onsite', 'full_onsite' ), true ) ? 'onsite' : ( 'deposit_online' === $option ? 'online' : 'none' ),
			'invoices'     => $parts,
		);
	}

	/**
	 * Invoice part.
	 *
	 * @param int $net_c Net cents.
	 * @param int $tax_c Tax cents.
	 * @return array
	 */
	private static function part( int $net_c, int $tax_c ): array {
		return array(
			'net'   => Money::amount( $net_c ),
			'tax'   => Money::amount( $tax_c ),
			'total' => Money::amount( $net_c + $tax_c ),
		);
	}
}
