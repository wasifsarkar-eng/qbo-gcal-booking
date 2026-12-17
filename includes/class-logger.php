<?php
/**
 * Audit and integration log. Context is redacted before it is stored.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Logger {
	private const REDACT_KEYS = array( 'access_token', 'refresh_token', 'client_secret', 'authorization', 'token', 'card', 'number', 'cvc', 'cvv', 'expmonth', 'expyear', 'code', 'id_token', 'password', 'verifier' );

	/**
	 * Write a log line.
	 *
	 * @param string   $level      info|warning|error.
	 * @param string   $channel    booking|qbo|google|jobs|webhook|email.
	 * @param string   $message    Message.
	 * @param array    $context    Context.
	 * @param int|null $booking_id Booking.
	 * @param string   $actor      Actor.
	 * @return void
	 */
	public static function log( string $level, string $channel, string $message, array $context = array(), ?int $booking_id = null, string $actor = '' ): void {
		global $wpdb;
		if ( '' === $actor ) {
			$user  = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
			$actor = ( $user && $user->ID ) ? 'user:' . $user->ID : 'system';
		}
		$wpdb->insert(
			Schema::table( 'audit_log' ),
			array(
				'booking_id' => $booking_id,
				'level'      => $level,
				'channel'    => $channel,
				'actor'      => $actor,
				'message'    => $message,
				'context'    => $context ? wp_json_encode( self::redact( $context ) ) : null,
				'created_at' => Clock::mysql(),
			)
		);
	}

	/**
	 * Info.
	 *
	 * @param string   $channel    Channel.
	 * @param string   $message    Message.
	 * @param array    $context    Context.
	 * @param int|null $booking_id Booking.
	 * @return void
	 */
	public static function info( string $channel, string $message, array $context = array(), ?int $booking_id = null ): void {
		self::log( 'info', $channel, $message, $context, $booking_id );
	}

	/**
	 * Warning.
	 *
	 * @param string   $channel    Channel.
	 * @param string   $message    Message.
	 * @param array    $context    Context.
	 * @param int|null $booking_id Booking.
	 * @return void
	 */
	public static function warning( string $channel, string $message, array $context = array(), ?int $booking_id = null ): void {
		self::log( 'warning', $channel, $message, $context, $booking_id );
	}

	/**
	 * Error.
	 *
	 * @param string   $channel    Channel.
	 * @param string   $message    Message.
	 * @param array    $context    Context.
	 * @param int|null $booking_id Booking.
	 * @return void
	 */
	public static function error( string $channel, string $message, array $context = array(), ?int $booking_id = null ): void {
		self::log( 'error', $channel, $message, $context, $booking_id );
	}

	/**
	 * Recursively redact sensitive keys.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	public static function redact( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), self::REDACT_KEYS, true ) ) {
				$data[ $key ] = '[redacted]';
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::redact( $value );
			}
		}
		return $data;
	}
}
