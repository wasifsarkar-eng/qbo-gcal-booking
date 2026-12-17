<?php
/**
 * Two-way Google Calendar sync.
 *
 * Google → website: push notifications trigger incremental sync (syncToken) per calendar;
 * periodic reconciliation covers missed pushes; a 410 resets to a full sync. Recurring events
 * are expanded server-side (singleEvents=true), cancelled instances/events delete their cached
 * block, transparent ("free") events never block. Only times are cached — never titles,
 * attendees or descriptions — so nothing private can reach the public booking page.
 *
 * Website → Google: confirmed bookings get an event with a deterministic ID and a private
 * extended property linking it to the booking. Our own writes are recognised by etag, which
 * prevents sync loops; the deterministic ID prevents duplicate events on retries.
 *
 * @package QboGcalBooking\Google
 */

namespace QboGcalBooking\Google;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Availability;
use QboGcalBooking\Booking_Exception;
use QboGcalBooking\Booking_Manager;
use QboGcalBooking\Bookings;
use QboGcalBooking\Clock;
use QboGcalBooking\Crypto;
use QboGcalBooking\Jobs;
use QboGcalBooking\Logger;
use QboGcalBooking\Schema;
use QboGcalBooking\Services;
use QboGcalBooking\Settings;

defined( 'ABSPATH' ) || exit;

class Calendar_Sync {
	public const STATE_OPTION = 'qgb_gcal_state';

	/**
	 * Client.
	 *
	 * @var Google_Client
	 */
	private Google_Client $client;

	/**
	 * Constructor.
	 *
	 * @param Google_Client|null $client Client.
	 */
	public function __construct( ?Google_Client $client = null ) {
		$this->client = $client ?? new Google_Client();
	}

	/**
	 * Calendars to sync with their role.
	 *
	 * @return array<string,string> calendar_id => busy|bookable
	 */
	public static function calendars(): array {
		$out = array();
		foreach ( (array) Settings::get( 'google_conflict_calendars', array() ) as $id ) {
			if ( '' !== (string) $id ) {
				$out[ (string) $id ] = 'busy';
			}
		}
		$booking = (string) Settings::get( 'google_booking_calendar', '' );
		if ( '' !== $booking ) {
			$out[ $booking ] = 'busy';
		}
		$bookable = (string) Settings::get( 'google_bookable_calendar', '' );
		if ( '' !== $bookable && in_array( Settings::get( 'availability_source' ), array( 'calendar', 'both' ), true ) ) {
			$out[ $bookable ] = 'bookable';
		}
		return $out;
	}

	/**
	 * Site marker stored on our events.
	 *
	 * @return string
	 */
	public static function site_hash(): string {
		return substr( md5( home_url() ), 0, 10 );
	}

	/**
	 * Deterministic Google event ID (base32hex alphabet: 0-9, a-v).
	 *
	 * @param array $booking Booking.
	 * @return string
	 */
	public static function event_id( array $booking ): string {
		return 'qgb' . self::site_hash() . strtolower( preg_replace( '/[^0-9a-v]/', '', strtolower( $booking['public_ref'] ) ) ) . 'b' . $booking['id'];
	}

	/**
	 * Sync one calendar (incremental when a sync token exists).
	 *
	 * @param string $calendar_id Calendar.
	 * @param bool   $full        Force full sync.
	 * @return int Events processed.
	 */
	public function sync_calendar( string $calendar_id, bool $full = false ): int {
		$roles = self::calendars();
		if ( ! isset( $roles[ $calendar_id ] ) ) {
			return 0;
		}
		$role  = $roles[ $calendar_id ];
		$hash  = sha1( $calendar_id );
		$state = self::state( $hash );
		$tz    = Settings::timezone();
		if ( ! empty( $state['time_zone'] ) ) {
			try {
				$tz = new \DateTimeZone( $state['time_zone'] );
			} catch ( \Exception $e ) {
				$tz = Settings::timezone();
			}
		}
		$token = $full ? null : ( $state['sync_token'] ?? null );
		if ( null === $token ) {
			$this->clear_cache( $hash );
		}

		$count = 0;
		$page  = null;
		do {
			$query = array(
				'singleEvents' => 'true',
				'showDeleted'  => 'true',
				'maxResults'   => 250,
			);
			if ( $token ) {
				$query['syncToken'] = $token;
			} else {
				$query['timeMin'] = Clock::now()->modify( '-1 day' )->format( 'Y-m-d\TH:i:s\Z' );
			}
			if ( $page ) {
				$query['pageToken'] = $page;
			}

			$r = $this->client->request( 'GET', 'calendars/' . rawurlencode( $calendar_id ) . '/events', $query, null, array( 410 ) );
			if ( 410 === $r['status'] ) {
				Logger::info( 'google', 'Sync token expired; running full sync', array( 'calendar' => $hash ) );
				$this->save_state( $hash, array( 'sync_token' => null ) );
				return $this->sync_calendar( $calendar_id, true );
			}
			$body = $r['body'];
			if ( ! empty( $body['timeZone'] ) && ( $state['time_zone'] ?? '' ) !== $body['timeZone'] ) {
				$this->save_state( $hash, array( 'time_zone' => $body['timeZone'] ) );
			}
			foreach ( $body['items'] ?? array() as $event ) {
				$this->apply_event( $calendar_id, $hash, $role, $event, $tz );
				++$count;
			}
			$page = $body['nextPageToken'] ?? null;
			if ( ! $page && ! empty( $body['nextSyncToken'] ) ) {
				$this->save_state(
					$hash,
					array(
						'calendar_id' => $calendar_id,
						'sync_token'  => $body['nextSyncToken'],
						'last_sync'   => Clock::mysql(),
						'last_full'   => $token ? ( $state['last_full'] ?? null ) : Clock::mysql(),
						'error'       => null,
					)
				);
			}
		} while ( $page );

		return $count;
	}

	/**
	 * Sync all configured calendars; record errors for the health screen.
	 *
	 * @param bool $full Full.
	 * @return void
	 */
	public function sync_all( bool $full = false ): void {
		if ( ! Google_Client::is_connected() ) {
			return;
		}
		foreach ( array_keys( self::calendars() ) as $calendar_id ) {
			try {
				$this->sync_calendar( $calendar_id, $full );
			} catch ( \Throwable $e ) {
				$this->save_state( sha1( $calendar_id ), array( 'error' => $e->getMessage() ) );
				Logger::error( 'google', 'Calendar sync failed: ' . $e->getMessage(), array( 'calendar' => sha1( $calendar_id ) ) );
			}
		}
	}

	/**
	 * Apply one event from Google.
	 *
	 * @param string        $calendar_id Calendar.
	 * @param string        $hash        Calendar hash.
	 * @param string        $role        busy|bookable.
	 * @param array         $event       Event resource.
	 * @param \DateTimeZone $tz          Calendar timezone (all-day events).
	 * @return void
	 */
	private function apply_event( string $calendar_id, string $hash, string $role, array $event, \DateTimeZone $tz ): void {
		global $wpdb;
		$table = Schema::table( 'gcal_events' );
		$id    = (string) ( $event['id'] ?? '' );
		if ( '' === $id ) {
			return;
		}

		$private    = $event['extendedProperties']['private'] ?? array();
		$booking_id = ( ( $private['qgb_site'] ?? '' ) === self::site_hash() ) ? (int) ( $private['qgb_booking_id'] ?? 0 ) : 0;
		if ( $booking_id ) {
			$booking = Bookings::get( $booking_id );
			if ( $booking ) {
				$this->apply_booking_event( $booking, $event );
			}
			$wpdb->delete(
				$table,
				array(
					'calendar_hash' => $hash,
					'event_id'      => $id,
				)
			);
			return;
		}

		$cancelled   = 'cancelled' === ( $event['status'] ?? '' );
		$transparent = 'transparent' === ( $event['transparency'] ?? 'opaque' );
		$times       = self::event_times( $event, $tz );
		$horizon     = Clock::now()->modify( '+' . ( (int) Settings::get( 'max_days_ahead', 60 ) + 7 ) . ' days' )->getTimestamp();

		if ( $cancelled || ! $times || ( 'busy' === $role && $transparent ) || $times[1] < Clock::now()->modify( '-1 day' )->getTimestamp() || $times[0] > $horizon ) {
			$wpdb->delete(
				$table,
				array(
					'calendar_hash' => $hash,
					'event_id'      => $id,
				)
			);
			return;
		}

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO $table (calendar_id, calendar_hash, event_id, kind, start_utc, end_utc, etag, updated_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %s) ON DUPLICATE KEY UPDATE kind = VALUES(kind), start_utc = VALUES(start_utc), end_utc = VALUES(end_utc), etag = VALUES(etag), updated_at = VALUES(updated_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$calendar_id,
				$hash,
				$id,
				$role,
				gmdate( 'Y-m-d H:i:s', $times[0] ),
				gmdate( 'Y-m-d H:i:s', $times[1] ),
				(string) ( $event['etag'] ?? '' ),
				Clock::mysql()
			)
		);
	}

	/**
	 * A change to one of our booking events made in Google Calendar.
	 *
	 * @param array $booking Booking.
	 * @param array $event   Event.
	 * @return void
	 */
	private function apply_booking_event( array $booking, array $event ): void {
		if ( 'cancelled' === ( $event['status'] ?? '' ) ) {
			if ( in_array( $booking['gcal_sync_state'], array( 'deleted', 'deleting' ), true ) ) {
				return; // Our own delete.
			}
			Booking_Manager::on_google_event_deleted( $booking['id'] );
			return;
		}
		$etag = (string) ( $event['etag'] ?? '' );
		if ( '' !== $etag && $etag === $booking['gcal_etag'] ) {
			return; // Echo of our own write.
		}
		$times = self::event_times( $event, Settings::timezone() );
		if ( ! $times ) {
			return;
		}
		if ( strtotime( $booking['start_utc'] . ' UTC' ) === $times[0] && strtotime( $booking['end_utc'] . ' UTC' ) === $times[1] ) {
			Bookings::update( $booking['id'], array( 'gcal_etag' => $etag ) );
			return;
		}
		Booking_Manager::on_google_event_moved( $booking['id'], $times[0], $times[1], $etag );
	}

	/**
	 * Create or update the Google event for a booking.
	 *
	 * @param int $booking_id Booking.
	 * @return void
	 */
	public function upsert_booking_event( int $booking_id ): void {
		$booking  = Bookings::get( $booking_id );
		$calendar = (string) Settings::get( 'google_booking_calendar', '' );
		if ( ! $booking || '' === $calendar || ! Google_Client::is_connected() ) {
			return;
		}
		if ( ! in_array( $booking['status'], array( 'confirmed', 'completed' ), true ) ) {
			return;
		}
		$calendar = $booking['gcal_calendar_id'] ?: $calendar;
		$service  = Services::get( $booking['service_id'] );
		$tz       = Settings::timezone()->getName();
		$event_id = $booking['gcal_event_id'] ?: self::event_id( $booking );
		$body     = array(
			'summary'            => sprintf( '%s — %s', $service['name'] ?? 'Booking', $booking['customer_name'] ),
			'description'        => sprintf(
				"Booking %s\nCustomer: %s <%s> %s\nPayment: %s (paid %s, due %s)\nManage: %s",
				$booking['public_ref'],
				$booking['customer_name'],
				$booking['customer_email'],
				$booking['customer_phone'],
				$booking['payment_status'],
				number_format( $booking['amount_paid'], 2 ),
				number_format( $booking['balance_due'], 2 ),
				admin_url( 'admin.php?page=qgb-bookings&booking=' . $booking['id'] )
			),
			'start'              => array(
				'dateTime' => Clock::utc( $booking['start_utc'] )->format( 'Y-m-d\TH:i:s\Z' ),
				'timeZone' => $tz,
			),
			'end'                => array(
				'dateTime' => Clock::utc( $booking['end_utc'] )->format( 'Y-m-d\TH:i:s\Z' ),
				'timeZone' => $tz,
			),
			'status'             => 'confirmed',
			'transparency'       => 'opaque',
			'extendedProperties' => array(
				'private' => array(
					'qgb_booking_id' => (string) $booking['id'],
					'qgb_site'       => self::site_hash(),
				),
			),
		);

		$path = 'calendars/' . rawurlencode( $calendar ) . '/events';
		if ( $booking['gcal_event_id'] ) {
			$r = $this->client->request( 'PATCH', $path . '/' . rawurlencode( $event_id ), array(), $body, array( 404, 410 ) );
			if ( in_array( $r['status'], array( 404, 410 ), true ) ) {
				$r = $this->insert_event( $path, $event_id, $body );
			}
		} else {
			$r = $this->insert_event( $path, $event_id, $body );
		}

		Bookings::update(
			$booking_id,
			array(
				'gcal_calendar_id' => $calendar,
				'gcal_event_id'    => $event_id,
				'gcal_etag'        => (string) ( $r['body']['etag'] ?? '' ),
				'gcal_sync_state'  => 'synced',
			)
		);
		Logger::info( 'google', 'Booking event synced to Google Calendar', array(), $booking_id );
	}

	/**
	 * Insert with a client-chosen ID; on 409 (exists, possibly cancelled) restore via PATCH.
	 *
	 * @param string $path     Events path.
	 * @param string $event_id Event ID.
	 * @param array  $body     Body.
	 * @return array
	 */
	private function insert_event( string $path, string $event_id, array $body ): array {
		$r = $this->client->request( 'POST', $path, array(), array( 'id' => $event_id ) + $body, array( 409 ) );
		if ( 409 === $r['status'] ) {
			$r = $this->client->request( 'PATCH', $path . '/' . rawurlencode( $event_id ), array(), $body );
		}
		return $r;
	}

	/**
	 * Delete the Google event of a booking.
	 *
	 * @param int $booking_id Booking.
	 * @return void
	 */
	public function delete_booking_event( int $booking_id ): void {
		$booking = Bookings::get( $booking_id );
		if ( ! $booking || ! $booking['gcal_event_id'] || ! Google_Client::is_connected() ) {
			return;
		}
		Bookings::update( $booking_id, array( 'gcal_sync_state' => 'deleting' ) );
		$this->client->request( 'DELETE', 'calendars/' . rawurlencode( $booking['gcal_calendar_id'] ) . '/events/' . rawurlencode( $booking['gcal_event_id'] ), array(), null, array( 404, 410 ) );
		Bookings::update( $booking_id, array( 'gcal_sync_state' => 'deleted' ) );
		Logger::info( 'google', 'Booking event removed from Google Calendar', array(), $booking_id );
	}

	/**
	 * Re-verify an interval against Google right before committing a booking.
	 *
	 * @param int      $block_start Block start ts.
	 * @param int      $block_end   Block end ts.
	 * @param int|null $exclude_id  Booking whose own event should be ignored.
	 * @return void
	 * @throws Booking_Exception When busy or unverifiable.
	 */
	public function recheck( int $block_start, int $block_end, ?int $exclude_id = null ): void {
		if ( ! Google_Client::is_connected() ) {
			return;
		}
		$busy_calendars = array_keys( array_filter( self::calendars(), static fn( $r ) => 'busy' === $r ) );
		$own            = $exclude_id ? Bookings::get( $exclude_id ) : null;

		try {
			if ( $busy_calendars ) {
				$busy = $this->client->free_busy( $busy_calendars, new \DateTimeImmutable( '@' . $block_start ), new \DateTimeImmutable( '@' . $block_end ) );
				foreach ( $busy as $periods ) {
					foreach ( $periods as $p ) {
						if ( $own && $p[0] >= strtotime( $own['start_utc'] . ' UTC' ) && $p[1] <= strtotime( $own['end_utc'] . ' UTC' ) ) {
							continue;
						}
						if ( $p[0] < $block_end && $p[1] > $block_start ) {
							throw new Booking_Exception( 'slot_unavailable', __( 'Sorry, that time is no longer available. Please choose another time.', 'qbo-gcal-booking' ), 409 );
						}
					}
				}
			}
			$bookable = (string) Settings::get( 'google_bookable_calendar', '' );
			if ( '' !== $bookable && isset( self::calendars()[ $bookable ] ) ) {
				$this->sync_calendar( $bookable );
			}
		} catch ( Api_Exception $e ) {
			if ( 'cached' !== Settings::get( 'google_fail_mode' ) || ! self::cache_is_fresh() ) {
				Logger::error( 'google', 'Could not verify Google availability: ' . $e->getMessage() );
				throw new Booking_Exception( 'availability_unverified', __( 'We could not confirm availability right now. Please try again in a minute.', 'qbo-gcal-booking' ), 503 );
			}
			Logger::warning( 'google', 'Google recheck failed; using fresh cached availability: ' . $e->getMessage() );
		}
	}

	/**
	 * Whether every calendar synced within 15 minutes.
	 *
	 * @return bool
	 */
	public static function cache_is_fresh(): bool {
		$limit = Clock::now()->modify( '-15 minutes' );
		foreach ( array_keys( self::calendars() ) as $calendar_id ) {
			$state = self::state( sha1( $calendar_id ) );
			if ( empty( $state['last_sync'] ) || Clock::utc( $state['last_sync'] ) < $limit ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Start a push channel for a calendar (requires a public HTTPS site URL).
	 *
	 * @param string $calendar_id Calendar.
	 * @return bool
	 */
	public function watch( string $calendar_id ): bool {
		global $wpdb;
		$address = rest_url( 'qgb/v1/google/push' );
		if ( 0 !== strpos( $address, 'https://' ) ) {
			update_option( 'qgb_gcal_push_unavailable', 'Push notifications need a public HTTPS URL; relying on periodic reconciliation.', false );
			return false;
		}
		$channel_id = Crypto::uuid();
		$token      = Crypto::token( 24 );
		$body       = $this->client->request(
			'POST',
			'calendars/' . rawurlencode( $calendar_id ) . '/events/watch',
			array(),
			array(
				'id'      => $channel_id,
				'type'    => 'web_hook',
				'address' => $address,
				'token'   => $token,
				'params'  => array( 'ttl' => (string) ( 7 * DAY_IN_SECONDS ) ),
			)
		)['body'];
		$expires    = isset( $body['expiration'] ) ? (int) floor( (int) $body['expiration'] / 1000 ) : Clock::now()->getTimestamp() + 7 * DAY_IN_SECONDS;
		$wpdb->insert(
			Schema::table( 'gcal_channels' ),
			array(
				'calendar_id' => $calendar_id,
				'channel_id'  => $channel_id,
				'resource_id' => (string) ( $body['resourceId'] ?? '' ),
				'token_hash'  => Crypto::hash_token( $token ),
				'expires_at'  => gmdate( 'Y-m-d H:i:s', $expires ),
				'created_at'  => Clock::mysql(),
			)
		);
		delete_option( 'qgb_gcal_push_unavailable' );
		Logger::info( 'google', 'Push channel started', array( 'calendar' => sha1( $calendar_id ), 'expires' => gmdate( 'c', $expires ) ) );
		return true;
	}

	/**
	 * Ensure each calendar has a channel valid for 24h+, replacing expiring ones and stopping
	 * channels for calendars no longer configured.
	 *
	 * @return void
	 */
	public function renew_channels(): void {
		global $wpdb;
		if ( ! Google_Client::is_connected() ) {
			return;
		}
		$table     = Schema::table( 'gcal_channels' );
		$active    = $wpdb->get_results( "SELECT * FROM $table WHERE stopped_at IS NULL", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$threshold = Clock::now()->modify( '+24 hours' );
		$calendars = self::calendars();
		$covered   = array();

		foreach ( $active as $ch ) {
			$expiring = Clock::utc( $ch['expires_at'] ) < $threshold;
			if ( $expiring || ! isset( $calendars[ $ch['calendar_id'] ] ) ) {
				$this->stop_channel( $ch );
			} else {
				$covered[ $ch['calendar_id'] ] = true;
			}
		}
		foreach ( array_keys( $calendars ) as $calendar_id ) {
			if ( empty( $covered[ $calendar_id ] ) ) {
				try {
					$this->watch( $calendar_id );
				} catch ( \Throwable $e ) {
					Logger::error( 'google', 'Could not start push channel: ' . $e->getMessage(), array( 'calendar' => sha1( $calendar_id ) ) );
				}
			}
		}
	}

	/**
	 * Stop a channel.
	 *
	 * @param array $ch Channel row.
	 * @return void
	 */
	private function stop_channel( array $ch ): void {
		global $wpdb;
		try {
			$this->client->request(
				'POST',
				'channels/stop',
				array(),
				array(
					'id'         => $ch['channel_id'],
					'resourceId' => $ch['resource_id'],
				),
				array( 404 )
			);
		} catch ( \Throwable $e ) {
			Logger::warning( 'google', 'Stopping channel failed: ' . $e->getMessage() );
		}
		$wpdb->update( Schema::table( 'gcal_channels' ), array( 'stopped_at' => Clock::mysql() ), array( 'id' => $ch['id'] ) );
	}

	/**
	 * Handle a push notification.
	 *
	 * @param string $channel_id Channel.
	 * @param string $token      Channel token.
	 * @param string $state      Resource state.
	 * @return bool Accepted.
	 */
	public static function handle_push( string $channel_id, string $token, string $state ): bool {
		global $wpdb;
		$ch = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'gcal_channels' ) . ' WHERE channel_id = %s AND stopped_at IS NULL', $channel_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $ch || ! hash_equals( $ch['token_hash'], Crypto::hash_token( $token ) ) ) {
			return false;
		}
		if ( 'sync' !== $state ) {
			Jobs::enqueue( 'gcal_sync', array( 'calendar_id' => $ch['calendar_id'] ), 'gcal_sync:' . sha1( $ch['calendar_id'] ) );
		}
		update_option( 'qgb_gcal_last_push', Clock::mysql(), false );
		return true;
	}

	/**
	 * Parse event start/end to UTC timestamps.
	 *
	 * @param array         $event Event.
	 * @param \DateTimeZone $tz    Zone for all-day events.
	 * @return int[]|null
	 */
	public static function event_times( array $event, \DateTimeZone $tz ): ?array {
		$s = $event['start'] ?? array();
		$e = $event['end'] ?? array();
		if ( ! empty( $s['dateTime'] ) && ! empty( $e['dateTime'] ) ) {
			return array( strtotime( $s['dateTime'] ), strtotime( $e['dateTime'] ) );
		}
		if ( ! empty( $s['date'] ) && ! empty( $e['date'] ) ) {
			return array( ( new \DateTimeImmutable( $s['date'] . ' 00:00:00', $tz ) )->getTimestamp(), ( new \DateTimeImmutable( $e['date'] . ' 00:00:00', $tz ) )->getTimestamp() );
		}
		return null;
	}

	/**
	 * Sync state for a calendar.
	 *
	 * @param string $hash Calendar hash.
	 * @return array
	 */
	public static function state( string $hash ): array {
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$all = get_option( self::STATE_OPTION, array() );
		return is_array( $all[ $hash ] ?? null ) ? $all[ $hash ] : array();
	}

	/**
	 * Merge state.
	 *
	 * @param string $hash   Calendar hash.
	 * @param array  $values Values.
	 * @return void
	 */
	private function save_state( string $hash, array $values ): void {
		$all          = get_option( self::STATE_OPTION, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $hash ] = array_merge( $all[ $hash ] ?? array(), $values );
		update_option( self::STATE_OPTION, $all, false );
	}

	/**
	 * Drop cached events of a calendar before a full sync.
	 *
	 * @param string $hash Calendar hash.
	 * @return void
	 */
	private function clear_cache( string $hash ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'gcal_events' ), array( 'calendar_hash' => $hash ) );
	}
}
