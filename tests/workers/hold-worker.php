<?php
/**
 * Concurrency worker: waits for a shared start instant, then tries to hold a slot.
 * Usage: php hold-worker.php <start_utc> <duration_min> <go_at_microtime>
 *
 * @package QboGcalBooking\Tests
 */

define( 'QGB_TEST_TABLE_PREFIX', 'wp_qgbtest_' );
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST'] = 'my-test-site.local';
require dirname( __DIR__, 5 ) . '/wp-load.php';
if ( ! class_exists( '\QboGcalBooking\Bookings' ) ) {
	require_once dirname( __DIR__, 2 ) . '/qbo-gcal-booking.php';
}

[ , $start, $duration, $go_at ] = $argv;
$start_ts = strtotime( $start );
$end_ts   = $start_ts + (int) $duration * 60;
$data     = array(
	'public_ref'      => 'BK' . strtoupper( substr( md5( uniqid( '', true ) ), 0, 10 ) ),
	'access_key_hash' => str_repeat( '0', 64 ),
	'service_id'      => 1,
	'resource_key'    => 'default',
	'start_utc'       => gmdate( 'Y-m-d H:i:s', $start_ts ),
	'end_utc'         => gmdate( 'Y-m-d H:i:s', $end_ts ),
	'block_start_utc' => gmdate( 'Y-m-d H:i:s', $start_ts ),
	'block_end_utc'   => gmdate( 'Y-m-d H:i:s', $end_ts + 900 ),
	'holds_slot'      => 1,
	'status'          => 'pending_payment',
	'payment_status'  => 'unpaid',
	'payment_option'  => 'deposit_online',
	'hold_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 1200 ),
	'customer_name'   => 'Racer ' . getmypid(),
	'customer_email'  => 'racer@example.test',
);
// Spin until the shared start instant so all workers hit the DB together.
while ( microtime( true ) < (float) $go_at ) {
	usleep( 200 );
}
$id = \QboGcalBooking\Bookings::insert_with_hold( $data );
echo $id ? "OK $id\n" : "TAKEN\n";
