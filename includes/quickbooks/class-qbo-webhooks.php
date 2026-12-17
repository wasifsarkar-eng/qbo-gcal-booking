<?php
/**
 * Intuit webhook receiver.
 *
 * - Verifies `intuit-signature` = base64(HMAC-SHA256(raw body, verifier token)) in constant time.
 * - Accepts both the CloudEvents payload (array of envelopes with intuitentityid /
 *   intuitaccountid / type "qbo.<entity>.<op>.v1") and the legacy eventNotifications format.
 * - Stores a dedupe record per event and enqueues a coalesced job per entity, then answers
 *   quickly (Intuit expects a response within ~3s). The job fetches authoritative records;
 *   the webhook body itself is never trusted for amounts or status.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Quickbooks;

use QboGcalBooking\Clock;
use QboGcalBooking\Jobs;
use QboGcalBooking\Logger;
use QboGcalBooking\Schema;
use QboGcalBooking\Settings;
use QboGcalBooking\Token_Store;

defined( 'ABSPATH' ) || exit;

class Qbo_Webhooks {
	private const ENTITIES = array( 'Invoice', 'Payment' );

	/**
	 * Verify signature.
	 *
	 * @param string $raw       Raw body.
	 * @param string $signature Header value.
	 * @param string $verifier  Verifier token.
	 * @return bool
	 */
	public static function verify( string $raw, string $signature, string $verifier ): bool {
		if ( '' === $verifier || '' === $signature ) {
			return false;
		}
		$expected = base64_encode( hash_hmac( 'sha256', $raw, $verifier, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return hash_equals( $expected, trim( $signature ) );
	}

	/**
	 * Parse either payload format into normalized events.
	 *
	 * @param array $payload Decoded payload.
	 * @return array[] Each: key, realm, entity, id, operation.
	 */
	public static function parse( array $payload ): array {
		$events = array();

		if ( isset( $payload['eventNotifications'] ) ) {
			foreach ( (array) $payload['eventNotifications'] as $n ) {
				$realm = (string) ( $n['realmId'] ?? '' );
				foreach ( (array) ( $n['dataChangeEvent']['entities'] ?? array() ) as $e ) {
					$events[] = array(
						'key'       => sprintf( 'qbo:legacy:%s:%s:%s:%s:%s', $realm, $e['name'] ?? '', $e['id'] ?? '', $e['operation'] ?? '', $e['lastUpdated'] ?? '' ),
						'realm'     => $realm,
						'entity'    => (string) ( $e['name'] ?? '' ),
						'id'        => (string) ( $e['id'] ?? '' ),
						'operation' => (string) ( $e['operation'] ?? '' ),
					);
				}
			}
			return $events;
		}

		$list = array_is_list( $payload ) ? $payload : array( $payload );
		foreach ( $list as $ce ) {
			if ( ! is_array( $ce ) || empty( $ce['type'] ) ) {
				continue;
			}
			$parts    = explode( '.', (string) $ce['type'] ); // qbo.payment.created.v1.
			$entity   = ucfirst( strtolower( $parts[1] ?? '' ) );
			$events[] = array(
				'key'       => 'qbo:ce:' . ( $ce['id'] ?? md5( wp_json_encode( $ce ) ) ),
				'realm'     => (string) ( $ce['intuitaccountid'] ?? '' ),
				'entity'    => $entity,
				'id'        => (string) ( $ce['intuitentityid'] ?? '' ),
				'operation' => (string) ( $parts[2] ?? '' ),
			);
		}
		return $events;
	}

	/**
	 * Handle a request.
	 *
	 * @param string $raw       Raw body.
	 * @param string $signature Signature header.
	 * @return array{status:int, accepted:int}
	 */
	public static function handle( string $raw, string $signature ): array {
		if ( ! self::verify( $raw, $signature, (string) Settings::get( 'qbo_webhook_verifier' ) ) ) {
			Logger::warning( 'webhook', 'Rejected QuickBooks webhook with invalid signature' );
			return array(
				'status'   => 401,
				'accepted' => 0,
			);
		}
		$payload = json_decode( $raw, true );
		if ( ! is_array( $payload ) ) {
			return array(
				'status'   => 400,
				'accepted' => 0,
			);
		}

		global $wpdb;
		$realm    = (string) ( Token_Store::get( 'qbo' )['realm_id'] ?? '' );
		$accepted = 0;
		foreach ( self::parse( $payload ) as $event ) {
			if ( '' === $event['id'] || ! in_array( $event['entity'], self::ENTITIES, true ) || ( '' !== $realm && $event['realm'] !== $realm ) ) {
				continue;
			}
			$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . Schema::table( 'webhook_events' ) . ' (provider, event_key, entity, entity_id, operation, received_at) VALUES (%s, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					'qbo',
					substr( $event['key'], 0, 190 ),
					$event['entity'],
					$event['id'],
					$event['operation'],
					Clock::mysql()
				)
			);
			if ( 1 !== (int) $inserted ) {
				continue; // Duplicate delivery.
			}
			Jobs::enqueue(
				'qbo_entity',
				array(
					'entity' => $event['entity'],
					'id'     => $event['id'],
				),
				'qbo_entity:' . $event['entity'] . ':' . $event['id']
			);
			++$accepted;
		}
		update_option( 'qgb_qbo_last_webhook', Clock::mysql(), false );
		return array(
			'status'   => 200,
			'accepted' => $accepted,
		);
	}
}
