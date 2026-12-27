<?php
/**
 * Scan runner.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Repairs\Rechecker;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Schedule;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Moves a scan forward in short, repeatable batches.
 *
 * Phases: content, media, site (theme and widgets), files, link (match missing files to
 * attachments), clean (forget deleted content), recheck (look again at stored images),
 * external (ask other websites, when allowed), totals. Progress is saved after every batch.
 * A batch repeated after a crash updates the same rows.
 */
final class Runner {

	/**
	 * Group sizes for the finishing phases.
	 */
	const GROUPS = array(
		'link'    => 500,
		'clean'   => 2000,
		'totals'  => 1000,
		'recheck' => 200,
	);

	/**
	 * Phases that read items one by one. One damaged item can be skipped.
	 */
	const READERS = array( 'content', 'media', 'site', 'files', 'recheck' );

	/**
	 * Failed tries on one item before it is skipped.
	 */
	const TRIES = 4;

	/**
	 * Skips in a row that mean the problem is not one item.
	 */
	const MAX_SKIPS_IN_ROW = 10;

	/**
	 * Starts a scan.
	 *
	 * @param string $type   Scan type.
	 * @param array  $custom Choices for a custom scan.
	 * @param string $origin What started it: schedule, cli, or empty for a person.
	 * @return array|\WP_Error Scan.
	 */
	public static function start( string $type, array $custom = array(), string $origin = '' ) {
		Database::maybe_upgrade();
		$config = Scan_Options::build( $type, $custom );
		if ( is_wp_error( $config ) ) {
			return $config;
		}
		if ( Scans::active() ) {
			return self::already_active();
		}
		if ( Batches::running() ) {
			return new \WP_Error( 'cobif_repair_active', __( 'A repair is in progress. Wait for it to finish, or pause it under Fix History.', 'broken-image-fixer' ), array( 'status' => 409 ) );
		}

		$base   = in_array( $type, array( 'full', 'incremental' ), true ) ? Scan_Options::coverage( $config ) : null;
		$totals = array();
		if ( array_intersect( Fields::POST_SOURCES, $config['sources'] ) ) {
			$totals['content'] = Content_Source::count( $config );
		}
		if ( in_array( 'media', $config['sources'], true ) ) {
			$totals['media'] = Media_Source::count( $config );
		}
		if ( Site_Source::count( $config ) ) {
			$totals['site'] = Site_Source::count( $config );
		}
		if ( in_array( 'file', $config['sources'], true ) ) {
			$totals['files'] = count( File_Source::files() );
		}
		$phases = array_merge( array_keys( $totals ), array( 'link', 'clean' ) );
		if ( 'broken' === $type ) {
			$totals['recheck'] = Results::count_due( $config );
			$phases            = array( 'recheck' );
		} elseif ( isset( $config['changes'] ) ) {
			$phases[] = 'recheck';
		}
		if ( in_array( 'external', $config['sources'], true ) ) {
			$phases[] = 'external';
		}
		if ( '' !== $origin ) {
			$config['origin'] = $origin;
		}
		Results::note_broken();
		$state = array(
			'phases'     => array_merge( $phases, array( 'totals' ) ),
			'cursor'     => 0,
			'size'       => 0,
			'tries'      => 0,
			'skips'      => 0,
			'skipped'    => array(),
			'skip_count' => 0,
			'seconds'    => 0,
			'totals'     => $totals,
			'phase_done' => 0,
			'phase_time' => 0,
			'base'       => $base,
		);

		$id = Scans::create( $type, $config, $state, array_sum( $totals ) );
		if ( ! $id ) {
			return Scans::active() ? self::already_active() : new \WP_Error( 'cobif_scan_storage', __( 'The scan could not be saved. Check that the plugin tables are present under Tools.', 'broken-image-fixer' ), array( 'status' => 500 ) );
		}
		Scheduler::start_background();
		Scheduler::start_cleanup();
		return Scans::get( $id );
	}

	/**
	 * Works on the active scan for a short time.
	 *
	 * @param float $budget      Seconds to use.
	 * @param int   $max_batches Stop after this many batches. 0 means no limit.
	 * @return string worked, busy or idle.
	 */
	public static function run( float $budget, int $max_batches = 0 ): string {
		Database::maybe_upgrade();
		$scan = Scans::active();
		if ( ! $scan || ! in_array( $scan['status'], array( 'running', 'cancelling' ), true ) ) {
			return 'idle';
		}
		$token = Scans::lock( $scan['id'] );
		if ( '' === $token ) {
			return 'busy';
		}

		$id = $scan['id'];
		// A fatal error, such as running out of memory, still frees the scan for the next try.
		register_shutdown_function( array( Scans::class, 'unlock' ), $id, $token );

		$scan    = Scans::get( $id );
		$started = microtime( true );
		$limit   = (int) ini_get( 'max_execution_time' );
		$budget  = $limit > 0 ? min( $budget, $limit * 0.6 ) : $budget;
		$memory  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$batches = 0;
		$longest = 0;

		// Recorded before the work starts. It stays above zero only if the last worker died.
		++$scan['state']['tries'];
		$status = Scans::save( $scan, $token );
		if ( $scan['state']['tries'] > 1 && self::is_hopeless( $scan, false ) ) {
			self::fail( $scan, $token );
			return 'worked';
		}
		try {
			$recorder = new Recorder();
			while ( in_array( $status, array( 'running', 'cancelling' ), true ) ) {
				if ( 'cancelling' === $status && 'totals' !== $scan['phase'] ) {
					self::enter( $scan, 'totals' );
				}
				$before = microtime( true );
				$phase  = $scan['phase'];
				$size   = self::size( $scan );
				$done   = self::batch( $recorder, $scan, $size );
				$spent  = microtime( true ) - $before;

				$scan['state']['seconds']    = round( $scan['state']['seconds'] + $spent, 3 );
				$scan['state']['phase_time'] = round( $scan['state']['phase_time'] + $spent, 3 );
				$scan['last_error']          = '';
				if ( $phase === $scan['phase'] ) {
					self::adapt( $scan, $spent, $size );
				}
				++$batches;
				$longest = max( $longest, $spent );

				if ( $done ) {
					$end  = 'cancelling' === $status ? 'cancelled' : 'completed';
					$scan = array_merge( $scan, Results::scan_counts( $id ) );
					if ( 'completed' === $end && ! empty( $scan['state']['base'] ) ) {
						update_option( Scan_Options::BASELINE, $scan['state']['base'], false );
					}
					Scans::finish( $scan, $token, $end, Results::refresh_summary() + Results::changes() );
					Scheduler::stop_background();
					Schedule::scan_ended( $id );
					return 'worked';
				}

				$stop                   = microtime( true ) - $started + $longest > $budget
					|| ( $max_batches && $batches >= $max_batches )
					|| ( $memory > 0 && memory_get_usage( true ) > $memory * 0.7 );
				$scan['state']['tries'] = $stop ? 0 : 1;
				$status                 = Scans::save( $scan, $token );
				if ( $stop ) {
					break;
				}
			}
			if ( 'paused' === $status ) {
				$scan['state']['tries'] = 0;
				Scans::save( $scan, $token );
			}
		} catch ( \Throwable $error ) {
			self::record_failure( $scan, $token, $error );
		}
		Scans::unlock( $id, $token );
		return 'worked';
	}

	/**
	 * Runs one batch of a paused scan, then leaves it paused.
	 *
	 * @param int $id Scan ID.
	 */
	public static function step( int $id ): bool {
		if ( Batches::running() || ! Scans::change_status( $id, array( 'paused' ), 'running' ) ) {
			return false;
		}
		self::run( (float) Settings::get( 'batch_seconds' ), 1 );
		Scans::change_status( $id, array( 'running' ), 'paused' );
		return true;
	}

	/**
	 * Pauses a running scan.
	 *
	 * @param int $id Scan ID.
	 */
	public static function pause( int $id ): bool {
		$changed = Scans::change_status( $id, array( 'running' ), 'paused' );
		if ( $changed ) {
			Scheduler::stop_background();
		}
		return $changed;
	}

	/**
	 * Resumes a paused or failed scan.
	 *
	 * @param int $id Scan ID.
	 */
	public static function resume( int $id ): bool {
		$changed = ! Batches::running() && Scans::change_status( $id, array( 'paused', 'failed' ), 'running' );
		if ( $changed ) {
			Scheduler::start_background();
		}
		return $changed;
	}

	/**
	 * Cancels a scan. Results found so far are kept, and their totals are brought up to date.
	 *
	 * @param int $id Scan ID.
	 */
	public static function cancel( int $id ): bool {
		$changed = Scans::change_status( $id, array( 'running', 'paused', 'failed' ), 'cancelling' );
		if ( $changed ) {
			Scheduler::start_background();
		}
		return $changed;
	}

	/**
	 * Does one batch.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param array    $scan     Scan, updated in place.
	 * @param int      $size     Batch size.
	 * @return bool Whether the whole scan is finished.
	 * @throws Scan_Error When the database fails.
	 */
	private static function batch( Recorder $recorder, array &$scan, int $size ): bool {
		$state = &$scan['state'];
		$phase = $scan['phase'];

		if ( in_array( $phase, self::READERS, true ) ) {
			$ids = self::next_ids( $scan, $size );
			if ( '' !== $GLOBALS['wpdb']->last_error ) {
				throw new Scan_Error( 'database' );
			}
			if ( ! $ids ) {
				if ( 'files' === $phase ) {
					File_Source::finish( $scan['id'] );
				}
				return self::next_phase( $scan );
			}
			if ( $state['tries'] > self::TRIES ) {
				++$state['skip_count'];
				++$state['skips'];
				if ( 'recheck' !== $phase ) { // Those are numbers of stored results, which mean nothing to people.
					$state['skipped'] = array_slice( array_merge( $state['skipped'], array( $ids[0] ) ), 0, 50 );
				}
				$ids = array( $ids[0] );
			} else {
				$counts                  = self::read( $recorder, $scan, $ids );
				$scan['images_found']   += $counts['found'];
				$scan['images_checked'] += $counts['checked'];
				$scan['broken_found']    = max( 0, $scan['broken_found'] + $counts['broken'] );
				$state['skips']          = 0;
			}
			$state['cursor']      = end( $ids );
			$state['phase_done'] += count( $ids );
			$scan['items_done']  += count( $ids );
			return false;
		}

		if ( 'external' === $phase ) {
			$scan['broken_found'] += $recorder->external()->scan_batch( $state, $scan['id'] )['broken'];
			return $state['cursor'] < 0 && self::next_phase( $scan );
		}
		if ( 'link' === $phase ) {
			$last = self::link( $recorder, $scan['id'], $state['cursor'], $size );
		} else {
			$last = Results::group_end( 'clean' === $phase ? 'occurrences' : 'images', $state['cursor'], $size );
			if ( $last && 'clean' === $phase ) {
				Results::remove_deleted_content( $state['cursor'], $last, $scan['id'] );
			} elseif ( $last ) {
				Results::count_uses( $state['cursor'], $last );
			}
		}
		if ( ! $last ) {
			return self::next_phase( $scan );
		}
		$state['cursor'] = $last;
		return false;
	}

	/**
	 * Finds the next items of a reading phase.
	 *
	 * @param array $scan Scan.
	 * @param int   $size Most to return.
	 * @return int[]
	 */
	private static function next_ids( array $scan, int $size ): array {
		$after = $scan['state']['cursor'];
		switch ( $scan['phase'] ) {
			case 'content':
				return Content_Source::next_ids( $scan['config'], $after, $size );
			case 'media':
				return Media_Source::next_ids( $scan['config'], $after, $size );
			case 'site':
				return array_slice( Site_Source::next_ids( $scan['config'], $after ), 0, 1 );
			case 'recheck':
				return Results::next_due( $scan['config'], $scan['id'], $after, $size );
			default:
				return File_Source::next_ids( $after, $size );
		}
	}

	/**
	 * Reads and records items.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param array    $scan     Scan.
	 * @param int[]    $ids      Items.
	 * @return array{found: int, checked: int, broken: int}
	 */
	private static function read( Recorder $recorder, array $scan, array $ids ): array {
		switch ( $scan['phase'] ) {
			case 'content':
				return Content_Source::scan( $recorder, $scan['config'], $scan['id'], $ids );
			case 'media':
				return Media_Source::scan( $recorder, $scan['id'], $ids );
			case 'site':
				return Site_Source::scan( $recorder, $scan['id'], $ids[0] );
			case 'recheck':
				return ( new Rechecker( $recorder ) )->for_scan( $ids, $scan['id'], 'broken' === $scan['type'] );
			default:
				return File_Source::scan( $recorder, $scan['id'], $ids );
		}
	}

	/**
	 * Matches missing files to attachments, which tells a missing thumbnail from a missing original.
	 *
	 * Runs in large groups because WordPress has no index for this search.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param int      $scan_id  Scan ID.
	 * @param int      $after    Last image ID handled.
	 * @param int      $limit    Group size.
	 * @return int Last image ID handled now, or 0 when finished.
	 */
	private static function link( Recorder $recorder, int $scan_id, int $after, int $limit ): int {
		$rows = Results::unlinked( $scan_id, $after, $limit );
		if ( ! $rows ) {
			return 0;
		}
		$images = array();
		$files  = array();
		foreach ( $rows as $row ) {
			$image = $recorder->resolver->resolve( $row['url'] );
			if ( $image && '' !== $image['upload'] ) {
				$images[] = array( $image, $row );
				array_push( $files, ...Attachments::possible_files( $image['upload'] ) );
			}
		}
		$ids         = Attachments::ids_by_file( $files );
		$attachments = Attachments::load( $ids );
		$changed     = array();
		foreach ( $images as list( $image, $row ) ) {
			foreach ( Attachments::possible_files( $image['upload'] ) as $file ) {
				$attachment = isset( $ids[ $file ] ) ? $attachments[ $ids[ $file ] ] ?? null : null;
				$check      = $attachment ? $recorder->validator->check( $image, $attachment ) : null;
				if ( $check && $check['attachment'] ) {
					$changed[] = Recorder::image_row( $image, $check, $row );
					break;
				}
			}
		}
		if ( $changed ) {
			Results::save_images( $changed, $scan_id );
		}
		return (int) end( $rows )['id'];
	}

	/**
	 * Moves to the next phase.
	 *
	 * @param array $scan Scan, updated in place.
	 * @return bool Whether there is none.
	 */
	private static function next_phase( array &$scan ): bool {
		$phases = $scan['state']['phases'];
		$next   = $phases[ (int) array_search( $scan['phase'], $phases, true ) + 1 ] ?? '';
		if ( '' === $next ) {
			return true;
		}
		self::enter( $scan, $next );
		return false;
	}

	/**
	 * Begins a phase.
	 *
	 * @param array  $scan  Scan, updated in place.
	 * @param string $phase Phase name.
	 */
	private static function enter( array &$scan, string $phase ): void {
		$scan['phase'] = $phase;
		$scan['state'] = array_merge(
			$scan['state'],
			array(
				'cursor'     => 0,
				'size'       => 0,
				'phase_done' => 0,
				'phase_time' => 0,
			)
		);
	}

	/**
	 * Chooses the batch size. After a failure it shrinks to one, to isolate the cause.
	 *
	 * @param array $scan Scan.
	 */
	private static function size( array $scan ): int {
		$size  = $scan['state']['size'] ? $scan['state']['size'] : self::base_size( $scan['phase'] );
		$tries = $scan['state']['tries'];
		if ( $tries > 2 ) {
			return 1;
		}
		return $tries > 1 ? max( 1, intdiv( $size, 4 ) ) : $size;
	}

	/**
	 * Adjusts the size so that each batch takes roughly half a second to two seconds.
	 *
	 * @param array $scan  Scan, updated in place.
	 * @param float $spent Seconds used by the last batch.
	 * @param int   $size  Size of the last batch.
	 */
	private static function adapt( array &$scan, float $spent, int $size ): void {
		if ( $spent > 2 ) {
			$size = max( 1, intdiv( $size, 2 ) );
		} elseif ( $spent < 0.5 ) {
			$size = min( self::base_size( $scan['phase'] ) * 8, $size * 2 );
		}
		$scan['state']['size'] = $size;
	}

	/**
	 * Starting batch size.
	 *
	 * @param string $phase Phase name.
	 */
	private static function base_size( string $phase ): int {
		return self::GROUPS[ $phase ] ?? (int) Settings::get( 'media' === $phase ? 'media_batch' : 'content_batch' );
	}

	/**
	 * Saves a failed attempt. The same batch is tried again, then the scan stops with an error.
	 *
	 * @param array      $scan  Scan.
	 * @param string     $token Lock token.
	 * @param \Throwable $error What happened.
	 */
	private static function record_failure( array $scan, string $token, \Throwable $error ): void {
		// Read again so that progress is not mixed with the half-finished batch.
		$saved = Scans::get( $scan['id'] );
		if ( ! $saved ) {
			return;
		}
		$is_storage          = $error instanceof Scan_Error;
		$saved['last_error'] = $is_storage ? 'database' : 'item';
		Scans::save( $saved, $token );
		if ( self::is_hopeless( $saved, $is_storage ) ) {
			self::fail( $saved, $token );
		}
	}

	/**
	 * Whether trying again is unlikely to help. One damaged item is skipped instead.
	 *
	 * @param array $scan       Scan.
	 * @param bool  $is_storage Whether saving results failed.
	 */
	private static function is_hopeless( array $scan, bool $is_storage ): bool {
		$reads_items = in_array( $scan['phase'], self::READERS, true );
		return $scan['state']['skips'] >= self::MAX_SKIPS_IN_ROW
			|| ( $is_storage && $scan['state']['tries'] >= self::TRIES )
			|| ( ! $reads_items && $scan['state']['tries'] > self::TRIES );
	}

	/**
	 * Stops a scan with an error. It can be resumed from the same place.
	 *
	 * @param array  $scan  Scan.
	 * @param string $token Lock token.
	 */
	private static function fail( array $scan, string $token ): void {
		$scan['last_error']     = '' === $scan['last_error'] ? 'item' : $scan['last_error'];
		$scan['state']['tries'] = 0;
		$scan['state']['skips'] = 0;
		Scans::save( $scan, $token );
		Scans::change_status( $scan['id'], array( 'running', 'cancelling' ), 'failed' );
		Scans::unlock( $scan['id'], $token );
		Scheduler::stop_background();
		Schedule::scan_ended( $scan['id'] );
	}

	/**
	 * Error for a second scan.
	 */
	private static function already_active(): \WP_Error {
		return new \WP_Error( 'cobif_scan_active', __( 'A scan is already in progress. Resume or cancel it first.', 'broken-image-fixer' ), array( 'status' => 409 ) );
	}
}
