<?php
/**
 * Customer-facing booking failure (message is safe to display).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Booking_Exception extends \RuntimeException {
	/**
	 * Machine code.
	 *
	 * @var string
	 */
	public string $error_code;

	/**
	 * Constructor.
	 *
	 * @param string $error_code Code.
	 * @param string $message    Message.
	 * @param int    $status     HTTP status.
	 */
	public function __construct( string $error_code, string $message, int $status = 400 ) {
		parent::__construct( $message, $status );
		$this->error_code = $error_code;
	}
}
