<?php
/**
 * REST endpoints (namespace qgb/v1).
 *
 * Public: services, days, slots, quote, create booking, booking status, balance charge.
 * Webhooks: QuickBooks (HMAC verified) and Google push (channel token verified).
 * OAuth callbacks: validated by single-use state bound to the admin who started the flow.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

use QboGcalBooking\Google\Calendar_Sync;
use QboGcalBooking\Google\Google_Client;
use QboGcalBooking\Quickbooks\Qbo_Client;
use QboGcalBooking\Quickbooks\Qbo_Payments;
use QboGcalBooking\Quickbooks\Qbo_Webhooks;

defined( 'ABSPATH' ) || exit;

class Rest_Api {
	public const NS = 'qgb/v1';

	/**
	 * Register.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public function routes(): void {
		$public = '__return_true';
		register_rest_route( self::NS, '/services', array( 'methods' => 'GET', 'callback' => array( $this, 'services' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/days', array( 'methods' => 'GET', 'callback' => array( $this, 'days' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/slots', array( 'methods' => 'GET', 'callback' => array( $this, 'slots' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/quote', array( 'methods' => 'POST', 'callback' => array( $this, 'quote' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/bookings', array( 'methods' => 'POST', 'callback' => array( $this, 'create_booking' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/bookings/(?P<ref>BK[0-9A-V]{10})/status', array( 'methods' => 'GET', 'callback' => array( $this, 'status' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/balance/charge', array( 'methods' => 'POST', 'callback' => array( $this, 'balance_charge' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/webhooks/qbo', array( 'methods' => 'POST', 'callback' => array( $this, 'qbo_webhook' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/google/push', array( 'methods' => 'POST', 'callback' => array( $this, 'google_push' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/oauth/qbo', array( 'methods' => 'GET', 'callback' => array( $this, 'oauth_qbo' ), 'permission_callback' => $public ) );
		register_rest_route( self::NS, '/oauth/google', array( 'methods' => 'GET', 'callback' => array( $this, 'oauth_google' ), 'permission_callback' => $public ) );
	}

	/**
	 * Active services (public fields only).
	 *
	 * @return \WP_REST_Response
	 */
	public function services(): \WP_REST_Response {
		$out = array();
		foreach ( Services::all( true ) as $s ) {
			$options = array();
			foreach ( Booking_Manager::available_options() as $option ) {
				try {
					$options[ $option ] = Pricing::for_service( $s, $option );
				} catch ( Booking_Exception $e ) {
					continue;
				} catch ( \Throwable $e ) {
					Logger::error( 'qbo', 'Pricing unavailable: ' . $e->getMessage() );
					continue;
				}
			}
			if ( ! $options ) {
				continue;
			}
			$out[] = array(
				'id'           => $s['id'],
				'name'         => $s['name'],
				'description'  => $s['description'],
				'duration_min' => $s['duration_min'],
				'price'        => $s['price'],
				'deposit'      => $s['deposit_amount'],
				'options'      => $options,
			);
		}
		return new \WP_REST_Response(
			array(
				'services' => $out,
				'timezone' => Settings::timezone()->getName(),
				'currency' => Settings::get( 'currency' ),
			)
		);
	}

	/**
	 * Days with at least one slot in a month.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function days( \WP_REST_Request $request ): \WP_REST_Response {
		$service = Services::get( absint( $request['service_id'] ) );
		$month   = (string) $request['month'];
		if ( ! $service || ! $service['active'] || ! preg_match( '/^\d{4}-\d{2}$/', $month ) ) {
			return $this->error( 'invalid_request', __( 'Invalid request.', 'qbo-gcal-booking' ), 400 );
		}
		$this->rate_limit( 'days', 120 );
		$tz    = Settings::timezone();
		$first = new \DateTimeImmutable( $month . '-01', $tz );
		$days  = array();
		for ( $d = $first; $d->format( 'Y-m' ) === $month; $d = $d->modify( '+1 day' ) ) {
			if ( Availability::slots( $service, $d->format( 'Y-m-d' ) ) ) {
				$days[] = $d->format( 'Y-m-d' );
			}
		}
		return new \WP_REST_Response( array( 'days' => $days ) );
	}

	/**
	 * Slots for a date.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function slots( \WP_REST_Request $request ): \WP_REST_Response {
		$service = Services::get( absint( $request['service_id'] ) );
		if ( ! $service || ! $service['active'] ) {
			return $this->error( 'invalid_service', __( 'Please choose a service.', 'qbo-gcal-booking' ), 400 );
		}
		$this->rate_limit( 'slots', 240 );
		$slots = array_map(
			static fn( $s ) => array(
				'start' => $s['start'],
				'label' => $s['label'],
			),
			Availability::slots( $service, sanitize_text_field( (string) $request['date'] ) )
		);
		return new \WP_REST_Response( array( 'slots' => $slots ) );
	}

	/**
	 * Server-side quote.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function quote( \WP_REST_Request $request ): \WP_REST_Response {
		$service = Services::get( absint( $request['service_id'] ) );
		if ( ! $service || ! $service['active'] ) {
			return $this->error( 'invalid_service', __( 'Please choose a service.', 'qbo-gcal-booking' ), 400 );
		}
		try {
			$q = Pricing::for_service( $service, sanitize_key( (string) $request['payment_option'] ) );
			unset( $q['invoices'] );
			return new \WP_REST_Response( $q );
		} catch ( Booking_Exception $e ) {
			return $this->error( $e->error_code, $e->getMessage(), $e->getCode() );
		}
	}

	/**
	 * Create booking.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function create_booking( \WP_REST_Request $request ): \WP_REST_Response {
		if ( '' !== (string) $request['website'] ) {
			return $this->error( 'rejected', __( 'Request rejected.', 'qbo-gcal-booking' ), 400 ); // Honeypot.
		}
		$this->rate_limit( 'book', 10 );
		try {
			$result = Booking_Manager::create( $request->get_params() );
			return new \WP_REST_Response(
				array(
					'reference'    => $result['reference'],
					'status'       => $result['status'],
					'checkout_url' => $result['checkout_url'],
					'status_url'   => $result['status_url'],
					'access_key'   => $result['access_key'],
					'due_now'      => $result['quote']['due_now'],
					'due_later'    => $result['quote']['due_later'],
					'total'        => $result['quote']['total'],
				),
				201
			);
		} catch ( Booking_Exception $e ) {
			return $this->error( $e->error_code, $e->getMessage(), $e->getCode() );
		} catch ( \Throwable $e ) {
			Logger::error( 'booking', 'Booking creation failed: ' . $e->getMessage() );
			return $this->error( 'server_error', __( 'Something went wrong. Please try again.', 'qbo-gcal-booking' ), 500 );
		}
	}

	/**
	 * Booking status for the customer (access key required). Never trusts the return from checkout.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function status( \WP_REST_Request $request ): \WP_REST_Response {
		$booking = Bookings::get_by_ref( (string) $request['ref'] );
		if ( ! $booking || ! Bookings::check_access_key( $booking, (string) $request['k'] ) ) {
			return $this->error( 'not_found', __( 'Booking not found.', 'qbo-gcal-booking' ), 404 );
		}
		return new \WP_REST_Response( Frontend::status_payload( $booking ) );
	}

	/**
	 * Strict-mode balance charge with a browser-tokenized card.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function balance_charge( \WP_REST_Request $request ): \WP_REST_Response {
		if ( 'strict_api' !== Settings::get( 'balance_payment_mode' ) ) {
			return $this->error( 'not_enabled', __( 'Online card payment is not enabled.', 'qbo-gcal-booking' ), 400 );
		}
		$this->rate_limit( 'charge', 10 );
		try {
			return new \WP_REST_Response( Qbo_Payments::charge_balance( (string) $request['link'], (string) $request['card_token'] ) );
		} catch ( Booking_Exception $e ) {
			return $this->error( $e->error_code, $e->getMessage(), $e->getCode() );
		} catch ( \Throwable $e ) {
			Logger::error( 'qbo', 'Balance charge error: ' . $e->getMessage() );
			return $this->error( 'server_error', __( 'Payment could not be completed. You have not been charged twice; please try again shortly.', 'qbo-gcal-booking' ), 500 );
		}
	}

	/**
	 * QuickBooks webhook.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function qbo_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		$result = Qbo_Webhooks::handle( (string) $request->get_body(), (string) $request->get_header( 'intuit-signature' ) );
		if ( 200 === $result['status'] && $result['accepted'] ) {
			self::process_after_response();
		}
		return new \WP_REST_Response( array( 'accepted' => $result['accepted'] ), $result['status'] );
	}

	/**
	 * Google push.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function google_push( \WP_REST_Request $request ): \WP_REST_Response {
		$ok = Calendar_Sync::handle_push(
			(string) $request->get_header( 'x_goog_channel_id' ),
			(string) $request->get_header( 'x_goog_channel_token' ),
			(string) $request->get_header( 'x_goog_resource_state' )
		);
		if ( $ok ) {
			self::process_after_response();
		}
		return new \WP_REST_Response( null, $ok ? 200 : 404 );
	}

	/**
	 * QuickBooks OAuth callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function oauth_qbo( \WP_REST_Request $request ): \WP_REST_Response {
		$back = admin_url( 'admin.php?page=qgb-settings&tab=quickbooks' );
		if ( ! Oauth_State::consume( 'qbo', (string) $request['state'] ) ) {
			return $this->redirect( add_query_arg( 'qgb_notice', 'oauth_state', $back ) );
		}
		try {
			Qbo_Client::exchange_code( sanitize_text_field( (string) $request['code'] ), sanitize_text_field( (string) $request['realmId'] ) );
			return $this->redirect( add_query_arg( 'qgb_notice', 'qbo_connected', $back ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'qbo', 'OAuth failed: ' . $e->getMessage() );
			return $this->redirect( add_query_arg( 'qgb_notice', 'oauth_failed', $back ) );
		}
	}

	/**
	 * Google OAuth callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function oauth_google( \WP_REST_Request $request ): \WP_REST_Response {
		$back = admin_url( 'admin.php?page=qgb-settings&tab=google' );
		if ( ! Oauth_State::consume( 'google', (string) $request['state'] ) ) {
			return $this->redirect( add_query_arg( 'qgb_notice', 'oauth_state', $back ) );
		}
		try {
			Google_Client::exchange_code( (string) $request['code'] );
			return $this->redirect( add_query_arg( 'qgb_notice', 'google_connected', $back ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'google', 'OAuth failed: ' . $e->getMessage() );
			return $this->redirect( add_query_arg( 'qgb_notice', 'oauth_failed', $back ) );
		}
	}

	/**
	 * Run queued work after the response is flushed (keeps webhook responses fast).
	 *
	 * @return void
	 */
	private static function process_after_response(): void {
		add_action(
			'shutdown',
			static function () {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
					Jobs::run( 10, 20 );
				} else {
					spawn_cron();
				}
			}
		);
	}

	/**
	 * Basic per-IP rate limit.
	 *
	 * @param string $bucket Bucket.
	 * @param int    $limit  Requests per 10 minutes.
	 * @return void
	 */
	private function rate_limit( string $bucket, int $limit ): void {
		if ( defined( 'QGB_DISABLE_RATE_LIMIT' ) && QGB_DISABLE_RATE_LIMIT ) {
			return;
		}
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		$key   = 'qgb_rl_' . $bucket . '_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			wp_send_json( array( 'code' => 'rate_limited', 'message' => __( 'Too many requests. Please wait a few minutes.', 'qbo-gcal-booking' ) ), 429 );
		}
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Error response.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return \WP_REST_Response
	 */
	private function error( string $code, string $message, int $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'code'    => $code,
				'message' => $message,
			),
			$status >= 400 ? $status : 400
		);
	}

	/**
	 * Redirect response.
	 *
	 * @param string $url URL.
	 * @return \WP_REST_Response
	 */
	private function redirect( string $url ): \WP_REST_Response {
		$r = new \WP_REST_Response( null, 302 );
		$r->header( 'Location', $url );
		return $r;
	}
}
