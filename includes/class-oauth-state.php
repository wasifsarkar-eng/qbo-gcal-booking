<?php
/**
 * Single-use OAuth state values bound to the admin who started the flow.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Oauth_State {
	/**
	 * Create a state.
	 *
	 * @param string $provider Provider.
	 * @return string
	 */
	public static function create( string $provider ): string {
		$state = Crypto::token( 24 );
		set_transient(
			'qgb_oauth_' . Crypto::hash_token( $state ),
			array(
				'provider' => $provider,
				'user_id'  => get_current_user_id(),
			),
			15 * MINUTE_IN_SECONDS
		);
		return $state;
	}

	/**
	 * Consume a state.
	 *
	 * @param string $provider Provider.
	 * @param string $state    State.
	 * @return int|null User ID that initiated the flow.
	 */
	public static function consume( string $provider, string $state ): ?int {
		if ( '' === $state ) {
			return null;
		}
		$key  = 'qgb_oauth_' . Crypto::hash_token( $state );
		$data = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $data ) || $provider !== $data['provider'] ) {
			return null;
		}
		$user = get_userdata( (int) $data['user_id'] );
		return ( $user && user_can( $user, 'manage_options' ) ) ? (int) $user->ID : null;
	}
}
