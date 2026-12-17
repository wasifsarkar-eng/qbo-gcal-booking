<?php
/**
 * Pricing, tax split and slot generation.
 *
 * @package QboGcalBooking\Tests
 */

use QboGcalBooking\Availability;
use QboGcalBooking\Booking_Exception;
use QboGcalBooking\Clock;
use QboGcalBooking\Pricing;
use QboGcalBooking\Services;

$t = 'Qgb_Test';

$t::test(
	'pricing: $150 service, $40 deposit → $40 now / $110 later for all four options',
	static function () use ( $t ) {
		$d = Pricing::quote( 150, 40, 'deposit_online', 0 );
		$t::money( 40, $d['due_now'], 'deposit due now' );
		$t::money( 110, $d['due_later'], 'deposit balance' );
		$t::money( 40, $d['invoices']['deposit']['total'], 'deposit invoice' );
		$t::money( 110, $d['invoices']['balance']['total'], 'balance invoice' );
		$t::eq( 'online', $d['due_later_on'], 'balance online' );

		$o = Pricing::quote( 150, 40, 'deposit_onsite', 0 );
		$t::money( 40, $o['due_now'], 'onsite deposit now' );
		$t::money( 110, $o['due_later'], 'onsite balance' );
		$t::eq( 'onsite', $o['due_later_on'], 'balance onsite' );

		$f = Pricing::quote( 150, 40, 'full_online', 0 );
		$t::money( 150, $f['due_now'], 'full now' );
		$t::money( 0, $f['due_later'], 'full later' );
		$t::eq( array( 'full' ), array_keys( $f['invoices'] ), 'single invoice for full payment' );

		$s = Pricing::quote( 150, 40, 'full_onsite', 0 );
		$t::money( 0, $s['due_now'], 'onsite nothing now' );
		$t::money( 150, $s['due_later'], 'onsite all later' );
	}
);

$t::test(
	'pricing: tax split across deposit/balance invoices equals single-invoice tax (exclusive & inclusive)',
	static function () use ( $t ) {
		foreach ( array( 0.0825, 0.07, 0.13, 0.0625 ) as $rate ) {
			$full = Pricing::quote( 150, 40, 'full_online', $rate );
			foreach ( array( 'exclusive', 'inclusive' ) as $mode ) {
				$q = Pricing::quote( 150, 40, 'deposit_online', $rate, $mode );
				$t::money( $full['tax_total'], $q['invoices']['deposit']['tax'] + $q['invoices']['balance']['tax'], "tax preserved $rate $mode" );
				$t::money( $full['total'], $q['invoices']['deposit']['total'] + $q['invoices']['balance']['total'], "total preserved $rate $mode" );
				$t::money( 150, $q['invoices']['deposit']['net'] + $q['invoices']['balance']['net'], "net preserved $rate $mode" );
			}
		}
		$inc = Pricing::quote( 150, 40, 'deposit_online', 0.0825, 'inclusive' );
		$t::money( 40, $inc['due_now'], 'inclusive deposit charges exactly $40' );
		$exc = Pricing::quote( 150, 40, 'deposit_online', 0.0825, 'exclusive' );
		$t::money( 43.30, $exc['due_now'], 'exclusive deposit adds tax' );
		$t::money( 162.38, $exc['total'], '150 + 8.25% tax' );
	}
);

$t::test(
	'pricing: deposit option unavailable when deposit ≥ price; deposit configurable per service',
	static function () use ( $t ) {
		$t::throws( static fn() => Pricing::quote( 30, 40, 'deposit_online', 0 ), 'deposit_not_available', 'deposit > price' );
		$q = Pricing::quote( 300, 75, 'deposit_online', 0 );
		$t::money( 75, $q['due_now'], 'custom deposit' );
		$t::money( 225, $q['due_later'], 'custom balance' );
		$t::money( 40, Services::get( $t::$service_id )['deposit_amount'], 'default deposit is $40' );
	}
);

$t::test(
	'availability: business hours, duration, buffers, min notice, timezone labels',
	static function () use ( $t ) {
		$svc   = Services::get( $t::$service_id );
		$slots = Availability::slots( $svc, '2026-11-10' ); // Tuesday, EST (UTC-5).
		$t::eq( 15, count( $slots ), '09:00..16:00 every 30 min for a 60-min service' );
		$t::eq( '2026-11-10T14:00:00Z', $slots[0]['start'], '9:00 EST = 14:00 UTC' );
		$t::eq( '2026-11-10T21:00:00Z', end( $slots )['start'], '16:00 EST last slot' );
		$t::eq( array( 'start', 'end', 'label', 'local' ), array_keys( $slots[0] ), 'only times exposed' );
		$t::eq( array(), Availability::slots( $svc, '2026-11-14' ), 'Saturday closed' );
		$today = Availability::slots( $svc, '2026-11-09' ); // now = 09:00, 2h notice.
		$t::eq( '2026-11-09T16:00:00Z', $today[0]['start'], 'min notice respected' );
		$t::eq( array(), Availability::slots( $svc, '2027-03-01' ), 'beyond max days ahead' );
	}
);

$t::test(
	'availability: DST — same local hours map to different UTC instants; spring-forward gap skipped',
	static function () use ( $t ) {
		$svc = Services::get( $t::$service_id );
		Clock::freeze( '2026-10-20 12:00:00' );
		$t::eq( '2026-10-30T13:00:00Z', Availability::slots( $svc, '2026-10-30' )[0]['start'], 'Fri before fall-back: 9:00 EDT = 13:00 UTC' );
		$t::eq( '2026-11-02T14:00:00Z', Availability::slots( $svc, '2026-11-02' )[0]['start'], 'Mon after fall-back: 9:00 EST = 14:00 UTC' );

		Clock::freeze( '2026-03-01 12:00:00' );
		$hours        = array_fill_keys( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ), array() );
		$hours['sun'] = array( array( '01:00', '05:00' ) );
		$t::set( array( 'business_hours' => $hours ) );
		$slots = Availability::slots( $svc, '2026-03-08' ); // 02:00-03:00 does not exist.
		$utc   = array_column( $slots, 'start' );
		$t::eq( count( $utc ), count( array_unique( $utc ) ), 'no duplicate instants' );
		$t::eq( '2026-03-08T06:00:00Z', $utc[0], '01:00 EST = 06:00 UTC' );
		$t::ok( ( strtotime( end( $utc ) ) + 3600 ) <= strtotime( '2026-03-08T09:00:00Z' ), 'window closes at 05:00 EDT = 09:00 UTC (3 real hours)' );
		$t::eq( 5, count( $slots ), '3-hour real window, 30-min steps, 60-min service' );
	}
);
