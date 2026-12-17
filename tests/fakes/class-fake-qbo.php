<?php
/**
 * In-memory QuickBooks Online + Payments API fake (behaviour modelled on Intuit docs:
 * requestid idempotency, InvoiceLink only with BillEmail + online card payment enabled,
 * void => TotalAmt 0 + "Voided" note, CDC, Payments Request-Id idempotency).
 *
 * @package QboGcalBooking\Tests
 */

class Fake_Qbo {
	public array $customers  = array();
	public array $items      = array();
	public array $invoices   = array();
	public array $payments   = array();
	public array $charges    = array();
	public array $request_ids = array();
	public array $changed    = array();
	public array $calls      = array();
	public array $fail_next  = array();
	public int $seq          = 100;
	public float $tax_rate   = 0.0;
	public string $realm     = '9341455000000';
	public bool $after_create_crash = false;

	public function __construct() {
		$this->items['1'] = array( 'Id' => '1', 'Name' => 'Detailing Service', 'Type' => 'Service', 'UnitPrice' => 150, 'Taxable' => false, 'SyncToken' => '0' );
		$this->items['2'] = array( 'Id' => '2', 'Name' => 'Taxable Service', 'Type' => 'Service', 'UnitPrice' => 150, 'Taxable' => true, 'SyncToken' => '0' );
	}

	public function count_calls( string $method, string $pattern ): int {
		return count( array_filter( $this->calls, static fn( $c ) => $c[0] === $method && preg_match( $pattern, $c[1] ) ) );
	}

	private function id(): string {
		return (string) ++$this->seq;
	}

	private function touch( string $entity, string $id ): void {
		$this->changed[] = array( $entity, $id, Qgb_Test::now_ts() );
	}

	/**
	 * Simulate a customer/staff payment recorded in QuickBooks (hosted checkout or manual entry).
	 */
	public function pay_invoice( string $invoice_id, float $amount, bool $manual = false ): string {
		$inv = &$this->invoices[ $invoice_id ];
		$pid = $this->id();
		$this->payments[ $pid ] = array(
			'Id'          => $pid,
			'TotalAmt'    => $amount,
			'CustomerRef' => $inv['CustomerRef'],
			'TxnDate'     => gmdate( 'Y-m-d', Qgb_Test::now_ts() ),
			'Line'        => array( array( 'Amount' => $amount, 'LinkedTxn' => array( array( 'TxnId' => $invoice_id, 'TxnType' => 'Invoice' ) ) ) ),
		) + ( $manual ? array() : array( 'CreditCardPayment' => array( 'CreditChargeResponse' => array( 'CCTransId' => 'hosted-' . $pid ) ) ) );
		$this->apply_payment( $pid );
		return $pid;
	}

	private function apply_payment( string $pid ): void {
		foreach ( $this->payments[ $pid ]['Line'] as $line ) {
			foreach ( $line['LinkedTxn'] as $lt ) {
				$inv               = &$this->invoices[ $lt['TxnId'] ];
				$inv['Balance']    = round( $inv['Balance'] - $line['Amount'], 2 );
				$inv['LinkedTxn'][] = array( 'TxnId' => $pid, 'TxnType' => 'Payment' );
				$inv['SyncToken']  = (string) ( (int) $inv['SyncToken'] + 1 );
				$this->touch( 'Invoice', $lt['TxnId'] );
				unset( $inv );
			}
		}
		$this->touch( 'Payment', $pid );
	}

	public function delete_payment( string $pid ): void {
		foreach ( $this->payments[ $pid ]['Line'] as $line ) {
			foreach ( $line['LinkedTxn'] as $lt ) {
				$inv              = &$this->invoices[ $lt['TxnId'] ];
				$inv['Balance']   = round( $inv['Balance'] + $line['Amount'], 2 );
				$inv['LinkedTxn'] = array_values( array_filter( $inv['LinkedTxn'], static fn( $x ) => $x['TxnId'] !== $pid ) );
				$this->touch( 'Invoice', $lt['TxnId'] );
				unset( $inv );
			}
		}
		unset( $this->payments[ $pid ] );
		$this->touch( 'Payment', $pid );
	}

	public function find_invoice_by_doc( string $doc ): ?array {
		foreach ( $this->invoices as $inv ) {
			if ( ( $inv['DocNumber'] ?? '' ) === $doc ) {
				return $inv;
			}
		}
		return null;
	}

	/**
	 * Handle a request.
	 */
	public function handle( string $method, string $url, array $headers, $body ): array {
		$this->calls[] = array( $method, $url );
		$parts         = wp_parse_url( $url );
		parse_str( $parts['query'] ?? '', $q );
		$path = $parts['path'];
		$data = is_string( $body ) && '' !== $body ? json_decode( $body, true ) : array();

		foreach ( $this->fail_next as $pattern => $status ) {
			if ( preg_match( $pattern, $method . ' ' . $path ) ) {
				unset( $this->fail_next[ $pattern ] );
				return array( $status, array( 'Fault' => array( 'Error' => array( array( 'Message' => 'Simulated failure' ) ) ) ) );
			}
		}

		if ( false !== strpos( $url, 'oauth2/v1/tokens/bearer' ) ) {
			return array( 200, array( 'access_token' => 'qbo-at-' . wp_generate_password( 8, false ), 'refresh_token' => 'qbo-rt-2', 'expires_in' => 3600, 'x_refresh_token_expires_in' => 8726400 ) );
		}

		if ( false !== strpos( $path, '/quickbooks/v4/payments/charges' ) ) {
			$rid = $headers['Request-Id'] ?? '';
			if ( isset( $this->charges[ $rid ] ) ) {
				return array( 201, $this->charges[ $rid ] );
			}
			$charge = array( 'id' => 'CHG' . $this->id(), 'status' => 'tok_decline' === ( $data['token'] ?? '' ) ? 'DECLINED' : 'CAPTURED', 'amount' => $data['amount'], 'currency' => $data['currency'] );
			$this->charges[ $rid ] = $charge;
			return array( 201, $charge );
		}

		if ( ! preg_match( '#/v3/company/([^/]+)/(.*)$#', $path, $m ) ) {
			return array( 404, array() );
		}
		$resource = $m[2];
		$rid      = $q['requestid'] ?? null;
		if ( $rid && isset( $this->request_ids[ $rid ] ) ) {
			return $this->request_ids[ $rid ];
		}
		$result = $this->route( $method, $resource, $q, $data );
		if ( $rid && 'POST' === $method && $result[0] < 400 ) {
			$this->request_ids[ $rid ] = $result;
			if ( $this->after_create_crash ) {
				$this->after_create_crash = false;
				return array( 503, array( 'Fault' => array( 'Error' => array( array( 'Message' => 'Gateway timeout after commit' ) ) ) ) );
			}
		}
		return $result;
	}

	private function not_found(): array {
		return array( 400, array( 'Fault' => array( 'Error' => array( array( 'Message' => 'Object Not Found', 'code' => '610' ) ) ) ) );
	}

	private function route( string $method, string $resource, array $q, array $data ): array {
		if ( 'GET' === $method && 'query' === $resource ) {
			$sql = $q['query'];
			if ( preg_match( "/from Customer where PrimaryEmailAddr = '(.*)'/i", $sql, $mm ) ) {
				$hits = array_values( array_filter( $this->customers, static fn( $c ) => strcasecmp( $c['PrimaryEmailAddr']['Address'] ?? '', stripslashes( $mm[1] ) ) === 0 ) );
				return array( 200, array( 'QueryResponse' => $hits ? array( 'Customer' => $hits ) : array() ) );
			}
			if ( preg_match( "/from Invoice where DocNumber = '(.*)'/i", $sql, $mm ) ) {
				$inv = $this->find_invoice_by_doc( stripslashes( $mm[1] ) );
				return array( 200, array( 'QueryResponse' => $inv ? array( 'Invoice' => array( $inv ) ) : array() ) );
			}
			return array( 200, array( 'QueryResponse' => array() ) );
		}
		if ( 'POST' === $method && 'customer' === $resource ) {
			$id                     = $this->id();
			$this->customers[ $id ] = $data + array( 'Id' => $id, 'SyncToken' => '0' );
			return array( 200, array( 'Customer' => $this->customers[ $id ] ) );
		}
		if ( 'POST' === $method && 'invoice' === $resource && 'void' === ( $q['operation'] ?? '' ) ) {
			$inv = &$this->invoices[ $data['Id'] ];
			$inv['TotalAmt']    = 0;
			$inv['Balance']     = 0;
			$inv['PrivateNote'] = 'Voided';
			$inv['AllowOnlineCreditCardPayment'] = false;
			$this->touch( 'Invoice', $data['Id'] );
			return array( 200, array( 'Invoice' => $inv ) );
		}
		if ( 'POST' === $method && 'invoice' === $resource ) {
			if ( empty( $data['Line'][0]['SalesItemLineDetail']['ItemRef']['value'] ) ) {
				return array( 400, array( 'Fault' => array( 'Error' => array( array( 'Message' => 'ItemRef required' ) ) ) ) );
			}
			$id  = $this->id();
			$net = array_sum( array_map( static fn( $l ) => $l['Amount'], $data['Line'] ) );
			$tax = 0.0;
			foreach ( $data['Line'] as $l ) {
				if ( 'TAX' === ( $l['SalesItemLineDetail']['TaxCodeRef']['value'] ?? '' ) ) {
					$tax += round( $l['Amount'] * $this->tax_rate, 2 );
				}
			}
			$total                 = round( $net + $tax, 2 );
			$this->invoices[ $id ] = $data + array( 'Id' => $id, 'SyncToken' => '0', 'TotalAmt' => $total, 'Balance' => $total, 'LinkedTxn' => array(), 'TxnTaxDetail' => array( 'TotalTax' => $tax ) );
			$this->touch( 'Invoice', $id );
			return array( 200, array( 'Invoice' => $this->invoices[ $id ] ) );
		}
		if ( 'POST' === $method && preg_match( '#^invoice/(\d+)/send$#', $resource, $mm ) ) {
			$this->invoices[ $mm[1] ]['EmailStatus'] = 'EmailSent';
			return array( 200, array( 'Invoice' => $this->invoices[ $mm[1] ] ) );
		}
		if ( 'GET' === $method && preg_match( '#^invoice/(\d+)$#', $resource, $mm ) ) {
			$inv = $this->invoices[ $mm[1] ] ?? null;
			if ( ! $inv ) {
				return $this->not_found();
			}
			if ( 'invoiceLink' === ( $q['include'] ?? '' ) && ! empty( $inv['AllowOnlineCreditCardPayment'] ) && ! empty( $inv['BillEmail']['Address'] ) && $inv['TotalAmt'] > 0 ) {
				$inv['InvoiceLink'] = 'https://app.sandbox.qbo.intuit.com/app/customer/pay/' . $inv['Id'] . '?token=fake';
			}
			return array( 200, array( 'Invoice' => $inv ) );
		}
		if ( 'POST' === $method && 'payment' === $resource ) {
			$id                    = $this->id();
			$this->payments[ $id ] = $data + array( 'Id' => $id, 'TxnDate' => gmdate( 'Y-m-d', Qgb_Test::now_ts() ) );
			$this->apply_payment( $id );
			return array( 200, array( 'Payment' => $this->payments[ $id ] ) );
		}
		if ( 'GET' === $method && preg_match( '#^payment/(\d+)$#', $resource, $mm ) ) {
			return isset( $this->payments[ $mm[1] ] ) ? array( 200, array( 'Payment' => $this->payments[ $mm[1] ] ) ) : $this->not_found();
		}
		if ( 'GET' === $method && preg_match( '#^item/(\d+)$#', $resource, $mm ) ) {
			return isset( $this->items[ $mm[1] ] ) ? array( 200, array( 'Item' => $this->items[ $mm[1] ] ) ) : $this->not_found();
		}
		if ( 'GET' === $method && 'cdc' === $resource ) {
			$since = strtotime( $q['changedSince'] );
			$out   = array( 'Invoice' => array(), 'Payment' => array() );
			$seen  = array();
			foreach ( $this->changed as $c ) {
				if ( $c[2] >= $since && empty( $seen[ $c[0] . $c[1] ] ) ) {
					$seen[ $c[0] . $c[1] ] = true;
					$obj                   = 'Invoice' === $c[0] ? ( $this->invoices[ $c[1] ] ?? null ) : ( $this->payments[ $c[1] ] ?? null );
					$out[ $c[0] ][]        = $obj ?? array( 'Id' => $c[1], 'status' => 'Deleted' );
				}
			}
			return array( 200, array( 'CDCResponse' => array( array( 'QueryResponse' => array( array( 'Invoice' => $out['Invoice'] ), array( 'Payment' => $out['Payment'] ) ) ) ) ) );
		}
		return array( 404, array() );
	}
}
