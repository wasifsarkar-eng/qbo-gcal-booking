<?php
/**
 * In-memory Google Calendar v3 fake: events with etags, syncToken incremental sync with
 * deleted events (showDeleted), 410 on invalidated tokens, client-specified IDs (409 on
 * reuse), freeBusy from opaque events, watch/stop channels.
 *
 * @package QboGcalBooking\Tests
 */

class Fake_Google {
	public array $events    = array(); // calendar => id => event.
	public array $channels  = array();
	public array $calls     = array();
	public int $version     = 1;
	public bool $expire_tokens = false;
	public bool $fail_all   = false;

	public function add_event( string $cal, string $id, string $start, string $end, array $extra = array() ): array {
		$event = array_merge(
			array(
				'id'           => $id,
				'status'       => 'confirmed',
				'summary'      => 'PRIVATE: dentist appointment',
				'description'  => 'secret details',
				'start'        => strlen( $start ) === 10 ? array( 'date' => $start ) : array( 'dateTime' => $start ),
				'end'          => strlen( $end ) === 10 ? array( 'date' => $end ) : array( 'dateTime' => $end ),
				'transparency' => 'opaque',
			),
			$extra
		);
		return $this->put( $cal, $event );
	}

	/** Expand a daily/weekly recurring series as Google does with singleEvents=true. */
	public function add_recurring( string $cal, string $id, string $start, string $end, int $count, int $every_days ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$s = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $start ) + $i * $every_days * 86400 );
			$e = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $end ) + $i * $every_days * 86400 );
			$this->add_event( $cal, $id . '_' . gmdate( 'Ymd\THis\Z', strtotime( $s ) ), $s, $e, array( 'recurringEventId' => $id ) );
		}
	}

	public function move( string $cal, string $id, string $start, string $end ): void {
		$e          = $this->events[ $cal ][ $id ];
		$e['start'] = array( 'dateTime' => $start, 'timeZone' => 'America/New_York' );
		$e['end']   = array( 'dateTime' => $end, 'timeZone' => 'America/New_York' );
		$this->put( $cal, $e );
	}

	public function delete( string $cal, string $id ): void {
		$e           = $this->events[ $cal ][ $id ];
		$e['status'] = 'cancelled';
		$this->put( $cal, $e );
	}

	private function put( string $cal, array $event ): array {
		++$this->version;
		$event['etag']               = '"' . $this->version . '"';
		$event['_v']                 = $this->version;
		$this->events[ $cal ][ $event['id'] ] = $event;
		return $event;
	}

	private function public_event( array $e ): array {
		unset( $e['_v'] );
		return $e;
	}

	public function handle( string $method, string $url, array $headers, $body ): array {
		$this->calls[] = array( $method, $url );
		if ( $this->fail_all ) {
			return array( 503, array( 'error' => array( 'message' => 'backendError' ) ) );
		}
		if ( false !== strpos( $url, 'oauth2.googleapis.com/token' ) ) {
			return array( 200, array( 'access_token' => 'g-at', 'expires_in' => 3599 ) );
		}
		$parts = wp_parse_url( $url );
		parse_str( $parts['query'] ?? '', $q );
		$path = preg_replace( '#^/calendar/v3/#', '', $parts['path'] );
		$data = is_string( $body ) && '' !== $body ? json_decode( $body, true ) : array();

		if ( 'POST' === $method && 'freeBusy' === $path ) {
			$from = strtotime( $data['timeMin'] );
			$to   = strtotime( $data['timeMax'] );
			$out  = array();
			foreach ( $data['items'] as $item ) {
				$busy = array();
				foreach ( $this->events[ $item['id'] ] ?? array() as $e ) {
					if ( 'cancelled' === $e['status'] || 'transparent' === ( $e['transparency'] ?? '' ) ) {
						continue;
					}
					$s = strtotime( $e['start']['dateTime'] ?? $e['start']['date'] . 'T00:00:00-05:00' );
					$n = strtotime( $e['end']['dateTime'] ?? $e['end']['date'] . 'T00:00:00-05:00' );
					if ( $s < $to && $n > $from ) {
						$busy[] = array( 'start' => gmdate( 'c', max( $s, $from ) ), 'end' => gmdate( 'c', min( $n, $to ) ) );
					}
				}
				$out[ $item['id'] ] = array( 'busy' => $busy );
			}
			return array( 200, array( 'calendars' => $out ) );
		}
		if ( 'GET' === $method && 'users/me/calendarList' === $path ) {
			return array( 200, array( 'items' => array( array( 'id' => 'primary', 'summary' => 'Owner' ), array( 'id' => 'bookings@group', 'summary' => 'Bookings' ), array( 'id' => 'slots@group', 'summary' => 'Bookable Slots' ) ) ) );
		}
		if ( 'POST' === $method && 'channels/stop' === $path ) {
			$this->channels[ $data['id'] ]['stopped'] = true;
			return array( 204, array() );
		}
		if ( ! preg_match( '#^calendars/([^/]+)/events(?:/(watch|[^/]+))?$#', $path, $m ) ) {
			return array( 404, array() );
		}
		$cal = rawurldecode( $m[1] );
		$sub = isset( $m[2] ) ? rawurldecode( $m[2] ) : '';

		if ( 'POST' === $method && 'watch' === $sub ) {
			$this->channels[ $data['id'] ] = array( 'calendar' => $cal, 'token' => $data['token'], 'address' => $data['address'] );
			return array( 200, array( 'id' => $data['id'], 'resourceId' => 'res-' . md5( $cal ), 'expiration' => (string) ( ( Qgb_Test::now_ts() + 7 * 86400 ) * 1000 ) ) );
		}
		if ( 'GET' === $method && '' === $sub ) {
			$since = 0;
			if ( isset( $q['syncToken'] ) ) {
				if ( $this->expire_tokens ) {
					$this->expire_tokens = false;
					return array( 410, array( 'error' => array( 'code' => 410, 'message' => 'Sync token is no longer valid' ) ) );
				}
				$since = (int) substr( $q['syncToken'], 3 );
			}
			$items = array();
			foreach ( $this->events[ $cal ] ?? array() as $e ) {
				if ( $e['_v'] > $since && ( $since > 0 || 'cancelled' !== $e['status'] || 'true' === ( $q['showDeleted'] ?? '' ) ) ) {
					$items[] = $this->public_event( $e );
				}
			}
			return array( 200, array( 'items' => $items, 'nextSyncToken' => 'tok' . $this->version, 'timeZone' => 'America/New_York' ) );
		}
		if ( 'POST' === $method && '' === $sub ) {
			if ( isset( $this->events[ $cal ][ $data['id'] ] ) ) {
				return array( 409, array( 'error' => array( 'code' => 409, 'message' => 'The requested identifier already exists.' ) ) );
			}
			return array( 200, $this->public_event( $this->put( $cal, $data ) ) );
		}
		if ( 'PATCH' === $method && $sub ) {
			if ( ! isset( $this->events[ $cal ][ $sub ] ) ) {
				return array( 404, array() );
			}
			return array( 200, $this->public_event( $this->put( $cal, array_merge( $this->events[ $cal ][ $sub ], $data ) ) ) );
		}
		if ( 'DELETE' === $method && $sub ) {
			if ( ! isset( $this->events[ $cal ][ $sub ] ) || 'cancelled' === $this->events[ $cal ][ $sub ]['status'] ) {
				return array( 410, array() );
			}
			$this->delete( $cal, $sub );
			return array( 204, array() );
		}
		return array( 404, array() );
	}
}
