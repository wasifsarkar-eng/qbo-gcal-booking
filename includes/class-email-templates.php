<?php
/**
 * Email templates (theme-overridable via templates/emails/layout.php).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Email_Templates {
	/**
	 * Payment option labels.
	 *
	 * @return array
	 */
	public static function option_labels(): array {
		return array(
			'deposit_online' => __( 'Deposit now, balance online later', 'qbo-gcal-booking' ),
			'deposit_onsite' => __( 'Deposit now, balance on-site', 'qbo-gcal-booking' ),
			'full_online'    => __( 'Pay in full now', 'qbo-gcal-booking' ),
			'full_onsite'    => __( 'Pay in full on-site', 'qbo-gcal-booking' ),
		);
	}

	/**
	 * Render.
	 *
	 * @param string $type    Type.
	 * @param array  $booking Booking.
	 * @param array  $ctx     Context.
	 * @return array{subject:string, html:string}|null
	 */
	public static function render( string $type, array $booking, array $ctx ): ?array {
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$service = Services::get( $booking['service_id'] );
		$when    = self::when( $booking );
		$admin   = admin_url( 'admin.php?page=qgb-bookings&booking=' . $booking['id'] );
		$cur     = $booking['currency'];
		$status  = ! empty( $ctx['access_key'] ) ? Booking_Manager::status_url( $booking['public_ref'], $ctx['access_key'] ) : '';

		$details = self::details( $booking, $service, $when );
		$p       = static fn( string $t ) => '<p>' . $t . '</p>';
		$btn     = static fn( string $url, string $label ) => '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:12px 20px;background:#1d4ed8;color:#fff;text-decoration:none;border-radius:6px">' . esc_html( $label ) . '</a></p>';
		$hello   = $p( sprintf( esc_html__( 'Hi %s,', 'qbo-gcal-booking' ), esc_html( $booking['customer_name'] ) ) );

		switch ( $type ) {
			case 'booking_received':
				$subject = sprintf( __( 'Complete your booking — %s', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( sprintf( esc_html__( 'We are holding your time for a short while. Your booking is confirmed once QuickBooks verifies your payment of %s.', 'qbo-gcal-booking' ), esc_html( Money::format( $booking['due_now'], $cur ) ) ) ) . $details . ( $status ? $btn( $status, __( 'View booking & pay', 'qbo-gcal-booking' ) ) : '' );
				break;
			case 'pending_approval':
				$subject = sprintf( __( 'Booking request received — %s', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( esc_html__( 'We received your booking request. We will email you once a team member confirms it.', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'booking_confirmed':
				$subject = sprintf( __( 'Booking confirmed — %s', 'qbo-gcal-booking' ), $site );
				$extra   = '';
				if ( Money::cents( $booking['balance_due'] ) > 0 ) {
					$extra = 'deposit_online' === $booking['payment_option']
						? $p( esc_html__( 'We will email you a secure link to pay the remaining balance online.', 'qbo-gcal-booking' ) )
						: $p( sprintf( esc_html__( 'Amount due on-site: %s', 'qbo-gcal-booking' ), '<strong>' . esc_html( Money::format( $booking['balance_due'], $cur ) ) . '</strong>' ) );
				}
				$body = $hello . $p( esc_html__( 'Your booking is confirmed.', 'qbo-gcal-booking' ) ) . $details . $extra;
				break;
			case 'balance_link':
				$subject = sprintf( __( 'Pay your remaining balance — %s', 'qbo-gcal-booking' ), $site );
				$expires = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $ctx['expires_at'] . ' UTC' ), Settings::timezone() );
				$body    = $hello . $p( sprintf( esc_html__( 'Your remaining balance is %1$s. This secure link expires on %2$s.', 'qbo-gcal-booking' ), esc_html( Money::format( $booking['balance_due'], $cur ) ), esc_html( $expires ) ) ) . $btn( $ctx['url'], __( 'Pay balance', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'paid_in_full':
				$subject = sprintf( __( 'Paid in full — thank you! (%s)', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( esc_html__( 'We received your full payment. Nothing more is due.', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'hold_expired':
				$subject = sprintf( __( 'Your reserved time was released — %s', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( esc_html__( 'We did not receive payment in time, so the reserved time was released. Please book again if you still need an appointment.', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'late_payment_customer':
				$subject = sprintf( __( 'We received your payment — action needed (%s)', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( esc_html__( 'Your payment arrived after your reservation expired and that time has since been booked. Your payment is safe; our team will contact you to rebook or refund.', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'rescheduled':
				$subject = sprintf( __( 'Your booking time has changed — %s', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( esc_html__( 'Your booking has been moved to the new time below.', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'cancelled':
				$subject = sprintf( __( 'Booking cancelled — %s', 'qbo-gcal-booking' ), $site );
				$body    = $hello . $p( esc_html__( 'Your booking has been cancelled. If you paid, we will contact you about any refund.', 'qbo-gcal-booking' ) ) . $details;
				break;
			case 'admin_new_booking':
				$subject = sprintf( '[%s] New confirmed booking %s', $site, $booking['public_ref'] );
				$body    = $details . $btn( $admin, 'Open booking' );
				break;
			case 'admin_approval_needed':
				$subject = sprintf( '[%s] Booking %s needs approval', $site, $booking['public_ref'] );
				$body    = $details . $btn( $admin, 'Review & approve' );
				break;
			case 'admin_review':
				$subject = sprintf( '[%s] Booking %s needs review', $site, $booking['public_ref'] );
				$items   = '';
				foreach ( $booking['review_flags'] as $flag ) {
					if ( empty( $flag['resolved_at'] ) ) {
						$items .= '<li>' . esc_html( $flag['message'] ) . '</li>';
					}
				}
				$body = '<ul>' . $items . '</ul>' . $details . $btn( $admin, 'Open booking' );
				break;
			default:
				return null;
		}

		ob_start();
		$template = locate_template( 'qbo-gcal-booking/emails/layout.php' ) ?: QGB_PATH . 'templates/emails/layout.php';
		$title    = $subject;
		include $template;
		return array(
			'subject' => $subject,
			'html'    => (string) ob_get_clean(),
		);
	}

	/**
	 * Local date/time string.
	 *
	 * @param array $booking Booking.
	 * @return string
	 */
	public static function when( array $booking ): string {
		$tz = Settings::timezone();
		$s  = strtotime( $booking['start_utc'] . ' UTC' );
		return wp_date( get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), $s, $tz ) . ' (' . wp_date( 'T', $s, $tz ) . ')';
	}

	/**
	 * Details table.
	 *
	 * @param array      $booking Booking.
	 * @param array|null $service Service.
	 * @param string     $when    When.
	 * @return string
	 */
	private static function details( array $booking, ?array $service, string $when ): string {
		$cur  = $booking['currency'];
		$rows = array(
			__( 'Reference', 'qbo-gcal-booking' ) => $booking['public_ref'],
			__( 'Service', 'qbo-gcal-booking' )   => $service['name'] ?? '',
			__( 'When', 'qbo-gcal-booking' )      => $when,
			__( 'Payment', 'qbo-gcal-booking' )   => self::option_labels()[ $booking['payment_option'] ] ?? $booking['payment_option'],
			__( 'Total', 'qbo-gcal-booking' )     => Money::format( $booking['total'], $cur ) . ( Money::cents( $booking['tax_total'] ) > 0 ? ' (' . sprintf( __( 'incl. %s tax', 'qbo-gcal-booking' ), Money::format( $booking['tax_total'], $cur ) ) . ')' : '' ),
			__( 'Paid', 'qbo-gcal-booking' )      => Money::format( $booking['amount_paid'], $cur ),
			__( 'Balance', 'qbo-gcal-booking' )   => Money::format( $booking['balance_due'], $cur ),
		);
		$html = '<table cellpadding="6" style="border-collapse:collapse;margin:16px 0">';
		foreach ( $rows as $label => $value ) {
			$html .= '<tr><td style="color:#555;border-bottom:1px solid #eee">' . esc_html( $label ) . '</td><td style="border-bottom:1px solid #eee"><strong>' . esc_html( (string) $value ) . '</strong></td></tr>';
		}
		return $html . '</table>';
	}
}
