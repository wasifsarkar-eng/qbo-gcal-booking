<?php
/**
 * Customer and staff emails. Each (booking, type, key) is claimed in the notifications
 * table with a UNIQUE key before sending, so webhook retries/duplicates never re-send.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Notifications {
	private const ADMIN_TYPES = array( 'admin_new_booking', 'admin_approval_needed', 'admin_review' );

	/**
	 * Send once.
	 *
	 * @param int    $booking_id Booking.
	 * @param string $type       Type.
	 * @param array  $context    Template context.
	 * @param string $key        Distinguishes repeatable notices (e.g. per reschedule).
	 * @return bool True if this call sent it.
	 */
	public static function send( int $booking_id, string $type, array $context = array(), string $key = '' ): bool {
		global $wpdb;
		$booking = Bookings::get( $booking_id );
		if ( ! $booking ) {
			return false;
		}
		if ( 'admin_review' === $type && '' === $key ) {
			$open = array_keys( array_filter( $booking['review_flags'], static fn( $f ) => empty( $f['resolved_at'] ) ) );
			$key  = md5( implode( ',', $open ) );
		}
		$admin     = in_array( $type, self::ADMIN_TYPES, true );
		$recipient = $admin ? (string) Settings::get( 'notify_admin_email', get_option( 'admin_email' ) ) : $booking['customer_email'];
		$notify    = substr( $booking_id . ':' . $type . ':' . $key, 0, 190 );
		$table     = Schema::table( 'notifications' );

		$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (booking_id, notify_key, recipient, created_at) VALUES (%d, %s, %s, %s)", $booking_id, $notify, $recipient, Clock::mysql() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 !== (int) $claimed ) {
			return false;
		}

		$message = Email_Templates::render( $type, $booking, $context );
		if ( ! $message ) {
			return false;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$from    = (string) Settings::get( 'email_from_name', get_bloginfo( 'name' ) );
		if ( '' !== $from ) {
			$headers[] = sprintf( 'From: %s <%s>', wp_specialchars_decode( $from ), get_option( 'admin_email' ) );
		}
		if ( ! $admin ) {
			$headers[] = 'Reply-To: ' . Settings::get( 'notify_admin_email', get_option( 'admin_email' ) );
		}

		$sent = wp_mail( $recipient, $message['subject'], $message['html'], $headers );
		if ( $sent ) {
			$wpdb->update( $table, array( 'sent_at' => Clock::mysql() ), array( 'notify_key' => $notify ) );
			Logger::info( 'email', 'Sent ' . $type . ' email', array(), $booking_id );
		} else {
			// Release the claim so a retry can send it.
			$wpdb->delete( $table, array( 'notify_key' => $notify ) );
			Logger::error( 'email', 'Failed to send ' . $type . ' email', array(), $booking_id );
		}
		return $sent;
	}
}
