<?php
/**
 * Test bootstrap: loads WordPress against the local DB but uses isolated tables
 * (wp_qgbtest_*), fake HTTP for Google/Intuit, captured email, and restores options after.
 *
 * Usage: php tests/run.php [filter]
 *
 * @package QboGcalBooking\Tests
 */

if ( ! defined( 'QGB_TEST_TABLE_PREFIX' ) ) {
	define( 'QGB_TEST_TABLE_PREFIX', 'wp_qgbtest_' );
}
define( 'QGB_DISABLE_RATE_LIMIT', true );
define( 'WP_USE_THEMES', false );
define( 'QGB_ENCRYPTION_KEY', 'test-only-key-not-for-production' );
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'my-test-site.local';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_NAME'] = 'my-test-site.local';

$wp_root = getenv( 'WP_ROOT' ) ?: dirname( __DIR__, 4 );
require_once $wp_root . '/wp-load.php';

if ( ! class_exists( '\QboGcalBooking\Plugin' ) ) {
	require_once dirname( __DIR__ ) . '/qbo-gcal-booking.php';
	\QboGcalBooking\Plugin::instance()->init();
}
// Never let a test run reach a real endpoint.
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( preg_match( '/(intuit\.com|googleapis\.com|google\.com)$/', $host ) ) {
		$fake   = preg_match( '/intuit\.com$/', $host ) ? Qgb_Test::$qbo : Qgb_Test::$google;
		$result = $fake->handle( $args['method'], $url, (array) $args['headers'], $args['body'] ?? '' );
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $result[1] ),
			'response' => array( 'code' => $result[0], 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	return $pre;
}, 10, 3 );

require_once __DIR__ . '/fakes/class-fake-qbo.php';
require_once __DIR__ . '/fakes/class-fake-google.php';
require_once __DIR__ . '/class-qgb-test.php';
