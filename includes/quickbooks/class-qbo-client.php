<?php
/**
 * QuickBooks Online Accounting + Payments API client with OAuth 2.0.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Quickbooks;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Clock;
use QboGcalBooking\Http;
use QboGcalBooking\Logger;
use QboGcalBooking\Settings;
use QboGcalBooking\Token_Store;

defined( 'ABSPATH' ) || exit;

class Qbo_Client {
	public const MINOR_VERSION = 75;
	public const AUTH_URL      = 'https://appcenter.intuit.com/connect/oauth2';
	public const TOKEN_URL     = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';
	public const REVOKE_URL    = 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke';
	public const SCOPES        = 'com.intuit.quickbooks.accounting com.intuit.quickbooks.payment';

	/**
	 * Is the integration connected.
	 *
	 * @return bool
	 */
	public static function is_connected(): bool {
		$t = Token_Store::get( 'qbo' );
		return ! empty( $t['refresh_token'] ) && ! empty( $t['realm_id'] );
	}

	/**
	 * Sandbox or production.
	 *
	 * @return bool
	 */
	public static function is_sandbox(): bool {
		return 'production' !== Settings::get( 'qbo_environment', 'sandbox' );
	}

	/**
	 * Accounting API base.
	 *
	 * @return string
	 */
	public static function accounting_base(): string {
		return self::is_sandbox() ? 'https://sandbox-quickbooks.api.intuit.com/v3/company/' : 'https://quickbooks.api.intuit.com/v3/company/';
	}

	/**
	 * Payments API base.
	 *
	 * @return string
	 */
	public static function payments_base(): string {
		return self::is_sandbox() ? 'https://sandbox.api.intuit.com/quickbooks/v4/payments/' : 'https://api.intuit.com/quickbooks/v4/payments/';
	}

	/**
	 * Public card tokenization endpoint (called from the customer's browser, no OAuth).
	 *
	 * @return string
	 */
	public static function tokens_url(): string {
		return self::payments_base() . 'tokens';
	}

	/**
	 * OAuth redirect URI to register in the Intuit developer portal.
	 *
	 * @return string
	 */
	public static function redirect_uri(): string {
		return rest_url( 'qgb/v1/oauth/qbo' );
	}

	/**
	 * Authorization URL.
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function authorize_url( string $state ): string {
		return add_query_arg(
			array(
				'client_id'     => rawurlencode( (string) Settings::get( 'qbo_client_id' ) ),
				'response_type' => 'code',
				'scope'         => rawurlencode( self::SCOPES ),
				'redirect_uri'  => rawurlencode( self::redirect_uri() ),
				'state'         => rawurlencode( $state ),
			),
			self::AUTH_URL
		);
	}

	/**
	 * Exchange an authorization code.
	 *
	 * @param string $code     Code.
	 * @param string $realm_id Company realm ID.
	 * @return void
	 * @throws Api_Exception On failure.
	 */
	public static function exchange_code( string $code, string $realm_id ): void {
		$response = self::token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => self::redirect_uri(),
			)
		);
		self::store_tokens( $response, $realm_id );
		Logger::info( 'qbo', 'QuickBooks connected', array( 'realm_id' => $realm_id ) );
	}

	/**
	 * Disconnect and revoke.
	 *
	 * @return void
	 */
	public static function disconnect(): void {
		$tokens = Token_Store::get( 'qbo' );
		if ( ! empty( $tokens['refresh_token'] ) ) {
			try {
				Http::request( 'POST', self::REVOKE_URL, self::basic_auth_header(), array( 'token' => $tokens['refresh_token'] ) );
			} catch ( \Throwable $e ) {
				Logger::warning( 'qbo', 'Token revoke failed: ' . $e->getMessage() );
			}
		}
		Token_Store::delete( 'qbo' );
	}

	/**
	 * Realm ID.
	 *
	 * @return string
	 */
	public function realm_id(): string {
		return (string) ( Token_Store::get( 'qbo' )['realm_id'] ?? '' );
	}

	/**
	 * GET an accounting resource path, e.g. "invoice/123".
	 *
	 * @param string $path  Path.
	 * @param array  $query Query.
	 * @return array
	 */
	public function get( string $path, array $query = array() ): array {
		return $this->request( 'GET', $path, $query );
	}

	/**
	 * POST an accounting resource, idempotent through Intuit's requestid parameter.
	 *
	 * @param string      $path       Path.
	 * @param array       $body       Body.
	 * @param string|null $request_id Idempotency key.
	 * @param array       $query      Query.
	 * @return array
	 */
	public function post( string $path, array $body, ?string $request_id = null, array $query = array() ): array {
		if ( null !== $request_id ) {
			$query['requestid'] = $request_id;
		}
		return $this->request( 'POST', $path, $query, $body );
	}

	/**
	 * Run a QBO SQL-like query.
	 *
	 * @param string $sql Query.
	 * @return array QueryResponse.
	 */
	public function query( string $sql ): array {
		return $this->get( 'query', array( 'query' => $sql ) )['QueryResponse'] ?? array();
	}

	/**
	 * Accounting request.
	 *
	 * @param string     $method Method.
	 * @param string     $path   Path.
	 * @param array      $query  Query.
	 * @param array|null $body   Body.
	 * @return array
	 * @throws Api_Exception On failure.
	 */
	public function request( string $method, string $path, array $query = array(), ?array $body = null ): array {
		$realm = $this->realm_id();
		if ( '' === $realm ) {
			throw new Api_Exception( 'QuickBooks is not connected', 0, false );
		}
		$query['minorversion'] = self::MINOR_VERSION;
		$url                   = self::accounting_base() . rawurlencode( $realm ) . '/' . ltrim( $path, '/' ) . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );

		$response = $this->authorized( $method, $url, $body );
		if ( $response['status'] >= 400 ) {
			throw Api_Exception::from_response( 'QuickBooks', $response );
		}
		if ( isset( $response['body']['Fault'] ) ) {
			throw new Api_Exception( 'QuickBooks fault: ' . wp_json_encode( $response['body']['Fault'] ), 400, false, $response['body'] );
		}
		return $response['body'];
	}

	/**
	 * Payments API request (v4). Request-Id makes charges idempotent.
	 *
	 * @param string     $method     Method.
	 * @param string     $path       Path, e.g. "charges".
	 * @param array|null $body       Body.
	 * @param string     $request_id Request-Id.
	 * @return array
	 * @throws Api_Exception On failure.
	 */
	public function payments( string $method, string $path, ?array $body, string $request_id ): array {
		$response = $this->authorized( $method, self::payments_base() . ltrim( $path, '/' ), $body, array( 'Request-Id' => $request_id ) );
		if ( $response['status'] >= 400 ) {
			throw Api_Exception::from_response( 'QuickBooks Payments', $response );
		}
		return $response['body'];
	}

	/**
	 * Request with bearer token, refreshing once on 401.
	 *
	 * @param string     $method  Method.
	 * @param string     $url     URL.
	 * @param array|null $body    Body.
	 * @param array      $headers Extra headers.
	 * @return array
	 */
	private function authorized( string $method, string $url, ?array $body, array $headers = array() ): array {
		$token    = $this->access_token();
		$response = Http::request( $method, $url, array_merge( $headers, array( 'Authorization' => 'Bearer ' . $token ) ), $body );
		if ( 401 === $response['status'] ) {
			$token    = $this->access_token( true );
			$response = Http::request( $method, $url, array_merge( $headers, array( 'Authorization' => 'Bearer ' . $token ) ), $body );
		}
		return $response;
	}

	/**
	 * Valid access token.
	 *
	 * @param bool $force Force refresh.
	 * @return string
	 * @throws Api_Exception When not connected.
	 */
	private function access_token( bool $force = false ): string {
		$tokens = Token_Store::get( 'qbo' );
		if ( empty( $tokens['refresh_token'] ) ) {
			throw new Api_Exception( 'QuickBooks is not connected', 0, false );
		}
		if ( ! $force && ! empty( $tokens['access_token'] ) && (int) $tokens['expires_at'] > Clock::now()->getTimestamp() + 120 ) {
			return $tokens['access_token'];
		}

		return Token_Store::with_lock(
			'qbo_refresh',
			static function () use ( $tokens ) {
				$fresh = Token_Store::get( 'qbo' );
				// Another process refreshed while we waited.
				if ( ( $fresh['access_token'] ?? '' ) !== ( $tokens['access_token'] ?? '' ) && (int) $fresh['expires_at'] > Clock::now()->getTimestamp() + 120 ) {
					return $fresh['access_token'];
				}
				$response = self::token_request(
					array(
						'grant_type'    => 'refresh_token',
						'refresh_token' => $fresh['refresh_token'],
					)
				);
				return self::store_tokens( $response, (string) $fresh['realm_id'] );
			}
		);
	}

	/**
	 * Token endpoint call.
	 *
	 * @param array $form Form.
	 * @return array
	 * @throws Api_Exception On failure.
	 */
	private static function token_request( array $form ): array {
		$response = Http::request( 'POST', self::TOKEN_URL, self::basic_auth_header(), $form, true );
		if ( 200 !== $response['status'] || empty( $response['body']['access_token'] ) ) {
			$invalid_grant = 'invalid_grant' === ( $response['body']['error'] ?? '' );
			if ( $invalid_grant ) {
				update_option( 'qgb_qbo_reauth_required', 1, false );
			}
			throw new Api_Exception( 'QuickBooks token request failed (' . ( $response['body']['error'] ?? $response['status'] ) . ')' . ( $invalid_grant ? ' — reconnect QuickBooks in Settings.' : '' ), $response['status'], ! $invalid_grant && $response['status'] >= 500 );
		}
		return $response['body'];
	}

	/**
	 * Persist token response.
	 *
	 * @param array  $response Token response.
	 * @param string $realm_id Realm.
	 * @return string Access token.
	 */
	private static function store_tokens( array $response, string $realm_id ): string {
		$now = Clock::now()->getTimestamp();
		Token_Store::save(
			'qbo',
			array(
				'access_token'       => $response['access_token'],
				'refresh_token'      => $response['refresh_token'],
				'expires_at'         => $now + (int) ( $response['expires_in'] ?? 3600 ),
				'refresh_expires_at' => $now + (int) ( $response['x_refresh_token_expires_in'] ?? 8640000 ),
				'realm_id'           => $realm_id,
				'environment'        => self::is_sandbox() ? 'sandbox' : 'production',
				'updated_at'         => $now,
			)
		);
		delete_option( 'qgb_qbo_reauth_required' );
		return $response['access_token'];
	}

	/**
	 * Basic auth header.
	 *
	 * @return array
	 */
	private static function basic_auth_header(): array {
		return array( 'Authorization' => 'Basic ' . base64_encode( Settings::get( 'qbo_client_id' ) . ':' . Settings::get( 'qbo_client_secret' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
