<?php
/**
 * Google Calendar API v3 client with OAuth 2.0 (offline access).
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Google;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Clock;
use QboGcalBooking\Http;
use QboGcalBooking\Logger;
use QboGcalBooking\Settings;
use QboGcalBooking\Token_Store;

defined( 'ABSPATH' ) || exit;

class Google_Client {
	public const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
	public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	public const API       = 'https://www.googleapis.com/calendar/v3/';
	public const SCOPE     = 'https://www.googleapis.com/auth/calendar';

	/**
	 * Connected.
	 *
	 * @return bool
	 */
	public static function is_connected(): bool {
		return ! empty( Token_Store::get( 'google' )['refresh_token'] );
	}

	/**
	 * Redirect URI.
	 *
	 * @return string
	 */
	public static function redirect_uri(): string {
		return rest_url( 'qgb/v1/oauth/google' );
	}

	/**
	 * Authorization URL.
	 *
	 * @param string $state State.
	 * @return string
	 */
	public static function authorize_url( string $state ): string {
		return self::AUTH_URL . '?' . http_build_query(
			array(
				'client_id'              => Settings::get( 'google_client_id' ),
				'redirect_uri'           => self::redirect_uri(),
				'response_type'          => 'code',
				'scope'                  => self::SCOPE,
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Exchange code.
	 *
	 * @param string $code Code.
	 * @return void
	 * @throws Api_Exception On failure.
	 */
	public static function exchange_code( string $code ): void {
		$r = Http::request(
			'POST',
			self::TOKEN_URL,
			array(),
			array(
				'code'          => $code,
				'client_id'     => Settings::get( 'google_client_id' ),
				'client_secret' => Settings::get( 'google_client_secret' ),
				'redirect_uri'  => self::redirect_uri(),
				'grant_type'    => 'authorization_code',
			),
			true
		);
		if ( 200 !== $r['status'] || empty( $r['body']['refresh_token'] ) ) {
			throw new Api_Exception( 'Google token exchange failed: ' . ( $r['body']['error'] ?? $r['status'] ), $r['status'] );
		}
		Token_Store::save(
			'google',
			array(
				'access_token'  => $r['body']['access_token'],
				'refresh_token' => $r['body']['refresh_token'],
				'expires_at'    => Clock::now()->getTimestamp() + (int) $r['body']['expires_in'],
			)
		);
		delete_option( 'qgb_google_reauth_required' );
		Logger::info( 'google', 'Google Calendar connected' );
	}

	/**
	 * Disconnect.
	 *
	 * @return void
	 */
	public static function disconnect(): void {
		$t = Token_Store::get( 'google' );
		if ( ! empty( $t['refresh_token'] ) ) {
			try {
				Http::request( 'POST', 'https://oauth2.googleapis.com/revoke', array(), array( 'token' => $t['refresh_token'] ), true );
			} catch ( \Throwable $e ) {
				Logger::warning( 'google', 'Revoke failed: ' . $e->getMessage() );
			}
		}
		Token_Store::delete( 'google' );
	}

	/**
	 * API request.
	 *
	 * @param string     $method  Method.
	 * @param string     $path    Path relative to API root.
	 * @param array      $query   Query.
	 * @param array|null $body    Body.
	 * @param int[]      $allowed Non-2xx statuses returned instead of thrown.
	 * @return array{status:int, body:array}
	 * @throws Api_Exception On failure.
	 */
	public function request( string $method, string $path, array $query = array(), ?array $body = null, array $allowed = array() ): array {
		$url = self::API . ltrim( $path, '/' ) . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
		$r   = Http::request( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token() ), $body );
		if ( 401 === $r['status'] ) {
			$r = Http::request( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token( true ) ), $body );
		}
		if ( ( $r['status'] >= 400 || 0 === $r['status'] ) && ! in_array( $r['status'], $allowed, true ) ) {
			throw Api_Exception::from_response( 'Google Calendar', $r );
		}
		return array(
			'status' => $r['status'],
			'body'   => $r['body'],
		);
	}

	/**
	 * Calendars the user can access.
	 *
	 * @return array[]
	 */
	public function calendars(): array {
		$items = array();
		$page  = null;
		do {
			$q = array( 'maxResults' => 250 );
			if ( $page ) {
				$q['pageToken'] = $page;
			}
			$body  = $this->request( 'GET', 'users/me/calendarList', $q )['body'];
			$items = array_merge( $items, $body['items'] ?? array() );
			$page  = $body['nextPageToken'] ?? null;
		} while ( $page );
		return $items;
	}

	/**
	 * Free/busy for calendars.
	 *
	 * @param string[]           $calendar_ids Calendars.
	 * @param \DateTimeImmutable $from         From.
	 * @param \DateTimeImmutable $to           To.
	 * @return array<string, array[]> calendar => [[start_ts, end_ts], ...]
	 * @throws Api_Exception On per-calendar errors (cannot verify).
	 */
	public function free_busy( array $calendar_ids, \DateTimeImmutable $from, \DateTimeImmutable $to ): array {
		$body = $this->request(
			'POST',
			'freeBusy',
			array(),
			array(
				'timeMin' => $from->format( 'Y-m-d\TH:i:s\Z' ),
				'timeMax' => $to->format( 'Y-m-d\TH:i:s\Z' ),
				'items'   => array_map( static fn( $id ) => array( 'id' => $id ), array_values( $calendar_ids ) ),
			)
		)['body'];
		$out  = array();
		foreach ( $body['calendars'] ?? array() as $id => $cal ) {
			if ( ! empty( $cal['errors'] ) ) {
				throw new Api_Exception( 'Google free/busy unavailable for a calendar: ' . ( $cal['errors'][0]['reason'] ?? 'error' ), 0, true );
			}
			foreach ( $cal['busy'] ?? array() as $b ) {
				$out[ $id ][] = array( strtotime( $b['start'] ), strtotime( $b['end'] ) );
			}
		}
		return $out;
	}

	/**
	 * Access token.
	 *
	 * @param bool $force Force refresh.
	 * @return string
	 * @throws Api_Exception When not connected.
	 */
	private function token( bool $force = false ): string {
		$t = Token_Store::get( 'google' );
		if ( empty( $t['refresh_token'] ) ) {
			throw new Api_Exception( 'Google Calendar is not connected', 0, false );
		}
		if ( ! $force && ! empty( $t['access_token'] ) && (int) $t['expires_at'] > Clock::now()->getTimestamp() + 120 ) {
			return $t['access_token'];
		}
		return Token_Store::with_lock(
			'google_refresh',
			static function () use ( $t ) {
				$fresh = Token_Store::get( 'google' );
				if ( ( $fresh['access_token'] ?? '' ) !== ( $t['access_token'] ?? '' ) && (int) $fresh['expires_at'] > Clock::now()->getTimestamp() + 120 ) {
					return $fresh['access_token'];
				}
				$r = Http::request(
					'POST',
					self::TOKEN_URL,
					array(),
					array(
						'client_id'     => Settings::get( 'google_client_id' ),
						'client_secret' => Settings::get( 'google_client_secret' ),
						'refresh_token' => $fresh['refresh_token'],
						'grant_type'    => 'refresh_token',
					),
					true
				);
				if ( 200 !== $r['status'] || empty( $r['body']['access_token'] ) ) {
					if ( 'invalid_grant' === ( $r['body']['error'] ?? '' ) ) {
						update_option( 'qgb_google_reauth_required', 1, false );
					}
					throw new Api_Exception( 'Google token refresh failed: ' . ( $r['body']['error'] ?? $r['status'] ), $r['status'], $r['status'] >= 500 );
				}
				$fresh['access_token'] = $r['body']['access_token'];
				$fresh['expires_at']   = Clock::now()->getTimestamp() + (int) $r['body']['expires_in'];
				Token_Store::save( 'google', $fresh );
				return $fresh['access_token'];
			}
		);
	}
}
