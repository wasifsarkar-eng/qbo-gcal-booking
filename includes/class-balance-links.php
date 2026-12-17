<?php
/**
 * Opaque, expiring balance-payment links. Only an HMAC hash of the token is stored.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Balance_Links {
	/**
	 * Issue a new link, revoking any previous active link for the booking.
	 *
	 * @param int    $booking_id Booking.
	 * @param string $kind       Invoice kind.
	 * @param int    $user_id    Issuer (0 = system).
	 * @return array{token:string, url:string, expires_at:string}
	 */
	public static function issue( int $booking_id, string $kind = 'balance', int $user_id = 0 ): array {
		global $wpdb;
		$table = Schema::table( 'link_tokens' );
		$now   = Clock::mysql();
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET revoked_at = %s WHERE booking_id = %d AND revoked_at IS NULL", $now, $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$token   = Crypto::token( 32 );
		$expires = Clock::to_mysql( Clock::now()->modify( '+' . max( 1, (int) Settings::get( 'balance_link_ttl_hours', 72 ) ) . ' hours' ) );
		$wpdb->insert(
			$table,
			array(
				'booking_id'   => $booking_id,
				'invoice_kind' => $kind,
				'token_hash'   => Crypto::hash_token( $token ),
				'expires_at'   => $expires,
				'created_by'   => $user_id,
				'created_at'   => $now,
			)
		);
		Logger::info( 'booking', 'Balance payment link issued' . ( $user_id ? ' by staff' : '' ), array( 'expires_at' => $expires ), $booking_id );

		return array(
			'token'      => $token,
			'url'        => self::url( $token ),
			'expires_at' => $expires,
		);
	}

	/**
	 * Revoke all active links for a booking.
	 *
	 * @param int $booking_id Booking.
	 * @return int Revoked count.
	 */
	public static function revoke_all( int $booking_id ): int {
		global $wpdb;
		$count = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'link_tokens' ) . ' SET revoked_at = %s WHERE booking_id = %d AND revoked_at IS NULL', Clock::mysql(), $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $count ) {
			Logger::info( 'booking', 'Balance payment link revoked', array(), $booking_id );
		}
		return $count;
	}

	/**
	 * Validate a token: exists, not revoked, not expired.
	 *
	 * @param string $token Token.
	 * @return array Link row.
	 * @throws Booking_Exception When invalid.
	 */
	public static function validate( string $token ): array {
		global $wpdb;
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{20,100}$/', $token ) ) {
			throw new Booking_Exception( 'link_invalid', __( 'This payment link is not valid.', 'qbo-gcal-booking' ), 404 );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'link_tokens' ) . ' WHERE token_hash = %s', Crypto::hash_token( $token ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $row ) {
			throw new Booking_Exception( 'link_invalid', __( 'This payment link is not valid.', 'qbo-gcal-booking' ), 404 );
		}
		if ( null !== $row['revoked_at'] ) {
			throw new Booking_Exception( 'link_revoked', __( 'This payment link has been replaced. Please use the most recent link we sent you, or contact us for a new one.', 'qbo-gcal-booking' ), 410 );
		}
		if ( Clock::utc( $row['expires_at'] ) <= Clock::now() ) {
			throw new Booking_Exception( 'link_expired', __( 'This payment link has expired. Please contact us and we will send you a new one.', 'qbo-gcal-booking' ), 410 );
		}
		$wpdb->update( Schema::table( 'link_tokens' ), array( 'last_used_at' => Clock::mysql() ), array( 'id' => $row['id'] ) );
		return $row;
	}

	/**
	 * Latest link row for a booking (admin display).
	 *
	 * @param int $booking_id Booking.
	 * @return array|null
	 */
	public static function latest( int $booking_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT id, expires_at, revoked_at, last_used_at, created_at, created_by FROM ' . Schema::table( 'link_tokens' ) . ' WHERE booking_id = %d ORDER BY id DESC LIMIT 1', $booking_id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Public URL.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function url( string $token ): string {
		$page = (int) Settings::get( 'payment_page_id', 0 );
		$base = $page ? get_permalink( $page ) : home_url( '/' );
		return add_query_arg( 'qgb_pay', $token, $base ?: home_url( '/' ) );
	}
}
