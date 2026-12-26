<?php
/**
 * REST API.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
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
