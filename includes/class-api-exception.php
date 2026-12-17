<?php
/**
 * External API failure.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Api_Exception extends \RuntimeException {
	/**
	 * HTTP status (0 for transport errors).
	 *
	 * @var int
	 */
	public int $status;

	/**
	 * Whether a retry might succeed.
	 *
	 * @var bool
	 */
	public bool $retryable;

	/**
	 * Decoded response body.
	 *
	 * @var array
	 */
	public array $body;

	/**
	 * Constructor.
	 *
	 * @param string $message   Message.
	 * @param int    $status    HTTP status.
	 * @param bool   $retryable Retryable.
	 * @param array  $body      Body.
	 */
	public function __construct( string $message, int $status = 0, bool $retryable = false, array $body = array() ) {
		parent::__construct( $message, $status );
		$this->status    = $status;
		$this->retryable = $retryable;
		$this->body      = $body;
	}

	/**
	 * Build from a response.
	 *
	 * @param string $service  Service label.
	 * @param array  $response Response from Http::request().
	 * @return self
	 */
	public static function from_response( string $service, array $response ): self {
		$status    = $response['status'];
		$retryable = 429 === $status || $status >= 500;
		$detail    = substr( wp_strip_all_tags( $response['raw'] ), 0, 500 );
		return new self( sprintf( '%s API error %d: %s', $service, $status, $detail ), $status, $retryable, $response['body'] );
	}
}
