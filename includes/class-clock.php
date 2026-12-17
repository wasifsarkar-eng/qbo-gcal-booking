<?php
/**
 * Clock abstraction (frozen in tests).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Clock {
	/**
	 * Frozen time for tests.
	 *
	 * @var \DateTimeImmutable|null
	 */
	private static ?\DateTimeImmutable $frozen = null;

	/**
	 * Current UTC time.
	 *
	 * @return \DateTimeImmutable
	 */
	public static function now(): \DateTimeImmutable {
		return self::$frozen ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Current UTC time as MySQL DATETIME.
	 *
	 * @return string
	 */
	public static function mysql(): string {
		return self::now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Freeze (or unfreeze with null).
	 *
	 * @param \DateTimeImmutable|string|null $time Time.
	 * @return void
	 */
	public static function freeze( $time ): void {
		if ( null === $time ) {
			self::$frozen = null;
			return;
		}
		self::$frozen = is_string( $time ) ? new \DateTimeImmutable( $time, new \DateTimeZone( 'UTC' ) ) : $time->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Parse a UTC MySQL datetime.
	 *
	 * @param string $value Value.
	 * @return \DateTimeImmutable
	 */
	public static function utc( string $value ): \DateTimeImmutable {
		return new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Format a DateTime for MySQL in UTC.
	 *
	 * @param \DateTimeInterface $time Time.
	 * @return string
	 */
	public static function to_mysql( \DateTimeInterface $time ): string {
		return ( new \DateTimeImmutable( '@' . $time->getTimestamp() ) )->format( 'Y-m-d H:i:s' );
	}
}
