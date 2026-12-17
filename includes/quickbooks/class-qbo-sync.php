<?php
/**
 * QuickBooks → website reconciliation.
 *
 * Every path (webhook, Change Data Capture poll, sweep, manual refresh) ends in
 * recompute_booking(), which derives payment state ONLY from invoices re-fetched from
 * QuickBooks. Order of notifications therefore does not matter and replays are harmless.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Quickbooks;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Booking_Manager;
use QboGcalBooking\Bookings;
use QboGcalBooking\Clock;
use QboGcalBooking\Logger;
use QboGcalBooking\Money;
use QboGcalBooking\Schema;

defined( 'ABSPATH' ) || exit;

class Qbo_Sync {
	/**
	 * Invoices service.
	 *
	 * @var Qbo_Invoices
	 */
	private Qbo_Invoices $invoices;

	/**
	 * Client.
	 *
	 * @var Qbo_Client
	 */
	private Qbo_Client $client;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->client   = new Qbo_Client();
		$this->invoices = new Qbo_Invoices( $this->client );
	}

	/**
	 * Process one changed entity (from webhook or CDC).
	 *
	 * @param string $entity Entity name.
	 * @param string $id     Entity Id.
	 * @return void
	 */
	public function process_entity( string $entity, string $id ): void {
		global $wpdb;
		$entity      = ucfirst( strtolower( $entity ) );
		$invoice_ids = array();

		if ( 'Invoice' === $entity ) {
			$invoice_ids[] = $id;
		} elseif ( 'Payment' === $entity ) {
			try {
				$payment = $this->client->get( 'payment/' . rawurlencode( $id ) )['Payment'] ?? array();
				foreach ( $payment['Line'] ?? array() as $line ) {
					foreach ( $line['LinkedTxn'] ?? array() as $lt ) {
						if ( 'Invoice' === ( $lt['TxnType'] ?? '' ) ) {
							$invoice_ids[] = (string) $lt['TxnId'];
						}
					}
				}
			} catch ( Api_Exception $e ) {
				if ( 0 === $e->status || $e->retryable ) {
					throw $e;
				}
				// Deleted payment: fall through to the invoices we previously linked it to.
			}
			$previous    = $wpdb->get_col( $wpdb->prepare( 'SELECT i.qbo_invoice_id FROM ' . Schema::table( 'payments' ) . ' p JOIN ' . Schema::table( 'invoices' ) . ' i ON i.id = p.invoice_id WHERE p.qbo_payment_id = %s', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$invoice_ids = array_merge( $invoice_ids, $previous );
		} else {
			return;
		}

		$bookings = array();
		foreach ( array_unique( $invoice_ids ) as $qbo_invoice_id ) {
			$row = Qbo_Invoices::find_by_qbo_id( (string) $qbo_invoice_id );
			if ( ! $row ) {
				continue; // Not a website booking invoice.
			}
			$this->invoices->refresh( (int) $row['id'] );
			$bookings[ (int) $row['booking_id'] ] = true;
		}
		foreach ( array_keys( $bookings ) as $booking_id ) {
			self::recompute_booking( $booking_id );
		}
	}

	/**
	 * Refresh all invoices of a booking from QuickBooks and recompute.
	 *
	 * @param int $booking_id Booking.
	 * @return void
	 */
	public function refresh_booking( int $booking_id ): void {
		foreach ( Bookings::invoices( $booking_id ) as $row ) {
			if ( ! empty( $row['qbo_invoice_id'] ) ) {
				$this->invoices->refresh( (int) $row['id'] );
			}
		}
		self::recompute_booking( $booking_id );
	}

	/**
	 * Derive payment state from local copies of authoritative QBO invoices.
	 *
	 * @param int $booking_id Booking.
	 * @return void
	 */
	public static function recompute_booking( int $booking_id ): void {
		$booking = Bookings::get( $booking_id );
		if ( ! $booking ) {
			return;
		}
		$snap     = json_decode( (string) $booking['pricing_snapshot'], true );
		$invoices = Bookings::invoices( $booking_id );
		$paid_c   = 0;
		$due_c    = 0;
		$paid     = array();

		foreach ( (array) ( $snap['invoices'] ?? array() ) as $kind => $part ) {
			$row = $invoices[ $kind ] ?? null;
			if ( $row && null !== $row['qbo_total'] && ! in_array( $row['status'], array( 'voided', 'deleted' ), true ) ) {
				$paid_c        += Money::cents( $row['qbo_total'] ) - Money::cents( $row['qbo_balance'] );
				$due_c         += Money::cents( $row['qbo_balance'] );
				$paid[ $kind ] = Money::cents( $row['qbo_balance'] ) <= 0 && Money::cents( $row['qbo_total'] ) > 0;
			} elseif ( $row && in_array( $row['status'], array( 'voided', 'deleted' ), true ) ) {
				$paid[ $kind ] = false;
			} else {
				$due_c        += Money::cents( $part['total'] );
				$paid[ $kind ] = false;
			}
		}

		if ( $due_c <= 0 && $paid_c > 0 ) {
			$status = 'paid';
		} elseif ( ! empty( $paid['deposit'] ) ) {
			$status = 'deposit_paid';
		} elseif ( $paid_c > 0 ) {
			$status = 'partially_paid';
		} else {
			$status = 'unpaid';
		}

		$previous = $booking['payment_status'];
		Bookings::update(
			$booking_id,
			array(
				'payment_status' => $status,
				'amount_paid'    => Money::amount( $paid_c ),
				'balance_due'    => Money::amount( $due_c ),
			)
		);

		if ( Money::cents( $booking['amount_paid'] ) > $paid_c && in_array( $booking['status'], array( 'confirmed', 'completed' ), true ) ) {
			Bookings::flag( $booking_id, 'payment_reversed', sprintf( 'Recorded payments dropped from %s to %s in QuickBooks (payment deleted, voided or refunded).', $booking['amount_paid'], Money::amount( $paid_c ) ) );
		}

		if ( $previous !== $status || Money::cents( $booking['amount_paid'] ) !== $paid_c ) {
			Logger::info( 'qbo', sprintf( 'Payment status %s → %s (paid %s, due %s)', $previous, $status, Money::amount( $paid_c ), Money::amount( $due_c ) ), array(), $booking_id );
		}
		Booking_Manager::on_payment_update( $booking_id, $paid );
	}

	/**
	 * Change Data Capture poll — recovers missed or failed webhooks (lookback ≤ 30 days).
	 *
	 * @return int Entities processed.
	 */
	public function cdc(): int {
		if ( ! Qbo_Client::is_connected() ) {
			return 0;
		}
		$since = (string) get_option( 'qgb_qbo_cdc_since', '' );
		$floor = Clock::now()->modify( '-29 days' );
		$start = '' === $since ? Clock::now()->modify( '-1 day' ) : max( $floor, new \DateTimeImmutable( $since ) );
		$now   = Clock::now();

		$response = $this->client->get(
			'cdc',
			array(
				'entities'     => 'Invoice,Payment',
				'changedSince' => $start->format( 'Y-m-d\TH:i:sP' ),
			)
		);
		$count    = 0;
		foreach ( $response['CDCResponse'] ?? array() as $cdc ) {
			foreach ( $cdc['QueryResponse'] ?? array() as $qr ) {
				foreach ( array( 'Invoice', 'Payment' ) as $entity ) {
					foreach ( $qr[ $entity ] ?? array() as $obj ) {
						if ( ! empty( $obj['Id'] ) ) {
							$this->process_entity( $entity, (string) $obj['Id'] );
							++$count;
						}
					}
				}
			}
		}
		// Overlap windows by 5 minutes to tolerate clock skew.
		update_option( 'qgb_qbo_cdc_since', $now->modify( '-5 minutes' )->format( 'c' ), false );
		update_option( 'qgb_qbo_last_reconcile', Clock::mysql(), false );
		return $count;
	}

	/**
	 * Directly re-fetch invoices of bookings still waiting on money (belt and braces).
	 *
	 * @param int $limit Max bookings.
	 * @return int
	 */
	public function sweep( int $limit = 20 ): int {
		global $wpdb;
		$stale = Clock::to_mysql( Clock::now()->modify( '-10 minutes' ) );
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT DISTINCT b.id FROM ' . Schema::table( 'bookings' ) . ' b JOIN ' . Schema::table( 'invoices' ) . " i ON i.booking_id = b.id WHERE i.qbo_invoice_id IS NOT NULL AND i.status IN ('open','partial') AND b.status IN ('pending_payment','confirmed','expired','pending_approval') AND (i.last_fetched_at IS NULL OR i.last_fetched_at < %s) ORDER BY i.last_fetched_at LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$stale,
				$limit
			)
		);
		foreach ( $ids as $id ) {
			$this->refresh_booking( (int) $id );
		}
		return count( $ids );
	}
}
