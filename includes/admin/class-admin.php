<?php
/**
 * Admin: bookings, services, settings, integration health.
 *
 * Booking operations require the qgb_manage_bookings capability (administrators and editors
 * by default); settings, credentials and services require manage_options. Every action is
 * nonce-protected and audited.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking\Admin;

use QboGcalBooking\Api_Exception;
use QboGcalBooking\Balance_Links;
use QboGcalBooking\Booking_Exception;
use QboGcalBooking\Booking_Manager;
use QboGcalBooking\Bookings;
use QboGcalBooking\Clock;
use QboGcalBooking\Crypto;
use QboGcalBooking\Email_Templates;
use QboGcalBooking\Google\Calendar_Sync;
use QboGcalBooking\Google\Google_Client;
use QboGcalBooking\Jobs;
use QboGcalBooking\Logger;
use QboGcalBooking\Money;
use QboGcalBooking\Oauth_State;
use QboGcalBooking\Plugin;
use QboGcalBooking\Quickbooks\Qbo_Client;
use QboGcalBooking\Quickbooks\Qbo_Invoices;
use QboGcalBooking\Quickbooks\Qbo_Sync;
use QboGcalBooking\Schema;
use QboGcalBooking\Services;
use QboGcalBooking\Settings;

defined( 'ABSPATH' ) || exit;

class Admin {
	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'health_notice' ) );
		foreach ( array( 'save_settings', 'save_service', 'delete_service', 'sync_item', 'connect_qbo', 'disconnect_qbo', 'connect_google', 'disconnect_google', 'booking_action', 'retry_job', 'run_jobs', 'capability_test', 'gcal_sync_now', 'qbo_reconcile_now' ) as $action ) {
			add_action( 'admin_post_qgb_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Menu.
	 *
	 * @return void
	 */
	public function menu(): void {
		global $wpdb;
		$review = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'bookings' ) . ' WHERE needs_review = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$badge  = $review ? ' <span class="awaiting-mod">' . $review . '</span>' : '';
		add_menu_page( 'Bookings', 'Bookings' . $badge, Plugin::CAP, 'qgb-bookings', array( $this, 'page_bookings' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( 'qgb-bookings', 'Bookings', 'All Bookings', Plugin::CAP, 'qgb-bookings', array( $this, 'page_bookings' ) );
		add_submenu_page( 'qgb-bookings', 'Services', 'Services', 'manage_options', 'qgb-services', array( $this, 'page_services' ) );
		add_submenu_page( 'qgb-bookings', 'Settings', 'Settings', 'manage_options', 'qgb-settings', array( $this, 'page_settings' ) );
		add_submenu_page( 'qgb-bookings', 'Integration Health', 'Integration Health', Plugin::CAP, 'qgb-health', array( $this, 'page_health' ) );
	}

	/**
	 * Assets.
	 *
	 * @param string $hook Hook.
	 * @return void
	 */
	public function assets( string $hook ): void {
		if ( false !== strpos( $hook, 'qgb-' ) ) {
			wp_enqueue_style( 'qgb-admin', QGB_URL . 'assets/css/admin.css', array(), QGB_VERSION );
		}
	}

	/**
	 * Global notice for broken integrations.
	 *
	 * @return void
	 */
	public function health_notice(): void {
		if ( ! current_user_can( Plugin::CAP ) ) {
			return;
		}
		$msgs = array();
		if ( get_option( 'qgb_qbo_reauth_required' ) ) {
			$msgs[] = 'QuickBooks authorization expired or was revoked — reconnect it in Bookings → Settings.';
		}
		if ( get_option( 'qgb_google_reauth_required' ) ) {
			$msgs[] = 'Google Calendar authorization expired or was revoked — reconnect it in Bookings → Settings.';
		}
		$dead = Jobs::counts()['dead'] ?? 0;
		if ( $dead ) {
			$msgs[] = sprintf( '%d booking sync job(s) failed permanently. See Bookings → Integration Health.', $dead );
		}
		foreach ( $msgs as $m ) {
			echo '<div class="notice notice-error"><p><strong>Booking Sync:</strong> ' . esc_html( $m ) . '</p></div>';
		}
	}

	/* ---------------------------------------------------------------- Bookings */

	/**
	 * Bookings page.
	 *
	 * @return void
	 */
	public function page_bookings(): void {
		$this->notice();
		$id = isset( $_GET['booking'] ) ? absint( $_GET['booking'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $id ) {
			$this->booking_detail( $id );
			return;
		}
		global $wpdb;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$review = ! empty( $_GET['review'] );
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		// phpcs:enable
		$where  = array( '1=1' );
		$args   = array();
		if ( $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		if ( $review ) {
			$where[] = 'needs_review = 1';
		}
		if ( '' !== $search ) {
			$where[] = '(public_ref LIKE %s OR customer_email LIKE %s OR customer_name LIKE %s)';
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			array_push( $args, $like, $like, $like );
		}
		$sql   = 'SELECT * FROM ' . Schema::table( 'bookings' ) . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY start_utc DESC LIMIT 50 OFFSET ' . ( ( $paged - 1 ) * 50 );
		$rows  = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$base  = admin_url( 'admin.php?page=qgb-bookings' );
		$tz    = Settings::timezone();
		?>
		<div class="wrap qgb-admin">
			<h1 class="wp-heading-inline">Bookings</h1>
			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( $base ); ?>">All</a> |</li>
				<li><a href="<?php echo esc_url( add_query_arg( 'review', 1, $base ) ); ?>">Needs review</a> |</li>
				<?php foreach ( array( 'pending_payment', 'pending_approval', 'confirmed', 'expired', 'cancelled' ) as $s ) : ?>
					<li><a href="<?php echo esc_url( add_query_arg( 'status', $s, $base ) ); ?>"><?php echo esc_html( ucwords( str_replace( '_', ' ', $s ) ) ); ?></a> |</li>
				<?php endforeach; ?>
			</ul>
			<form method="get" class="search-box"><input type="hidden" name="page" value="qgb-bookings"><input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Ref, name or email"><button class="button">Search</button></form>
			<table class="widefat striped">
				<thead><tr><th>Ref</th><th>When (<?php echo esc_html( $tz->getName() ); ?>)</th><th>Service</th><th>Customer</th><th>Booking</th><th>Payment</th><th>Paid / Balance</th><th>Calendar</th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="8">No bookings found.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $b ) : ?>
					<?php $svc = Services::get( (int) $b['service_id'] ); ?>
					<tr>
						<td><a href="<?php echo esc_url( add_query_arg( 'booking', $b['id'], $base ) ); ?>"><strong><?php echo esc_html( $b['public_ref'] ); ?></strong></a><?php echo $b['needs_review'] ? ' <span class="qgb-pill qgb-pill-warn">review</span>' : ''; ?></td>
						<td><?php echo esc_html( wp_date( 'M j, Y g:i a', strtotime( $b['start_utc'] . ' UTC' ), $tz ) ); ?></td>
						<td><?php echo esc_html( $svc['name'] ?? '' ); ?></td>
						<td><?php echo esc_html( $b['customer_name'] ); ?><br><small><?php echo esc_html( $b['customer_email'] ); ?></small></td>
						<td><span class="qgb-pill qgb-st-<?php echo esc_attr( $b['status'] ); ?>"><?php echo esc_html( str_replace( '_', ' ', $b['status'] ) ); ?></span></td>
						<td><span class="qgb-pill"><?php echo esc_html( str_replace( '_', ' ', $b['payment_status'] ) ); ?></span><br><small><?php echo esc_html( Email_Templates::option_labels()[ $b['payment_option'] ] ?? '' ); ?></small></td>
						<td><?php echo esc_html( Money::format( (float) $b['amount_paid'] ) . ' / ' . Money::format( (float) $b['balance_due'] ) ); ?></td>
						<td><?php echo esc_html( $b['gcal_sync_state'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Booking detail.
	 *
	 * @param int $id Booking.
	 * @return void
	 */
	private function booking_detail( int $id ): void {
		global $wpdb;
		$b = Bookings::get( $id );
		if ( ! $b ) {
			echo '<div class="wrap"><p>Booking not found.</p></div>';
			return;
		}
		$svc      = Services::get( $b['service_id'] );
		$tz       = Settings::timezone();
		$invoices = Bookings::invoices( $id );
		$payments = Bookings::payments( $id );
		$link     = Balance_Links::latest( $id );
		$log      = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'audit_log' ) . ' WHERE booking_id = %d ORDER BY id DESC LIMIT 100', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$open     = array_filter( $b['review_flags'], static fn( $f ) => empty( $f['resolved_at'] ) );
		$fmt      = static fn( $utc ) => $utc ? wp_date( 'M j, Y g:i a T', strtotime( $utc . ' UTC' ), $tz ) : '—';
		$action   = function ( string $sub, string $label, string $class = 'button', array $fields = array(), string $confirm = '' ) use ( $id ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="qgb-inline"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . '>';
			wp_nonce_field( 'qgb_booking_' . $id );
			echo '<input type="hidden" name="action" value="qgb_booking_action"><input type="hidden" name="booking_id" value="' . esc_attr( (string) $id ) . '"><input type="hidden" name="sub" value="' . esc_attr( $sub ) . '">';
			foreach ( $fields as $name => $html ) {
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup below.
				unset( $name );
			}
			echo '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
		};
		?>
		<div class="wrap qgb-admin">
			<h1>Booking <?php echo esc_html( $b['public_ref'] ); ?> <a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=qgb-bookings' ) ); ?>">Back</a></h1>

			<?php foreach ( $open as $code => $flag ) : ?>
				<div class="notice notice-warning inline"><p><strong>Needs review:</strong> <?php echo esc_html( $flag['message'] ); ?></p>
					<p>
					<?php
					if ( 'calendar_move_conflict' === $code ) {
						echo 'Proposed: ' . esc_html( $fmt( $flag['data']['proposed_start'] ?? '' ) ) . ' ';
						$action( 'accept_move', 'Accept Google time', 'button button-primary' );
						$action( 'revert_move', 'Revert Google event to website time' );
					}
					if ( 'calendar_event_deleted' === $code ) {
						$action( 'restore_event', 'Restore Google event', 'button button-primary' );
					}
					$action( 'resolve_flag', 'Mark resolved', 'button', array( 'flag' => '<input type="hidden" name="flag" value="' . esc_attr( $code ) . '">' ) );
					?>
					</p>
				</div>
			<?php endforeach; ?>

			<div class="qgb-grid">
				<div class="qgb-box">
					<h2>Booking</h2>
					<table class="form-table qgb-kv">
						<tr><th>Status</th><td><span class="qgb-pill qgb-st-<?php echo esc_attr( $b['status'] ); ?>"><?php echo esc_html( $b['status'] ); ?></span></td></tr>
						<tr><th>Service</th><td><?php echo esc_html( ( $svc['name'] ?? '' ) . ' (' . ( $svc['duration_min'] ?? '' ) . ' min)' ); ?></td></tr>
						<tr><th>Start</th><td><?php echo esc_html( $fmt( $b['start_utc'] ) ); ?></td></tr>
						<tr><th>End</th><td><?php echo esc_html( $fmt( $b['end_utc'] ) ); ?></td></tr>
						<tr><th>Hold expires</th><td><?php echo esc_html( $fmt( $b['hold_expires_at'] ) ); ?></td></tr>
						<tr><th>Customer</th><td><?php echo esc_html( $b['customer_name'] ); ?><br><a href="mailto:<?php echo esc_attr( $b['customer_email'] ); ?>"><?php echo esc_html( $b['customer_email'] ); ?></a> <?php echo esc_html( $b['customer_phone'] ); ?></td></tr>
						<tr><th>Notes</th><td><?php echo esc_html( (string) $b['customer_notes'] ); ?></td></tr>
						<tr><th>Google Calendar</th><td><?php echo esc_html( $b['gcal_sync_state'] . ( $b['gcal_event_id'] ? ' · ' . $b['gcal_event_id'] : '' ) ); ?></td></tr>
					</table>
					<p>
						<?php
						if ( 'pending_approval' === $b['status'] ) {
							$action( 'approve', 'Approve booking', 'button button-primary' );
						}
						if ( in_array( $b['status'], array( 'confirmed', 'pending_approval', 'pending_payment' ), true ) ) {
							$local = wp_date( 'Y-m-d\TH:i', strtotime( $b['start_utc'] . ' UTC' ), $tz );
							$action( 'reschedule', 'Reschedule', 'button', array( 'start' => '<input type="datetime-local" name="start" value="' . esc_attr( $local ) . '" required> ' ) );
						}
						if ( in_array( $b['status'], array( 'confirmed', 'completed' ), true ) ) {
							$action( 'resync_gcal', 'Re-sync Google event' );
						}
						if ( ! in_array( $b['status'], array( 'cancelled', 'completed' ), true ) ) {
							$action( 'cancel', 'Cancel booking', 'button button-link-delete', array(), 'Cancel this booking? Unpaid invoices will be voided; payments stay in QuickBooks.' );
						}
						?>
					</p>
				</div>

				<div class="qgb-box">
					<h2>Payment <small>(QuickBooks is the source of truth)</small></h2>
					<table class="form-table qgb-kv">
						<tr><th>Option</th><td><?php echo esc_html( Email_Templates::option_labels()[ $b['payment_option'] ] ?? '' ); ?></td></tr>
						<tr><th>Payment status</th><td><span class="qgb-pill"><?php echo esc_html( $b['payment_status'] ); ?></span></td></tr>
						<tr><th>Total</th><td><?php echo esc_html( Money::format( $b['total'] ) . ' (net ' . Money::format( $b['price_net'] ) . ' + tax ' . Money::format( $b['tax_total'] ) . ')' ); ?></td></tr>
						<tr><th>Paid</th><td><?php echo esc_html( Money::format( $b['amount_paid'] ) ); ?></td></tr>
						<tr><th>Outstanding</th><td><strong><?php echo esc_html( Money::format( $b['balance_due'] ) ); ?></strong></td></tr>
						<tr><th>QBO customer</th><td><?php echo esc_html( (string) $b['qbo_customer_id'] ); ?></td></tr>
					</table>
					<h3>Invoices</h3>
					<table class="widefat">
						<thead><tr><th>Kind</th><th>Doc #</th><th>QBO Id</th><th>Total</th><th>Balance</th><th>Status</th><th>Online</th></tr></thead>
						<?php foreach ( $invoices as $inv ) : ?>
							<tr><td><?php echo esc_html( $inv['kind'] ); ?></td><td><?php echo esc_html( $inv['doc_number'] ); ?></td><td><?php echo esc_html( (string) $inv['qbo_invoice_id'] ); ?></td><td><?php echo esc_html( null === $inv['qbo_total'] ? '(' . $inv['expected_total'] . ')' : $inv['qbo_total'] ); ?></td><td><?php echo esc_html( (string) $inv['qbo_balance'] ); ?></td><td><?php echo esc_html( $inv['status'] ); ?></td><td><?php echo $inv['online_payable'] ? 'yes' : 'no'; ?></td></tr>
						<?php endforeach; ?>
					</table>
					<h3>Payments</h3>
					<table class="widefat">
						<thead><tr><th>QBO Payment</th><th>Invoice</th><th>Amount</th><th>Source</th><th>State</th><th>Date</th></tr></thead>
						<?php foreach ( $payments as $p ) : ?>
							<tr><td><?php echo esc_html( $p['qbo_payment_id'] ); ?></td><td><?php echo esc_html( (string) $p['invoice_id'] ); ?></td><td><?php echo esc_html( $p['amount'] ); ?></td><td><?php echo esc_html( $p['source'] ); ?></td><td><?php echo esc_html( $p['state'] ); ?></td><td><?php echo esc_html( (string) $p['txn_date'] ); ?></td></tr>
						<?php endforeach; ?>
					</table>
					<p>
						<?php
						$action( 'refresh_qbo', 'Refresh from QuickBooks' );
						$bal = $invoices['balance'] ?? ( $invoices['full'] ?? null );
						if ( $bal && ! empty( $bal['qbo_invoice_id'] ) && Money::cents( (float) $bal['qbo_balance'] ) > 0 ) {
							$action(
								'record_payment',
								'Record on-site payment in QuickBooks',
								'button button-primary',
								array(
									'amount' => '<input type="number" step="0.01" min="0.01" name="amount" value="' . esc_attr( (string) $bal['qbo_balance'] ) . '" style="width:110px"> ',
									'kind'   => '<input type="hidden" name="kind" value="' . esc_attr( $bal['kind'] ) . '"><input type="hidden" name="idem" value="' . esc_attr( Crypto::uuid() ) . '">',
									'memo'   => '<input type="text" name="memo" placeholder="Memo (cash, card terminal…)"> ',
								),
								'Create a payment in QuickBooks applied to the ' . $bal['kind'] . ' invoice?'
							);
						}
						?>
					</p>
					<?php if ( 'deposit_online' === $b['payment_option'] ) : ?>
						<h3>Balance link</h3>
						<p>
						<?php
						if ( $link ) {
							echo esc_html( sprintf( 'Latest link: created %s, expires %s%s%s', $fmt( $link['created_at'] ), $fmt( $link['expires_at'] ), $link['revoked_at'] ? ', revoked ' . $fmt( $link['revoked_at'] ) : '', $link['last_used_at'] ? ', last opened ' . $fmt( $link['last_used_at'] ) : '' ) );
						} else {
							echo 'No link issued yet.';
						}
						?>
						</p>
						<p>
							<?php
							if ( ! empty( $invoices['balance']['qbo_invoice_id'] ) ) {
								$action( 'reissue_link', 'Reissue & email new link (revokes previous)', 'button' );
							}
							if ( $link && ! $link['revoked_at'] ) {
								$action( 'revoke_link', 'Revoke link', 'button button-link-delete' );
							}
							?>
						</p>
					<?php endif; ?>
				</div>
			</div>

			<div class="qgb-box">
				<h2>Audit log</h2>
				<table class="widefat striped">
					<thead><tr><th>Time</th><th>Level</th><th>Channel</th><th>Actor</th><th>Message</th></tr></thead>
					<?php foreach ( $log as $l ) : ?>
						<tr><td><?php echo esc_html( $fmt( $l['created_at'] ) ); ?></td><td><?php echo esc_html( $l['level'] ); ?></td><td><?php echo esc_html( $l['channel'] ); ?></td><td><?php echo esc_html( $l['actor'] ); ?></td><td><?php echo esc_html( $l['message'] ); ?></td></tr>
					<?php endforeach; ?>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Booking actions.
	 *
	 * @return void
	 */
	public function handle_booking_action(): void {
		$id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
		check_admin_referer( 'qgb_booking_' . $id );
		if ( ! current_user_can( Plugin::CAP ) ) {
			wp_die( 'Forbidden', 403 );
		}
		$sub    = isset( $_POST['sub'] ) ? sanitize_key( $_POST['sub'] ) : '';
		$notice = 'done';
		try {
			switch ( $sub ) {
				case 'approve':
					Booking_Manager::approve( $id );
					break;
				case 'cancel':
					Booking_Manager::cancel( $id, 'by staff' );
					break;
				case 'reschedule':
					$local = isset( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : '';
					$start = new \DateTimeImmutable( $local, Settings::timezone() );
					Booking_Manager::reschedule( $id, $start->getTimestamp(), 'staff' );
					break;
				case 'refresh_qbo':
					( new Qbo_Sync() )->refresh_booking( $id );
					break;
				case 'record_payment':
					$kind = isset( $_POST['kind'] ) ? sanitize_key( $_POST['kind'] ) : 'balance';
					$row  = Bookings::invoices( $id )[ $kind ] ?? null;
					if ( ! $row ) {
						throw new Booking_Exception( 'no_invoice', 'Invoice not found.' );
					}
					( new Qbo_Invoices() )->record_payment( (int) $row['id'], (float) ( $_POST['amount'] ?? 0 ), sanitize_text_field( wp_unslash( $_POST['idem'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['memo'] ?? '' ) ) );
					Qbo_Sync::recompute_booking( $id );
					break;
				case 'reissue_link':
					Booking_Manager::send_balance_link( $id, get_current_user_id() );
					break;
				case 'revoke_link':
					Balance_Links::revoke_all( $id );
					break;
				case 'accept_move':
					Booking_Manager::accept_google_move( $id );
					break;
				case 'revert_move':
					Booking_Manager::revert_google_move( $id );
					break;
				case 'restore_event':
					Booking_Manager::restore_google_event( $id );
					break;
				case 'resync_gcal':
					Jobs::enqueue( 'gcal_upsert', array( 'booking_id' => $id ), 'gcal_upsert:' . $id );
					break;
				case 'resolve_flag':
					Bookings::resolve_flag( $id, sanitize_key( $_POST['flag'] ?? '' ) );
					break;
			}
			Jobs::run( 5, 15 );
		} catch ( \Throwable $e ) {
			Logger::error( 'booking', 'Admin action ' . $sub . ' failed: ' . $e->getMessage(), array(), $id );
			$notice = 'error:' . $e->getMessage();
		}
		$this->back( admin_url( 'admin.php?page=qgb-bookings&booking=' . $id ), $notice );
	}

	/* ---------------------------------------------------------------- Services */

	/**
	 * Services page.
	 *
	 * @return void
	 */
	public function page_services(): void {
		$this->notice();
		$edit = isset( $_GET['edit'] ) ? Services::get( absint( $_GET['edit'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$s    = $edit ?? array(
			'id'                => 0,
			'name'              => '',
			'description'       => '',
			'duration_min'      => 60,
			'buffer_before_min' => 0,
			'buffer_after_min'  => 15,
			'price'             => 150,
			'deposit_amount'    => Services::DEFAULT_DEPOSIT,
			'taxable'           => 0,
			'qbo_item_id'       => '',
			'resource_key'      => 'default',
			'active'            => 1,
			'sort_order'        => 0,
		);
		?>
		<div class="wrap qgb-admin">
			<h1>Services</h1>
			<table class="widefat striped">
				<thead><tr><th>Name</th><th>Duration</th><th>Buffers</th><th>Price (QuickBooks)</th><th>Deposit</th><th>QBO item</th><th>Resource</th><th>Active</th><th></th></tr></thead>
				<?php foreach ( Services::all() as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['name'] ); ?></td><td><?php echo esc_html( $row['duration_min'] . ' min' ); ?></td>
						<td><?php echo esc_html( $row['buffer_before_min'] . ' / ' . $row['buffer_after_min'] ); ?></td>
						<td><?php echo esc_html( Money::format( $row['price'] ) . ( $row['taxable'] ? ' + tax' : '' ) ); ?><br><small><?php echo esc_html( $row['price_synced_at'] ? 'synced ' . $row['price_synced_at'] . ' UTC' : 'not synced' ); ?></small></td>
						<td><?php echo esc_html( Money::format( $row['deposit_amount'] ) ); ?></td><td><?php echo esc_html( (string) $row['qbo_item_id'] ); ?></td>
						<td><?php echo esc_html( $row['resource_key'] ); ?></td><td><?php echo $row['active'] ? 'yes' : 'no'; ?></td>
						<td><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=qgb-services&edit=' . $row['id'] ) ); ?>">Edit</a>
							<?php if ( $row['qbo_item_id'] ) : ?>
								<form class="qgb-inline" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'qgb_sync_item' ); ?><input type="hidden" name="action" value="qgb_sync_item"><input type="hidden" name="id" value="<?php echo esc_attr( (string) $row['id'] ); ?>"><button class="button">Sync price</button></form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>

			<h2><?php echo $s['id'] ? 'Edit service' : 'Add service'; ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'qgb_save_service' ); ?>
				<input type="hidden" name="action" value="qgb_save_service"><input type="hidden" name="id" value="<?php echo esc_attr( (string) $s['id'] ); ?>">
				<table class="form-table">
					<tr><th>Name</th><td><input class="regular-text" name="name" required value="<?php echo esc_attr( $s['name'] ); ?>"></td></tr>
					<tr><th>Description</th><td><textarea class="large-text" name="description" rows="2"><?php echo esc_textarea( (string) $s['description'] ); ?></textarea></td></tr>
					<tr><th>Duration (min)</th><td><input type="number" min="5" name="duration_min" value="<?php echo esc_attr( (string) $s['duration_min'] ); ?>"></td></tr>
					<tr><th>Buffer before / after (min)</th><td><input type="number" min="0" name="buffer_before_min" value="<?php echo esc_attr( (string) $s['buffer_before_min'] ); ?>"> <input type="number" min="0" name="buffer_after_min" value="<?php echo esc_attr( (string) $s['buffer_after_min'] ); ?>"></td></tr>
					<tr><th>QuickBooks service item Id</th><td><input name="qbo_item_id" value="<?php echo esc_attr( (string) $s['qbo_item_id'] ); ?>"> <p class="description">Price and taxable flag are pulled from this QuickBooks item (source of truth) when you save or click "Sync price".</p></td></tr>
					<tr><th>Price (fallback until synced)</th><td><input type="number" step="0.01" min="0" name="price" value="<?php echo esc_attr( (string) $s['price'] ); ?>"> <label><input type="checkbox" name="taxable" value="1" <?php checked( $s['taxable'] ); ?>> Taxable</label></td></tr>
					<tr><th>Deposit</th><td><input type="number" step="0.01" min="0" name="deposit_amount" value="<?php echo esc_attr( (string) $s['deposit_amount'] ); ?>"> <p class="description">Default $40.00. Deposit options are hidden if the deposit is not less than the price.</p></td></tr>
					<tr><th>Resource key</th><td><input name="resource_key" value="<?php echo esc_attr( $s['resource_key'] ); ?>"> <p class="description">Services sharing a resource key cannot overlap (e.g. one practitioner or room).</p></td></tr>
					<tr><th>Active</th><td><label><input type="checkbox" name="active" value="1" <?php checked( $s['active'] ); ?>> Bookable</label></td></tr>
				</table>
				<?php submit_button( $s['id'] ? 'Update service' : 'Add service' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Save service.
	 *
	 * @return void
	 */
	public function handle_save_service(): void {
		check_admin_referer( 'qgb_save_service' );
		$this->require_cap( 'manage_options' );
		$data           = wp_unslash( $_POST );
		$data['active'] = ! empty( $data['active'] );
		$id             = Services::save( $data, absint( $data['id'] ?? 0 ) ?: null );
		$notice         = 'saved';
		if ( ! empty( $data['qbo_item_id'] ) && Qbo_Client::is_connected() ) {
			$notice = $this->sync_item_price( $id );
		}
		$this->back( admin_url( 'admin.php?page=qgb-services' ), $notice );
	}

	/**
	 * Sync price from QuickBooks.
	 *
	 * @return void
	 */
	public function handle_sync_item(): void {
		check_admin_referer( 'qgb_sync_item' );
		$this->require_cap( 'manage_options' );
		$this->back( admin_url( 'admin.php?page=qgb-services' ), $this->sync_item_price( absint( $_POST['id'] ?? 0 ) ) );
	}

	/**
	 * Delete (deactivate) a service.
	 *
	 * @return void
	 */
	public function handle_delete_service(): void {
		check_admin_referer( 'qgb_delete_service' );
		$this->require_cap( 'manage_options' );
		Services::delete( absint( $_POST['id'] ?? 0 ) );
		$this->back( admin_url( 'admin.php?page=qgb-services' ), 'saved' );
	}

	/**
	 * Pull a QBO item into a service.
	 *
	 * @param int $id Service.
	 * @return string Notice.
	 */
	private function sync_item_price( int $id ): string {
		$s = Services::get( $id );
		try {
			$item = ( new Qbo_Client() )->get( 'item/' . rawurlencode( (string) $s['qbo_item_id'] ) )['Item'] ?? null;
			if ( ! $item ) {
				return 'error:QuickBooks item not found.';
			}
			Services::apply_qbo_item( $id, $item );
			return 'synced';
		} catch ( \Throwable $e ) {
			return 'error:' . $e->getMessage();
		}
	}

	/* ---------------------------------------------------------------- Settings */

	/**
	 * Settings page.
	 *
	 * @return void
	 */
	public function page_settings(): void {
		$this->notice();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$s    = Settings::all();
		$tabs = array(
			'general'    => 'General & availability',
			'payments'   => 'Payments',
			'quickbooks' => 'QuickBooks',
			'google'     => 'Google Calendar',
		);
		$lock = static fn( string $key ) => Settings::is_constant( $key ) ? ' disabled title="Defined in wp-config.php"' : '';
		?>
		<div class="wrap qgb-admin">
			<h1>Booking Settings</h1>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a class="nav-tab <?php echo $tab === $k ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=qgb-settings&tab=' . $k ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'qgb_save_settings' ); ?>
				<input type="hidden" name="action" value="qgb_save_settings"><input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
				<table class="form-table">
				<?php if ( 'general' === $tab ) : ?>
					<tr><th>Business timezone</th><td><select name="business_timezone"><?php echo wp_timezone_choice( $s['business_timezone'], get_user_locale() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></select></td></tr>
					<tr><th>Offered hours come from</th><td><select name="availability_source">
						<?php foreach ( array( 'hours' => 'Weekly business hours', 'calendar' => 'Google "Bookable Slots" calendar only', 'both' => 'Both (union)' ) as $k => $l ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $s['availability_source'], $k ); ?>><?php echo esc_html( $l ); ?></option>
						<?php endforeach; ?></select></td></tr>
					<tr><th>Weekly business hours</th><td>
						<?php foreach ( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ) as $d ) : ?>
							<?php $ranges = implode( ', ', array_map( static fn( $r ) => $r[0] . '-' . $r[1], (array) ( $s['business_hours'][ $d ] ?? array() ) ) ); ?>
							<label class="qgb-hours"><span><?php echo esc_html( ucfirst( $d ) ); ?></span><input name="hours[<?php echo esc_attr( $d ); ?>]" value="<?php echo esc_attr( $ranges ); ?>" placeholder="09:00-12:00, 13:00-17:00"></label>
						<?php endforeach; ?>
						<p class="description">24h ranges, comma-separated. Leave empty for closed.</p></td></tr>
					<tr><th>Slot interval (min)</th><td><input type="number" min="5" name="slot_interval_min" value="<?php echo esc_attr( (string) $s['slot_interval_min'] ); ?>"></td></tr>
					<tr><th>Minimum notice (hours)</th><td><input type="number" min="0" name="min_notice_hours" value="<?php echo esc_attr( (string) $s['min_notice_hours'] ); ?>"></td></tr>
					<tr><th>Book up to (days ahead)</th><td><input type="number" min="1" name="max_days_ahead" value="<?php echo esc_attr( (string) $s['max_days_ahead'] ); ?>"></td></tr>
					<tr><th>Staff notification email</th><td><input type="email" class="regular-text" name="notify_admin_email" value="<?php echo esc_attr( $s['notify_admin_email'] ); ?>"></td></tr>
					<tr><th>Email "From" name</th><td><input class="regular-text" name="email_from_name" value="<?php echo esc_attr( $s['email_from_name'] ); ?>"></td></tr>
					<tr><th>Pages</th><td>Booking form: <?php wp_dropdown_pages( array( 'name' => 'booking_page_id', 'selected' => (int) $s['booking_page_id'], 'show_option_none' => '—' ) ); ?> Payment/status: <?php wp_dropdown_pages( array( 'name' => 'payment_page_id', 'selected' => (int) $s['payment_page_id'], 'show_option_none' => '—' ) ); ?></td></tr>
					<tr><th>Uninstall</th><td><label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( $s['delete_data_on_uninstall'] ); ?>> Delete all booking, payment and audit data when the plugin is deleted</label></td></tr>
				<?php elseif ( 'payments' === $tab ) : ?>
					<tr><th>Enabled payment options</th><td>
						<?php foreach ( Email_Templates::option_labels() as $k => $l ) : ?>
							<label style="display:block"><input type="checkbox" name="enabled_payment_options[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, (array) $s['enabled_payment_options'], true ) ); ?>> <?php echo esc_html( $l ); ?></label>
						<?php endforeach; ?></td></tr>
					<tr><th>Hold time while paying (min)</th><td><input type="number" min="5" name="hold_minutes" value="<?php echo esc_attr( (string) $s['hold_minutes'] ); ?>"> <p class="description">How long a slot is reserved while QuickBooks verifies an online payment.</p></td></tr>
					<tr><th>Void unpaid invoices after hold expiry (hours)</th><td><input type="number" min="1" name="unpaid_invoice_void_hours" value="<?php echo esc_attr( (string) $s['unpaid_invoice_void_hours'] ); ?>"> <p class="description">Voiding makes the QuickBooks-hosted link stop accepting payment. Payments arriving before then are handled as late payments.</p></td></tr>
					<tr><th>Pay in full on-site</th><td><label><input type="checkbox" name="onsite_requires_approval" value="1" <?php checked( $s['onsite_requires_approval'] ); ?>> Require staff approval (otherwise shown as confirmed with payment due on-site)</label></td></tr>
					<tr><th>Deposit &amp; tax</th><td><select name="deposit_tax_mode"><option value="exclusive" <?php selected( $s['deposit_tax_mode'], 'exclusive' ); ?>>Deposit is pre-tax (tax added to deposit)</option><option value="inclusive" <?php selected( $s['deposit_tax_mode'], 'inclusive' ); ?>>Deposit includes tax (charge exactly the deposit)</option></select></td></tr>
					<tr><th>Balance link lifetime (hours)</th><td><input type="number" min="1" name="balance_link_ttl_hours" value="<?php echo esc_attr( (string) $s['balance_link_ttl_hours'] ); ?>"></td></tr>
					<tr><th>Online balance payment</th><td><select name="balance_payment_mode">
						<option value="hosted" <?php selected( $s['balance_payment_mode'], 'hosted' ); ?>>QuickBooks-hosted invoice checkout (recommended)</option>
						<option value="strict_api" <?php selected( $s['balance_payment_mode'], 'strict_api' ); ?>>Strict cutoff: QuickBooks Payments API card form</option>
					</select>
					<p class="description"><strong>Important:</strong> a QuickBooks-hosted invoice link has no expiry of its own — it accepts payment until the invoice is paid or voided, even after the website link expires. Choose "Strict cutoff" if payment must be refused after the website link expires; the balance invoice is then not payable online in QuickBooks and cards are tokenized by Intuit in the browser and charged only after a server-side expiry check. Requires the QuickBooks Payments scope.</p></td></tr>
				<?php elseif ( 'quickbooks' === $tab ) : ?>
					<tr><th>Connection</th><td><?php $this->qbo_status(); ?></td></tr>
					<tr><th>Environment</th><td><select name="qbo_environment"<?php echo $lock( 'qbo_environment' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><option value="sandbox" <?php selected( $s['qbo_environment'], 'sandbox' ); ?>>Sandbox</option><option value="production" <?php selected( $s['qbo_environment'], 'production' ); ?>>Production</option></select></td></tr>
					<tr><th>Client ID</th><td><input class="regular-text" name="qbo_client_id" value="<?php echo esc_attr( $s['qbo_client_id'] ); ?>"<?php echo $lock( 'qbo_client_id' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>></td></tr>
					<tr><th>Client secret</th><td><input type="password" class="regular-text" name="qbo_client_secret" value="" placeholder="<?php echo $s['qbo_client_secret'] ? '•••••••• (stored encrypted)' : ''; ?>" autocomplete="new-password"<?php echo $lock( 'qbo_client_secret' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>></td></tr>
					<tr><th>Webhook verifier token</th><td><input type="password" class="regular-text" name="qbo_webhook_verifier" value="" placeholder="<?php echo $s['qbo_webhook_verifier'] ? '•••••••• (stored encrypted)' : ''; ?>" autocomplete="new-password"<?php echo $lock( 'qbo_webhook_verifier' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>></td></tr>
					<tr><th>Redirect URI</th><td><code><?php echo esc_html( Qbo_Client::redirect_uri() ); ?></code></td></tr>
					<tr><th>Webhook URL</th><td><code><?php echo esc_html( rest_url( 'qgb/v1/webhooks/qbo' ) ); ?></code> <p class="description">Subscribe to Invoice and Payment events.</p></td></tr>
					<tr><th>Tax</th><td><select name="tax_mode"><option value="none" <?php selected( $s['tax_mode'], 'none' ); ?>>No sales tax</option><option value="qbo_tax_code" <?php selected( $s['tax_mode'], 'qbo_tax_code' ); ?>>QuickBooks tax code</option><option value="fixed_rate" <?php selected( $s['tax_mode'], 'fixed_rate' ); ?>>Fixed rate (testing only)</option></select>
						Tax code Id <input name="qbo_tax_code_id" value="<?php echo esc_attr( $s['qbo_tax_code_id'] ); ?>" style="width:90px"> Fixed % <input type="number" step="0.001" name="fixed_tax_rate" value="<?php echo esc_attr( (string) $s['fixed_tax_rate'] ); ?>" style="width:90px">
						<select name="qbo_tax_region"><option value="us" <?php selected( $s['qbo_tax_region'] ?? 'us', 'us' ); ?>>US company (TAX/NON line codes)</option><option value="global" <?php selected( $s['qbo_tax_region'] ?? 'us', 'global' ); ?>>Non-US company (tax code per line)</option></select></td></tr>
					<tr><th>Currency</th><td><input name="currency" value="<?php echo esc_attr( $s['currency'] ); ?>" maxlength="3" style="width:70px"></td></tr>
					<tr><th>Deposit-to account Id</th><td><input name="qbo_deposit_account_id" value="<?php echo esc_attr( $s['qbo_deposit_account_id'] ); ?>"> <p class="description">Optional; QuickBooks defaults to Undeposited Funds.</p></td></tr>
					<tr><th>On-site payment method Id</th><td><input name="qbo_onsite_payment_method" value="<?php echo esc_attr( $s['qbo_onsite_payment_method'] ); ?>"></td></tr>
					<tr><th>Email invoices from QuickBooks</th><td><label><input type="checkbox" name="qbo_send_invoice_email" value="1" <?php checked( $s['qbo_send_invoice_email'] ); ?>> Also send payable invoices via QuickBooks' own email</label></td></tr>
				<?php elseif ( 'google' === $tab ) : ?>
					<tr><th>Connection</th><td><?php $this->google_status(); ?></td></tr>
					<tr><th>OAuth client ID</th><td><input class="regular-text" name="google_client_id" value="<?php echo esc_attr( $s['google_client_id'] ); ?>"<?php echo $lock( 'google_client_id' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>></td></tr>
					<tr><th>OAuth client secret</th><td><input type="password" class="regular-text" name="google_client_secret" value="" placeholder="<?php echo $s['google_client_secret'] ? '•••••••• (stored encrypted)' : ''; ?>" autocomplete="new-password"<?php echo $lock( 'google_client_secret' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>></td></tr>
					<tr><th>Redirect URI</th><td><code><?php echo esc_html( Google_Client::redirect_uri() ); ?></code></td></tr>
					<?php $this->calendar_selects( $s ); ?>
					<tr><th>If Google is unreachable</th><td><select name="google_fail_mode"><option value="block" <?php selected( $s['google_fail_mode'], 'block' ); ?>>Refuse new bookings until verified</option><option value="cached" <?php selected( $s['google_fail_mode'], 'cached' ); ?>>Use cached availability if synced within 15 minutes</option></select></td></tr>
				<?php endif; ?>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Calendar pickers.
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	private function calendar_selects( array $s ): void {
		$cals = array();
		if ( Google_Client::is_connected() ) {
			try {
				$cals = ( new Google_Client() )->calendars();
			} catch ( \Throwable $e ) {
				echo '<tr><th>Calendars</th><td><div class="notice notice-error inline"><p>' . esc_html( $e->getMessage() ) . '</p></div></td></tr>';
			}
		}
		if ( ! $cals ) {
			echo '<tr><th>Calendars</th><td>Connect Google to choose calendars.</td></tr>';
			return;
		}
		$opt = static function ( string $selected ) use ( $cals ) {
			$html = '<option value="">—</option>';
			foreach ( $cals as $c ) {
				$html .= '<option value="' . esc_attr( $c['id'] ) . '" ' . selected( $selected, $c['id'], false ) . '>' . esc_html( $c['summary'] ?? $c['id'] ) . '</option>';
			}
			return $html;
		};
		echo '<tr><th>Calendar for bookings</th><td><select name="google_booking_calendar">' . $opt( $s['google_booking_calendar'] ) . '</select><p class="description">Confirmed bookings are written here. Its other events also block availability.</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<tr><th>Calendars to check for conflicts</th><td>';
		foreach ( $cals as $c ) {
			echo '<label style="display:block"><input type="checkbox" name="google_conflict_calendars[]" value="' . esc_attr( $c['id'] ) . '" ' . checked( in_array( $c['id'], (array) $s['google_conflict_calendars'], true ), true, false ) . '> ' . esc_html( $c['summary'] ?? $c['id'] ) . '</label>';
		}
		echo '<p class="description">Busy (opaque) events block website availability. Event details never appear on the public site.</p></td></tr>';
		echo '<tr><th>Bookable Slots calendar</th><td><select name="google_bookable_calendar">' . $opt( $s['google_bookable_calendar'] ) . '</select><p class="description">Optional dedicated calendar: events here define offered hours (set "Offered hours come from" to include it).</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Save settings.
	 *
	 * @return void
	 */
	public function handle_save_settings(): void {
		check_admin_referer( 'qgb_save_settings' );
		$this->require_cap( 'manage_options' );
		$p   = wp_unslash( $_POST );
		$tab = sanitize_key( $p['tab'] ?? 'general' );
		$v   = array();

		if ( 'general' === $tab ) {
			$tz                     = sanitize_text_field( $p['business_timezone'] ?? '' );
			$v['business_timezone'] = in_array( $tz, timezone_identifiers_list(), true ) ? $tz : 'UTC';
			$v['availability_source'] = in_array( $p['availability_source'] ?? '', array( 'hours', 'calendar', 'both' ), true ) ? $p['availability_source'] : 'hours';
			$hours                    = array();
			foreach ( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ) as $d ) {
				$hours[ $d ] = array();
				foreach ( array_filter( array_map( 'trim', explode( ',', (string) ( $p['hours'][ $d ] ?? '' ) ) ) ) as $range ) {
					if ( preg_match( '/^(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})$/', $range, $m ) ) {
						$hours[ $d ][] = array( $m[1], $m[2] );
					}
				}
			}
			$v['business_hours']           = $hours;
			$v['slot_interval_min']        = max( 5, absint( $p['slot_interval_min'] ?? 30 ) );
			$v['min_notice_hours']         = absint( $p['min_notice_hours'] ?? 0 );
			$v['max_days_ahead']           = max( 1, absint( $p['max_days_ahead'] ?? 60 ) );
			$v['notify_admin_email']       = sanitize_email( $p['notify_admin_email'] ?? '' );
			$v['email_from_name']          = sanitize_text_field( $p['email_from_name'] ?? '' );
			$v['booking_page_id']          = absint( $p['booking_page_id'] ?? 0 );
			$v['payment_page_id']          = absint( $p['payment_page_id'] ?? 0 );
			$v['delete_data_on_uninstall'] = ! empty( $p['delete_data_on_uninstall'] );
		} elseif ( 'payments' === $tab ) {
			$v['enabled_payment_options']   = array_values( array_intersect( (array) ( $p['enabled_payment_options'] ?? array() ), array( 'deposit_online', 'deposit_onsite', 'full_online', 'full_onsite' ) ) );
			$v['hold_minutes']              = max( 5, absint( $p['hold_minutes'] ?? 20 ) );
			$v['unpaid_invoice_void_hours'] = max( 1, absint( $p['unpaid_invoice_void_hours'] ?? 24 ) );
			$v['onsite_requires_approval']  = ! empty( $p['onsite_requires_approval'] );
			$v['deposit_tax_mode']          = 'inclusive' === ( $p['deposit_tax_mode'] ?? '' ) ? 'inclusive' : 'exclusive';
			$v['balance_link_ttl_hours']    = max( 1, absint( $p['balance_link_ttl_hours'] ?? 72 ) );
			$v['balance_payment_mode']      = 'strict_api' === ( $p['balance_payment_mode'] ?? '' ) ? 'strict_api' : 'hosted';
		} elseif ( 'quickbooks' === $tab ) {
			foreach ( array( 'qbo_client_id', 'qbo_client_secret', 'qbo_webhook_verifier', 'qbo_tax_code_id', 'qbo_deposit_account_id', 'qbo_onsite_payment_method' ) as $k ) {
				if ( isset( $p[ $k ] ) && ! Settings::is_constant( $k ) ) {
					$v[ $k ] = sanitize_text_field( $p[ $k ] );
				}
			}
			if ( ! Settings::is_constant( 'qbo_environment' ) ) {
				$v['qbo_environment'] = 'production' === ( $p['qbo_environment'] ?? '' ) ? 'production' : 'sandbox';
			}
			$v['tax_mode']               = in_array( $p['tax_mode'] ?? '', array( 'none', 'qbo_tax_code', 'fixed_rate' ), true ) ? $p['tax_mode'] : 'none';
			$v['fixed_tax_rate']         = max( 0, (float) ( $p['fixed_tax_rate'] ?? 0 ) );
			$v['qbo_tax_region']         = 'global' === ( $p['qbo_tax_region'] ?? '' ) ? 'global' : 'us';
			$v['currency']               = strtoupper( substr( sanitize_key( $p['currency'] ?? 'USD' ), 0, 3 ) ) ?: 'USD';
			$v['qbo_send_invoice_email'] = ! empty( $p['qbo_send_invoice_email'] );
			delete_transient( 'qgb_tax_rate_' . md5( (string) ( $p['qbo_tax_code_id'] ?? '' ) ) );
		} elseif ( 'google' === $tab ) {
			foreach ( array( 'google_client_id', 'google_client_secret' ) as $k ) {
				if ( isset( $p[ $k ] ) && ! Settings::is_constant( $k ) ) {
					$v[ $k ] = sanitize_text_field( $p[ $k ] );
				}
			}
			if ( isset( $p['google_booking_calendar'] ) ) {
				$v['google_booking_calendar']   = sanitize_text_field( $p['google_booking_calendar'] );
				$v['google_conflict_calendars'] = array_map( 'sanitize_text_field', (array) ( $p['google_conflict_calendars'] ?? array() ) );
				$v['google_bookable_calendar']  = sanitize_text_field( $p['google_bookable_calendar'] ?? '' );
				if ( $v['google_bookable_calendar'] && ( $v['google_bookable_calendar'] === $v['google_booking_calendar'] || in_array( $v['google_bookable_calendar'], $v['google_conflict_calendars'], true ) ) ) {
					$this->back( admin_url( 'admin.php?page=qgb-settings&tab=google' ), 'error:The Bookable Slots calendar must be a dedicated calendar, not the booking or a conflict calendar.' );
				}
			}
			$v['google_fail_mode'] = 'cached' === ( $p['google_fail_mode'] ?? '' ) ? 'cached' : 'block';
		}

		Settings::update( $v );
		Logger::info( 'booking', 'Settings updated (' . $tab . ')' );
		if ( 'google' === $tab && Google_Client::is_connected() ) {
			Jobs::enqueue( 'gcal_reconcile', array( 'full' => true ), 'gcal_reconcile_manual' );
			Jobs::enqueue( 'gcal_renew_channels', array(), 'gcal_renew_manual' );
		}
		$this->back( admin_url( 'admin.php?page=qgb-settings&tab=' . $tab ), 'saved' );
	}

	/**
	 * QBO status widget.
	 *
	 * @return void
	 */
	private function qbo_status(): void {
		if ( Qbo_Client::is_connected() ) {
			echo '<span class="qgb-pill qgb-ok">Connected</span> ' . esc_html( ( Qbo_Client::is_sandbox() ? 'Sandbox' : 'Production' ) . ' · realm ' . ( new Qbo_Client() )->realm_id() ) . ' ';
			$this->post_button( 'disconnect_qbo', 'Disconnect' );
		} elseif ( Settings::get( 'qbo_client_id' ) && Settings::get( 'qbo_client_secret' ) ) {
			$this->post_button( 'connect_qbo', 'Connect to QuickBooks', 'button button-primary' );
		} else {
			echo 'Enter the Client ID and secret from your Intuit developer app, save, then connect.';
		}
	}

	/**
	 * Google status widget.
	 *
	 * @return void
	 */
	private function google_status(): void {
		if ( Google_Client::is_connected() ) {
			echo '<span class="qgb-pill qgb-ok">Connected</span> ';
			$this->post_button( 'disconnect_google', 'Disconnect' );
		} elseif ( Settings::get( 'google_client_id' ) && Settings::get( 'google_client_secret' ) ) {
			$this->post_button( 'connect_google', 'Connect Google Calendar', 'button button-primary' );
		} else {
			echo 'Enter an OAuth client (Web application) ID and secret, save, then connect.';
		}
	}

	/**
	 * Connect QBO.
	 *
	 * @return void
	 */
	public function handle_connect_qbo(): void {
		check_admin_referer( 'qgb_connect_qbo' );
		$this->require_cap( 'manage_options' );
		wp_redirect( Qbo_Client::authorize_url( Oauth_State::create( 'qbo' ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Disconnect QBO.
	 *
	 * @return void
	 */
	public function handle_disconnect_qbo(): void {
		check_admin_referer( 'qgb_disconnect_qbo' );
		$this->require_cap( 'manage_options' );
		Qbo_Client::disconnect();
		Logger::info( 'qbo', 'QuickBooks disconnected' );
		$this->back( admin_url( 'admin.php?page=qgb-settings&tab=quickbooks' ), 'saved' );
	}

	/**
	 * Connect Google.
	 *
	 * @return void
	 */
	public function handle_connect_google(): void {
		check_admin_referer( 'qgb_connect_google' );
		$this->require_cap( 'manage_options' );
		wp_redirect( Google_Client::authorize_url( Oauth_State::create( 'google' ) ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Disconnect Google.
	 *
	 * @return void
	 */
	public function handle_disconnect_google(): void {
		check_admin_referer( 'qgb_disconnect_google' );
		$this->require_cap( 'manage_options' );
		Google_Client::disconnect();
		Logger::info( 'google', 'Google Calendar disconnected' );
		$this->back( admin_url( 'admin.php?page=qgb-settings&tab=google' ), 'saved' );
	}

	/* ---------------------------------------------------------------- Health */

	/**
	 * Health page.
	 *
	 * @return void
	 */
	public function page_health(): void {
		global $wpdb;
		$this->notice();
		$counts = Jobs::counts();
		$failed = $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'jobs' ) . " WHERE status IN ('dead') OR (status = 'queued' AND attempts > 0) ORDER BY updated_at DESC LIMIT 50", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$errors = $wpdb->get_results( 'SELECT * FROM ' . Schema::table( 'audit_log' ) . " WHERE level IN ('error','warning') ORDER BY id DESC LIMIT 40", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$chans  = $wpdb->get_results( 'SELECT calendar_id, expires_at FROM ' . Schema::table( 'gcal_channels' ) . ' WHERE stopped_at IS NULL', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$link   = get_option( 'qgb_qbo_invoice_link_status', array() );
		$tick   = get_option( 'qgb_last_tick' );
		$checks = array(
			array( Qbo_Client::is_connected(), 'QuickBooks connected', Qbo_Client::is_connected() ? ( Qbo_Client::is_sandbox() ? 'Sandbox' : 'Production' ) : 'Not connected — online payments cannot be verified.' ),
			array( '' !== (string) Settings::get( 'qbo_webhook_verifier' ), 'QuickBooks webhook verifier set', 'Last webhook: ' . ( get_option( 'qgb_qbo_last_webhook' ) ?: 'never' ) . ' UTC' ),
			array( (bool) get_option( 'qgb_qbo_last_reconcile' ), 'QuickBooks reconciliation (CDC)', 'Last run: ' . ( get_option( 'qgb_qbo_last_reconcile' ) ?: 'never' ) . ' UTC' ),
			array( ! empty( $link['ok'] ), 'QuickBooks hosted checkout link available', $link ? ( $link['ok'] ? 'Last checked ' . $link['checked_at'] : 'QuickBooks returned no InvoiceLink (' . $link['checked_at'] . '). QuickBooks Payments must be active with online card payments enabled.' ) : 'Not yet tested — run the capability test below.' ),
			array( Google_Client::is_connected(), 'Google Calendar connected', Google_Client::is_connected() ? count( Calendar_Sync::calendars() ) . ' calendar(s) synced' : 'Not connected — Google busy times are ignored.' ),
			array( (bool) $chans, 'Google push channels', $chans ? count( $chans ) . ' active' : ( get_option( 'qgb_gcal_push_unavailable' ) ?: 'None active (periodic sync still runs every 15 min).' ) ),
			array( $tick && strtotime( $tick . ' UTC' ) > time() - 600, 'Background jobs running', 'Last tick: ' . ( $tick ?: 'never' ) . ' UTC. Use a real system cron for reliability.' ),
			array( empty( $counts['dead'] ), 'No permanently failed jobs', sprintf( 'queued %d · running %d · done %d · failed %d', $counts['queued'] ?? 0, $counts['running'] ?? 0, $counts['done'] ?? 0, $counts['dead'] ?? 0 ) ),
			array( defined( 'QGB_ENCRYPTION_KEY' ), 'Dedicated encryption key', defined( 'QGB_ENCRYPTION_KEY' ) ? 'QGB_ENCRYPTION_KEY defined' : 'Using WordPress salts. Define QGB_ENCRYPTION_KEY in wp-config.php.' ),
		);
		?>
		<div class="wrap qgb-admin">
			<h1>Integration Health</h1>
			<table class="widefat striped">
				<?php foreach ( $checks as $c ) : ?>
					<tr><td style="width:30px"><?php echo $c[0] ? '<span class="dashicons dashicons-yes-alt qgb-okc"></span>' : '<span class="dashicons dashicons-warning qgb-warnc"></span>'; ?></td><td><strong><?php echo esc_html( $c[1] ); ?></strong></td><td><?php echo esc_html( $c[2] ); ?></td></tr>
				<?php endforeach; ?>
			</table>
			<p>
				<?php
				$this->post_button( 'run_jobs', 'Run queued jobs now' );
				$this->post_button( 'qbo_reconcile_now', 'Reconcile QuickBooks now' );
				$this->post_button( 'gcal_sync_now', 'Full Google re-sync now' );
				if ( Qbo_Client::is_connected() && Qbo_Client::is_sandbox() && current_user_can( 'manage_options' ) ) {
					$this->post_button( 'capability_test', 'Run QuickBooks sandbox capability test' );
				}
				?>
			</p>
			<h2>Google calendars</h2>
			<table class="widefat"><thead><tr><th>Calendar</th><th>Role</th><th>Last sync (UTC)</th><th>Last full sync</th><th>Error</th></tr></thead>
				<?php foreach ( Calendar_Sync::calendars() as $cal => $role ) : ?>
					<?php $st = Calendar_Sync::state( sha1( $cal ) ); ?>
					<tr><td><?php echo esc_html( $cal ); ?></td><td><?php echo esc_html( $role ); ?></td><td><?php echo esc_html( $st['last_sync'] ?? 'never' ); ?></td><td><?php echo esc_html( $st['last_full'] ?? '—' ); ?></td><td><?php echo esc_html( $st['error'] ?? '' ); ?></td></tr>
				<?php endforeach; ?>
			</table>
			<h2>Jobs needing attention</h2>
			<table class="widefat striped"><thead><tr><th>Job</th><th>Status</th><th>Attempts</th><th>Next run (UTC)</th><th>Error</th><th></th></tr></thead>
				<?php foreach ( $failed as $j ) : ?>
					<tr><td><?php echo esc_html( $j['type'] . ' #' . $j['id'] ); ?></td><td><?php echo esc_html( $j['status'] ); ?></td><td><?php echo esc_html( $j['attempts'] . '/' . $j['max_attempts'] ); ?></td><td><?php echo esc_html( $j['run_after'] ); ?></td><td><?php echo esc_html( (string) $j['last_error'] ); ?></td>
						<td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'qgb_retry_job' ); ?><input type="hidden" name="action" value="qgb_retry_job"><input type="hidden" name="id" value="<?php echo esc_attr( $j['id'] ); ?>"><button class="button">Retry</button></form></td></tr>
				<?php endforeach; ?>
			</table>
			<h2>Recent errors &amp; warnings</h2>
			<table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>Level</th><th>Channel</th><th>Booking</th><th>Message</th></tr></thead>
				<?php foreach ( $errors as $e ) : ?>
					<tr><td><?php echo esc_html( $e['created_at'] ); ?></td><td><?php echo esc_html( $e['level'] ); ?></td><td><?php echo esc_html( $e['channel'] ); ?></td><td><?php echo $e['booking_id'] ? '<a href="' . esc_url( admin_url( 'admin.php?page=qgb-bookings&booking=' . $e['booking_id'] ) ) . '">#' . esc_html( $e['booking_id'] ) . '</a>' : ''; ?></td><td><?php echo esc_html( $e['message'] ); ?></td></tr>
				<?php endforeach; ?>
			</table>
		</div>
		<?php
	}

	/**
	 * Retry job.
	 *
	 * @return void
	 */
	public function handle_retry_job(): void {
		check_admin_referer( 'qgb_retry_job' );
		$this->require_cap( Plugin::CAP );
		Jobs::retry( absint( $_POST['id'] ?? 0 ) );
		Jobs::run( 5, 15 );
		$this->back( admin_url( 'admin.php?page=qgb-health' ), 'done' );
	}

	/**
	 * Run jobs.
	 *
	 * @return void
	 */
	public function handle_run_jobs(): void {
		check_admin_referer( 'qgb_run_jobs' );
		$this->require_cap( Plugin::CAP );
		Plugin::tick();
		$this->back( admin_url( 'admin.php?page=qgb-health' ), 'done' );
	}

	/**
	 * Reconcile QBO now.
	 *
	 * @return void
	 */
	public function handle_qbo_reconcile_now(): void {
		check_admin_referer( 'qgb_qbo_reconcile_now' );
		$this->require_cap( Plugin::CAP );
		try {
			Plugin::reconcile_qbo();
			$notice = 'done';
		} catch ( \Throwable $e ) {
			$notice = 'error:' . $e->getMessage();
		}
		$this->back( admin_url( 'admin.php?page=qgb-health' ), $notice );
	}

	/**
	 * Full Google sync now.
	 *
	 * @return void
	 */
	public function handle_gcal_sync_now(): void {
		check_admin_referer( 'qgb_gcal_sync_now' );
		$this->require_cap( Plugin::CAP );
		( new Calendar_Sync() )->sync_all( true );
		( new Calendar_Sync() )->renew_channels();
		$this->back( admin_url( 'admin.php?page=qgb-health' ), 'done' );
	}

	/**
	 * Sandbox-only capability test: creates a $1 invoice, checks InvoiceLink, voids it.
	 *
	 * @return void
	 */
	public function handle_capability_test(): void {
		check_admin_referer( 'qgb_capability_test' );
		$this->require_cap( 'manage_options' );
		if ( ! Qbo_Client::is_sandbox() ) {
			wp_die( 'The capability test only runs against a QuickBooks sandbox company.' );
		}
		$client  = new Qbo_Client();
		$results = array();
		try {
			$item     = $client->query( "select * from Item where Type = 'Service' maxresults 1" )['Item'][0] ?? null;
			$customer = $client->query( 'select * from Customer maxresults 1' )['Customer'][0] ?? null;
			if ( ! $item || ! $customer ) {
				throw new Api_Exception( 'Sandbox needs at least one service item and one customer.' );
			}
			$inv       = $client->post(
				'invoice',
				array(
					'CustomerRef'                  => array( 'value' => $customer['Id'] ),
					'BillEmail'                    => array( 'Address' => (string) Settings::get( 'notify_admin_email' ) ),
					'AllowOnlineCreditCardPayment' => true,
					'AllowOnlineACHPayment'        => true,
					'PrivateNote'                  => 'Booking Sync capability test — safe to delete',
					'Line'                         => array(
						array(
							'DetailType'          => 'SalesItemLineDetail',
							'Amount'              => 1.00,
							'SalesItemLineDetail' => array( 'ItemRef' => array( 'value' => $item['Id'] ), 'Qty' => 1, 'UnitPrice' => 1.00 ),
						),
					),
				),
				Crypto::uuid()
			)['Invoice'];
			$results[] = 'Create invoice: OK (#' . $inv['Id'] . ')';
			$fetched   = $client->get( 'invoice/' . $inv['Id'], array( 'include' => 'invoiceLink' ) )['Invoice'];
			$ok        = ! empty( $fetched['InvoiceLink'] );
			update_option( 'qgb_qbo_invoice_link_status', array( 'ok' => $ok, 'checked_at' => Clock::mysql() ), false );
			$results[] = 'InvoiceLink: ' . ( $ok ? 'available' : 'NOT returned (enable QuickBooks Payments / online card payments)' );
			try {
				$client->post( 'invoice/' . $inv['Id'] . '/send', array(), null, array( 'sendTo' => (string) Settings::get( 'notify_admin_email' ) ) );
				$results[] = 'Send invoice email: OK';
			} catch ( \Throwable $e ) {
				$results[] = 'Send invoice email: failed (' . $e->getMessage() . ')';
			}
			$client->post( 'invoice', array( 'Id' => $fetched['Id'], 'SyncToken' => $fetched['SyncToken'] ), null, array( 'operation' => 'void' ) );
			$results[] = 'Void invoice: OK';
			$notice    = 'info:' . implode( ' | ', $results );
		} catch ( \Throwable $e ) {
			$notice = 'error:' . implode( ' | ', $results ) . ' ' . $e->getMessage();
		}
		Logger::info( 'qbo', 'Capability test: ' . $notice );
		$this->back( admin_url( 'admin.php?page=qgb-health' ), $notice );
	}

	/* ---------------------------------------------------------------- Helpers */

	/**
	 * Post button.
	 *
	 * @param string $action Action suffix.
	 * @param string $label  Label.
	 * @param string $class  Class.
	 * @return void
	 */
	private function post_button( string $action, string $label, string $class = 'button' ): void {
		echo '<form class="qgb-inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'qgb_' . $action );
		echo '<input type="hidden" name="action" value="qgb_' . esc_attr( $action ) . '"><button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * Capability guard.
	 *
	 * @param string $cap Capability.
	 * @return void
	 */
	private function require_cap( string $cap ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
	}

	/**
	 * Redirect back with notice.
	 *
	 * @param string $url    URL.
	 * @param string $notice Notice.
	 * @return void
	 */
	private function back( string $url, string $notice ): void {
		set_transient( 'qgb_notice_' . get_current_user_id(), $notice, 60 );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Show pending notice.
	 *
	 * @return void
	 */
	private function notice(): void {
		$key    = 'qgb_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$qs = isset( $_GET['qgb_notice'] ) ? sanitize_key( $_GET['qgb_notice'] ) : '';
		$map = array(
			'qbo_connected'    => 'QuickBooks connected.',
			'google_connected' => 'Google Calendar connected. Now choose calendars below.',
			'oauth_state'      => 'error:Authorization expired or was not started from this site. Please try again.',
			'oauth_failed'     => 'error:Authorization failed. See Integration Health for details.',
		);
		if ( isset( $map[ $qs ] ) ) {
			$notice = $map[ $qs ];
		}
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );
		$labels = array(
			'saved'  => 'Saved.',
			'done'   => 'Done.',
			'synced' => 'Price synced from QuickBooks.',
		);
		if ( 0 === strpos( $notice, 'error:' ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( substr( $notice, 6 ) ) . '</p></div>';
		} elseif ( 0 === strpos( $notice, 'info:' ) ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( substr( $notice, 5 ) ) . '</p></div>';
		} else {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $labels[ $notice ] ?? $notice ) . '</p></div>';
		}
	}
}
