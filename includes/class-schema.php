<?php
/**
 * Database schema.
 *
 * All money is stored as DECIMAL(12,2); all times as UTC DATETIME.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Schema {
	public const TABLES = array( 'resources', 'services', 'bookings', 'invoices', 'payments', 'link_tokens', 'jobs', 'webhook_events', 'gcal_events', 'gcal_channels', 'notifications', 'audit_log' );

	/**
	 * Full table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function table( string $name ): string {
		global $wpdb;
		$prefix = defined( 'QGB_TEST_TABLE_PREFIX' ) ? QGB_TEST_TABLE_PREFIX : $wpdb->prefix . 'qgb_';
		return $prefix . $name;
	}

	/**
	 * Create or upgrade tables.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$c = $wpdb->get_charset_collate() . ' ENGINE=InnoDB';
		$t = array();
		foreach ( self::TABLES as $name ) {
			$t[ $name ] = self::table( $name );
		}

		$sql = array();

		$sql[] = "CREATE TABLE {$t['resources']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			resource_key VARCHAR(64) NOT NULL,
			name VARCHAR(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY resource_key (resource_key)
		) $c;";

		$sql[] = "CREATE TABLE {$t['services']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL,
			description TEXT NULL,
			duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 60,
			buffer_before_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			buffer_after_min SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			deposit_amount DECIMAL(12,2) NOT NULL DEFAULT 40.00,
			taxable TINYINT(1) NOT NULL DEFAULT 0,
			qbo_item_id VARCHAR(32) NULL,
			price_synced_at DATETIME NULL,
			resource_key VARCHAR(64) NOT NULL DEFAULT 'default',
			active TINYINT(1) NOT NULL DEFAULT 1,
			sort_order INT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id)
		) $c;";

		$sql[] = "CREATE TABLE {$t['bookings']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			public_ref CHAR(20) NOT NULL,
			access_key_hash CHAR(64) NOT NULL,
			service_id BIGINT UNSIGNED NOT NULL,
			resource_key VARCHAR(64) NOT NULL,
			start_utc DATETIME NOT NULL,
			end_utc DATETIME NOT NULL,
			block_start_utc DATETIME NOT NULL,
			block_end_utc DATETIME NOT NULL,
			holds_slot TINYINT(1) NOT NULL DEFAULT 1,
			status VARCHAR(24) NOT NULL,
			payment_status VARCHAR(24) NOT NULL,
			payment_option VARCHAR(24) NOT NULL,
			hold_expires_at DATETIME NULL,
			customer_name VARCHAR(190) NOT NULL,
			customer_email VARCHAR(190) NOT NULL,
			customer_phone VARCHAR(64) NOT NULL DEFAULT '',
			customer_notes TEXT NULL,
			currency CHAR(3) NOT NULL DEFAULT 'USD',
			price_net DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			tax_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			due_now DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			due_later DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			balance_due DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			pricing_snapshot LONGTEXT NULL,
			qbo_customer_id VARCHAR(32) NULL,
			gcal_calendar_id VARCHAR(255) NULL,
			gcal_event_id VARCHAR(255) NULL,
			gcal_etag VARCHAR(128) NULL,
			gcal_sync_state VARCHAR(24) NOT NULL DEFAULT 'none',
			review_flags LONGTEXT NULL,
			needs_review TINYINT(1) NOT NULL DEFAULT 0,
			confirmed_at DATETIME NULL,
			cancelled_at DATETIME NULL,
			lock_version INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY public_ref (public_ref),
			KEY slot_lookup (resource_key, holds_slot, block_start_utc, block_end_utc),
			KEY status (status),
			KEY needs_review (needs_review),
			KEY gcal_event (gcal_event_id(64))
		) $c;";

		$sql[] = "CREATE TABLE {$t['invoices']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			booking_id BIGINT UNSIGNED NOT NULL,
			kind VARCHAR(16) NOT NULL,
			request_id CHAR(36) NOT NULL,
			doc_number VARCHAR(21) NOT NULL,
			qbo_invoice_id VARCHAR(32) NULL,
			qbo_sync_token VARCHAR(16) NULL,
			online_payable TINYINT(1) NOT NULL DEFAULT 1,
			expected_net DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			expected_tax DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			expected_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
			qbo_total DECIMAL(12,2) NULL,
			qbo_balance DECIMAL(12,2) NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'pending',
			invoice_link TEXT NULL,
			last_fetched_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY booking_kind (booking_id, kind),
			UNIQUE KEY request_id (request_id),
			KEY qbo_invoice_id (qbo_invoice_id)
		) $c;";

		$sql[] = "CREATE TABLE {$t['payments']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			booking_id BIGINT UNSIGNED NOT NULL,
			invoice_id BIGINT UNSIGNED NOT NULL,
			qbo_payment_id VARCHAR(32) NOT NULL,
			qbo_charge_id VARCHAR(64) NULL,
			amount DECIMAL(12,2) NOT NULL,
			source VARCHAR(24) NOT NULL DEFAULT 'qbo',
			state VARCHAR(16) NOT NULL DEFAULT 'applied',
			txn_date DATE NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY payment_invoice (qbo_payment_id, invoice_id),
			KEY booking_id (booking_id)
		) $c;";

		$sql[] = "CREATE TABLE {$t['link_tokens']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			booking_id BIGINT UNSIGNED NOT NULL,
			invoice_kind VARCHAR(16) NOT NULL DEFAULT 'balance',
			token_hash CHAR(64) NOT NULL,
			expires_at DATETIME NOT NULL,
			revoked_at DATETIME NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_used_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY booking_id (booking_id)
		) $c;";

		$sql[] = "CREATE TABLE {$t['jobs']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			type VARCHAR(64) NOT NULL,
			unique_key VARCHAR(190) NULL,
			payload LONGTEXT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'queued',
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 8,
			run_after DATETIME NOT NULL,
			locked_until DATETIME NULL,
			last_error TEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY unique_key (unique_key),
			KEY runnable (status, run_after)
		) $c;";

		$sql[] = "CREATE TABLE {$t['webhook_events']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			provider VARCHAR(16) NOT NULL,
			event_key VARCHAR(190) NOT NULL,
			entity VARCHAR(32) NOT NULL DEFAULT '',
			entity_id VARCHAR(64) NOT NULL DEFAULT '',
			operation VARCHAR(32) NOT NULL DEFAULT '',
			received_at DATETIME NOT NULL,
			processed_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_key (event_key)
		) $c;";

		$sql[] = "CREATE TABLE {$t['gcal_events']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			calendar_id VARCHAR(255) NOT NULL,
			calendar_hash CHAR(40) NOT NULL,
			event_id VARCHAR(255) NOT NULL,
			kind VARCHAR(16) NOT NULL,
			start_utc DATETIME NOT NULL,
			end_utc DATETIME NOT NULL,
			etag VARCHAR(128) NULL,
			booking_id BIGINT UNSIGNED NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY cal_event (calendar_hash, event_id(150)),
			KEY range_lookup (kind, start_utc, end_utc)
		) $c;";

		$sql[] = "CREATE TABLE {$t['gcal_channels']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			calendar_id VARCHAR(255) NOT NULL,
			channel_id CHAR(36) NOT NULL,
			resource_id VARCHAR(255) NOT NULL DEFAULT '',
			token_hash CHAR(64) NOT NULL,
			expires_at DATETIME NOT NULL,
			stopped_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY channel_id (channel_id)
		) $c;";

		$sql[] = "CREATE TABLE {$t['notifications']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			booking_id BIGINT UNSIGNED NOT NULL,
			notify_key VARCHAR(190) NOT NULL,
			recipient VARCHAR(190) NOT NULL,
			sent_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY notify_key (notify_key)
		) $c;";

		$sql[] = "CREATE TABLE {$t['audit_log']} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			booking_id BIGINT UNSIGNED NULL,
			level VARCHAR(10) NOT NULL DEFAULT 'info',
			channel VARCHAR(24) NOT NULL DEFAULT 'booking',
			actor VARCHAR(64) NOT NULL DEFAULT 'system',
			message TEXT NOT NULL,
			context LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY booking_id (booking_id),
			KEY channel_level (channel, level, created_at)
		) $c;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t['resources']} (resource_key, name) VALUES (%s, %s)", 'default', 'Default' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		update_option( 'qgb_db_version', QGB_DB_VERSION, false );
	}

	/**
	 * Drop all plugin tables (uninstall / tests).
	 *
	 * @return void
	 */
	public static function drop(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
	}
}
