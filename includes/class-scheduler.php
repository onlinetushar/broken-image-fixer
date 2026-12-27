<?php
/**
 * Background processing.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Continues scans and approved repairs through WordPress scheduled tasks when no browser tab is open.
 */
final class Scheduler {

	const HOOK     = 'cobif_run_batch';
	const CLEANUP  = 'cobif_cleanup';
	const INTERVAL = 'cobif_minute';
	const TEST     = 'cobif_test_tasks';

	/**
	 * Registers hooks.
	 */
	public static function register(): void {
		// phpcs:ignore WordPress.WP.CronInterval -- Used only while a scan is active, for short batches.
		add_filter( 'cron_schedules', array( self::class, 'add_interval' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::CLEANUP, array( Cleanup::class, 'run' ) );
		add_action( self::TEST, array( self::class, 'finish_test' ) );
	}

	/**
	 * Asks WordPress to run one small task, to see whether scheduled tasks work.
	 */
	public static function start_test(): void {
		wp_unschedule_hook( self::TEST );
		update_option( self::TEST, array( 'asked' => time() ), false );
		wp_schedule_single_event( time(), self::TEST );
	}

	/**
	 * The task itself. Notes that it ran.
	 */
	public static function finish_test(): void {
		$test = get_option( self::TEST );
		if ( is_array( $test ) && isset( $test['asked'] ) ) {
			update_option( self::TEST, array( 'done' => time() ) + $test, false );
		}
	}

	/**
	 * Adds the one-minute interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function add_interval( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => 'Broken Image Fixer',
		);
		return $schedules;
	}

	/**
	 * Schedules background work. A repeating event survives a crashed request.
	 */
	public static function start_background(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Stops background work.
	 */
	public static function stop_background(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Runs one background turn. No visitor waits for it, so it may take longer than a browser batch.
	 */
	public static function run(): void {
		$seconds = 3 * (float) Settings::get( 'batch_seconds' );
		if ( 'idle' !== Runner::run( $seconds ) ) {
			return;
		}
		$batch = Batches::running();
		if ( $batch ) {
			Repair_Runner::run( $batch['id'], $seconds );
		} else {
			self::stop_background();
		}
	}

	/**
	 * Schedules daily cleanup. Needed only once the plugin has been used.
	 */
	public static function start_cleanup(): void {
		if ( ! wp_next_scheduled( self::CLEANUP ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CLEANUP );
		}
	}

	/**
	 * Explains why background work may not run.
	 *
	 * @return string disabled, late or empty when nothing is wrong.
	 */
	public static function problem(): string {
		$next = wp_next_scheduled( self::HOOK );
		if ( $next && $next < time() - 5 * MINUTE_IN_SECONDS ) {
			return 'late';
		}
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled' : '';
	}

	/**
	 * Restores the event for a running scan or repair, for example after the plugin was turned off and on.
	 */
	public static function repair(): void {
		$scan = Scans::active();
		if ( Batches::running() || ( $scan && in_array( $scan['status'], array( 'running', 'cancelling' ), true ) ) ) {
			self::start_background();
		}
	}
}
