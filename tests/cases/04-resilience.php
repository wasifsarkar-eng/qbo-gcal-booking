<?php
/**
 * Concurrency, webhooks, expired links, late payments, strict cutoff, retries.
 *
 * @package QboGcalBooking\Tests
 */

use QboGcalBooking\Balance_Links;
use QboGcalBooking\Booking_Manager;
use QboGcalBooking\Bookings;
use QboGcalBooking\Frontend;
use QboGcalBooking\Jobs;
use QboGcalBooking\Quickbooks\Qbo_Payments;
use QboGcalBooking\Quickbooks\Qbo_Webhooks;
use QboGcalBooking\Rest_Api;
use QboGcalBooking\Schema;

$t = 'Qgb_Test';

$t::test(
	'concurrency: 8 parallel processes racing for overlapping times (different durations) → exactly one wins',
	static function () use ( $t ) {
		global $wpdb;
		$php    = PHP_BINARY;
		$ini    = php_ini_loaded_file();
		$worker = dirname( __DIR__ ) . '/workers/hold-worker.php';
		$go_at  = microtime( true ) + 4.0;
		// Same resource, different start times and durations, all mutually overlapping 10:00–10:30.
		$jobs  = array( array( '2026-11-10T15:00:00Z', 60 ), array( '2026-11-10T15:00:00Z', 30 ), array( '2026-11-10T14:30:00Z', 90 ), array( '2026-11-10T15:15:00Z', 45 ), array( '2026-11-10T14:45:00Z', 60 ), array( '2026-11-10T15:00:00Z', 120 ), array( '2026-11-10T15:10:00Z', 20 ), array( '2026-11-10T14:00:00Z', 75 ) );
		$procs = array();
		foreach ( $jobs as $i => $j ) {
			$cmd           = sprintf( '"%s" -c "%s" -d xdebug.mode=off -d display_startup_errors=0 -d display_errors=0 "%s" %s %d %F', $php, $ini, $worker, $j[0], $j[1], $go_at );
			$procs[ $i ]   = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes[ $i ] );
		}
		$out = array();
		foreach ( $procs as $i => $p ) {
			$lines     = preg_split( '/\R/', trim( stream_get_contents( $pipes[ $i ][1] ) ) );
			$out[ $i ] = trim( (string) end( $lines ) );
			stream_get_contents( $pipes[ $i ][2] );
			proc_close( $p );
		}
		$wins = array_filter( $out, static fn( $o ) => 0 === strpos( $o, 'OK' ) );
		$lose = array_filter( $out, static fn( $o ) => 'TAKEN' === $o );
		$t::eq( 1, count( $wins ), 'exactly one hold created: ' . implode( ' | ', $out ) );
		$t::eq( 7, count( $lose ), 'all others rejected' );
		$t::eq( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'bookings' ) . ' WHERE holds_slot = 1' ), 'one holding row in DB' );
	}
);

$t::test(
	'concurrency: overlapping website booking rejected; adjacent booking respecting buffer allowed',
	static function () use ( $t ) {
		$t::book( 'deposit_online' ); // 10:00–11:00 + 15 min buffer.
		$t::throws( static fn() => $t::book( 'full_onsite', '2026-11-10T15:30:00Z', array( 'email' => 'x@example.test' ) ), 'slot_unavailable', 'overlap rejected' );
		$t::throws( static fn() => $t::book( 'full_onsite', '2026-11-10T16:00:00Z', array( 'email' => 'x@example.test' ) ), 'slot_unavailable', '11:00 inside buffer rejected' );
		$ok = $t::book( 'full_onsite', '2026-11-10T16:30:00Z', array( 'email' => 'x@example.test' ) );
		$t::eq( 'confirmed', $ok['status'], '11:30 after buffer allowed' );
		// Google recheck at commit time: busy event added after slots were listed.
		$t::$google->add_event( 'primary', 'late-busy', '2026-11-12T10:00:00-05:00', '2026-11-12T11:00:00-05:00' );
		$t::throws( static fn() => $t::book( 'full_onsite', '2026-11-12T15:00:00Z', array( 'email' => 'y@example.test' ) ), 'slot_unavailable', 'Google free/busy rechecked before commit' );
		$t::$google->fail_all = true;
		$t::throws( static fn() => $t::book( 'full_onsite', '2026-11-13T15:00:00Z', array( 'email' => 'z@example.test' ) ), 'availability_unverified', 'Google outage fails closed by default' );
	}
);

$t::test(
	'webhooks: signature verified; duplicate deliveries processed once; legacy format accepted',
	static function () use ( $t ) {
		global $wpdb;
		$r   = $t::book( 'deposit_online' );
		$dep = $t::invoice( $r['id'], 'deposit' );
		$pid = $t::$qbo->pay_invoice( $dep['qbo_invoice_id'], 40 );

		$bad = Qbo_Webhooks::handle( '[{"type":"qbo.payment.created.v1","intuitentityid":"' . $pid . '"}]', 'forged' );
		$t::eq( 401, $bad['status'], 'invalid signature rejected' );
		$t::eq( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'jobs' ) . " WHERE type = 'qbo_entity'" ), 'nothing enqueued' );
		$t::eq( 'pending_payment', $t::booking( $r['id'] )['status'], 'forged webhook changed nothing' );

		// Through the real REST route with headers.
		$payload = wp_json_encode( array( array( 'specversion' => '1.0', 'id' => 'evt-1', 'type' => 'qbo.payment.created.v1', 'intuitentityid' => $pid, 'intuitaccountid' => $t::$qbo->realm ) ) );
		$req     = new WP_REST_Request( 'POST', '/' . Rest_Api::NS . '/webhooks/qbo' );
		$req->set_body( $payload );
		$req->set_header( 'intuit-signature', $t::sign( $payload ) );
		$req->set_header( 'content-type', 'application/json' );
		$t::eq( 200, rest_do_request( $req )->get_status(), 'REST webhook accepted' );
		for ( $i = 0; $i < 3; $i++ ) {
			$t::eq( 0, Qbo_Webhooks::handle( $payload, $t::sign( $payload ) )['accepted'], 'duplicate delivery ignored' );
		}
		$t::run_jobs();
		$t::webhook( 'Payment', $pid ); // Same entity, new event id (Intuit retry semantics differ) — idempotent.
		$t::webhook( 'Invoice', $dep['qbo_invoice_id'] );

		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'confirmed' );
		$t::eq( 1, count( $t::mails_of( 'Booking confirmed' ) ), 'exactly one confirmation email' );
		$t::eq( 1, count( Bookings::payments( $r['id'] ) ), 'one payment row' );
		$t::eq( 1, $t::$qbo->count_calls( 'POST', '#/invoice\?.*requestid#' ) - 1, 'one balance invoice created (plus the deposit)' );
		$t::eq( 1, count( $t::mails_of( 'Pay your remaining balance' ) ), 'one balance link email' );

		$legacy = wp_json_encode( array( 'eventNotifications' => array( array( 'realmId' => $t::$qbo->realm, 'dataChangeEvent' => array( 'entities' => array( array( 'name' => 'Invoice', 'id' => $dep['qbo_invoice_id'], 'operation' => 'Update', 'lastUpdated' => '2026-11-09T14:00:00Z' ) ) ) ) ) ) );
		$t::eq( 1, Qbo_Webhooks::handle( $legacy, $t::sign( $legacy ) )['accepted'], 'legacy payload accepted' );
		$other = wp_json_encode( array( array( 'id' => 'evt-x', 'type' => 'qbo.payment.created.v1', 'intuitentityid' => '1', 'intuitaccountid' => 'someone-else' ) ) );
		$t::eq( 0, Qbo_Webhooks::handle( $other, $t::sign( $other ) )['accepted'], 'other company realm ignored' );
	}
);

$t::test(
	'balance links: expire, reissue revokes previous, paid invoice shows paid instead of new payment',
	static function () use ( $t ) {
		$r = $t::book( 'deposit_online' );
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $t::invoice( $r['id'], 'deposit' )['qbo_invoice_id'], 40 ) );
		$first = Balance_Links::issue( $r['id'] );
		$t::eq( 'due', Frontend::balance_view( $first['token'] )['state'], 'valid link' );

		$second = Booking_Manager::send_balance_link( $r['id'], 1 );
		$v      = Frontend::balance_view( $first['token'] );
		$t::eq( 'link_revoked', $v['code'], 'previous link revoked on reissue' );
		$t::eq( 'due', Frontend::balance_view( $second['token'] )['state'], 'new link works' );

		$t::advance( '+73 hours' );
		$t::eq( 'link_expired', Frontend::balance_view( $second['token'] )['code'], 'link expires after TTL' );
		$t::eq( 'link_invalid', Frontend::balance_view( 'x' . substr( $second['token'], 1 ) )['code'], 'tampered token invalid' );

		$third = Booking_Manager::send_balance_link( $r['id'], 1 );
		$t::$qbo->pay_invoice( $t::invoice( $r['id'], 'balance' )['qbo_invoice_id'], 110 ); // Paid in QBO, no webhook yet.
		$t::eq( 'paid', Frontend::balance_view( $third['token'] )['state'], 'visit fetches live QBO balance → paid confirmation' );
		$t::eq( 'paid', $t::booking( $r['id'] )['payment_status'], 'booking updated from live fetch' );
	}
);

$t::test(
	'late payment: hold expired and slot re-booked → payment kept linked, flagged, no duplicate reservation',
	static function () use ( $t ) {
		$late = $t::book( 'deposit_online' );
		$t::advance( '+21 minutes' );
		Booking_Manager::expire_holds();
		$t::eq( 'expired', $t::booking( $late['id'] )['status'], 'hold expired' );
		$t::eq( 1, count( $t::mails_of( 'released' ) ), 'customer told the hold was released' );

		$winner = $t::book( 'full_onsite', '2026-11-10T15:00:00Z', array( 'email' => 'winner@example.test' ) );
		$t::eq( 'confirmed', $winner['status'], 'slot re-booked by another customer' );

		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $t::invoice( $late['id'], 'deposit' )['qbo_invoice_id'], 40 ) );
		$b = $t::booking( $late['id'] );
		$t::eq( 'expired', $b['status'], 'late booking NOT confirmed' );
		$t::eq( 0, $b['holds_slot'], 'does not hold the slot' );
		$t::eq( 'deposit_paid', $b['payment_status'], 'payment recorded and linked' );
		$t::ok( isset( $b['review_flags']['late_payment_conflict'] ), 'flagged for staff' );
		$t::eq( 1, count( $t::mails_of( 'needs review', 'staff@example.test' ) ), 'staff alerted' );
		$t::eq( 0, count( $t::mails_of( 'Booking confirmed', 'jane@example.test' ) ), 'no confirmation for duplicate reservation' );
		$t::eq( 1, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'bookings' ) . " WHERE holds_slot = 1 AND status = 'confirmed'" ), 'one confirmed reservation for the slot' );

		$t::advance( '+25 hours' );
		$t::run_jobs();
		$t::eq( 'paid', $t::invoice( $late['id'], 'deposit' )['status'], 'paid deposit invoice is never voided' );
	}
);

$t::test(
	'late payment: hold expired but slot still free → re-acquired atomically and confirmed',
	static function () use ( $t ) {
		$r = $t::book( 'full_online' );
		$t::advance( '+30 minutes' );
		Booking_Manager::expire_holds();
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $t::invoice( $r['id'], 'full' )['qbo_invoice_id'], 150 ) );
		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'confirmed' );
		$t::eq( 1, $b['holds_slot'], 'slot held again' );
		$t::eq( 0, $b['needs_review'], 'no review needed' );
	}
);

$t::test(
	'missed webhook: payment found by pre-expiry QBO check confirms within hold; unpaid hosted invoice voided later',
	static function () use ( $t ) {
		$paid = $t::book( 'deposit_online' );
		$t::$qbo->pay_invoice( $t::invoice( $paid['id'], 'deposit' )['qbo_invoice_id'], 40 );
		$unpaid = $t::book( 'full_online', '2026-11-12T15:00:00Z', array( 'email' => 'slow@example.test' ) );
		\QboGcalBooking\Plugin::reconcile_qbo(); // CDC.
		$t::eq( 'confirmed', $t::booking( $paid['id'] )['status'], 'reconciliation confirmed without webhook' );

		$t::advance( '+21 minutes' );
		Booking_Manager::expire_holds();
		$t::eq( 'expired', $t::booking( $unpaid['id'] )['status'], 'unpaid expired' );
		$t::advance( '+25 hours' );
		$t::run_jobs();
		$inv = $t::invoice( $unpaid['id'], 'full' );
		$t::eq( 'voided', $inv['status'], 'unpaid hosted invoice voided so its link stops accepting payment' );
		$t::ok( empty( $t::$qbo->invoices[ $inv['qbo_invoice_id'] ]['AllowOnlineCreditCardPayment'] ), 'voided in QBO' );
	}
);

$t::test(
	'strict cutoff: balance charged via Payments API token only before expiry; idempotent; declines handled',
	static function () use ( $t ) {
		$t::set( array( 'balance_payment_mode' => 'strict_api' ) );
		$r = $t::book( 'deposit_online' );
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $t::invoice( $r['id'], 'deposit' )['qbo_invoice_id'], 40 ) );
		$bal = $t::invoice( $r['id'], 'balance' );
		$t::eq( 0, (int) $bal['online_payable'], 'balance invoice NOT payable via QBO-hosted link in strict mode' );
		$t::eq( null, $bal['invoice_link'], 'no hosted link' );
		$link = Balance_Links::issue( $r['id'] );
		$t::eq( 'strict', Frontend::balance_view( $link['token'] )['mode'], 'card form mode' );

		$t::throws( static fn() => Qbo_Payments::charge_balance( $link['token'], 'tok_decline' ), 'charge_declined', 'decline surfaces' );
		$res = Qbo_Payments::charge_balance( $link['token'], 'tok_visa_123456' );
		$t::eq( 'captured', $res['status'], 'charged' );
		$t::money( 110, $res['amount'], 'charged live QBO balance $110' );
		$res2 = Qbo_Payments::charge_balance( $link['token'], 'tok_visa_123456' );
		$t::eq( 'paid', $res2['status'], 'second submit sees paid balance — no double charge' );
		$t::eq( 2, count( $t::$qbo->charges ), 'one decline + one capture only' );
		$pay = end( $t::$qbo->payments );
		$t::eq( 'IntuitPayment', $pay['TxnSource'], 'QBO payment linked to charge' );
		$t::eq( $bal['qbo_invoice_id'], $pay['Line'][0]['LinkedTxn'][0]['TxnId'], 'applied to the balance invoice' );
		$t::eq( 'paid', $t::booking( $r['id'] )['payment_status'], 'paid' );

		$r2 = $t::book( 'deposit_online', '2026-11-12T15:00:00Z', array( 'email' => 'cut@example.test' ) );
		$t::webhook( 'Payment', $t::$qbo->pay_invoice( $t::invoice( $r2['id'], 'deposit' )['qbo_invoice_id'], 40 ) );
		$l2     = Balance_Links::issue( $r2['id'] );
		$before = count( $t::$qbo->charges );
		$t::advance( '+73 hours' );
		$t::throws( static fn() => Qbo_Payments::charge_balance( $l2['token'], 'tok_visa_999999' ), 'link_expired', 'cutoff enforced server-side' );
		$t::eq( $before, count( $t::$qbo->charges ), 'no charge attempted after cutoff' );
		$log = $GLOBALS['wpdb']->get_col( 'SELECT CONCAT(message, IFNULL(context, "")) FROM ' . Schema::table( 'audit_log' ) );
		$t::ok( ! preg_match( '/tok_visa|4111/', implode( ' ', $log ) ), 'card tokens never logged' );
	}
);

$t::test(
	'retries: QBO timeout after commit → job retry reuses requestid, no duplicate invoice; checkout appears later',
	static function () use ( $t ) {
		$t::$qbo->after_create_crash = true;
		$t::$qbo->fail_next['#^GET .*/query#'] = 503; // Customer lookup fails first.
		$r = $t::book( 'full_online' );
		$t::eq( null, $r['checkout_url'], 'checkout not ready yet' );
		$t::eq( 'pending_payment', $r['status'], 'slot still held' );
		$t::run_jobs();
		$t::advance( '+2 minutes' );
		$t::run_jobs();
		$t::advance( '+5 minutes' );
		$t::run_jobs();
		$inv = $t::invoice( $r['id'], 'full' );
		$t::ok( ! empty( $inv['qbo_invoice_id'] ), 'invoice created on retry' );
		$t::eq( 1, count( $t::$qbo->invoices ), 'exactly one QBO invoice' );
		$t::ok( ! empty( $inv['invoice_link'] ), 'checkout link now available' );
		$status = Frontend::status_payload( $t::booking( $r['id'] ) );
		$t::ok( ! empty( $status['checkout_url'] ), 'status page shows pay button once ready' );
	}
);

$t::test(
	'payment reversed in QuickBooks after confirmation is flagged; REST create returns server quote',
	static function () use ( $t ) {
		$req = new WP_REST_Request( 'POST', '/' . Rest_Api::NS . '/bookings' );
		$req->set_body_params( array( 'service_id' => $t::$service_id, 'start' => '2026-11-10T15:00:00Z', 'payment_option' => 'deposit_online', 'name' => 'Rest User', 'email' => 'rest@example.test', 'price' => '1.00' ) );
		$res = rest_do_request( $req );
		$t::eq( 201, $res->get_status(), 'created' );
		$t::money( 40, $res->get_data()['due_now'], 'client-sent price ignored; server quote used' );
		$t::money( 110, $res->get_data()['due_later'], 'server balance' );
		$req->set_body_params( array( 'service_id' => $t::$service_id, 'start' => '2026-11-10T15:00:00Z', 'payment_option' => 'deposit_online', 'name' => 'Bot', 'email' => 'bot@example.test', 'website' => 'spam' ) );
		$t::eq( 400, rest_do_request( $req )->get_status(), 'honeypot rejects bots' );

		$b   = Bookings::get_by_ref( $res->get_data()['reference'] );
		$pid = $t::$qbo->pay_invoice( $t::invoice( $b['id'], 'deposit' )['qbo_invoice_id'], 40 );
		$t::webhook( 'Payment', $pid );
		$t::$qbo->delete_payment( $pid );
		$t::webhook( 'Payment', $pid, 'deleted' );
		$b = $t::booking( $b['id'] );
		$t::eq( 'unpaid', $b['payment_status'], 'payment status follows QBO' );
		$t::ok( isset( $b['review_flags']['payment_reversed'] ), 'reversal flagged for staff' );
		$t::eq( 'confirmed', $b['status'], 'booking not auto-cancelled' );
	}
);

$t::test(
	'online payment options are withheld while QuickBooks is disconnected',
	static function () use ( $t ) {
		\QboGcalBooking\Token_Store::delete( 'qbo' );
		$t::eq( array( 'full_onsite' ), Booking_Manager::available_options(), 'only on-site option' );
		$t::throws( static fn() => $t::book( 'deposit_online' ), 'invalid_option', 'online option rejected server-side' );
		$t::eq( 'confirmed', $t::book( 'full_onsite' )['status'], 'on-site still bookable' );
	}
);
