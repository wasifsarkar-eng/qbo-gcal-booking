<?php
/**
 * Shortcodes: [qgb_booking_form] and [qgb_booking_payment] (status + balance pages).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

use QboGcalBooking\Quickbooks\Qbo_Client;
use QboGcalBooking\Quickbooks\Qbo_Invoices;
use QboGcalBooking\Quickbooks\Qbo_Sync;

defined( 'ABSPATH' ) || exit;

class Frontend {
	/**
	 * Register.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'qgb_booking_form', array( $this, 'booking_form' ) );
		add_shortcode( 'qgb_booking_payment', array( $this, 'payment_page' ) );
		add_action( 'template_redirect', array( $this, 'hosted_redirect' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
	}

	/**
	 * Register assets.
	 *
	 * @return void
	 */
	public function register_assets(): void {
		wp_register_style( 'qgb-frontend', QGB_URL . 'assets/css/frontend.css', array(), QGB_VERSION );
		wp_register_script( 'qgb-booking-form', QGB_URL . 'assets/js/booking-form.js', array(), QGB_VERSION, true );
		wp_register_script( 'qgb-payment', QGB_URL . 'assets/js/payment.js', array(), QGB_VERSION, true );
	}

	/**
	 * Booking form.
	 *
	 * @return string
	 */
	public function booking_form(): string {
		wp_enqueue_style( 'qgb-frontend' );
		wp_enqueue_script( 'qgb-booking-form' );
		wp_localize_script(
			'qgb-booking-form',
			'QGB',
			array(
				'api'     => esc_url_raw( rest_url( Rest_Api::NS ) ),
				'labels'  => Email_Templates::option_labels(),
				'locale'  => str_replace( '_', '-', get_locale() ),
				'i18n'    => array(
					'noSlots'   => __( 'No times available on this day.', 'qbo-gcal-booking' ),
					'loading'   => __( 'Loading…', 'qbo-gcal-booking' ),
					'dueNow'    => __( 'Due now', 'qbo-gcal-booking' ),
					'dueLater'  => __( 'Due later', 'qbo-gcal-booking' ),
					'dueOnsite' => __( 'Due on-site', 'qbo-gcal-booking' ),
					'total'     => __( 'Total', 'qbo-gcal-booking' ),
					'tax'       => __( 'Tax', 'qbo-gcal-booking' ),
					'error'     => __( 'Something went wrong. Please try again.', 'qbo-gcal-booking' ),
				),
			)
		);
		ob_start();
		include self::template( 'booking-form.php' );
		return (string) ob_get_clean();
	}

	/**
	 * Status/balance page.
	 *
	 * @return string
	 */
	public function payment_page(): string {
		wp_enqueue_style( 'qgb-frontend' );
		nocache_headers();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- capability-less public pages authorized by opaque tokens.
		$pay = isset( $_GET['qgb_pay'] ) ? sanitize_text_field( wp_unslash( $_GET['qgb_pay'] ) ) : '';
		$ref = isset( $_GET['qgb_booking'] ) ? sanitize_text_field( wp_unslash( $_GET['qgb_booking'] ) ) : '';
		$key = isset( $_GET['k'] ) ? sanitize_text_field( wp_unslash( $_GET['k'] ) ) : '';
		// phpcs:enable

		ob_start();
		if ( '' !== $pay ) {
			$view = self::balance_view( $pay );
			if ( 'strict' === ( $view['mode'] ?? '' ) ) {
				wp_enqueue_script( 'qgb-payment' );
				wp_localize_script(
					'qgb-payment',
					'QGBPay',
					array(
						'tokensUrl' => Qbo_Client::tokens_url(),
						'chargeUrl' => esc_url_raw( rest_url( Rest_Api::NS . '/balance/charge' ) ),
						'link'      => $pay,
						'error'     => __( 'Payment failed. Please check your card details.', 'qbo-gcal-booking' ),
					)
				);
			}
			include self::template( 'balance-page.php' );
		} elseif ( '' !== $ref ) {
			$booking = Bookings::get_by_ref( $ref );
			if ( ! $booking || ! Bookings::check_access_key( $booking, $key ) ) {
				echo '<div class="qgb-notice qgb-error">' . esc_html__( 'Booking not found.', 'qbo-gcal-booking' ) . '</div>';
			} else {
				wp_enqueue_script( 'qgb-payment' );
				wp_localize_script(
					'qgb-payment',
					'QGBStatus',
					array(
						'url' => esc_url_raw( rest_url( Rest_Api::NS . '/bookings/' . $booking['public_ref'] . '/status' ) . '?k=' . rawurlencode( $key ) ),
					)
				);
				$status = self::status_payload( $booking );
				include self::template( 'status-page.php' );
			}
		}
		return (string) ob_get_clean();
	}

	/**
	 * Hosted mode: validate the website link, fetch a fresh QuickBooks checkout URL and redirect.
	 *
	 * @return void
	 */
	public function hosted_redirect(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['qgb_pay'] ) || empty( $_GET['go'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['qgb_pay'] ) );
		// phpcs:enable
		$view = self::balance_view( $token );
		if ( 'hosted' === ( $view['mode'] ?? '' ) && ! empty( $view['invoice_row_id'] ) ) {
			try {
				$url = ( new Qbo_Invoices() )->refresh_link( (int) $view['invoice_row_id'] );
				if ( $url ) {
					nocache_headers();
					wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- QuickBooks-hosted checkout.
					exit;
				}
			} catch ( \Throwable $e ) {
				Logger::error( 'qbo', 'Could not fetch checkout link: ' . $e->getMessage() );
			}
		}
		wp_safe_redirect( remove_query_arg( 'go' ) );
		exit;
	}

	/**
	 * Build balance page state from a token, using the live QuickBooks balance.
	 *
	 * @param string $token Token.
	 * @return array
	 */
	public static function balance_view( string $token ): array {
		try {
			$link = Balance_Links::validate( $token );
		} catch ( Booking_Exception $e ) {
			return array(
				'state'   => 'error',
				'code'    => $e->error_code,
				'message' => $e->getMessage(),
			);
		}
		$booking = Bookings::get( (int) $link['booking_id'] );
		$row     = Bookings::invoices( $booking['id'] )[ $link['invoice_kind'] ] ?? null;
		if ( ! $row || empty( $row['qbo_invoice_id'] ) ) {
			return array(
				'state'   => 'error',
				'code'    => 'not_ready',
				'message' => __( 'Your invoice is being prepared. Please try again in a few minutes.', 'qbo-gcal-booking' ),
			);
		}
		try {
			$row = ( new Qbo_Invoices() )->refresh( (int) $row['id'] );
			Qbo_Sync::recompute_booking( $booking['id'] );
			$booking = Bookings::get( $booking['id'] );
		} catch ( \Throwable $e ) {
			Logger::error( 'qbo', 'Live balance lookup failed: ' . $e->getMessage(), array(), $booking['id'] );
			return array(
				'state'   => 'error',
				'code'    => 'qbo_unavailable',
				'message' => __( 'We cannot confirm your balance right now. Please try again shortly.', 'qbo-gcal-booking' ),
			);
		}

		$base = array(
			'booking'        => $booking,
			'invoice_row_id' => (int) $row['id'],
			'balance'        => (float) $row['qbo_balance'],
			'expires_at'     => $link['expires_at'],
			'when'           => Email_Templates::when( $booking ),
			'service'        => Services::get( $booking['service_id'] ),
		);
		if ( Money::cents( $row['qbo_balance'] ) <= 0 ) {
			return $base + array( 'state' => 'paid' );
		}
		if ( 'cancelled' === $booking['status'] ) {
			return array(
				'state'   => 'error',
				'code'    => 'cancelled',
				'message' => __( 'This booking was cancelled. Please contact us.', 'qbo-gcal-booking' ),
			);
		}
		return $base + array(
			'state' => 'due',
			'mode'  => $row['online_payable'] ? 'hosted' : ( 'strict_api' === Settings::get( 'balance_payment_mode' ) ? 'strict' : 'offline' ),
		);
	}

	/**
	 * Customer-safe status payload.
	 *
	 * @param array $booking Booking.
	 * @return array
	 */
	public static function status_payload( array $booking ): array {
		$checkout = null;
		$hold     = null;
		if ( 'pending_payment' === $booking['status'] ) {
			$kind     = Pricing::is_deposit( $booking['payment_option'] ) ? 'deposit' : 'full';
			$row      = Bookings::invoices( $booking['id'] )[ $kind ] ?? null;
			$checkout = $row['invoice_link'] ?? null;
			$hold     = $booking['hold_expires_at'] ? max( 0, strtotime( $booking['hold_expires_at'] . ' UTC' ) - Clock::now()->getTimestamp() ) : null;
		}
		$messages = array(
			'pending_payment'  => __( 'Waiting for QuickBooks to confirm your payment. This page updates automatically.', 'qbo-gcal-booking' ),
			'pending_approval' => __( 'Your request was received and is awaiting confirmation by our team.', 'qbo-gcal-booking' ),
			'confirmed'        => __( 'Your booking is confirmed.', 'qbo-gcal-booking' ),
			'expired'          => __( 'Your reservation expired before payment was confirmed.', 'qbo-gcal-booking' ),
			'cancelled'        => __( 'This booking was cancelled.', 'qbo-gcal-booking' ),
			'completed'        => __( 'This booking is complete. Thank you!', 'qbo-gcal-booking' ),
		);
		$service  = Services::get( $booking['service_id'] );
		return array(
			'reference'       => $booking['public_ref'],
			'status'          => $booking['status'],
			'payment_status'  => $booking['payment_status'],
			'message'         => $messages[ $booking['status'] ] ?? '',
			'service'         => $service['name'] ?? '',
			'when'            => Email_Templates::when( $booking ),
			'payment_option'  => Email_Templates::option_labels()[ $booking['payment_option'] ] ?? '',
			'total'           => Money::format( $booking['total'], $booking['currency'] ),
			'paid'            => Money::format( $booking['amount_paid'], $booking['currency'] ),
			'balance'         => Money::format( $booking['balance_due'], $booking['currency'] ),
			'due_now'         => Money::format( $booking['due_now'], $booking['currency'] ),
			'balance_onsite'  => in_array( $booking['payment_option'], array( 'deposit_onsite', 'full_onsite' ), true ),
			'checkout_url'    => $checkout,
			'hold_seconds'    => $hold,
		);
	}

	/**
	 * Theme-overridable template path.
	 *
	 * @param string $name File.
	 * @return string
	 */
	public static function template( string $name ): string {
		return locate_template( 'qbo-gcal-booking/' . $name ) ?: QGB_PATH . 'templates/' . $name;
	}
}
