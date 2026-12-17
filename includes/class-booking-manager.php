<?php
/**
 * Booking workflows: create/hold, confirm on verified payment, late payments, reschedules,
 * cancellations and reactions to Google Calendar changes.
 *
 * Confirmation is only ever triggered from QuickBooks data fetched by the server
 * (Qbo_Sync::recompute_booking → on_payment_update). A customer returning from checkout
 * changes nothing.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

use QboGcalBooking\Google\Calendar_Sync;
use QboGcalBooking\Quickbooks\Qbo_Client;
use QboGcalBooking\Quickbooks\Qbo_Invoices;
use QboGcalBooking\Quickbooks\Qbo_Sync;

defined( 'ABSPATH' ) || exit;

class Booking_Manager {
	private const REF_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUV';

	/**
	 * Create a booking from customer input.
	 *
	 * @param array $input service_id, start (ISO 8601), payment_option, name, email, phone, notes.
	 * @return array
	 * @throws Booking_Exception On validation/availability failure.
	 */
	public static function create( array $input ): array {
		$service = Services::get( absint( $input['service_id'] ?? 0 ) );
		if ( ! $service || ! $service['active'] ) {
			throw new Booking_Exception( 'invalid_service', __( 'Please choose a service.', 'qbo-gcal-booking' ) );
		}
		$option = sanitize_key( $input['payment_option'] ?? '' );
		if ( ! in_array( $option, self::available_options(), true ) ) {
			throw new Booking_Exception( 'invalid_option', __( 'Please choose a valid payment option.', 'qbo-gcal-booking' ) );
		}
		$name  = sanitize_text_field( $input['name'] ?? '' );
		$email = sanitize_email( $input['email'] ?? '' );
		if ( '' === $name || ! is_email( $email ) ) {
			throw new Booking_Exception( 'invalid_contact', __( 'Please enter your name and a valid email address.', 'qbo-gcal-booking' ) );
		}
		try {
			$start = new \DateTimeImmutable( (string) ( $input['start'] ?? '' ) );
		} catch ( \Exception $e ) {
			throw new Booking_Exception( 'invalid_time', __( 'Please choose a time.', 'qbo-gcal-booking' ) );
		}
		$start = $start->setTimezone( new \DateTimeZone( 'UTC' ) );

		$quote = Pricing::for_service( $service, $option );
		if ( ! Availability::is_offered( $service, $start ) ) {
			throw new Booking_Exception( 'slot_unavailable', __( 'Sorry, that time is no longer available. Please choose another time.', 'qbo-gcal-booking' ), 409 );
		}

		$times = self::times( $service, $start->getTimestamp(), $start->getTimestamp() + $service['duration_min'] * 60 );
		( new Calendar_Sync() )->recheck( strtotime( $times['block_start_utc'] . ' UTC' ), strtotime( $times['block_end_utc'] . ' UTC' ) );

		$online = 'full_onsite' !== $option;
		if ( $online ) {
			$status = 'pending_payment';
		} else {
			$status = Settings::get( 'onsite_requires_approval' ) ? 'pending_approval' : 'confirmed';
		}
		$access_key = Crypto::token( 24 );
		$ref        = self::new_ref();

		$id = Bookings::insert_with_hold(
			$times + array(
				'public_ref'       => $ref,
				'access_key_hash'  => Crypto::hash_token( $access_key ),
				'service_id'       => $service['id'],
				'resource_key'     => $service['resource_key'],
				'holds_slot'       => 1,
				'status'           => $status,
				'payment_status'   => 'unpaid',
				'payment_option'   => $option,
				'hold_expires_at'  => $online ? Clock::to_mysql( Clock::now()->modify( '+' . max( 1, (int) Settings::get( 'hold_minutes', 20 ) ) . ' minutes' ) ) : null,
				'customer_name'    => $name,
				'customer_email'   => $email,
				'customer_phone'   => sanitize_text_field( $input['phone'] ?? '' ),
				'customer_notes'   => sanitize_textarea_field( $input['notes'] ?? '' ),
				'currency'         => $quote['currency'],
				'price_net'        => $quote['price_net'],
				'tax_total'        => $quote['tax_total'],
				'total'            => $quote['total'],
				'due_now'          => $quote['due_now'],
				'due_later'        => $quote['due_later'],
				'balance_due'      => $quote['total'],
				'pricing_snapshot' => wp_json_encode( $quote ),
				'confirmed_at'     => 'confirmed' === $status ? Clock::mysql() : null,
			)
		);
		if ( ! $id ) {
			throw new Booking_Exception( 'slot_unavailable', __( 'Sorry, someone just booked that time. Please choose another time.', 'qbo-gcal-booking' ), 409 );
		}
		Logger::info( 'booking', sprintf( 'Booking created (%s, %s)', $option, $status ), array( 'start' => $times['start_utc'] ), $id );

		$checkout = null;
		if ( $online ) {
			$checkout = self::prepare_checkout( $id );
			Notifications::send( $id, 'booking_received', array( 'access_key' => $access_key ) );
		} else {
			Jobs::enqueue( 'qbo_ensure_invoice', array( 'booking_id' => $id, 'kind' => 'full' ), 'qbo_inv:' . $id . ':full' );
			if ( 'confirmed' === $status ) {
				self::after_confirm( $id );
			} else {
				Notifications::send( $id, 'pending_approval', array( 'access_key' => $access_key ) );
				Notifications::send( $id, 'admin_approval_needed' );
			}
		}

		return array(
			'id'           => $id,
			'reference'    => $ref,
			'access_key'   => $access_key,
			'status'       => $status,
			'checkout_url' => $checkout,
			'status_url'   => self::status_url( $ref, $access_key ),
			'quote'        => $quote,
		);
	}

	/**
	 * Payment options customers may choose right now. Online options need QuickBooks
	 * connected, because only QuickBooks can verify the payment.
	 *
	 * @return string[]
	 */
	public static function available_options(): array {
		$enabled = (array) Settings::get( 'enabled_payment_options', array() );
		if ( ! Qbo_Client::is_connected() ) {
			$enabled = array_intersect( $enabled, array( 'full_onsite' ) );
		}
		return array_values( $enabled );
	}

	/**
	 * Create the payable invoice now if possible; otherwise queue it.
	 *
	 * @param int $id Booking.
	 * @return string|null Checkout URL.
	 */
	public static function prepare_checkout( int $id ): ?string {
		$booking = Bookings::get( $id );
		$kind    = Pricing::is_deposit( $booking['payment_option'] ) ? 'deposit' : 'full';
		try {
			$row = ( new Qbo_Invoices() )->ensure_invoice( $id, $kind );
			if ( ! empty( $row['invoice_link'] ) ) {
				return $row['invoice_link'];
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'qbo', 'Could not prepare checkout invoice yet: ' . $e->getMessage(), array(), $id );
		}
		Jobs::enqueue( 'qbo_ensure_invoice', array( 'booking_id' => $id, 'kind' => $kind ), 'qbo_inv:' . $id . ':' . $kind );
		return null;
	}

	/**
	 * React to recomputed payment state from QuickBooks.
	 *
	 * @param int   $id   Booking.
	 * @param array $paid kind => fully paid.
	 * @return void
	 */
	public static function on_payment_update( int $id, array $paid ): void {
		$booking = Bookings::get( $id );
		if ( ! $booking ) {
			return;
		}
		$required = Pricing::is_deposit( $booking['payment_option'] ) ? 'deposit' : ( 'full_online' === $booking['payment_option'] ? 'full' : null );
		$met      = null !== $required && ! empty( $paid[ $required ] );

		if ( 'pending_payment' === $booking['status'] && $met ) {
			if ( null !== $booking['hold_expires_at'] && Clock::utc( $booking['hold_expires_at'] ) <= Clock::now() ) {
				self::expire( $id, false );
				$booking = Bookings::get( $id );
			} else {
				self::confirm_paid( $id, array( 'pending_payment' ) );
				return;
			}
		}

		if ( 'expired' === $booking['status'] && $met ) {
			self::handle_late_payment( $id );
			return;
		}

		if ( 'cancelled' === $booking['status'] && Money::cents( $booking['amount_paid'] ) > 0 ) {
			Bookings::flag( $id, 'payment_on_cancelled', sprintf( 'QuickBooks shows %s paid on a cancelled booking — refund or rebook in QuickBooks.', Money::format( $booking['amount_paid'] ) ) );
		}

		if ( in_array( $booking['status'], array( 'confirmed', 'completed' ), true ) && 'paid' === $booking['payment_status'] && Pricing::is_deposit( $booking['payment_option'] ) ) {
			// Balance links are kept: visiting one now shows the paid confirmation (live QBO lookup).
			if ( Notifications::send( $id, 'paid_in_full' ) ) {
				Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
			}
		}
	}

	/**
	 * Confirm a booking whose required payment QuickBooks has verified.
	 *
	 * @param int      $id   Booking.
	 * @param string[] $from Allowed statuses.
	 * @return bool
	 */
	private static function confirm_paid( int $id, array $from ): bool {
		$booking = Bookings::get( $id );
		$won     = Bookings::transition(
			$id,
			$from,
			'confirmed',
			array(
				'hold_expires_at' => null,
				'confirmed_at'    => Clock::mysql(),
			)
		);
		if ( ! $won ) {
			return false;
		}
		Logger::info( 'booking', 'Booking confirmed after QuickBooks verified payment', array(), $id );

		try {
			( new Calendar_Sync() )->recheck( strtotime( $booking['block_start_utc'] . ' UTC' ), strtotime( $booking['block_end_utc'] . ' UTC' ), $id );
		} catch ( Booking_Exception $e ) {
			Bookings::flag( $id, 'google_conflict', 'A Google Calendar event now overlaps this paid booking (' . $e->error_code . '). The website slot was reserved first; please review.' );
			Notifications::send( $id, 'admin_review' );
		}
		self::after_confirm( $id );
		return true;
	}

	/**
	 * Payment arrived after the hold expired: re-acquire the slot only if still free.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	private static function handle_late_payment( int $id ): void {
		$booking = Bookings::get( $id );
		$free    = true;
		try {
			( new Calendar_Sync() )->recheck( strtotime( $booking['block_start_utc'] . ' UTC' ), strtotime( $booking['block_end_utc'] . ' UTC' ), $id );
		} catch ( Booking_Exception $e ) {
			$free = false;
		}

		$acquired = $free && Clock::utc( $booking['start_utc'] ) > Clock::now() && Bookings::move_with_hold(
			$id,
			array(
				'status'          => 'confirmed',
				'hold_expires_at' => null,
				'confirmed_at'    => Clock::mysql(),
			),
			array( 'expired' )
		);

		if ( $acquired ) {
			Logger::info( 'booking', 'Late payment: slot still free, booking confirmed', array(), $id );
			self::after_confirm( $id );
			return;
		}

		Bookings::flag( $id, 'late_payment_conflict', sprintf( 'Payment of %s arrived after the hold expired and the slot is no longer available. The payment stays linked in QuickBooks; rebook or refund the customer.', Money::format( $booking['amount_paid'] ) ) );
		Notifications::send( $id, 'admin_review' );
		Notifications::send( $id, 'late_payment_customer' );
	}

	/**
	 * Side effects after any confirmation (each idempotent).
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	public static function after_confirm( int $id ): void {
		$booking = Bookings::get( $id );
		Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
		Notifications::send( $id, 'booking_confirmed' );
		Notifications::send( $id, 'admin_new_booking' );
		if ( Pricing::is_deposit( $booking['payment_option'] ) ) {
			Jobs::enqueue( 'qbo_balance_invoice', array( 'booking_id' => $id ), 'qbo_balance:' . $id );
		}
	}

	/**
	 * Job: create the balance invoice and, for online balances, send the balance link once.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	public static function create_balance_invoice( int $id ): void {
		$booking = Bookings::get( $id );
		if ( ! $booking || in_array( $booking['status'], array( 'cancelled' ), true ) ) {
			return;
		}
		( new Qbo_Invoices() )->ensure_invoice( $id, 'balance' );
		Qbo_Sync::recompute_booking( $id );
		if ( 'deposit_online' === $booking['payment_option'] && null === Balance_Links::latest( $id ) ) {
			self::send_balance_link( $id, 0 );
		}
	}

	/**
	 * Issue (or reissue) and email the balance link.
	 *
	 * @param int $id      Booking.
	 * @param int $user_id Staff user (0 = system).
	 * @return array
	 */
	public static function send_balance_link( int $id, int $user_id ): array {
		$link = Balance_Links::issue( $id, 'balance', $user_id );
		Notifications::send(
			$id,
			'balance_link',
			array(
				'url'        => $link['url'],
				'expires_at' => $link['expires_at'],
			),
			substr( Crypto::hash_token( $link['token'] ), 0, 16 )
		);
		return $link;
	}

	/**
	 * Expire due holds (re-checking QuickBooks first in case a webhook was missed).
	 *
	 * @return int
	 */
	public static function expire_holds(): int {
		global $wpdb;
		$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'bookings' ) . " WHERE status = 'pending_payment' AND hold_expires_at <= %s LIMIT 50", Clock::mysql() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$count = 0;
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( Qbo_Client::is_connected() ) {
				try {
					// Gives a payment that arrived without a webhook its chance first; if paid now
					// but the hold has lapsed, the late-payment path runs.
					( new Qbo_Sync() )->refresh_booking( $id );
				} catch ( \Throwable $e ) {
					Logger::warning( 'qbo', 'Pre-expiry payment check failed: ' . $e->getMessage(), array(), $id );
				}
			}
			if ( self::expire( $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Expire one hold.
	 *
	 * @param int  $id     Booking.
	 * @param bool $notify Email the customer.
	 * @return bool
	 */
	private static function expire( int $id, bool $notify = true ): bool {
		if ( ! Bookings::transition( $id, array( 'pending_payment' ), 'expired', array( 'holds_slot' => 0 ) ) ) {
			return false;
		}
		Logger::info( 'booking', 'Hold expired before payment was verified; slot released', array(), $id );
		$hours = max( 1, (int) Settings::get( 'unpaid_invoice_void_hours', 24 ) );
		Jobs::enqueue( 'qbo_void_unpaid', array( 'booking_id' => $id ), 'qbo_void:' . $id, $hours * HOUR_IN_SECONDS );
		if ( $notify ) {
			Notifications::send( $id, 'hold_expired' );
		}
		return true;
	}

	/**
	 * Reschedule from the website/admin.
	 *
	 * @param int    $id       Booking.
	 * @param int    $start_ts New start.
	 * @param string $actor    customer|staff.
	 * @return void
	 * @throws Booking_Exception When not possible.
	 */
	public static function reschedule( int $id, int $start_ts, string $actor = 'staff' ): void {
		$booking = Bookings::get( $id );
		if ( ! $booking || ! in_array( $booking['status'], array( 'confirmed', 'pending_approval', 'pending_payment' ), true ) ) {
			throw new Booking_Exception( 'not_reschedulable', __( 'This booking cannot be rescheduled.', 'qbo-gcal-booking' ) );
		}
		$service = Services::get( $booking['service_id'] );
		$start   = new \DateTimeImmutable( '@' . $start_ts );
		if ( 'customer' === $actor && ! Availability::is_offered( $service, $start, $id ) ) {
			throw new Booking_Exception( 'slot_unavailable', __( 'That time is not available.', 'qbo-gcal-booking' ), 409 );
		}
		$times = self::times( $service, $start_ts, $start_ts + $service['duration_min'] * 60 );
		( new Calendar_Sync() )->recheck( strtotime( $times['block_start_utc'] . ' UTC' ), strtotime( $times['block_end_utc'] . ' UTC' ), $id );
		if ( ! Bookings::move_with_hold( $id, $times, array( $booking['status'] ) ) ) {
			throw new Booking_Exception( 'slot_unavailable', __( 'That time overlaps another booking.', 'qbo-gcal-booking' ), 409 );
		}
		Logger::info( 'booking', 'Rescheduled by ' . $actor, array( 'from' => $booking['start_utc'], 'to' => $times['start_utc'] ), $id );
		Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
		Notifications::send( $id, 'rescheduled', array(), $times['start_utc'] );
	}

	/**
	 * A linked event was moved in Google Calendar.
	 *
	 * @param int    $id       Booking.
	 * @param int    $start_ts New start.
	 * @param int    $end_ts   New end.
	 * @param string $etag     New etag.
	 * @return void
	 */
	public static function on_google_event_moved( int $id, int $start_ts, int $end_ts, string $etag ): void {
		$booking = Bookings::get( $id );
		if ( ! $booking || ! in_array( $booking['status'], array( 'confirmed', 'completed' ), true ) ) {
			return;
		}
		$service   = Services::get( $booking['service_id'] );
		$times     = self::times( $service, $start_ts, $end_ts );
		$conflicts = Availability::conflicts( $booking['resource_key'], strtotime( $times['block_start_utc'] . ' UTC' ), strtotime( $times['block_end_utc'] . ' UTC' ), $id );
		$problem   = null;
		if ( $start_ts <= Clock::now()->getTimestamp() ) {
			$problem = 'The new time is in the past.';
		} elseif ( $end_ts <= $start_ts ) {
			$problem = 'The new end time is before the start time.';
		} elseif ( $conflicts ) {
			$problem = 'The new time overlaps ' . count( $conflicts ) . ' other booking(s) or busy event(s).';
		}

		if ( null === $problem && Bookings::move_with_hold( $id, $times + array( 'gcal_etag' => $etag ), array( 'confirmed', 'completed' ) ) ) {
			Bookings::resolve_flag( $id, 'calendar_move_conflict' );
			Logger::info( 'google', 'Booking moved in Google Calendar; website updated', array( 'from' => $booking['start_utc'], 'to' => $times['start_utc'] ), $id );
			Notifications::send( $id, 'rescheduled', array(), $times['start_utc'] );
			return;
		}

		Bookings::update( $id, array( 'gcal_etag' => $etag ) );
		Bookings::flag(
			$id,
			'calendar_move_conflict',
			'Booking was moved in Google Calendar to a time that cannot be accepted: ' . ( $problem ?? 'The slot was taken.' ) . ' The website booking and customer were NOT changed.',
			array(
				'proposed_start' => $times['start_utc'],
				'proposed_end'   => $times['end_utc'],
				'conflicts'      => $conflicts,
			)
		);
		Notifications::send( $id, 'admin_review', array(), 'move:' . $times['start_utc'] );
	}

	/**
	 * Staff accepts a flagged Google move (booking overlaps are still never allowed).
	 *
	 * @param int $id Booking.
	 * @return void
	 * @throws Booking_Exception When overlapping a booking.
	 */
	public static function accept_google_move( int $id ): void {
		$booking = Bookings::get( $id );
		$data    = $booking['review_flags']['calendar_move_conflict']['data'] ?? array();
		if ( empty( $data['proposed_start'] ) ) {
			return;
		}
		$service = Services::get( $booking['service_id'] );
		$times   = self::times( $service, strtotime( $data['proposed_start'] . ' UTC' ), strtotime( $data['proposed_end'] . ' UTC' ) );
		if ( ! Bookings::move_with_hold( $id, $times ) ) {
			throw new Booking_Exception( 'slot_unavailable', __( 'The proposed time overlaps another website booking.', 'qbo-gcal-booking' ), 409 );
		}
		Bookings::resolve_flag( $id, 'calendar_move_conflict' );
		Notifications::send( $id, 'rescheduled', array(), $times['start_utc'] );
		Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
	}

	/**
	 * Staff reverts the Google event to the website time.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	public static function revert_google_move( int $id ): void {
		Bookings::resolve_flag( $id, 'calendar_move_conflict' );
		Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
	}

	/**
	 * A linked event was deleted in Google Calendar: never auto-cancel; flag for staff.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	public static function on_google_event_deleted( int $id ): void {
		$booking = Bookings::get( $id );
		if ( ! $booking || in_array( $booking['status'], array( 'cancelled', 'expired' ), true ) ) {
			return;
		}
		Bookings::update(
			$id,
			array(
				'gcal_sync_state' => 'deleted_in_google',
				'gcal_etag'       => null,
			)
		);
		$paid = Money::cents( $booking['amount_paid'] ) > 0;
		Bookings::flag(
			$id,
			'calendar_event_deleted',
			$paid
				? sprintf( 'The Google Calendar event for this PAID booking (%s paid) was deleted. Payment and audit records are preserved. Cancel/refund here and in QuickBooks, or restore the event.', Money::format( $booking['amount_paid'] ) )
				: 'The Google Calendar event for this booking was deleted. Cancel the booking here or restore the event.'
		);
		Notifications::send( $id, 'admin_review', array(), 'deleted' );
	}

	/**
	 * Restore a Google event deleted by the client.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	public static function restore_google_event( int $id ): void {
		Bookings::update( $id, array( 'gcal_sync_state' => 'pending' ) );
		Bookings::resolve_flag( $id, 'calendar_event_deleted' );
		Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
	}

	/**
	 * Approve a pending on-site booking.
	 *
	 * @param int $id Booking.
	 * @return bool
	 */
	public static function approve( int $id ): bool {
		if ( ! Bookings::transition( $id, array( 'pending_approval' ), 'confirmed', array( 'confirmed_at' => Clock::mysql() ) ) ) {
			return false;
		}
		Logger::info( 'booking', 'Approved by staff', array(), $id );
		self::after_confirm( $id );
		return true;
	}

	/**
	 * Cancel a booking. Payments stay in QuickBooks; unpaid invoices are voided.
	 *
	 * @param int    $id     Booking.
	 * @param string $reason Reason.
	 * @return bool
	 */
	public static function cancel( int $id, string $reason = '' ): bool {
		$booking = Bookings::get( $id );
		if ( ! $booking || ! Bookings::transition( $id, array( 'pending_payment', 'pending_approval', 'confirmed', 'expired' ), 'cancelled', array( 'holds_slot' => 0, 'cancelled_at' => Clock::mysql() ) ) ) {
			return false;
		}
		Logger::info( 'booking', 'Booking cancelled' . ( $reason ? ': ' . $reason : '' ), array(), $id );
		Balance_Links::revoke_all( $id );
		Jobs::enqueue( 'gcal_delete', array( 'booking_id' => $id ), 'gcal_delete:' . $id );
		Jobs::enqueue( 'qbo_void_unpaid', array( 'booking_id' => $id ), 'qbo_void:' . $id );
		if ( Money::cents( $booking['amount_paid'] ) > 0 ) {
			Bookings::flag( $id, 'refund_review', sprintf( '%s was paid on this cancelled booking. Issue any refund in QuickBooks.', Money::format( $booking['amount_paid'] ) ) );
		}
		Notifications::send( $id, 'cancelled' );
		return true;
	}

	/**
	 * Job: void unpaid invoices of an expired/cancelled booking.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	public static function void_unpaid( int $id ): void {
		$booking = Bookings::get( $id );
		if ( ! $booking || ! in_array( $booking['status'], array( 'expired', 'cancelled' ), true ) ) {
			return;
		}
		$qbo = new Qbo_Invoices();
		foreach ( Bookings::invoices( $id ) as $row ) {
			$qbo->void_if_unpaid( (int) $row['id'] );
		}
		Qbo_Sync::recompute_booking( $id );
	}

	/**
	 * Service/blocked times as MySQL UTC columns.
	 *
	 * @param array $service  Service.
	 * @param int   $start_ts Start.
	 * @param int   $end_ts   End.
	 * @return array
	 */
	public static function times( array $service, int $start_ts, int $end_ts ): array {
		return array(
			'start_utc'       => gmdate( 'Y-m-d H:i:s', $start_ts ),
			'end_utc'         => gmdate( 'Y-m-d H:i:s', $end_ts ),
			'block_start_utc' => gmdate( 'Y-m-d H:i:s', $start_ts - $service['buffer_before_min'] * 60 ),
			'block_end_utc'   => gmdate( 'Y-m-d H:i:s', $end_ts + $service['buffer_after_min'] * 60 ),
		);
	}

	/**
	 * Customer status page URL.
	 *
	 * @param string $ref Reference.
	 * @param string $key Access key.
	 * @return string
	 */
	public static function status_url( string $ref, string $key ): string {
		$page = (int) Settings::get( 'payment_page_id', 0 );
		$base = $page ? get_permalink( $page ) : home_url( '/' );
		return add_query_arg(
			array(
				'qgb_booking' => $ref,
				'k'           => $key,
			),
			$base ?: home_url( '/' )
		);
	}

	/**
	 * New public reference (base32hex so it maps into Google event IDs).
	 *
	 * @return string
	 */
	private static function new_ref(): string {
		$ref = 'BK';
		for ( $i = 0; $i < 10; $i++ ) {
			$ref .= self::REF_ALPHABET[ random_int( 0, 31 ) ];
		}
		return $ref;
	}
}
