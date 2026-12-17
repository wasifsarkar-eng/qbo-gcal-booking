<?php
/**
 * QuickBooks customers, invoices and payments for bookings.
 *
 * Idempotency: every create uses a deterministic Intuit `requestid`, a local row with a
 * UNIQUE(booking_id, kind) constraint, and a DocNumber lookup fallback, so retries after
 * timeouts or crashes never create duplicate invoices or payments.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Quickbooks;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Bookings;
use QboGcalBooking\Clock;
use QboGcalBooking\Logger;
use QboGcalBooking\Money;
use QboGcalBooking\Schema;
use QboGcalBooking\Services;
use QboGcalBooking\Settings;

defined( 'ABSPATH' ) || exit;

class Qbo_Invoices {
	/**
	 * Client.
	 *
	 * @var Qbo_Client
	 */
	private Qbo_Client $client;

	/**
	 * Constructor.
	 *
	 * @param Qbo_Client|null $client Client.
	 */
	public function __construct( ?Qbo_Client $client = null ) {
		$this->client = $client ?? new Qbo_Client();
	}

	/**
	 * Deterministic UUID-shaped idempotency key.
	 *
	 * @param string $seed Seed.
	 * @return string
	 */
	public static function request_id( string $seed ): string {
		$h = md5( 'qgb|' . home_url() . '|' . $seed );
		return sprintf( '%s-%s-%s-%s-%s', substr( $h, 0, 8 ), substr( $h, 8, 4 ), substr( $h, 12, 4 ), substr( $h, 16, 4 ), substr( $h, 20, 12 ) );
	}

	/**
	 * Find or create the QBO customer for a booking.
	 *
	 * @param array $booking Booking.
	 * @return string Customer Id.
	 */
	public function ensure_customer( array $booking ): string {
		if ( ! empty( $booking['qbo_customer_id'] ) ) {
			return $booking['qbo_customer_id'];
		}
		$email    = $booking['customer_email'];
		$existing = $this->client->query( sprintf( "select * from Customer where PrimaryEmailAddr = '%s'", self::escape( $email ) ) )['Customer'][0] ?? null;

		if ( $existing ) {
			$id = (string) $existing['Id'];
		} else {
			$name  = trim( $booking['customer_name'] );
			$parts = preg_split( '/\s+/', $name, 2 );
			$body  = array(
				'DisplayName'      => substr( $name . ' (' . $email . ')', 0, 500 ),
				'GivenName'        => substr( $parts[0] ?? '', 0, 100 ),
				'FamilyName'       => substr( $parts[1] ?? '', 0, 100 ),
				'PrimaryEmailAddr' => array( 'Address' => $email ),
			);
			if ( '' !== $booking['customer_phone'] ) {
				$body['PrimaryPhone'] = array( 'FreeFormNumber' => $booking['customer_phone'] );
			}
			$id = (string) $this->client->post( 'customer', $body, self::request_id( 'customer|' . strtolower( $email ) ) )['Customer']['Id'];
			Logger::info( 'qbo', 'Created QuickBooks customer', array( 'customer_id' => $id ), $booking['id'] );
		}
		Bookings::update( $booking['id'], array( 'qbo_customer_id' => $id ) );
		return $id;
	}

	/**
	 * Ensure the local invoice row and the QBO invoice exist.
	 *
	 * @param int    $booking_id Booking.
	 * @param string $kind       deposit|balance|full.
	 * @return array Invoice row.
	 * @throws Api_Exception On QBO failure.
	 */
	public function ensure_invoice( int $booking_id, string $kind ): array {
		global $wpdb;
		$booking = Bookings::get( $booking_id );
		$table   = Schema::table( 'invoices' );
		$snap    = json_decode( (string) $booking['pricing_snapshot'], true );
		$part    = $snap['invoices'][ $kind ] ?? null;
		if ( ! $part ) {
			throw new Api_Exception( "Booking {$booking_id} has no {$kind} invoice in its pricing", 0, false );
		}

		$online = $this->is_online_payable( $booking['payment_option'], $kind );
		$now    = Clock::mysql();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO $table (booking_id, kind, request_id, doc_number, online_payable, expected_net, expected_tax, expected_total, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, %s, %s, %s, 'pending', %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$booking_id,
				$kind,
				self::request_id( 'invoice|' . $booking['public_ref'] . '|' . $kind ),
				self::doc_number( $booking, $kind ),
				$online ? 1 : 0,
				$part['net'],
				$part['tax'],
				$part['total'],
				$now,
				$now
			)
		);
		$row = Bookings::invoices( $booking_id )[ $kind ];
		if ( ! empty( $row['qbo_invoice_id'] ) ) {
			return $row;
		}

		$customer_id = $this->ensure_customer( $booking );
		$found = $this->client->query( sprintf( "select * from Invoice where DocNumber = '%s'", self::escape( $row['doc_number'] ) ) )['Invoice'][0] ?? null;
		if ( $found && false === strpos( (string) ( $found['PrivateNote'] ?? '' ), $booking['public_ref'] ) ) {
			throw new Api_Exception( "QuickBooks already has an unrelated invoice numbered {$row['doc_number']}", 0, false );
		}
		$invoice     = $found ?? ( $this->client->post( 'invoice', $this->invoice_body( $booking, $row, $customer_id ), $row['request_id'] )['Invoice'] ?? array() );
		if ( empty( $invoice['Id'] ) ) {
			throw new Api_Exception( 'QuickBooks did not return an invoice Id', 0, true );
		}

		$this->apply_invoice( $row, $invoice );
		Logger::info( 'qbo', sprintf( 'QuickBooks %s invoice %s ready', $kind, $invoice['DocNumber'] ?? $invoice['Id'] ), array( 'invoice_id' => $invoice['Id'], 'total' => $invoice['TotalAmt'] ?? null ), $booking_id );

		if ( ! Money::equals( $invoice['TotalAmt'] ?? 0, $row['expected_total'] ) ) {
			Bookings::flag( $booking_id, 'qbo_total_mismatch_' . $kind, sprintf( 'QuickBooks %s invoice total %s differs from website quote %s (QuickBooks tax settings are authoritative).', $kind, $invoice['TotalAmt'] ?? '?', $row['expected_total'] ) );
		}

		if ( $online ) {
			$this->refresh_link( (int) $row['id'] );
			if ( Settings::get( 'qbo_send_invoice_email' ) ) {
				$this->send( (int) $row['id'] );
			}
		}
		return Bookings::invoices( $booking_id )[ $kind ];
	}

	/**
	 * Whether QuickBooks-hosted online payment is enabled on this invoice.
	 *
	 * In strict balance mode the balance invoice is NOT online-payable through QuickBooks,
	 * because a hosted invoice link stays payable until the invoice is paid or voided and the
	 * website cannot enforce a cutoff on it; the balance is charged via the Payments API instead.
	 *
	 * @param string $option Payment option.
	 * @param string $kind   Invoice kind.
	 * @return bool
	 */
	public function is_online_payable( string $option, string $kind ): bool {
		switch ( $kind ) {
			case 'deposit':
				return true;
			case 'balance':
				return 'deposit_online' === $option && 'strict_api' !== Settings::get( 'balance_payment_mode' );
			default:
				return 'full_online' === $option;
		}
	}

	/**
	 * Build the QBO invoice payload.
	 *
	 * @param array  $booking     Booking.
	 * @param array  $row         Invoice row.
	 * @param string $customer_id Customer.
	 * @return array
	 * @throws Api_Exception When the service has no QuickBooks item.
	 */
	private function invoice_body( array $booking, array $row, string $customer_id ): array {
		$service = Services::get( $booking['service_id'] );
		if ( empty( $service['qbo_item_id'] ) ) {
			throw new Api_Exception( "Service {$service['name']} is not linked to a QuickBooks service item", 0, false );
		}
		$tz         = Settings::timezone();
		$start      = Clock::utc( $booking['start_utc'] )->setTimezone( $tz );
		$labels     = array(
			'deposit' => 'Deposit',
			'balance' => 'Balance',
			'full'    => 'Service',
		);
		$tax_mode   = Settings::get( 'tax_mode' );
		$tax_code   = (string) Settings::get( 'qbo_tax_code_id' );
		$global_tax = 'global' === Settings::get( 'qbo_tax_region', 'us' );
		$line_tax   = $service['taxable'] ? ( $global_tax && '' !== $tax_code ? $tax_code : 'TAX' ) : ( $global_tax ? $tax_code : 'NON' );
		$siblings   = 'full' === $row['kind'] ? '' : sprintf( ' Linked invoices: %s, %s.', self::doc_number( $booking, 'deposit' ), self::doc_number( $booking, 'balance' ) );
		$detail     = array(
			'ItemRef'     => array( 'value' => $service['qbo_item_id'] ),
			'Qty'         => 1,
			'UnitPrice'   => (float) $row['expected_net'],
			'ServiceDate' => $start->format( 'Y-m-d' ),
		);
		if ( '' !== $line_tax ) {
			$detail['TaxCodeRef'] = array( 'value' => $line_tax );
		}

		$body = array(
			'DocNumber'                    => $row['doc_number'],
			'CustomerRef'                  => array( 'value' => $customer_id ),
			'TxnDate'                      => Clock::now()->setTimezone( $tz )->format( 'Y-m-d' ),
			'DueDate'                      => ( 'balance' === $row['kind'] ? $start : Clock::now()->setTimezone( $tz ) )->format( 'Y-m-d' ),
			'BillEmail'                    => array( 'Address' => $booking['customer_email'] ),
			'AllowOnlineCreditCardPayment' => (bool) $row['online_payable'],
			'AllowOnlineACHPayment'        => (bool) $row['online_payable'],
			'PrivateNote'                  => sprintf( 'Website booking %s — %s invoice.%s', $booking['public_ref'], strtolower( $labels[ $row['kind'] ] ), $siblings ),
			'CustomerMemo'                 => array( 'value' => sprintf( '%s for %s on %s (booking %s)', $labels[ $row['kind'] ], $service['name'], $start->format( 'M j, Y g:i a T' ), $booking['public_ref'] ) ),
			'Line'                         => array(
				array(
					'DetailType'          => 'SalesItemLineDetail',
					'Amount'              => (float) $row['expected_net'],
					'Description'         => sprintf( '%s — %s (%s)', $service['name'], $labels[ $row['kind'] ], $start->format( 'M j, Y g:i a' ) ),
					'SalesItemLineDetail' => $detail,
				),
			),
		);
		if ( 'qbo_tax_code' === $tax_mode && '' !== $tax_code && ! $global_tax ) {
			$body['TxnTaxDetail'] = array( 'TxnTaxCodeRef' => array( 'value' => $tax_code ) );
		}
		// QuickBooks computes tax on each invoice itself; a 1-cent split-rounding difference is
		// detected after creation (qbo_total_mismatch flag) — see docs/ACCOUNTING.md.
		return $body;
	}

	/**
	 * Fetch the authoritative invoice and update local state.
	 *
	 * @param int $invoice_row_id Local invoice row.
	 * @return array Updated row.
	 */
	public function refresh( int $invoice_row_id ): array {
		$row = self::row( $invoice_row_id );
		if ( empty( $row['qbo_invoice_id'] ) ) {
			return $row;
		}
		try {
			$invoice = $this->client->get( 'invoice/' . rawurlencode( $row['qbo_invoice_id'] ) )['Invoice'] ?? array();
		} catch ( Api_Exception $e ) {
			if ( in_array( $e->status, array( 400, 404 ), true ) && false !== strpos( $e->getMessage(), 'Object Not Found' ) ) {
				$this->update_row( $invoice_row_id, array( 'status' => 'deleted', 'qbo_balance' => 0 ) );
				Bookings::flag( (int) $row['booking_id'], 'invoice_deleted_' . $row['kind'], sprintf( 'The %s invoice was deleted in QuickBooks.', $row['kind'] ) );
				return self::row( $invoice_row_id );
			}
			throw $e;
		}
		$this->apply_invoice( $row, $invoice );
		$this->sync_linked_payments( self::row( $invoice_row_id ), $invoice );
		return self::row( $invoice_row_id );
	}

	/**
	 * Refresh the hosted checkout link (requires BillEmail + online payment enabled + QB Payments).
	 *
	 * @param int $invoice_row_id Row.
	 * @return string|null
	 */
	public function refresh_link( int $invoice_row_id ): ?string {
		$row = self::row( $invoice_row_id );
		if ( empty( $row['qbo_invoice_id'] ) || ! $row['online_payable'] ) {
			return null;
		}
		$invoice = $this->client->get( 'invoice/' . rawurlencode( $row['qbo_invoice_id'] ), array( 'include' => 'invoiceLink' ) )['Invoice'] ?? array();
		$this->apply_invoice( $row, $invoice );
		$link = $invoice['InvoiceLink'] ?? '';
		if ( '' === $link ) {
			Logger::warning( 'qbo', 'QuickBooks returned no InvoiceLink. Check that QuickBooks Payments is active and online card payments are enabled for this company.', array( 'invoice_id' => $row['qbo_invoice_id'] ), (int) $row['booking_id'] );
			update_option( 'qgb_qbo_invoice_link_status', array( 'ok' => false, 'checked_at' => Clock::mysql() ), false );
			return null;
		}
		update_option( 'qgb_qbo_invoice_link_status', array( 'ok' => true, 'checked_at' => Clock::mysql() ), false );
		$this->update_row( $invoice_row_id, array( 'invoice_link' => esc_url_raw( $link ) ) );
		return $link;
	}

	/**
	 * Email the invoice from QuickBooks.
	 *
	 * @param int $invoice_row_id Row.
	 * @return void
	 */
	public function send( int $invoice_row_id ): void {
		$row     = self::row( $invoice_row_id );
		$booking = Bookings::get( (int) $row['booking_id'] );
		$this->client->post( 'invoice/' . rawurlencode( $row['qbo_invoice_id'] ) . '/send', array(), null, array( 'sendTo' => $booking['customer_email'] ) );
	}

	/**
	 * Void an invoice only if QuickBooks confirms nothing has been paid on it.
	 *
	 * @param int $invoice_row_id Row.
	 * @return bool Voided.
	 */
	public function void_if_unpaid( int $invoice_row_id ): bool {
		$row = $this->refresh( $invoice_row_id );
		if ( empty( $row['qbo_invoice_id'] ) || in_array( $row['status'], array( 'voided', 'deleted' ), true ) ) {
			return false;
		}
		if ( ! Money::equals( $row['qbo_balance'], $row['qbo_total'] ) || Money::cents( $row['qbo_total'] ) <= 0 ) {
			return false;
		}
		$this->client->post(
			'invoice',
			array(
				'Id'        => $row['qbo_invoice_id'],
				'SyncToken' => $row['qbo_sync_token'],
			),
			null,
			array( 'operation' => 'void' )
		);
		$this->update_row(
			$invoice_row_id,
			array(
				'status'      => 'voided',
				'qbo_balance' => 0,
			)
		);
		Logger::info( 'qbo', sprintf( 'Voided unpaid %s invoice', $row['kind'] ), array( 'invoice_id' => $row['qbo_invoice_id'] ), (int) $row['booking_id'] );
		return true;
	}

	/**
	 * Record a staff-collected on-site payment against an invoice in QuickBooks.
	 *
	 * @param int    $invoice_row_id Row.
	 * @param float  $amount         Amount.
	 * @param string $idempotency    Unique per staff submission.
	 * @param string $note           Memo.
	 * @return string Payment Id.
	 * @throws Api_Exception When the amount exceeds the QuickBooks balance.
	 */
	public function record_payment( int $invoice_row_id, float $amount, string $idempotency, string $note = '' ): string {
		$row = $this->refresh( $invoice_row_id );
		if ( Money::cents( $amount ) <= 0 || Money::cents( $amount ) > Money::cents( $row['qbo_balance'] ) ) {
			throw new Api_Exception( sprintf( 'Amount must be between 0.01 and the QuickBooks balance (%s).', $row['qbo_balance'] ), 0, false );
		}
		$booking = Bookings::get( (int) $row['booking_id'] );
		$body    = array(
			'CustomerRef' => array( 'value' => $booking['qbo_customer_id'] ),
			'TotalAmt'    => $amount,
			'PrivateNote' => trim( 'On-site payment for booking ' . $booking['public_ref'] . '. ' . $note ),
			'Line'        => array(
				array(
					'Amount'    => $amount,
					'LinkedTxn' => array(
						array(
							'TxnId'   => $row['qbo_invoice_id'],
							'TxnType' => 'Invoice',
						),
					),
				),
			),
		);
		if ( Settings::get( 'qbo_onsite_payment_method' ) ) {
			$body['PaymentMethodRef'] = array( 'value' => (string) Settings::get( 'qbo_onsite_payment_method' ) );
		}
		if ( Settings::get( 'qbo_deposit_account_id' ) ) {
			$body['DepositToAccountRef'] = array( 'value' => (string) Settings::get( 'qbo_deposit_account_id' ) );
		}
		$payment = $this->client->post( 'payment', $body, self::request_id( 'onsite|' . $idempotency ) )['Payment'];
		Logger::info( 'qbo', 'Recorded on-site payment in QuickBooks', array( 'payment_id' => $payment['Id'], 'amount' => $amount ), (int) $row['booking_id'] );
		$this->refresh( $invoice_row_id );
		return (string) $payment['Id'];
	}

	/**
	 * Apply a Payments API charge to the invoice as a QBO Payment (strict balance mode).
	 *
	 * @param int    $invoice_row_id Row.
	 * @param string $charge_id      Captured charge id.
	 * @param float  $amount         Amount.
	 * @return string Payment Id.
	 */
	public function apply_charge( int $invoice_row_id, string $charge_id, float $amount ): string {
		global $wpdb;
		$row     = self::row( $invoice_row_id );
		$booking = Bookings::get( (int) $row['booking_id'] );
		$body    = array(
			'CustomerRef'       => array( 'value' => $booking['qbo_customer_id'] ),
			'TotalAmt'          => $amount,
			'TxnSource'         => 'IntuitPayment',
			'PrivateNote'       => 'Online balance payment for booking ' . $booking['public_ref'] . ' (charge ' . $charge_id . ')',
			'CreditCardPayment' => array(
				'CreditChargeInfo'     => array( 'ProcessPayment' => true ),
				'CreditChargeResponse' => array(
					'CCTransId' => $charge_id,
					'Status'    => 'Completed',
				),
			),
			'Line'              => array(
				array(
					'Amount'    => $amount,
					'LinkedTxn' => array(
						array(
							'TxnId'   => $row['qbo_invoice_id'],
							'TxnType' => 'Invoice',
						),
					),
				),
			),
		);
		if ( Settings::get( 'qbo_deposit_account_id' ) ) {
			$body['DepositToAccountRef'] = array( 'value' => (string) Settings::get( 'qbo_deposit_account_id' ) );
		}
		$payment = $this->client->post( 'payment', $body, self::request_id( 'charge|' . $charge_id ) )['Payment'];
		$wpdb->update(
			Schema::table( 'payments' ),
			array(
				'qbo_payment_id' => (string) $payment['Id'],
				'state'          => 'applied',
				'updated_at'     => Clock::mysql(),
			),
			array(
				'qbo_charge_id' => $charge_id,
				'invoice_id'    => $invoice_row_id,
			)
		);
		$this->refresh( $invoice_row_id );
		return (string) $payment['Id'];
	}

	/**
	 * Record payments linked to an invoice (amount applied to this invoice only).
	 *
	 * @param array $row     Invoice row.
	 * @param array $invoice QBO invoice.
	 * @return void
	 */
	private function sync_linked_payments( array $row, array $invoice ): void {
		global $wpdb;
		$table  = Schema::table( 'payments' );
		$linked = array();
		foreach ( $invoice['LinkedTxn'] ?? array() as $txn ) {
			if ( 'Payment' === ( $txn['TxnType'] ?? '' ) ) {
				$linked[] = (string) $txn['TxnId'];
			}
		}

		foreach ( $linked as $payment_id ) {
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE qbo_payment_id = %s AND invoice_id = %d AND state = 'applied'", $payment_id, $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $exists ) {
				continue;
			}
			$payment = $this->client->get( 'payment/' . rawurlencode( $payment_id ) )['Payment'] ?? array();
			$applied = 0;
			foreach ( $payment['Line'] ?? array() as $line ) {
				foreach ( $line['LinkedTxn'] ?? array() as $lt ) {
					if ( 'Invoice' === ( $lt['TxnType'] ?? '' ) && (string) $lt['TxnId'] === (string) $row['qbo_invoice_id'] ) {
						$applied += Money::cents( $line['Amount'] ?? 0 );
					}
				}
			}
			$source = ! empty( $payment['CreditCardPayment']['CreditChargeResponse']['CCTransId'] ) ? 'qbo_online' : 'qbo';
			$now    = Clock::mysql();
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO $table (booking_id, invoice_id, qbo_payment_id, amount, source, state, txn_date, created_at, updated_at) VALUES (%d, %d, %s, %s, %s, 'applied', %s, %s, %s) ON DUPLICATE KEY UPDATE amount = VALUES(amount), state = 'applied', updated_at = VALUES(updated_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$row['booking_id'],
					$row['id'],
					$payment_id,
					Money::amount( $applied ),
					$source,
					$payment['TxnDate'] ?? gmdate( 'Y-m-d' ),
					$now,
					$now
				)
			);
			Logger::info( 'qbo', sprintf( 'Payment %s of %s applied to %s invoice', $payment_id, Money::amount( $applied ), $row['kind'] ), array(), (int) $row['booking_id'] );
		}

		// Payments removed/unlinked in QuickBooks.
		$known = $wpdb->get_col( $wpdb->prepare( "SELECT qbo_payment_id FROM $table WHERE invoice_id = %d AND state = 'applied' AND qbo_payment_id NOT LIKE %s", $row['id'], 'charge:%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( array_diff( $known, $linked ) as $gone ) {
			$wpdb->update(
				$table,
				array(
					'state'      => 'removed',
					'updated_at' => Clock::mysql(),
				),
				array(
					'qbo_payment_id' => $gone,
					'invoice_id'     => $row['id'],
				)
			);
			Logger::warning( 'qbo', "Payment $gone is no longer applied to the {$row['kind']} invoice in QuickBooks", array(), (int) $row['booking_id'] );
		}
	}

	/**
	 * Map QBO invoice onto local row.
	 *
	 * @param array $row     Row.
	 * @param array $invoice QBO invoice.
	 * @return void
	 */
	private function apply_invoice( array $row, array $invoice ): void {
		$total   = (float) ( $invoice['TotalAmt'] ?? 0 );
		$balance = (float) ( $invoice['Balance'] ?? 0 );
		$voided  = Money::cents( $total ) === 0 && false !== stripos( (string) ( $invoice['PrivateNote'] ?? '' ), 'voided' );
		$status  = $voided ? 'voided' : ( Money::cents( $balance ) <= 0 && Money::cents( $total ) > 0 ? 'paid' : ( Money::cents( $balance ) < Money::cents( $total ) ? 'partial' : 'open' ) );
		$this->update_row(
			(int) $row['id'],
			array(
				'qbo_invoice_id'  => (string) $invoice['Id'],
				'qbo_sync_token'  => (string) ( $invoice['SyncToken'] ?? '0' ),
				'qbo_total'       => $total,
				'qbo_balance'     => $balance,
				'status'          => $status,
				'last_fetched_at' => Clock::mysql(),
			)
		);
	}

	/**
	 * Find local invoice row by QBO id.
	 *
	 * @param string $qbo_invoice_id QBO id.
	 * @return array|null
	 */
	public static function find_by_qbo_id( string $qbo_invoice_id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'invoices' ) . ' WHERE qbo_invoice_id = %s', $qbo_invoice_id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Local row.
	 *
	 * @param int $id Row.
	 * @return array
	 */
	public static function row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'invoices' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Update row.
	 *
	 * @param int   $id   Row.
	 * @param array $data Data.
	 * @return void
	 */
	private function update_row( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = Clock::mysql();
		$wpdb->update( Schema::table( 'invoices' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Invoice DocNumber (max 21 chars).
	 *
	 * @param array  $booking Booking.
	 * @param string $kind    Kind.
	 * @return string
	 */
	public static function doc_number( array $booking, string $kind ): string {
		$suffix = array(
			'deposit' => 'D',
			'balance' => 'B',
			'full'    => 'F',
		);
		return substr( $booking['public_ref'], 0, 18 ) . '-' . $suffix[ $kind ];
	}

	/**
	 * Escape a value for QBO query strings.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function escape( string $value ): string {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value );
	}
}
