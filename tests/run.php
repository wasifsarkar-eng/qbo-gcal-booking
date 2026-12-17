<?php
/**
 * Test runner: php tests/run.php [name-filter]
 *
 * @package QboGcalBooking\Tests
 */

require __DIR__ . '/bootstrap.php';

foreach ( glob( __DIR__ . '/cases/*.php' ) as $file ) {
	require $file;
}

echo "Booking Sync for QuickBooks & Google Calendar — local test suite (fakes; no live APIs)\n\n";
exit( Qgb_Test::run( $argv[1] ?? '' ) );
