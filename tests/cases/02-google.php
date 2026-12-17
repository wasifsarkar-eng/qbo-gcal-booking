<?php
/**
 * Google Calendar → website availability, website → Google events, reschedules, deletions.
 *
 * @package QboGcalBooking\Tests
 */

use QboGcalBooking\Availability;
use QboGcalBooking\Booking_Manager;
use QboGcalBooking\Google\Calendar_Sync;
use QboGcalBooking\Rest_Api;
use QboGcalBooking\Schema;
use QboGcalBooking\Services;

$t = 'Qgb_Test';

$starts = static fn( string $date ) => array_column( Availability::slots( Services::get( Qgb_Test::$service_id ), $date ), 'start' );

$t::test(
	'google→website: busy, all-day, recurring, transparent and deleted events change availability',
	static function () use ( $t, $starts ) {
		$g = $t::$google;
		$g->add_event( 'primary', 'busy1', '2026-11-10T10:00:00-05:00', '2026-11-10T11:00:00-05:00' );
		$g->add_event( 'primary', 'free1', '2026-11-10T13:00:00-05:00', '2026-11-10T14:00:00-05:00', array( 'transparency' => 'transparent' ) );
		$g->add_event( 'primary', 'allday', '2026-11-11', '2026-11-12' );
		$g->add_recurring( 'primary', 'standup', '2026-11-12T15:00:00Z', '2026-11-12T15:30:00Z', 5, 1 );
		$sync = new Calendar_Sync();
		$sync->sync_all();

		$s = $starts( '2026-11-10' );
		$t::ok( ! in_array( '2026-11-10T15:00:00Z', $s, true ), '10:00 busy blocks 10:00' );
		$t::ok( ! in_array( '2026-11-10T14:30:00Z', $s, true ), '09:30 + 60min overlaps busy' );
		$t::ok( ! in_array( '2026-11-10T14:00:00Z', $s, true ), '09:00 + 60min + 15min buffer overlaps 10:00 busy' );
		$t::ok( in_array( '2026-11-10T16:00:00Z', $s, true ), '11:00 free after busy ends' );
		$t::ok( in_array( '2026-11-10T18:00:00Z', $s, true ), 'transparent (free) event does not block' );
		$t::eq( array(), $starts( '2026-11-11' ), 'all-day busy blocks whole day' );
		$t::ok( ! in_array( '2026-11-13T15:00:00Z', $starts( '2026-11-13' ), true ), 'recurring instance blocks' );

		$rows = $GLOBALS['wpdb']->get_results( 'SELECT * FROM ' . Schema::table( 'gcal_events' ), ARRAY_A );
		$t::ok( ! preg_match( '/PRIVATE|secret|dentist/i', wp_json_encode( $rows ) ), 'no private event details stored' );

		$g->delete( 'primary', 'busy1' );
		$g->move( 'primary', 'standup_20261113T150000Z', '2026-11-13T17:00:00Z', '2026-11-13T17:30:00Z' );
		$sync->sync_all(); // Incremental via syncToken.
		$t::ok( in_array( '2026-11-10T15:00:00Z', $starts( '2026-11-10' ), true ), 'deleted event frees slot' );
		$s13 = $starts( '2026-11-13' );
		$t::ok( in_array( '2026-11-13T15:00:00Z', $s13, true ) && ! in_array( '2026-11-13T17:00:00Z', $s13, true ), 'edited recurring instance moves the block' );

		$res = rest_do_request( new WP_REST_Request( 'GET', '/' . Rest_Api::NS . '/slots' ) );
		$req = new WP_REST_Request( 'GET', '/' . Rest_Api::NS . '/slots' );
		$req->set_query_params( array( 'service_id' => $t::$service_id, 'date' => '2026-11-10' ) );
		$res = rest_do_request( $req );
		$t::eq( 200, $res->get_status(), 'slots endpoint ok' );
		$t::eq( array( 'start', 'label' ), array_keys( $res->get_data()['slots'][0] ), 'public endpoint returns only start + label' );
	}
);

$t::test(
	'google→website: Bookable Slots calendar defines offered hours; new/edited events update availability',
	static function () use ( $t, $starts ) {
		$t::set( array( 'availability_source' => 'calendar' ) );
		$g = $t::$google;
		$g->add_event( 'slots@group', 'open1', '2026-11-14T10:00:00-05:00', '2026-11-14T12:00:00-05:00' ); // Saturday.
		$sync = new Calendar_Sync();
		$sync->sync_all();
		$t::eq( array( '2026-11-14T15:00:00Z', '2026-11-14T15:30:00Z', '2026-11-14T16:00:00Z' ), $starts( '2026-11-14' ), 'Saturday opened from Google' );
		$t::eq( array(), $starts( '2026-11-10' ), 'weekday hours ignored in calendar-only mode' );

		$g->move( 'slots@group', 'open1', '2026-11-14T13:00:00-05:00', '2026-11-14T14:00:00-05:00' );
		$g->add_event( 'slots@group', 'open2', '2026-11-16T09:00:00-05:00', '2026-11-16T10:00:00-05:00' );
		Calendar_Sync::handle_push( 'nope', 'nope', 'exists' ); // Rejected silently.
		$sync->sync_all();
		$t::eq( array( '2026-11-14T18:00:00Z' ), $starts( '2026-11-14' ), 'edited bookable event changes offered hours' );
		$t::eq( array( '2026-11-16T14:00:00Z' ), $starts( '2026-11-16' ), 'new bookable event opens time' );
	}
);

$t::test(
	'google: push channel token validated, channels renewed before expiry, 410 triggers full resync',
	static function () use ( $t ) {
		$sync = new Calendar_Sync();
		// Simulate https site URL for watch().
		add_filter( 'rest_url', $f = static fn( $u ) => str_replace( 'http://', 'https://', $u ) );
		$sync->renew_channels();
		$t::eq( 2, count( $t::$google->channels ), 'one channel per synced calendar (conflict + booking)' );
		$ch      = array_key_first( $t::$google->channels );
		$token   = $t::$google->channels[ $ch ]['token'];
		$t::ok( ! Calendar_Sync::handle_push( $ch, 'wrong', 'exists' ), 'wrong channel token rejected' );
		$t::ok( Calendar_Sync::handle_push( $ch, $token, 'exists' ), 'valid push accepted' );
		$jobs = (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'jobs' ) . " WHERE type = 'gcal_sync'" );
		$t::eq( 1, $jobs, 'push enqueues an incremental sync job' );
		Calendar_Sync::handle_push( $ch, $token, 'exists' );
		$t::eq( 1, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'jobs' ) . " WHERE type = 'gcal_sync'" ), 'repeated pushes coalesce' );

		$t::advance( '+6 days 12 hours' );
		$sync->renew_channels();
		$t::eq( 4, count( $t::$google->channels ), 'expiring channels replaced' );
		$t::eq( 2, count( array_filter( $t::$google->channels, static fn( $c ) => ! empty( $c['stopped'] ) ) ), 'old channels stopped' );
		remove_filter( 'rest_url', $f );

		$sync->sync_all();
		$t::$google->add_event( 'primary', 'after410', '2026-11-17T10:00:00-05:00', '2026-11-17T11:00:00-05:00' );
		$t::$google->expire_tokens = true;
		$sync->sync_calendar( 'primary' );
		$t::eq( 1, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'gcal_events' ) . " WHERE event_id = 'after410'" ), '410 → full sync picks up events' );
	}
);

$t::test(
	'website→google: confirmed booking creates one linked event; reschedule patches; cancel deletes; no loops',
	static function () use ( $t ) {
		$r = $t::book( 'full_onsite' );
		$t::run_jobs();
		$b = $t::booking( $r['id'] );
		$t::eq( 'synced', $b['gcal_sync_state'], 'event synced' );
		$ev = $t::$google->events['bookings@group'][ $b['gcal_event_id'] ];
		$t::eq( (string) $r['id'], $ev['extendedProperties']['private']['qgb_booking_id'], 'event linked by private extended property' );
		$t::eq( '2026-11-10T15:00:00Z', $ev['start']['dateTime'], 'event time' );

		// Re-running the upsert (retry) must not duplicate.
		( new Calendar_Sync() )->upsert_booking_event( $r['id'] );
		$t::eq( 1, count( $t::$google->events['bookings@group'] ), 'no duplicate events on retry' );

		// Our own write echoes back through sync without changing anything.
		( new Calendar_Sync() )->sync_all();
		$t::eq( '2026-11-10 15:00:00', $t::booking( $r['id'] )['start_utc'], 'echo ignored (etag match)' );
		$t::eq( 0, count( $t::mails_of( 'time has changed' ) ), 'no reschedule email from echo' );

		Booking_Manager::reschedule( $r['id'], strtotime( '2026-11-12T16:00:00Z' ), 'customer' );
		$t::run_jobs();
		$ev = $t::$google->events['bookings@group'][ $b['gcal_event_id'] ];
		$t::eq( '2026-11-12T16:00:00Z', $ev['start']['dateTime'], 'website reschedule updates Google event' );
		$t::eq( 1, count( $t::mails_of( 'time has changed' ) ), 'customer notified once' );
		( new Calendar_Sync() )->sync_all();
		$t::eq( '2026-11-12 16:00:00', $t::booking( $r['id'] )['start_utc'], 'no sync loop after reschedule' );

		Booking_Manager::cancel( $r['id'] );
		$t::run_jobs();
		$t::eq( 'cancelled', $t::$google->events['bookings@group'][ $b['gcal_event_id'] ]['status'], 'cancel deletes event' );
		( new Calendar_Sync() )->sync_all();
		$t::eq( array(), $t::booking( $r['id'] )['review_flags'], 'own delete not flagged' );
		$t::eq( 'voided', $t::invoice( $r['id'], 'full' )['status'], 'unpaid invoice voided on cancel' );
	}
);

$t::test(
	'google→website: client moves linked event — valid time updates booking + notifies; conflict is flagged',
	static function () use ( $t ) {
		$r = $t::book( 'full_onsite' );
		$t::run_jobs();
		$eid = $t::booking( $r['id'] )['gcal_event_id'];

		$t::$google->move( 'bookings@group', $eid, '2026-11-11T13:00:00-05:00', '2026-11-11T14:00:00-05:00' );
		( new Calendar_Sync() )->sync_calendar( 'bookings@group' );
		$b = $t::booking( $r['id'] );
		$t::eq( '2026-11-11 18:00:00', $b['start_utc'], 'website booking moved' );
		$t::eq( '2026-11-11 19:15:00', $b['block_end_utc'], 'buffers re-applied' );
		$t::eq( 1, count( $t::mails_of( 'time has changed', 'jane@example.test' ) ), 'customer notified of move' );

		// Another booking + busy event; move onto them → conflict flagged, booking unchanged.
		$t::book( 'full_onsite', '2026-11-12T15:00:00Z', array( 'email' => 'other@example.test' ) );
		$t::$google->move( 'bookings@group', $eid, '2026-11-12T10:30:00-05:00', '2026-11-12T11:30:00-05:00' );
		( new Calendar_Sync() )->sync_all();
		$b = $t::booking( $r['id'] );
		$t::eq( '2026-11-11 18:00:00', $b['start_utc'], 'conflicting move not applied' );
		$t::ok( isset( $b['review_flags']['calendar_move_conflict'] ) && $b['needs_review'], 'conflict flagged for staff' );
		$t::eq( 1, count( $t::mails_of( 'needs review', 'staff@example.test' ) ), 'staff alerted' );
		$t::eq( 1, count( $t::mails_of( 'time has changed', 'jane@example.test' ) ), 'customer not notified of rejected move' );

		Booking_Manager::revert_google_move( $r['id'] );
		$t::run_jobs();
		$t::eq( '2026-11-11T18:00:00Z', $t::$google->events['bookings@group'][ $eid ]['start']['dateTime'], 'staff revert pushes website time back' );
		$t::eq( 0, $t::booking( $r['id'] )['needs_review'], 'flag resolved' );

		$t::$google->move( 'bookings@group', $eid, '2026-11-09T08:00:00-05:00', '2026-11-09T09:00:00-05:00' );
		( new Calendar_Sync() )->sync_all();
		$t::ok( isset( $t::booking( $r['id'] )['review_flags']['calendar_move_conflict'] ), 'move into the past flagged' );
	}
);

$t::test(
	'google→website: deleting a PAID booking event flags review and preserves payment & audit',
	static function () use ( $t ) {
		$r   = $t::book( 'full_online' );
		$inv = $t::invoice( $r['id'], 'full' );
		$pid = $t::$qbo->pay_invoice( $inv['qbo_invoice_id'], 150 );
		$t::webhook( 'Payment', $pid );
		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'confirmed' );

		$t::$google->delete( 'bookings@group', $b['gcal_event_id'] );
		( new Calendar_Sync() )->sync_all();
		$b = $t::booking( $r['id'] );
		$t::eq( 'confirmed', $b['status'], 'booking NOT auto-cancelled' );
		$t::eq( 'paid', $b['payment_status'], 'payment status preserved' );
		$t::ok( isset( $b['review_flags']['calendar_event_deleted'] ), 'flagged' );
		$t::ok( false !== strpos( $b['review_flags']['calendar_event_deleted']['message'], 'PAID' ), 'flag mentions payment' );
		$t::eq( 1, count( \QboGcalBooking\Bookings::payments( $r['id'] ) ), 'payment record kept' );
		Booking_Manager::restore_google_event( $r['id'] );
		$t::run_jobs();
		$t::eq( 'confirmed', $t::$google->events['bookings@group'][ $b['gcal_event_id'] ]['status'], 'staff can restore event (409 → patch)' );
	}
);
