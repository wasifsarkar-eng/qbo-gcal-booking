<?php
/**
 * Encrypted OAuth token storage with a cross-process refresh lock.
 *
 * Intuit rotates refresh tokens, so two processes refreshing at once could invalidate each
 * other; refreshes are serialized with a MySQL named lock and tokens are re-read inside it.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Token_Store {
	/**
	 * Load tokens.
	 *
	 * @param string $provider qbo|google.
	 * @return array
	 */
	public static function get( string $provider ): array {
		wp_cache_delete( 'qgb_tokens_' . $provider, 'options' );
		$raw   = get_option( 'qgb_tokens_' . $provider, '' );
		$plain = is_string( $raw ) ? Crypto::decrypt( $raw ) : '';
		$data  = json_decode( $plain, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Save tokens.
	 *
	 * @param string $provider Provider.
	 * @param array  $tokens   Tokens.
	 * @return void
	 */
	public static function save( string $provider, array $tokens ): void {
		update_option( 'qgb_tokens_' . $provider, Crypto::encrypt( (string) wp_json_encode( $tokens ) ), false );
	}

	/**
	 * Delete tokens.
	 *
	 * @param string $provider Provider.
	 * @return void
	 */
	public static function delete( string $provider ): void {
		delete_option( 'qgb_tokens_' . $provider );
	}

	/**
	 * Run a callback under a named DB lock.
	 *
	 * @param string   $name     Lock name.
	 * @param callable $callback Callback.
	 * @return mixed
	 * @throws Api_Exception When the lock cannot be acquired.
	 */
	public static function with_lock( string $name, callable $callback ) {
		global $wpdb;
		$lock = 'qgb_' . $name . '_' . get_current_blog_id();
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) ) ) {
			throw new Api_Exception( 'Could not acquire token refresh lock', 0, true );
		}
		try {
			return $callback();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
