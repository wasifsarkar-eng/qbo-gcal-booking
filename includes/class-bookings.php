<?php
/**
 * Booking repository, atomic slot holds and compare-and-set transitions.
 *
 * Booking status (lifecycle) and payment status (money) are separate columns:
 *   status:         pending_payment | pending_approval | confirmed | expired | cancelled | completed
 *   payment_status: unpaid | deposit_paid | partially_paid | paid | not_required
 * Review problems are tracked as flags (needs_review + review_flags), never as a status.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Bookings {
	public const STATUSES = array( 'pending_payment', 'pending_approval', 'confirmed', 'expired', 'cancelled', 'completed' );

	/**
	 * Get by ID.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'bookings' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * Get by public reference.
	 *
	 * @param string $ref Reference.
	 * @return array|null
	 */
	public static function get_by_ref( string $ref ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'bookings' ) . ' WHERE public_ref = %s', $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * Get by Google event.
	 *
	 * @param string $event_id Event ID.
	 * @return array|null
	 */
	public static function get_by_gcal_event( string $event_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'bookings' ) . ' WHERE gcal_event_id = %s', $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * Verify a customer access key.
	 *
	 * @param array  $booking Booking.
	 * @param string $key     Key.
	 * @return bool
	 */
	public static function check_access_key( array $booking, string $key ): bool {
		return '' !== $key && hash_equals( $booking['access_key_hash'], Crypto::hash_token( $key ) );
	}

	/**
	 * Atomically insert a slot-holding booking if no overlapping hold exists.
	 *
	 * Serializes on the resource row (SELECT ... FOR UPDATE) so concurrent requests for the
	 * same resource cannot both pass the overlap check, regardless of service durations.
	 *
	 * @param array $data Booking columns (must include resource_key, block_start_utc, block_end_utc).
	 * @return int|null New booking ID or null when the slot is taken.
	 * @throws \RuntimeException On database failure.
	 */
	public static function insert_with_hold( array $data ): ?int {
		global $wpdb;
		$now = Clock::mysql();
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Schema::table( 'resources' ) . ' (resource_key, name) VALUES (%s, %s)', $data['resource_key'], $data['resource_key'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$wpdb->query( 'START TRANSACTION' );
		try {
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'resources' ) . ' WHERE resource_key = %s FOR UPDATE', $data['resource_key'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! $locked ) {
				throw new \RuntimeException( 'Resource lock failed: ' . $wpdb->last_error );
			}

			if ( self::has_overlap( $data['resource_key'], $data['block_start_utc'], $data['block_end_utc'], (int) ( $data['id'] ?? 0 ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				return null;
			}

			$data['created_at'] = $data['created_at'] ?? $now;
			$data['updated_at'] = $now;
			if ( false === $wpdb->insert( Schema::table( 'bookings' ), $data ) ) {
				throw new \RuntimeException( 'Booking insert failed: ' . $wpdb->last_error );
			}
			$id = (int) $wpdb->insert_id;
			$wpdb->query( 'COMMIT' );
			return $id;
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
	}

	/**
	 * Atomically move an existing booking (or re-acquire its slot) if the new interval is free.
	 *
	 * @param int           $id               Booking.
	 * @param array         $changes          Columns incl. start/end/block times; holds_slot is set to 1.
	 * @param string[]|null $expected_status  Only apply if the booking is in one of these statuses.
	 * @return bool
	 */
	public static function move_with_hold( int $id, array $changes, ?array $expected_status = null ): bool {
		global $wpdb;
		$booking = self::get( $id );
		if ( ! $booking ) {
			return false;
		}
		$block_start = $changes['block_start_utc'] ?? $booking['block_start_utc'];
		$block_end   = $changes['block_end_utc'] ?? $booking['block_end_utc'];

		$wpdb->query( 'START TRANSACTION' );
		$wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'resources' ) . ' WHERE resource_key = %s FOR UPDATE', $booking['resource_key'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . Schema::table( 'bookings' ) . ' WHERE id = %d FOR UPDATE', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ( null !== $expected_status && ! in_array( $current, $expected_status, true ) ) || self::has_overlap( $booking['resource_key'], $block_start, $block_end, $id ) ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		$changes['holds_slot']   = 1;
		$changes['updated_at']   = Clock::mysql();
		$changes['lock_version'] = $booking['lock_version'] + 1;
		$wpdb->update( Schema::table( 'bookings' ), $changes, array( 'id' => $id ) );
		$wpdb->query( 'COMMIT' );
		return true;
	}

	/**
	 * Overlap check against live holds (locking read: always sees latest committed rows).
	 *
	 * @param string $resource_key Resource.
	 * @param string $block_start  Start (UTC MySQL).
	 * @param string $block_end    End.
	 * @param int    $exclude_id   Booking to ignore.
	 * @return bool
	 */
	private static function has_overlap( string $resource_key, string $block_start, string $block_end, int $exclude_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT id FROM ' . Schema::table( 'bookings' ) . ' WHERE resource_key = %s AND holds_slot = 1 AND (hold_expires_at IS NULL OR hold_expires_at > %s) AND block_start_utc < %s AND block_end_utc > %s AND id <> %d LIMIT 1 FOR UPDATE', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$resource_key,
				Clock::mysql(),
				$block_end,
				$block_start,
				$exclude_id
			)
		);
	}

	/**
	 * Compare-and-set status transition. Returns true only for the caller that won.
	 *
	 * @param int      $id    Booking.
	 * @param string[] $from  Allowed current statuses.
	 * @param string   $to    New status.
	 * @param array    $extra Extra columns.
	 * @return bool
	 */
	public static function transition( int $id, array $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$set    = array_merge( $extra, array( 'status' => $to ) );
		$sql    = array();
		$values = array();
		foreach ( $set as $col => $val ) {
			if ( null === $val ) {
				$sql[] = "`$col` = NULL";
			} else {
				$sql[]    = "`$col` = %s";
				$values[] = $val;
			}
		}
		$sql[]        = '`updated_at` = %s';
		$values[]     = Clock::mysql();
		$sql[]        = '`lock_version` = `lock_version` + 1';
		$placeholders = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$values[]     = $id;
		$values       = array_merge( $values, $from );
		$affected     = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'bookings' ) . ' SET ' . implode( ', ', $sql ) . " WHERE id = %d AND status IN ($placeholders)", $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return 1 === (int) $affected;
	}

	/**
	 * Plain update.
	 *
	 * @param int   $id   ID.
	 * @param array $data Columns.
	 * @return void
	 */
	public static function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = Clock::mysql();
		$wpdb->update( Schema::table( 'bookings' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Add a review flag (idempotent by code).
	 *
	 * @param int    $id      Booking.
	 * @param string $code    Flag code.
	 * @param string $message Human message.
	 * @param array  $data    Extra data.
	 * @return bool True if newly added.
	 */
	public static function flag( int $id, string $code, string $message, array $data = array() ): bool {
		$booking = self::get( $id );
		if ( ! $booking ) {
			return false;
		}
		$flags  = $booking['review_flags'];
		$is_new = ! ( isset( $flags[ $code ] ) && empty( $flags[ $code ]['resolved_at'] ) );
		if ( ! $is_new && $flags[ $code ]['data'] === $data ) {
			return false;
		}
		$flags[ $code ] = array(
			'message'    => $message,
			'data'       => $data,
			'flagged_at' => $is_new ? Clock::mysql() : $flags[ $code ]['flagged_at'],
		);
		self::update(
			$id,
			array(
				'review_flags' => wp_json_encode( $flags ),
				'needs_review' => 1,
			)
		);
		Logger::warning( 'booking', 'Flagged for review: ' . $message, array( 'flag' => $code ) + $data, $id );
		return $is_new;
	}

	/**
	 * Resolve a review flag.
	 *
	 * @param int    $id   Booking.
	 * @param string $code Flag.
	 * @return void
	 */
	public static function resolve_flag( int $id, string $code ): void {
		$booking = self::get( $id );
		if ( ! $booking || ! isset( $booking['review_flags'][ $code ] ) ) {
			return;
		}
		$flags                         = $booking['review_flags'];
		$flags[ $code ]['resolved_at'] = Clock::mysql();
		$open                          = array_filter( $flags, static fn( $f ) => empty( $f['resolved_at'] ) );
		self::update(
			$id,
			array(
				'review_flags' => wp_json_encode( $flags ),
				'needs_review' => $open ? 1 : 0,
			)
		);
		Logger::info( 'booking', 'Review flag resolved: ' . $code, array(), $id );
	}

	/**
	 * Invoices for a booking keyed by kind.
	 *
	 * @param int $booking_id Booking.
	 * @return array<string,array>
	 */
	public static function invoices( int $booking_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'invoices' ) . ' WHERE booking_id = %d', $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( $rows ?: array() as $row ) {
			$out[ $row['kind'] ] = $row;
		}
		return $out;
	}

	/**
	 * Payments for a booking.
	 *
	 * @param int $booking_id Booking.
	 * @return array[]
	 */
	public static function payments( int $booking_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'payments' ) . ' WHERE booking_id = %d ORDER BY id', $booking_id ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Cast row.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function cast( array $row ): array {
		foreach ( array( 'id', 'service_id', 'holds_slot', 'needs_review', 'lock_version' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		foreach ( array( 'price_net', 'tax_total', 'total', 'due_now', 'due_later', 'amount_paid', 'balance_due' ) as $k ) {
			$row[ $k ] = (float) $row[ $k ];
		}
		$flags               = json_decode( (string) $row['review_flags'], true );
		$row['review_flags'] = is_array( $flags ) ? $flags : array();
		return $row;
	}
}
