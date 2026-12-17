<?php
/**
 * Thin JSON HTTP helper over the WordPress HTTP API.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Http {
	/**
	 * Perform a request.
	 *
	 * @param string            $method  Method.
	 * @param string            $url     URL.
	 * @param array             $headers Headers.
	 * @param array|string|null $body    Body (array => JSON unless form encoded).
	 * @param bool              $form    Send body form-encoded.
	 * @param int               $timeout Timeout seconds.
	 * @return array{status:int, body:array, raw:string, headers:array}
	 * @throws Api_Exception On transport failure.
	 */
	public static function request( string $method, string $url, array $headers = array(), $body = null, bool $form = false, int $timeout = 20 ): array {
		$headers = array_merge( array( 'Accept' => 'application/json' ), $headers );
		$args    = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => $timeout,
		);

		if ( null !== $body ) {
			if ( $form ) {
				$args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
				$args['body']                    = is_array( $body ) ? http_build_query( $body, '', '&' ) : $body;
			} else {
				$args['headers']['Content-Type'] = 'application/json';
				$args['body']                    = is_array( $body ) ? wp_json_encode( $body ) : $body;
			}
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new Api_Exception( 'HTTP transport error: ' . $response->get_error_message(), 0, true );
		}

		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );

		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => is_array( $decoded ) ? $decoded : array(),
			'raw'     => $raw,
			'headers' => (array) wp_remote_retrieve_headers( $response ),
		);
	}
}
