<?php
/**
 * Scheduled scans.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;

defined( 'ABSPATH' ) || exit;

/**
 * Starts scans at chosen times and sends the optional email. Scheduled scans only read: they never repair anything.
 *
 * There is at most one planned event. Each run plans the next one before it does anything else.
 */
final class Schedule {

	const HOOK = 'cobif_scheduled_scan';

	/**
	 * Remembers why a scheduled scan could not start, or why its email was not sent.
	 */
	const NOTE = 'cobif_schedule_note';

	const FREQUENCIES = array( 'off', 'daily', 'weekly', 'monthly', 'custom' );
	const TYPES       = array( 'full', 'incremental', 'broken' );

	/**
	 * Registers hooks.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'add_option_' . Settings::OPTION, array( self::class, 'settings_added' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'settings_changed' ), 10, 2 );
	}

	/**
	 * Handles the first save of the settings.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value New value.
	 */
	public static function settings_added( $name, $value ): void {
		self::settings_changed( array(), $value );
	}

	/**
	 * Plans again when the times change.
	 *
	 * @param mixed $before Old value.
	 * @param mixed $after  New value.
	 */
	public static function settings_changed( $before, $after ): void {
		$times = static function ( $value ) {
			return array_intersect_key( array_merge( Settings::defaults(), is_array( $value ) ? $value : array() ), array_flip( array( 'schedule', 'schedule_days', 'schedule_hour' ) ) );
		};
		if ( $times( $before ) !== $times( $after ) ) {
			wp_unschedule_hook( self::HOOK );
			delete_option( self::NOTE );
		}
		self::sync();
		Protection::rebuild();
	}

	/**
	 * Makes sure that the next scan is planned when it should be, and not otherwise.
	 */
	public static function sync(): void {
		$is_on = 'off' !== Settings::get( 'schedule' );
		$next  = wp_next_scheduled( self::HOOK );
		if ( $is_on && ! $next ) {
			self::plan( self::next( time(), false ) );
		} elseif ( ! $is_on && $next ) {
			wp_unschedule_hook( self::HOOK );
		}
	}

	/**
	 * Works out the next time, in the site's own time zone.
	 *
	 * @param int  $now     Current time.
	 * @param bool $has_run Whether a scan is running at this moment, which matters for "every few days".
	 * @return int Unix time.
	 */
	public static function next( int $now, bool $has_run ): int {
		$often = Settings::get( 'schedule' );
		$hour  = (int) Settings::get( 'schedule_hour' );
		$time  = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
		$day   = $time->setTime( $hour, 0 );
		if ( 'weekly' === $often ) {
			$day = $time->modify( 'monday this week' )->setTime( $hour, 0 );
		} elseif ( 'monthly' === $often ) {
			$day = $time->modify( 'first day of this month' )->setTime( $hour, 0 );
		} elseif ( 'custom' === $often && $has_run ) {
			return $time->modify( '+' . (int) Settings::get( 'schedule_days' ) . ' days' )->setTime( $hour, 0 )->getTimestamp();
		}
		if ( $day->getTimestamp() <= $now ) {
			$step = array(
				'weekly'  => '+7 days',
				'monthly' => 'first day of next month',
			)[ $often ] ?? '+1 day';
			$day  = $day->modify( $step )->setTime( $hour, 0 );
		}
		return $day->getTimestamp();
	}

	/**
	 * Runs at the planned time.
	 */
	public static function run(): void {
		$now = time();
		wp_unschedule_hook( self::HOOK );
		if ( 'off' === Settings::get( 'schedule' ) ) {
			return;
		}
		$next = self::next( $now, true );
		self::plan( $next );

		Database::maybe_upgrade();
		$scan = Scans::active();
		if ( $scan && 'failed' === $scan['status'] && 'schedule' === ( $scan['config']['origin'] ?? '' ) && Runner::resume( $scan['id'] ) ) {
			return; // The last scheduled scan stopped with an error. Going on is quicker than starting again.
		}
		if ( $scan || Batches::running() ) {
			// Someone is working. Try again in an hour, until the next planned time.
			self::note( 'busy' );
			if ( $now + HOUR_IN_SECONDS < $next ) {
				wp_unschedule_hook( self::HOOK );
				self::plan( $now + HOUR_IN_SECONDS );
			}
			return;
		}
		$started = Runner::start( Settings::get( 'schedule_type' ), array(), 'schedule' );
		if ( is_wp_error( $started ) ) {
			self::note( 'error' );
		} else {
			delete_option( self::NOTE );
		}
	}

	/**
	 * Sends the email when a scheduled scan has finished, or stopped with an error.
	 *
	 * @param int $id Scan ID.
	 */
	public static function scan_ended( int $id ): void {
		$scan = Scans::get( $id );
		if ( ! $scan || 'schedule' !== ( $scan['config']['origin'] ?? '' ) || ! in_array( $scan['status'], array( 'completed', 'failed' ), true ) || ! Settings::get( 'email' ) ) {
			return;
		}
		try {
			$is_sent = Scan_Email::send( $scan );
		} catch ( \Throwable $error ) {
			$is_sent = false; // An email plugin failed. The results are safe.
		}
		if ( ! $is_sent ) {
			self::note( 'email' );
		}
	}

	/**
	 * Explains the last problem with a scheduled scan.
	 *
	 * @return string Empty when there was none.
	 */
	public static function problem(): string {
		$note = get_option( self::NOTE );
		if ( ! is_array( $note ) || ! isset( $note['time'], $note['code'] ) || 'off' === Settings::get( 'schedule' ) ) {
			return '';
		}
		$texts = array(
			/* translators: %s: date and time. */
			'busy'  => __( 'The scheduled scan on %s could not start, because another scan or repair is not finished. It is tried again every hour.', 'broken-image-fixer' ),
			/* translators: %s: date and time. */
			'error' => __( 'The scheduled scan on %s could not start.', 'broken-image-fixer' ),
			/* translators: %s: date and time. */
			'email' => __( 'The email about the scheduled scan on %s could not be sent. Check that WordPress can send email from this server.', 'broken-image-fixer' ),
		);
		return isset( $texts[ $note['code'] ] ) ? sprintf( $texts[ $note['code'] ], Admin\Admin::date( gmdate( 'Y-m-d H:i:s', (int) $note['time'] ) ) ) : '';
	}

	/**
	 * Plans one event.
	 *
	 * @param int $time Unix time.
	 */
	private static function plan( int $time ): void {
		wp_schedule_single_event( $time, self::HOOK );
	}

	/**
	 * Remembers a problem, to show it in the dashboard.
	 *
	 * @param string $code Reason code.
	 */
	private static function note( string $code ): void {
		update_option(
			self::NOTE,
			array(
				'code' => $code,
				'time' => time(),
			),
			false
		);
	}
}
