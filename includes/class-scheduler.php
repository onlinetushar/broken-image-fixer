<?php
/**
 * Background processing.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Continues scans through WordPress scheduled tasks when no browser tab is open.
 */
final class Scheduler {

	const HOOK     = 'cobif_run_batch';
	const INTERVAL = 'cobif_minute';

	/**
	 * Registers hooks.
	 */
	public static function register(): void {
		// phpcs:ignore WordPress.WP.CronInterval -- Used only while a scan is active, for short batches.
		add_filter( 'cron_schedules', array( self::class, 'add_interval' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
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
		if ( 'idle' === Runner::run( 3 * (float) Settings::get( 'batch_seconds' ) ) ) {
			self::stop_background();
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
	 * Restores the event for a running scan, for example after the plugin was turned off and on.
	 */
	public static function repair(): void {
		$scan = Scans::active();
		if ( $scan && in_array( $scan['status'], array( 'running', 'cancelling' ), true ) ) {
			self::start_background();
		}
	}
}
