<?php
/**
 * Durable, DB-backed background jobs with retries, exponential backoff and coalescing.
 *
 * Jobs are driven by WP-Cron every minute (point a real system cron at wp-cron.php or run
 * `wp qgb jobs run` in production). A unique_key coalesces duplicate work: re-enqueueing a
 * key that is queued is a no-op; re-enqueueing one that is running/done re-queues it, and a
 * running job's completion only marks it done if nobody re-queued it meanwhile.
 *
 * @package QboGcalBooking
 */

namespace QboGcalBooking;

defined( 'ABSPATH' ) || exit;

class Jobs {
	public const CRON_HOOK = 'qgb_run_jobs';
	private const LEASE    = 300;

	/**
	 * Handlers: type => callable(array $payload): void.
	 *
	 * @var array<string,callable>
	 */
	private static array $handlers = array();

	/**
	 * Register a handler.
	 *
	 * @param string   $type     Type.
	 * @param callable $callback Callback.
	 * @return void
	 */
	public static function register( string $type, callable $callback ): void {
		self::$handlers[ $type ] = $callback;
	}

	/**
	 * Enqueue a job.
	 *
	 * @param string      $type         Type.
	 * @param array       $payload      Payload.
	 * @param string|null $unique_key   Coalescing key.
	 * @param int         $delay        Delay seconds.
	 * @param int         $max_attempts Max attempts.
	 * @return void
	 */
	public static function enqueue( string $type, array $payload = array(), ?string $unique_key = null, int $delay = 0, int $max_attempts = 8 ): void {
		global $wpdb;
		$table     = Schema::table( 'jobs' );
		$now       = Clock::mysql();
		$run_after = Clock::to_mysql( Clock::now()->modify( '+' . max( 0, $delay ) . ' seconds' ) );

		if ( null !== $unique_key ) {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM $table WHERE unique_key = %s", $unique_key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $existing ) {
				if ( 'queued' === $existing['status'] ) {
					return;
				}
				$wpdb->update(
					$table,
					array(
						'status'       => 'queued',
						'payload'      => wp_json_encode( $payload ),
						'attempts'     => 0,
						'max_attempts' => $max_attempts,
						'run_after'    => $run_after,
						'locked_until' => null,
						'last_error'   => null,
						'updated_at'   => $now,
					),
					array( 'id' => $existing['id'] )
				);
				return;
			}
		}

		$row = array(
			'type'         => $type,
			'unique_key'   => $unique_key,
			'payload'      => wp_json_encode( $payload ),
			'status'       => 'queued',
			'attempts'     => 0,
			'max_attempts' => $max_attempts,
			'run_after'    => $run_after,
			'created_at'   => $now,
			'updated_at'   => $now,
		);
		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $table, $row );
		$wpdb->suppress_errors( $suppress );
		if ( false === $inserted && null !== $unique_key ) {
			// Lost a race with another enqueue of the same key: that job will do the work.
			return;
		}
	}

	/**
	 * Run due jobs.
	 *
	 * @param int $limit       Max jobs.
	 * @param int $time_budget Seconds.
	 * @return int Jobs processed.
	 */
	public static function run( int $limit = 25, int $time_budget = 40 ): int {
		global $wpdb;
		$table   = Schema::table( 'jobs' );
		$started = time();
		$count   = 0;

		while ( $count < $limit && ( time() - $started ) < $time_budget ) {
			$now = Clock::mysql();
			$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE (status = 'queued' AND run_after <= %s) OR (status = 'running' AND locked_until < %s) ORDER BY run_after, id LIMIT 1", $now, $now ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $job ) {
				break;
			}
			$lease   = Clock::to_mysql( Clock::now()->modify( '+' . self::LEASE . ' seconds' ) );
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'running', locked_until = %s, attempts = attempts + 1, updated_at = %s WHERE id = %d AND status = %s AND updated_at = %s", $lease, $now, $job['id'], $job['status'], $job['updated_at'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 1 !== (int) $claimed ) {
				continue;
			}
			++$count;
			self::execute( $job );
		}
		return $count;
	}

	/**
	 * Execute one claimed job.
	 *
	 * @param array $job Job row.
	 * @return void
	 */
	private static function execute( array $job ): void {
		global $wpdb;
		$table    = Schema::table( 'jobs' );
		$attempts = (int) $job['attempts'] + 1;
		$handler  = self::$handlers[ $job['type'] ] ?? null;

		try {
			if ( ! $handler ) {
				throw new \RuntimeException( 'No handler for job type ' . $job['type'] );
			}
			$payload = json_decode( (string) $job['payload'], true );
			call_user_func( $handler, is_array( $payload ) ? $payload : array() );
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'done', locked_until = NULL, last_error = NULL, updated_at = %s WHERE id = %d AND status = 'running'", Clock::mysql(), $job['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} catch ( \Throwable $e ) {
			$retryable = ! ( $e instanceof Api_Exception ) || $e->retryable || 401 === $e->status;
			$dead      = ! $retryable || $attempts >= (int) $job['max_attempts'];
			$delay     = min( 3600, 30 * ( 2 ** min( 10, $attempts - 1 ) ) );
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE $table SET status = %s, run_after = %s, locked_until = NULL, last_error = %s, updated_at = %s WHERE id = %d AND status = 'running'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$dead ? 'dead' : 'queued',
					Clock::to_mysql( Clock::now()->modify( '+' . $delay . ' seconds' ) ),
					substr( $e->getMessage(), 0, 2000 ),
					Clock::mysql(),
					$job['id']
				)
			);
			Logger::log( $dead ? 'error' : 'warning', 'jobs', sprintf( 'Job %s #%d %s: %s', $job['type'], $job['id'], $dead ? 'failed permanently' : 'will retry', $e->getMessage() ) );
		}
	}

	/**
	 * Retry a dead job (admin action).
	 *
	 * @param int $id Job.
	 * @return void
	 */
	public static function retry( int $id ): void {
		global $wpdb;
		$wpdb->update(
			Schema::table( 'jobs' ),
			array(
				'status'     => 'queued',
				'attempts'   => 0,
				'run_after'  => Clock::mysql(),
				'updated_at' => Clock::mysql(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Counts by status.
	 *
	 * @return array<string,int>
	 */
	public static function counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT status, COUNT(*) c FROM ' . Schema::table( 'jobs' ) . ' GROUP BY status', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( $rows ?: array() as $r ) {
			$out[ $r['status'] ] = (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Purge old completed jobs.
	 *
	 * @return void
	 */
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'jobs' ) . " WHERE status = 'done' AND updated_at < %s", Clock::to_mysql( Clock::now()->modify( '-14 days' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
