<?php
/**
 * Strict-cutoff balance payments through the QuickBooks Payments API.
 *
 * Card data is tokenized in the customer's browser directly against Intuit's tokens
 * endpoint; this server only ever receives the one-time token. The cutoff (link expiry /
 * revocation) and the live QuickBooks balance are checked server-side, under a per-invoice
 * lock, immediately before the charge. The charge uses a deterministic Request-Id and is
 * then applied to the balance invoice as a QBO Payment (retried durably if that step fails).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Quickbooks;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Balance_Links;
use QboGcalBooking\Booking_Exception;
use QboGcalBooking\Bookings;
use QboGcalBooking\Clock;
use QboGcalBooking\Jobs;
use QboGcalBooking\Logger;
use QboGcalBooking\Money;
use QboGcalBooking\Schema;
use QboGcalBooking\Settings;
use QboGcalBooking\Token_Store;

defined( 'ABSPATH' ) || exit;

class Qbo_Payments {
	/**
	 * Charge the current balance for a balance link.
	 *
	 * @param string $link_token Website balance link token.
	 * @param string $card_token Intuit one-time card token.
	 * @return array{status:string, amount:float, message:string}
	 * @throws Booking_Exception On validation failure or decline.
	 */
	public static function charge_balance( string $link_token, string $card_token ): array {
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{8,200}$/', $card_token ) ) {
			throw new Booking_Exception( 'invalid_card_token', __( 'Card details could not be processed. Please try again.', 'qbo-gcal-booking' ) );
		}
		$link = Balance_Links::validate( $link_token );
		$row  = Bookings::invoices( (int) $link['booking_id'] )[ $link['invoice_kind'] ] ?? null;
		if ( ! $row || empty( $row['qbo_invoice_id'] ) ) {
			throw new Booking_Exception( 'invoice_unavailable', __( 'This invoice is not available yet. Please contact us.', 'qbo-gcal-booking' ) );
		}

		return Token_Store::with_lock(
			'charge_' . $row['id'],
			static function () use ( $link_token, $card_token, $row ) {
				// Re-validate inside the lock: the cutoff is enforced at the moment of charging.
				Balance_Links::validate( $link_token );
				$invoices = new Qbo_Invoices();
				$fresh    = $invoices->refresh( (int) $row['id'] );
				$amount   = (float) $fresh['qbo_balance'];
				if ( Money::cents( $amount ) <= 0 ) {
					return array(
						'status'  => 'paid',
						'amount'  => 0.0,
						'message' => __( 'This balance has already been paid.', 'qbo-gcal-booking' ),
					);
				}

				$client     = new Qbo_Client();
				$request_id = Qbo_Invoices::request_id( 'charge|' . $row['id'] . '|' . hash( 'sha256', $card_token ) );
				$booking    = Bookings::get( (int) $row['booking_id'] );
				try {
					$charge = $client->payments(
						'POST',
						'charges',
						array(
							'amount'      => number_format( $amount, 2, '.', '' ),
							'currency'    => (string) Settings::get( 'currency', 'USD' ),
							'token'       => $card_token,
							'capture'     => true,
							'description' => 'Balance for booking ' . $booking['public_ref'],
							'context'     => array(
								'mobile'      => false,
								'isEcommerce' => true,
							),
						),
						$request_id
					);
				} catch ( Api_Exception $e ) {
					Logger::warning( 'qbo', 'Balance charge failed: ' . $e->getMessage(), array(), (int) $row['booking_id'] );
					throw new Booking_Exception( 'charge_failed', __( 'Your card could not be charged. Please check the details or try another card.', 'qbo-gcal-booking' ), 402 );
				}

				if ( 'CAPTURED' !== ( $charge['status'] ?? '' ) || empty( $charge['id'] ) ) {
					Logger::warning( 'qbo', 'Balance charge not captured', array( 'status' => $charge['status'] ?? '' ), (int) $row['booking_id'] );
					throw new Booking_Exception( 'charge_declined', __( 'Your card was declined. Please try another card.', 'qbo-gcal-booking' ), 402 );
				}

				global $wpdb;
				$now = Clock::mysql();
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						'INSERT IGNORE INTO ' . Schema::table( 'payments' ) . " (booking_id, invoice_id, qbo_payment_id, qbo_charge_id, amount, source, state, txn_date, created_at, updated_at) VALUES (%d, %d, %s, %s, %s, 'api_charge', 'pending_apply', %s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
						$row['booking_id'],
						$row['id'],
						'charge:' . $charge['id'],
						$charge['id'],
						$amount,
						gmdate( 'Y-m-d' ),
						$now,
						$now
					)
				);
				Logger::info( 'qbo', 'Balance charge captured', array( 'charge_id' => $charge['id'], 'amount' => $amount ), (int) $row['booking_id'] );

				try {
					$invoices->apply_charge( (int) $row['id'], (string) $charge['id'], $amount );
					Qbo_Sync::recompute_booking( (int) $row['booking_id'] );
				} catch ( \Throwable $e ) {
					Jobs::enqueue(
						'qbo_apply_charge',
						array(
							'invoice_row_id' => (int) $row['id'],
							'charge_id'      => (string) $charge['id'],
							'amount'         => $amount,
						),
						'qbo_apply_charge:' . $charge['id'],
						30,
						20
					);
					Logger::error( 'qbo', 'Charge captured but applying it to the invoice failed; queued for retry: ' . $e->getMessage(), array(), (int) $row['booking_id'] );
				}
				return array(
					'status'  => 'captured',
					'amount'  => $amount,
					'message' => __( 'Thank you — your payment was received.', 'qbo-gcal-booking' ),
				);
			}
		);
	}
}
