<?php
/**
 * Repair runner.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Display;
use ContentOcean\BrokenImageFixer\Plugin;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Validators\External_Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Plans, approves and applies repairs in short, repeatable steps.
 *
 * Nothing changes until an administrator approves the stored plan.
 */
final class Repair_Runner {

	const ACTIONS = array( 'replace', 'remove', 'regenerate', 'hide', 'placeholder', 'show', 'ignore', 'unignore', 'recheck', 'undo' );

	/**
	 * Most images or places that can be ticked one by one.
	 */
	const MAX_CHOSEN = 1000;

	/**
	 * Tries on one item before it is marked as failed.
	 */
	const TRIES = 3;

	/**
	 * Checks a request and stores it as a draft.
	 *
	 * @param string $action Action.
	 * @param array  $input  Keys: images, places, filters, replacement, batch, operations.
	 * @return int|\WP_Error Batch ID.
	 */
	public static function create( string $action, array $input ) {
		Database::maybe_upgrade();
		$fail = static function ( $text, $code = 400 ) {
			return new \WP_Error( 'cobif_repair', $text, array( 'status' => $code ) );
		};
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return $fail( __( 'Choose an action.', 'broken-image-fixer' ) );
		}
		$ids = static function ( $key ) use ( $input ) {
			return array_values( array_unique( array_filter( array_map( 'absint', (array) ( $input[ $key ] ?? array() ) ) ) ) );
		};

		$params = array();
		if ( 'undo' === $action ) {
			$target = Batches::get( absint( $input['batch'] ?? 0 ) );
			if ( ! $target || ! in_array( $target['status'], array( 'completed', 'cancelled' ), true ) || in_array( $target['action'], array( 'undo', 'recheck' ), true ) ) {
				return $fail( __( 'This repair cannot be undone.', 'broken-image-fixer' ) );
			}
			$params['batch'] = $target['id'];
			if ( ! empty( $input['operations'] ) ) {
				$params['operations'] = array_slice( $ids( 'operations' ), 0, self::MAX_CHOSEN );
			}
		} elseif ( ! empty( $input['places'] ) && in_array( $action, array( 'replace', 'remove', 'ignore', 'unignore' ), true ) ) {
			$params['places'] = $ids( 'places' );
		} elseif ( isset( $input['filters'] ) && is_array( $input['filters'] ) ) {
			$params['filters'] = Report::clean_filters( $input['filters'] );
		} else {
			$params['images'] = $ids( 'images' );
		}
		$chosen = $params['places'] ?? $params['images'] ?? null;
		if ( array() === $chosen ) {
			return $fail( __( 'Select at least one image or place first.', 'broken-image-fixer' ) );
		}
		if ( is_array( $chosen ) && count( $chosen ) > self::MAX_CHOSEN ) {
			return $fail( __( 'Too many items were selected at once.', 'broken-image-fixer' ) );
		}
		if ( 'replace' === $action ) {
			$loaded = Replacement::load( absint( $input['replacement'] ?? 0 ), new Recorder() );
			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}
			$params['replacement'] = $loaded->id;
		}
		if ( 'placeholder' === $action && ! Settings::get( 'placeholder_id' ) ) {
			return $fail( __( 'Choose a placeholder image under Settings first.', 'broken-image-fixer' ) );
		}
		$conflict = 'recheck' === $action ? self::conflict() : null;
		if ( $conflict ) {
			return $conflict;
		}

		// A new draft replaces earlier ones that were never approved.
		Batches::delete_drafts( get_current_user_id(), gmdate( 'Y-m-d H:i:s' ) );
		$id = Batches::create( $action, $params, 'recheck' === $action ? 'running' : 'planning' );
		if ( ! $id ) {
			return $fail( __( 'The repair could not be saved. Check that the plugin tables are present under Tools.', 'broken-image-fixer' ), 500 );
		}
		if ( 'recheck' === $action ) {
			$token          = Batches::lock( $id );
			$batch          = Batches::get( $id );
			$batch['total'] = isset( $params['filters'] ) ? Report::count( $params['filters'] ) : count( $params['images'] );
			Batches::save( $batch, $token );
			Batches::unlock( $id, $token );
			Scheduler::start_background();
		}
		return $id;
	}

	/**
	 * Approves a plan. Only the exact plan that was shown can be approved, by the person who made it.
	 *
	 * @param int    $id   Batch ID.
	 * @param string $hash Fingerprint of the plan shown.
	 * @return true|\WP_Error
	 */
	public static function approve( int $id, string $hash ) {
		$batch = Batches::get( $id );
		if ( ! $batch || 'ready' !== $batch['status'] || get_current_user_id() !== $batch['created_by'] || ! hash_equals( $batch['plan_hash'], $hash ) || ! $batch['total'] ) {
			return new \WP_Error( 'cobif_plan', __( 'This plan can no longer be approved. Please start again.', 'broken-image-fixer' ), array( 'status' => 409 ) );
		}
		return self::start( $id, 'ready' );
	}

	/**
	 * Resumes a paused or failed repair.
	 *
	 * @param int $id Batch ID.
	 * @return true|\WP_Error
	 */
	public static function resume( int $id ) {
		$batch = Batches::get( $id );
		if ( $batch && 'failed' === $batch['status'] && 'recheck' !== $batch['action'] && '' === $batch['plan_hash'] ) {
			// It stopped while the preview was being made, so nobody has approved it.
			return new \WP_Error( 'cobif_plan', __( 'This plan can no longer be approved. Please start again.', 'broken-image-fixer' ), array( 'status' => 409 ) );
		}
		return self::start( $id, $batch && 'failed' === $batch['status'] ? 'failed' : 'paused' );
	}

	/**
	 * Pauses a running repair.
	 *
	 * @param int $id Batch ID.
	 */
	public static function pause( int $id ): bool {
		return Batches::change_status( $id, array( 'running' ), 'paused' );
	}

	/**
	 * Stops a repair. Changes already made stay, and can be undone.
	 *
	 * @param int $id Batch ID.
	 */
	public static function cancel( int $id ): bool {
		if ( ! Batches::change_status( $id, array( 'running', 'paused', 'failed' ), 'cancelled' ) ) {
			return false;
		}
		Operations::cancel_planned( $id );
		Display::rebuild();
		Results::refresh_summary();
		return true;
	}

	/**
	 * Works on a batch for a short time.
	 *
	 * @param int   $id     Batch ID.
	 * @param float $budget Seconds to use.
	 * @return string worked, busy or idle.
	 */
	public static function run( int $id, float $budget ): string {
		$batch = Batches::get( $id );
		if ( ! $batch || ! in_array( $batch['status'], array( 'planning', 'running' ), true ) ) {
			return 'idle';
		}
		if ( 'running' === $batch['status'] && is_wp_error( self::scan_conflict() ) ) {
			return 'busy';
		}
		$token = Batches::lock( $id );
		if ( '' === $token ) {
			return 'busy';
		}
		// A fatal error, such as running out of memory, still frees the batch for the next try.
		register_shutdown_function( array( Batches::class, 'unlock' ), $id, $token );

		// Work runs as the person who approved it, so WordPress applies their permissions and keeps their HTML.
		$visitor = get_current_user_id();
		// WordPress counts every post in a category after each save. Once at the end is enough.
		$was_deferred = wp_defer_term_counting();
		wp_defer_term_counting( true );
		if ( $visitor !== $batch['created_by'] ) {
			wp_set_current_user( $batch['created_by'] );
		}
		try {
			$batch = Batches::get( $id );
			if ( ! current_user_can( Plugin::CAPABILITY ) ) {
				self::stop( $batch, $token, 'approver_lost_access' );
			} elseif ( 'planning' === $batch['status'] ) {
				self::plan( $batch, $token, $budget );
			} elseif ( 'running' === $batch['status'] ) {
				self::work( $batch, $token, $budget );
			}
		} finally {
			wp_defer_term_counting( $was_deferred );
			Batches::unlock( $id, $token );
			if ( get_current_user_id() !== $visitor ) {
				wp_set_current_user( $visitor );
			}
		}
		return 'worked';
	}

	/**
	 * Plans for a short time.
	 *
	 * @param array  $batch  Batch.
	 * @param string $token  Lock token.
	 * @param float  $budget Seconds.
	 */
	private static function plan( array $batch, string $token, float $budget ): void {
		$end = microtime( true ) + $budget;
		try {
			$planner = new Planner( new Recorder(), $batch );
			do {
				$done = $planner->step( $batch );
				if ( $done ) {
					$batch['plan_hash'] = hash( 'sha256', $batch['id'] . '|' . $batch['state']['chain'] );
				}
				$status = Batches::save( $batch, $token );
				if ( $done && 'planning' === $status ) {
					Batches::change_status( $batch['id'], array( 'planning' ), 'ready' );
				}
			} while ( ! $done && 'planning' === $status && microtime( true ) < $end && ! self::memory_is_low() );
		} catch ( \Throwable $error ) {
			self::stop( $batch, $token, $error instanceof Repair_Conflict ? $error->getMessage() : 'unexpected' );
		}
	}

	/**
	 * Applies changes for a short time. Progress is saved after every item.
	 *
	 * @param array  $batch  Batch.
	 * @param string $token  Lock token.
	 * @param float  $budget Seconds.
	 */
	private static function work( array $batch, string $token, float $budget ): void {
		$limit = (int) ini_get( 'max_execution_time' );
		$end   = microtime( true ) + ( $limit > 0 ? min( $budget, $limit * 0.6 ) : $budget );
		$tools = new Recorder();
		$check = new Rechecker( $tools );
		// Recorded before the work starts. It stays above zero only if the last worker died.
		++$batch['state']['tries'];
		$status = Batches::save( $batch, $token );
		while ( 'running' === $status ) {
			$is_done = 'recheck' === $batch['action'] ? self::recheck_some( $check, $batch ) : self::apply_next( $tools, $check, $batch );
			if ( $is_done ) {
				Batches::save( $batch, $token );
				Display::rebuild();
				Results::refresh_summary();
				Batches::change_status( $batch['id'], array( 'running' ), 'completed' );
				return;
			}
			$stop                    = microtime( true ) >= $end || self::memory_is_low();
			$batch['state']['tries'] = $stop ? 0 : 1;
			$status                  = Batches::save( $batch, $token );
			if ( $stop ) {
				break;
			}
		}
		if ( in_array( $status, array( 'paused', 'cancelled' ), true ) ) {
			$batch['state']['tries'] = 0;
			Batches::save( $batch, $token );
			Results::refresh_summary();
		}
		Display::rebuild();
	}

	/**
	 * Applies the planned changes to the next item.
	 *
	 * @param Recorder  $tools Shared tools.
	 * @param Rechecker $check Rechecker.
	 * @param array     $batch Batch, updated in place.
	 * @return bool Whether nothing is left.
	 */
	private static function apply_next( Recorder $tools, Rechecker $check, array &$batch ): bool {
		$ops = Operations::next_group( $batch['id'] );
		if ( ! $ops ) {
			return true;
		}
		$ids = array_column( $ops, 'id' );
		if ( $batch['state']['tries'] > self::TRIES || 'restore' === $ops[0]['operation'] ) {
			$results                 = array_fill_keys( $ids, array( 'failed', 'interrupted' ) );
			$batch['state']['tries'] = 1;
		} else {
			try {
				$results = self::apply( $tools, $batch['action'], $ops );
			} catch ( \Throwable $error ) {
				$results = array_fill_keys( $ids, array( 'failed', 'unexpected' ) );
			}
		}
		$groups = array();
		foreach ( $results as $id => $result ) {
			$groups[ $result[0] . '|' . $result[1] ][] = $id;
			$key                                       = array(
				'applied'  => 'succeeded',
				'conflict' => 'skipped',
			)[ $result[0] ] ?? 'failed';
			++$batch[ $key ];
		}
		foreach ( $groups as $key => $list ) {
			list( $status, $reason ) = explode( '|', $key );
			Operations::mark( $list, $status, $reason );
		}
		self::refresh_results( $check, $ops );
		return false;
	}

	/**
	 * Sends operations to the class that handles them.
	 *
	 * @param Recorder $tools  Shared tools.
	 * @param string   $action Batch action.
	 * @param array[]  $ops    Operations on one item.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function apply( Recorder $tools, string $action, array $ops ): array {
		if ( 'undo' === $action ) {
			return Undo::apply( $tools, $ops );
		}
		if ( 'replace' === $action || 'remove' === $action ) {
			return Item_Repair::apply( $ops );
		}
		$results = array();
		foreach ( $ops as $op ) {
			$results[ $op['id'] ] = 'regenerate' === $action ? Image_Files::regenerate( $tools, $op ) : Image_Choices::apply( $op );
		}
		return $results;
	}

	/**
	 * Updates the report after an item changed. A failure here never undoes a good repair: the next scan corrects it.
	 *
	 * @param Rechecker $check Rechecker.
	 * @param array[]   $ops   Operations on one item.
	 */
	private static function refresh_results( Rechecker $check, array $ops ): void {
		try {
			if ( in_array( $ops[0]['object_type'], array( 'post', 'site' ), true ) ) {
				$check->item( $ops[0]['object_type'], $ops[0]['object_id'] );
			} elseif ( 'files' === $ops[0]['field_key'] ) {
				$check->attachment_or_image( 'attachment' === $ops[0]['object_type'] ? $ops[0]['object_id'] : 0, $ops[0]['image_id'], 'undo' !== $ops[0]['operation'] );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Checks the next images again. "Succeeded" counts images that work, "skipped" those that still need attention.
	 *
	 * @param Rechecker $check Rechecker.
	 * @param array     $batch Batch, updated in place.
	 * @return bool Whether nothing is left.
	 */
	private static function recheck_some( Rechecker $check, array &$batch ): bool {
		$rows = Planner::images( $batch, $batch['state']['tries'] > 1 ? 1 : 100 );
		if ( $rows && External_Validator::is_on() ) {
			// Other websites are asked slowly, so few of them fit in one step.
			$slow = 0;
			foreach ( $rows as $i => $row ) {
				$slow += $check->is_external( $row ) ? 1 : 0;
				if ( $slow >= External_Validator::PER_STEP ) {
					$rows = array_slice( $rows, 0, $i + 1 );
					break;
				}
			}
		}
		if ( ! $rows ) {
			$batch['total'] = $batch['succeeded'] + $batch['skipped'] + $batch['failed'];
			return true;
		}
		if ( $batch['state']['tries'] > self::TRIES ) {
			++$batch['failed'];
			$batch['state']['tries'] = 1;
		} else {
			foreach ( $check->check( $rows ) as $status ) {
				++$batch[ Image_Status::HEALTHY === $status ? 'succeeded' : 'skipped' ];
			}
		}
		$batch['state']['image'] = (int) end( $rows )->id;
		return false;
	}

	/**
	 * Starts work on a batch, one at a time.
	 *
	 * @param int    $id   Batch ID.
	 * @param string $from Expected status.
	 * @return true|\WP_Error
	 */
	private static function start( int $id, string $from ) {
		$problem = self::conflict();
		if ( $problem ) {
			return $problem;
		}
		if ( ! Batches::change_status( $id, array( $from ), 'running' ) ) {
			return new \WP_Error( 'cobif_state', __( 'The repair has already changed. The latest status is shown.', 'broken-image-fixer' ), array( 'status' => 409 ) );
		}
		Scheduler::start_background();
		Scheduler::start_cleanup();
		return true;
	}

	/**
	 * Error when other work would change the same things.
	 *
	 * @return \WP_Error|null
	 */
	public static function conflict() {
		$busy = self::busy();
		return $busy ? $busy : self::scan_conflict();
	}

	/**
	 * Error when another repair is running.
	 *
	 * @return \WP_Error|null
	 */
	private static function busy() {
		return Batches::running() ? new \WP_Error( 'cobif_repair_active', __( 'Another repair is in progress. Wait for it to finish, or pause it under Fix History.', 'broken-image-fixer' ), array( 'status' => 409 ) ) : null;
	}

	/**
	 * Error when a scan is running, because both would change the same results.
	 *
	 * @return \WP_Error|null
	 */
	public static function scan_conflict() {
		$scan = Scans::active();
		return $scan && in_array( $scan['status'], array( 'running', 'cancelling' ), true ) ? new \WP_Error( 'cobif_scan_active', __( 'A scan is running. Pause it or let it finish, then try again.', 'broken-image-fixer' ), array( 'status' => 409 ) ) : null;
	}

	/**
	 * Stops a batch with an error.
	 *
	 * @param array  $batch  Batch.
	 * @param string $token  Lock token.
	 * @param string $reason Reason code.
	 */
	private static function stop( array $batch, string $token, string $reason ): void {
		$batch['state']['error'] = $reason;
		$batch['state']['tries'] = 0;
		$batch['plan_hash']      = 'planning' === $batch['status'] ? '' : $batch['plan_hash'];
		Batches::save( $batch, $token );
		Batches::change_status( $batch['id'], array( 'planning', 'running' ), 'failed' );
	}

	/**
	 * Whether this request is close to its memory limit.
	 */
	private static function memory_is_low(): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage( true ) > $limit * 0.7;
	}
}
