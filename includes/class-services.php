<?php
/**
 * Service repository.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Services {
	public const DEFAULT_DEPOSIT = 40.00;

	/**
	 * Get a service.
	 *
	 * @param int $id ID.
	 * @return array|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'services' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::cast( $row ) : null;
	}

	/**
	 * List services.
	 *
	 * @param bool $active_only Only active.
	 * @return array[]
	 */
	public static function all( bool $active_only = false ): array {
		global $wpdb;
		$where = $active_only ? 'WHERE active = 1' : '';
		$rows  = $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'services' ) . " $where ORDER BY sort_order, name", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( __CLASS__, 'cast' ), $rows ?: array() );
	}

	/**
	 * Create or update.
	 *
	 * @param array    $data Data.
	 * @param int|null $id   ID for update.
	 * @return int
	 */
	public static function save( array $data, ?int $id = null ): int {
		global $wpdb;
		$fields = array(
			'name'              => sanitize_text_field( $data['name'] ?? '' ),
			'description'       => sanitize_textarea_field( $data['description'] ?? '' ),
			'duration_min'      => max( 5, absint( $data['duration_min'] ?? 60 ) ),
			'buffer_before_min' => absint( $data['buffer_before_min'] ?? 0 ),
			'buffer_after_min'  => absint( $data['buffer_after_min'] ?? 0 ),
			'price'             => Money::normalize( $data['price'] ?? 0 ),
			'deposit_amount'    => Money::normalize( $data['deposit_amount'] ?? self::DEFAULT_DEPOSIT ),
			'taxable'           => empty( $data['taxable'] ) ? 0 : 1,
			'qbo_item_id'       => isset( $data['qbo_item_id'] ) && '' !== $data['qbo_item_id'] ? sanitize_text_field( $data['qbo_item_id'] ) : null,
			'resource_key'      => sanitize_key( $data['resource_key'] ?? 'default' ) ?: 'default',
			'active'            => isset( $data['active'] ) ? ( $data['active'] ? 1 : 0 ) : 1,
			'sort_order'        => (int) ( $data['sort_order'] ?? 0 ),
			'updated_at'        => Clock::mysql(),
		);

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Schema::table( 'resources' ) . ' (resource_key, name) VALUES (%s, %s)', $fields['resource_key'], $fields['resource_key'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( $id ) {
			$wpdb->update( Schema::table( 'services' ), $fields, array( 'id' => $id ) );
			return $id;
		}
		$fields['created_at'] = Clock::mysql();
		$wpdb->insert( Schema::table( 'services' ), $fields );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update price/taxable from the QuickBooks item (source of truth for price).
	 *
	 * @param int   $id   Service.
	 * @param array $item QBO Item.
	 * @return void
	 */
	public static function apply_qbo_item( int $id, array $item ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'services' ),
			array(
				'price'           => Money::normalize( $item['UnitPrice'] ?? 0 ),
				'taxable'         => ! empty( $item['Taxable'] ) ? 1 : 0,
				'price_synced_at' => Clock::mysql(),
				'updated_at'      => Clock::mysql(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Delete.
	 *
	 * @param int $id ID.
	 * @return void
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'services' ), array( 'active' => 0 ), array( 'id' => $id ) );
	}

	/**
	 * Cast types.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function cast( array $row ): array {
		foreach ( array( 'id', 'duration_min', 'buffer_before_min', 'buffer_after_min', 'taxable', 'active', 'sort_order' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		$row['price']          = (float) $row['price'];
		$row['deposit_amount'] = (float) $row['deposit_amount'];
		return $row;
	}
}
