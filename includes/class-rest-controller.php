<?php
/**
 * REST API.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repairs\Image_Files;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Text;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;

defined( 'ABSPATH' ) || exit;

/**
 * Routes used by the admin screens. WordPress checks the nonce and we check the permission.
 */
final class Rest_Controller {

	const SPACE = 'broken-image-fixer/v1';

	/**
	 * Registers routes.
	 */
	public static function register(): void {
		$list = array(
			'type'    => 'array',
			'items'   => array( 'type' => 'string' ),
			'default' => array(),
		);
		self::route(
			'/scans',
			'POST',
			'start',
			array(
				'type'       => array(
					'type'     => 'string',
					'enum'     => Scan_Options::TYPES,
					'required' => true,
				),
				'post_types' => $list,
				'statuses'   => $list,
				'sources'    => $list,
			)
		);
		self::route( '/images/(?P<id>\d+)/places', 'GET', 'places' );
		self::route( '/scans/current', 'GET', 'current' );
		self::route( '/scans/(?P<id>\d+)/(?P<command>run|step|pause|resume|cancel)', 'POST', 'control' );

		$ids = array(
			'type'     => 'array',
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'maxItems' => Repair_Runner::MAX_CHOSEN,
		);
		self::route(
			'/repairs',
			'POST',
			'create_repair',
			array(
				'action'      => array(
					'type'     => 'string',
					'enum'     => Repair_Runner::ACTIONS,
					'required' => true,
				),
				'images'      => $ids,
				'places'      => $ids,
				'operations'  => $ids,
				'filters'     => array( 'type' => 'object' ),
				'replacement' => array( 'type' => 'integer' ),
				'batch'       => array( 'type' => 'integer' ),
			)
		);
		self::route( '/repairs/(?P<id>\d+)', 'GET', 'repair' );
		self::route( '/repairs/(?P<id>\d+)/(?P<command>run|pause|resume|cancel)', 'POST', 'control_repair' );
		self::route(
			'/repairs/(?P<id>\d+)/approve',
			'POST',
			'approve_repair',
			array(
				'plan' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		self::route( '/images/(?P<id>\d+)/restore', 'POST', 'restore' );
	}

	/**
	 * Prepares a repair. Nothing is changed until it is approved. Checking again is the exception, as it only reads.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function create_repair( \WP_REST_Request $request ) {
		$id = Repair_Runner::create( $request['action'], $request->get_params() );
		return is_wp_error( $id ) ? $id : self::describe_repair( Batches::get( $id ) );
	}

	/**
	 * Returns the progress of a repair.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function repair( \WP_REST_Request $request ) {
		$batch = Batches::get( (int) $request['id'] );
		return $batch ? self::describe_repair( $batch ) : self::repair_missing();
	}

	/**
	 * Approves a repair.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function approve_repair( \WP_REST_Request $request ) {
		$done = Repair_Runner::approve( (int) $request['id'], $request['plan'] );
		return is_wp_error( $done ) ? $done : self::describe_repair( Batches::get( (int) $request['id'] ) );
	}

	/**
	 * Runs, pauses, resumes or stops a repair.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function control_repair( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! Batches::get( $id ) ) {
			return self::repair_missing();
		}
		$busy = false;
		if ( 'run' === $request['command'] ) {
			$busy = 'busy' === Repair_Runner::run( $id, (float) Settings::get( 'batch_seconds' ) );
		} else {
			$done = call_user_func( array( Repair_Runner::class, $request['command'] ), $id );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			if ( ! $done ) {
				return new \WP_Error( 'cobif_state', __( 'The repair has already changed. The latest status is shown.', 'broken-image-fixer' ), array( 'status' => 409 ) );
			}
		}
		return array( 'busy' => $busy ) + self::describe_repair( Batches::get( $id ) );
	}

	/**
	 * Restores a missing file from an upload.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function restore( \WP_REST_Request $request ) {
		$image = Report::image( (int) $request['id'] );
		$files = $request->get_file_params();
		$error = Repair_Runner::conflict();
		if ( is_wp_error( $error ) ) {
			return $error;
		}
		if ( ! $image || empty( $files['file']['tmp_name'] ) || ! is_string( $files['file']['tmp_name'] ) || ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'cobif_restore', __( 'Choose a file to upload.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		// WordPress checks the upload first. The accepted copy is removed once it is in place.
		$upload = wp_handle_upload(
			$files['file'],
			array(
				'test_form' => false,
				'mimes'     => Image_Files::TYPES,
			)
		);
		if ( ! empty( $upload['error'] ) || empty( $upload['file'] ) ) {
			return new \WP_Error( 'cobif_restore', $upload['error'] ?? __( 'The upload failed.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		try {
			$id = Image_Files::restore( new Recorder(), $image, $upload['file'], ! empty( $request['overwrite'] ) );
		} finally {
			wp_delete_file( $upload['file'] );
		}
		return is_wp_error( $id ) ? $id : self::describe_repair( Batches::get( $id ) );
	}

	/**
	 * Describes a repair for the browser.
	 *
	 * @param array $batch Batch.
	 */
	public static function describe_repair( array $batch ): array {
		return array(
			'id'         => $batch['id'],
			'action'     => $batch['action'],
			'status'     => $batch['status'],
			'statusText' => Repair_Text::batch_status( $batch['status'] ),
			'plan'       => $batch['plan_hash'],
			'total'      => $batch['total'],
			'succeeded'  => $batch['succeeded'],
			'failed'     => $batch['failed'],
			'skipped'    => $batch['skipped'],
			'done'       => $batch['total'] - ( 'recheck' === $batch['action'] ? max( 0, $batch['total'] - $batch['succeeded'] - $batch['failed'] - $batch['skipped'] ) : ( Operations::counts( $batch['id'] )['planned'] ?? 0 ) ),
			'images'     => $batch['state']['images'],
			'items'      => $batch['state']['objects'],
			'error'      => '' === $batch['state']['error'] ? '' : Repair_Text::reason( $batch['state']['error'] ),
			'url'        => Admin\Admin::batch_url( $batch['id'] ),
		);
	}

	/**
	 * Error for an unknown repair.
	 */
	private static function repair_missing(): \WP_Error {
		return new \WP_Error( 'cobif_repair_missing', __( 'This repair no longer exists.', 'broken-image-fixer' ), array( 'status' => 404 ) );
	}

	/**
	 * Returns the first places that use an image.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function places( \WP_REST_Request $request ): array {
		$id = (int) $request['id'];
		return array(
			'total'  => Report::count_places( $id ),
			'places' => Admin\Places::page( $id, 10 ),
		);
	}

	/**
	 * Whether the user may use the plugin.
	 */
	public static function can_use(): bool {
		return current_user_can( Plugin::CAPABILITY );
	}

	/**
	 * Starts a scan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function start( \WP_REST_Request $request ) {
		$scan = Runner::start( $request['type'], $request->get_params() );
		return is_wp_error( $scan ) ? $scan : self::describe( $scan );
	}

	/**
	 * Returns the active scan, or the last finished one.
	 *
	 * @return array|null
	 */
	public static function current() {
		$scan = Scans::active();
		$scan = $scan ? $scan : Scans::latest_finished();
		return $scan ? self::describe( $scan ) : null;
	}

	/**
	 * Runs, steps, pauses, resumes or cancels a scan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function control( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		if ( ! Scans::get( $id ) ) {
			return new \WP_Error( 'cobif_scan_missing', __( 'This scan no longer exists.', 'broken-image-fixer' ), array( 'status' => 404 ) );
		}
		$busy = false;
		if ( 'run' === $request['command'] ) {
			$active = Scans::active();
			if ( $active && $active['id'] === $id ) {
				$busy = 'busy' === Runner::run( (float) Settings::get( 'batch_seconds' ) );
			}
		} elseif ( ! call_user_func( array( Runner::class, $request['command'] ), $id ) ) {
			return new \WP_Error( 'cobif_scan_state', __( 'The scan has already changed. The latest status is shown.', 'broken-image-fixer' ), array( 'status' => 409 ) );
		}
		return array( 'busy' => $busy ) + self::describe( Scans::get( $id ) );
	}

	/**
	 * Describes a scan for the browser. Contains no server paths or lock details.
	 *
	 * @param array $scan Scan.
	 */
	public static function describe( array $scan ): array {
		$state = $scan['state'];
		$total = $state['totals'][ $scan['phase'] ] ?? 0;
		$speed = $state['phase_time'] > 0 ? $state['phase_done'] / $state['phase_time'] : 0;
		return array(
			'id'           => $scan['id'],
			'type'         => $scan['type'],
			'status'       => $scan['status'],
			'phase'        => $scan['phase'],
			'step'         => (int) array_search( $scan['phase'], $state['phases'], true ) + 1,
			'steps'        => count( $state['phases'] ),
			'itemsDone'    => $scan['items_done'],
			'itemsTotal'   => $scan['items_total'],
			'phaseDone'    => $state['phase_done'],
			'phaseTotal'   => $total,
			'found'        => $scan['images_found'],
			'checked'      => $scan['images_checked'],
			'broken'       => $scan['broken_found'],
			'batchSize'    => $state['size'],
			'seconds'      => (int) $state['seconds'],
			'speed'        => round( $speed, 1 ),
			// Shown only once the speed has settled.
			'secondsLeft'  => $total && $speed > 0 && $state['phase_time'] >= 20 && $state['phase_done'] < $total ? (int) ceil( ( $total - $state['phase_done'] ) / $speed ) : null,
			'skippedCount' => $state['skip_count'],
			'skippedIds'   => $state['skipped'],
			'error'        => $scan['last_error'],
		);
	}

	/**
	 * Registers one route.
	 *
	 * @param string $path     Path.
	 * @param string $method   HTTP method.
	 * @param string $callback Method in this class.
	 * @param array  $args     Accepted arguments.
	 */
	private static function route( string $path, string $method, string $callback, array $args = array() ): void {
		register_rest_route(
			self::SPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( self::class, $callback ),
				'permission_callback' => array( self::class, 'can_use' ),
				'args'                => $args,
			)
		);
	}
}
