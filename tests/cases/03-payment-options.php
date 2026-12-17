<?php
/**
 * The four payment options end to end ($150 service, $40 deposit, $110 balance).
 *
 * @package QboGcalBooking\Tests
 */

use QboGcalBooking\Balance_Links;
use QboGcalBooking\Booking_Manager;
use QboGcalBooking\Bookings;
use QboGcalBooking\Frontend;
use QboGcalBooking\Quickbooks\Qbo_Invoices;
use QboGcalBooking\Rest_Api;

$t = 'Qgb_Test';

$t::test(
	'option 1: $40 deposit online → confirm on QBO-verified deposit → $110 balance link → paid in full',
	static function () use ( $t ) {
		$r = $t::book( 'deposit_online' );
		$t::eq( 'pending_payment', $r['status'], 'held pending payment' );
		$t::ok( (bool) preg_match( '#^https://app\.sandbox\.qbo\.intuit\.com/#', (string) $r['checkout_url'] ), 'QuickBooks-hosted checkout URL returned' );
		$dep = $t::invoice( $r['id'], 'deposit' );
		$t::money( 40, $dep['qbo_total'], 'deposit invoice $40 in QBO' );
		$t::eq( null, $t::invoice( $r['id'], 'balance' ), 'no balance invoice before deposit' );
		$q = $t::$qbo->invoices[ $dep['qbo_invoice_id'] ];
		$t::ok( $q['AllowOnlineCreditCardPayment'] && 'jane@example.test' === $q['BillEmail']['Address'], 'payable online with BillEmail' );
		$t::ok( false !== strpos( $q['PrivateNote'], $t::booking( $r['id'] )['public_ref'] ), 'invoice linked to booking ref' );

		// Customer "returns" from checkout without paying: status must not change.
		$req = new WP_REST_Request( 'GET', '/' . Rest_Api::NS . '/bookings/' . $r['reference'] . '/status' );
		$req->set_query_params( array( 'k' => $r['access_key'] ) );
		$t::eq( 'pending_payment', rest_do_request( $req )->get_data()['status'], 'return from checkout is not proof of payment' );
		$req->set_query_params( array( 'k' => 'wrong' ) );
		$t::eq( 404, rest_do_request( $req )->get_status(), 'status needs access key' );

		$pid = $t::$qbo->pay_invoice( $dep['qbo_invoice_id'], 40 );
		$t::webhook( 'Payment', $pid );
		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'confirmed after QBO verification' );
		$t::eq( 'deposit_paid', $b['payment_status'], 'payment status separate from booking status' );
		$t::money( 40, $b['amount_paid'], 'paid' );
		$t::money( 110, $b['balance_due'], 'balance' );
		$bal = $t::invoice( $r['id'], 'balance' );
		$t::money( 110, $bal['qbo_total'], 'balance invoice $110' );
		$t::eq( 1, (int) $bal['online_payable'], 'balance payable online (hosted mode)' );
		$t::eq( 'synced', $b['gcal_sync_state'], 'Google event created' );
		$t::eq( 1, count( $t::mails_of( 'Booking confirmed' ) ), 'one confirmation email' );
		$links = $t::mails_of( 'Pay your remaining balance' );
		$t::eq( 1, count( $links ), 'balance link emailed' );
		preg_match( '/qgb_pay=([A-Za-z0-9_\-]+)/', $links[0]['message'], $m );
		$token = $m[1];
		$t::eq( 1, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . \QboGcalBooking\Schema::table( 'link_tokens' ) . ' WHERE token_hash = %s', \QboGcalBooking\Crypto::hash_token( $token ) ) ), 'only the token hash is stored' );
		$t::eq( 0, (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . \QboGcalBooking\Schema::table( 'link_tokens' ) . ' WHERE token_hash = %s', $token ) ), 'raw token not stored' );

		$view = Frontend::balance_view( $token );
		$t::eq( 'due', $view['state'], 'balance page shows amount due' );
		$t::money( 110, $view['balance'], 'live QBO balance' );
		$t::eq( 'hosted', $view['mode'], 'hosted checkout' );

		$pid2 = $t::$qbo->pay_invoice( $bal['qbo_invoice_id'], 110 );
		$t::webhook( 'Payment', $pid2 );
		$b = $t::booking( $r['id'] );
		$t::eq( 'paid', $b['payment_status'], 'paid in full' );
		$t::money( 150, $b['amount_paid'], 'total paid $150' );
		$t::money( 0, $b['balance_due'], 'nothing outstanding' );
		$t::eq( 1, count( $t::mails_of( 'Paid in full' ) ), 'paid-in-full email' );
		$t::eq( 'paid', Frontend::balance_view( $token )['state'], 'link now shows paid confirmation, no new payment' );
	}
);

$t::test(
	'option 2: $40 deposit online + $110 on-site; staff records on-site payment against balance invoice',
	static function () use ( $t ) {
		$r   = $t::book( 'deposit_onsite' );
		$dep = $t::invoice( $r['id'], 'deposit' );
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $dep['qbo_invoice_id'], 40 ) );
		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'confirmed after deposit' );
		$bal = $t::invoice( $r['id'], 'balance' );
		$t::money( 110, $bal['qbo_balance'], 'outstanding $110 from QBO' );
		$t::eq( 0, (int) $bal['online_payable'], 'on-site balance not payable online' );
		$t::eq( 0, count( $t::mails_of( 'Pay your remaining balance' ) ), 'no balance link for on-site' );
		$t::ok( false !== strpos( $t::mails_of( 'Booking confirmed' )[0]['message'], '110.00' ), 'confirmation shows amount due on-site' );

		$q = $t::$qbo;
		// QuickBooks commits the payment but the response is lost; staff clicks again.
		$q->after_create_crash = true;
		try {
			( new Qbo_Invoices() )->record_payment( (int) $bal['id'], 110, 'form-123', 'cash' );
		} catch ( \QboGcalBooking\Api_Exception $e ) {
			$t::eq( 503, $e->status, 'first attempt lost' );
		}
		try {
			( new Qbo_Invoices() )->record_payment( (int) $bal['id'], 110, 'form-123', 'cash' );
		} catch ( \QboGcalBooking\Api_Exception $e ) {
			$t::ok( false !== strpos( $e->getMessage(), 'balance' ), 'retry refused: QBO already shows it paid' );
		}
		\QboGcalBooking\Quickbooks\Qbo_Sync::recompute_booking( $r['id'] );
		$b = $t::booking( $r['id'] );
		$t::eq( 'paid', $b['payment_status'], 'paid after on-site payment' );
		$t::eq( 2, count( $q->payments ), 'deposit + one on-site payment (no duplicate)' );
		$t::throws(
			static function () use ( $bal ) {
				try {
					( new Qbo_Invoices() )->record_payment( (int) $bal['id'], 10, 'form-999' );
				} catch ( \QboGcalBooking\Api_Exception $e ) {
					throw new \QboGcalBooking\Booking_Exception( 'overpay', $e->getMessage() );
				}
			},
			'overpay',
			'cannot record more than QBO balance'
		);
	}
);

$t::test(
	'option 2b: on-site payment entered directly in QuickBooks (no webhook) found by CDC reconciliation',
	static function () use ( $t ) {
		$r   = $t::book( 'deposit_onsite' );
		$dep = $t::invoice( $r['id'], 'deposit' );
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $dep['qbo_invoice_id'], 40 ) );
		$bal = $t::invoice( $r['id'], 'balance' );
		$t::advance( '+1 day' );
		$t::$qbo->pay_invoice( $bal['qbo_invoice_id'], 110, true ); // Manual, webhook missed.
		$t::eq( 'deposit_paid', $t::booking( $r['id'] )['payment_status'], 'not yet known' );
		\QboGcalBooking\Plugin::reconcile_qbo();
		$b = $t::booking( $r['id'] );
		$t::eq( 'paid', $b['payment_status'], 'CDC picked up the manual payment' );
		$sources = array_column( Bookings::payments( $r['id'] ), 'source' );
		$t::ok( in_array( 'qbo', $sources, true ), 'manual payment recorded with source qbo' );
	}
);

$t::test(
	'option 3: pay in full online — partial payment does not confirm; full amount does (single invoice)',
	static function () use ( $t ) {
		$r   = $t::book( 'full_online' );
		$inv = $t::invoice( $r['id'], 'full' );
		$t::money( 150, $inv['qbo_total'], 'single $150 invoice' );
		$t::eq( 1, count( Bookings::invoices( $r['id'] ) ), 'only one invoice' );
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $inv['qbo_invoice_id'], 100 ) );
		$b = $t::booking( $r['id'] );
		$t::eq( 'pending_payment', $b['status'], 'partial payment does not confirm' );
		$t::eq( 'partially_paid', $b['payment_status'], 'partially paid' );
		$t::webhook( 'Invoice', $inv['qbo_invoice_id'] ); // Out-of-order invoice event first.
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $inv['qbo_invoice_id'], 50 ) );
		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'confirmed on full verified amount' );
		$t::eq( 'paid', $b['payment_status'], 'paid' );
		$t::eq( 1, count( $t::mails_of( 'Booking confirmed' ) ), 'single confirmation' );
		$t::eq( null, $t::invoice( $r['id'], 'balance' ), 'no balance invoice' );
	}
);

$t::test(
	'option 4: pay in full on-site — confirmed + payment due on-site by default; approval setting',
	static function () use ( $t ) {
		$r = $t::book( 'full_onsite' );
		$t::eq( 'confirmed', $r['status'], 'confirmed immediately' );
		$t::run_jobs();
		$b = $t::booking( $r['id'] );
		$t::eq( 'unpaid', $b['payment_status'], 'payment due on-site' );
		$t::money( 150, $b['balance_due'], '$150 due on-site' );
		$inv = $t::invoice( $r['id'], 'full' );
		$t::eq( 0, (int) $inv['online_payable'], 'on-site invoice not payable online' );
		$t::money( 150, $inv['qbo_total'], 'QBO invoice created by background job' );
		$t::eq( 'synced', $b['gcal_sync_state'], 'calendar event created' );

		$t::set( array( 'onsite_requires_approval' => true ) );
		$r2 = $t::book( 'full_onsite', '2026-11-12T15:00:00Z', array( 'email' => 'b@example.test' ) );
		$t::eq( 'pending_approval', $r2['status'], 'needs approval' );
		$t::run_jobs();
		$t::eq( 'none', $t::booking( $r2['id'] )['gcal_sync_state'], 'no calendar event before approval' );
		$t::eq( 1, count( $t::mails_of( 'needs approval', 'staff@example.test' ) ), 'staff asked to approve' );
		$t::ok( Booking_Manager::approve( $r2['id'] ), 'approve' );
		$t::ok( ! Booking_Manager::approve( $r2['id'] ), 'approve is idempotent' );
		$t::run_jobs();
		$t::eq( 'confirmed', $t::booking( $r2['id'] )['status'], 'confirmed after approval' );
		$t::eq( 'synced', $t::booking( $r2['id'] )['gcal_sync_state'], 'event created after approval' );
	}
);
