<?php
/**
 * Customer-facing slot generation.
 *
 * Offered hours come from weekly business hours and/or the Google "Bookable Slots" calendar.
 * A slot is removed if its blocked interval (start - buffer_before .. end + buffer_after)
 * overlaps an existing slot-holding booking's blocked interval or a busy Google event.
 * All arithmetic is in UTC; local wall-clock times are resolved in the business timezone,
 * so DST transitions produce correct UTC instants (non-existent local times are skipped).
 * Only start/end times are exposed publicly — never Google event details.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Availability {
	private const DAYS = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );

	/**
	 * Slots for a service on a local date.
	 *
	 * @param array    $service            Service row.
	 * @param string   $date_local         Y-m-d in business timezone.
	 * @param int|null $exclude_booking_id Booking to ignore (reschedules).
	 * @return array[] Each: start (ISO UTC), end, label.
	 */
	public static function slots( array $service, string $date_local, ?int $exclude_booking_id = null ): array {
		$tz  = Settings::timezone();
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_local, $tz );
		if ( ! $day || $day->format( 'Y-m-d' ) !== $date_local ) {
			return array();
		}

		$now      = Clock::now();
		$earliest = $now->modify( '+' . (int) Settings::get( 'min_notice_hours', 0 ) . ' hours' );
		$latest   = $now->modify( '+' . (int) Settings::get( 'max_days_ahead', 60 ) . ' days' );
		$day_end  = $day->modify( '+1 day' );
		if ( $day_end <= $earliest || $day > $latest ) {
			return array();
		}

		$duration = (int) $service['duration_min'] * 60;
		$before   = (int) $service['buffer_before_min'] * 60;
		$after    = (int) $service['buffer_after_min'] * 60;
		$step     = max( 5, (int) Settings::get( 'slot_interval_min', 30 ) ) * 60;

		$range_start = $day->getTimestamp() - $before - DAY_IN_SECONDS;
		$range_end   = $day_end->getTimestamp() + $after + DAY_IN_SECONDS;
		$blocked     = self::blocked_intervals( (string) $service['resource_key'], $range_start, $range_end, $exclude_booking_id );

		$slots = array();
		$seen  = array();
		foreach ( self::windows( $day, $tz ) as $window ) {
			for ( $start = $window[0]; $start + $duration <= $window[1]; $start += $step ) {
				if ( isset( $seen[ $start ] ) || $start < $earliest->getTimestamp() || $start > $latest->getTimestamp() ) {
					continue;
				}
				$end = $start + $duration;
				if ( self::overlaps_any( $start - $before, $end + $after, $blocked ) ) {
					continue;
				}
				$seen[ $start ] = true;
				$local          = ( new \DateTimeImmutable( '@' . $start ) )->setTimezone( $tz );
				$slots[]        = array(
					'start' => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
					'end'   => gmdate( 'Y-m-d\TH:i:s\Z', $end ),
					'label' => wp_date( (string) get_option( 'time_format', 'g:i a' ), $start, $tz ),
					'local' => $local->format( 'Y-m-d\TH:i:sP' ),
				);
			}
		}
		usort( $slots, static fn( $a, $b ) => strcmp( $a['start'], $b['start'] ) );
		return $slots;
	}

	/**
	 * Is an exact UTC start an offered slot right now.
	 *
	 * @param array              $service            Service.
	 * @param \DateTimeImmutable $start              Start UTC.
	 * @param int|null           $exclude_booking_id Booking to ignore.
	 * @return bool
	 */
	public static function is_offered( array $service, \DateTimeImmutable $start, ?int $exclude_booking_id = null ): bool {
		$local = $start->setTimezone( Settings::timezone() )->format( 'Y-m-d' );
		$iso   = gmdate( 'Y-m-d\TH:i:s\Z', $start->getTimestamp() );
		foreach ( self::slots( $service, $local, $exclude_booking_id ) as $slot ) {
			if ( $slot['start'] === $iso ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Conflicts for an interval (used to validate Google-side moves).
	 *
	 * @param string   $resource_key       Resource.
	 * @param int      $block_start        Block start ts.
	 * @param int      $block_end          Block end ts.
	 * @param int|null $exclude_booking_id Booking to ignore.
	 * @return array[] Each: type, start, end (no private details).
	 */
	public static function conflicts( string $resource_key, int $block_start, int $block_end, ?int $exclude_booking_id = null ): array {
		$out = array();
		foreach ( self::blocked_intervals( $resource_key, $block_start, $block_end, $exclude_booking_id ) as $interval ) {
			if ( $interval[0] < $block_end && $interval[1] > $block_start ) {
				$out[] = array(
					'type'  => $interval[2],
					'start' => gmdate( 'c', $interval[0] ),
					'end'   => gmdate( 'c', $interval[1] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Offered windows for a local day as [start_ts, end_ts] pairs.
	 *
	 * @param \DateTimeImmutable $day Local midnight.
	 * @param \DateTimeZone      $tz  Timezone.
	 * @return array[]
	 */
	public static function windows( \DateTimeImmutable $day, \DateTimeZone $tz ): array {
		global $wpdb;
		$source  = (string) Settings::get( 'availability_source', 'hours' );
		$windows = array();

		if ( in_array( $source, array( 'hours', 'both' ), true ) ) {
			$hours = (array) Settings::get( 'business_hours', array() );
			$dow   = self::DAYS[ (int) $day->format( 'w' ) ];
			foreach ( (array) ( $hours[ $dow ] ?? array() ) as $range ) {
				$open  = self::local_time( $day, (string) ( $range[0] ?? '' ), $tz );
				$close = self::local_time( $day, (string) ( $range[1] ?? '' ), $tz );
				if ( null !== $open && null !== $close && $close > $open ) {
					$windows[] = array( $open, $close );
				}
			}
		}

		if ( in_array( $source, array( 'calendar', 'both' ), true ) ) {
			$day_start = $day->getTimestamp();
			$day_end   = $day->modify( '+1 day' )->getTimestamp();
			$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT start_utc, end_utc FROM ' . Schema::table( 'gcal_events' ) . " WHERE kind = 'bookable' AND start_utc < %s AND end_utc > %s", gmdate( 'Y-m-d H:i:s', $day_end ), gmdate( 'Y-m-d H:i:s', $day_start ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows ?: array() as $row ) {
				$windows[] = array( max( $day_start, strtotime( $row['start_utc'] . ' UTC' ) ), min( $day_end, strtotime( $row['end_utc'] . ' UTC' ) ) );
			}
		}

		return self::merge( $windows );
	}

	/**
	 * Resolve a local HH:MM on a day; null if that wall-clock time does not exist (DST gap).
	 *
	 * @param \DateTimeImmutable $day  Local midnight.
	 * @param string             $hhmm HH:MM (24:00 allowed).
	 * @param \DateTimeZone      $tz   Timezone.
	 * @return int|null
	 */
	private static function local_time( \DateTimeImmutable $day, string $hhmm, \DateTimeZone $tz ): ?int {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', $hhmm, $m ) ) {
			return null;
		}
		if ( 24 === (int) $m[1] ) {
			return $day->modify( '+1 day' )->getTimestamp();
		}
		$dt = new \DateTimeImmutable( $day->format( 'Y-m-d' ) . sprintf( ' %02d:%02d:00', $m[1], $m[2] ), $tz );
		if ( $dt->format( 'H:i' ) !== sprintf( '%02d:%02d', $m[1], $m[2] ) ) {
			return null;
		}
		return $dt->getTimestamp();
	}

	/**
	 * Blocked intervals: slot-holding bookings (with buffers) and Google busy events.
	 *
	 * @param string   $resource_key Resource.
	 * @param int      $from         From ts.
	 * @param int      $to           To ts.
	 * @param int|null $exclude_id   Booking to ignore.
	 * @return array[] [start, end, type].
	 */
	public static function blocked_intervals( string $resource_key, int $from, int $to, ?int $exclude_id = null ): array {
		global $wpdb;
		$from_s = gmdate( 'Y-m-d H:i:s', $from );
		$to_s   = gmdate( 'Y-m-d H:i:s', $to );
		$out    = array();

		$bookings = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT id, block_start_utc, block_end_utc FROM ' . Schema::table( 'bookings' ) . ' WHERE resource_key = %s AND holds_slot = 1 AND (hold_expires_at IS NULL OR hold_expires_at > %s) AND block_start_utc < %s AND block_end_utc > %s AND id <> %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$resource_key,
				Clock::mysql(),
				$to_s,
				$from_s,
				(int) $exclude_id
			),
			ARRAY_A
		);
		foreach ( $bookings ?: array() as $b ) {
			$out[] = array( strtotime( $b['block_start_utc'] . ' UTC' ), strtotime( $b['block_end_utc'] . ' UTC' ), 'booking' );
		}

		$busy = $wpdb->get_results( $wpdb->prepare( 'SELECT start_utc, end_utc FROM ' . Schema::table( 'gcal_events' ) . " WHERE kind = 'busy' AND start_utc < %s AND end_utc > %s", $to_s, $from_s ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $busy ?: array() as $e ) {
			$out[] = array( strtotime( $e['start_utc'] . ' UTC' ), strtotime( $e['end_utc'] . ' UTC' ), 'calendar_busy' );
		}
		return $out;
	}

	/**
	 * Overlap test.
	 *
	 * @param int     $start     Start.
	 * @param int     $end       End.
	 * @param array[] $intervals Intervals.
	 * @return bool
	 */
	private static function overlaps_any( int $start, int $end, array $intervals ): bool {
		foreach ( $intervals as $i ) {
			if ( $i[0] < $end && $i[1] > $start ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Merge overlapping windows.
	 *
	 * @param array[] $windows Windows.
	 * @return array[]
	 */
	private static function merge( array $windows ): array {
		usort( $windows, static fn( $a, $b ) => $a[0] <=> $b[0] );
		$merged = array();
		foreach ( $windows as $w ) {
			if ( $w[1] <= $w[0] ) {
				continue;
			}
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $w[0] <= $merged[ $last ][1] ) {
				$merged[ $last ][1] = max( $merged[ $last ][1], $w[1] );
			} else {
				$merged[] = $w;
			}
		}
		return $merged;
	}
}
