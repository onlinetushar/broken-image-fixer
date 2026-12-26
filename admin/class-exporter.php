<?php
/**
 * Downloads.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Plugin;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the report as CSV and scan summaries as JSON.
 */
final class Exporter {

	const CSV_ACTION      = 'cobif_export_csv';
	const JSON_ACTION     = 'cobif_export_scan';
	const REPAIR_ACTION   = 'cobif_export_repair';
	const ORIGINAL_ACTION = 'cobif_download_original';

	/**
	 * Registers hooks.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::CSV_ACTION, array( self::class, 'csv' ) );
		add_action( 'admin_post_' . self::JSON_ACTION, array( self::class, 'json' ) );
		add_action( 'admin_post_' . self::REPAIR_ACTION, array( self::class, 'repair' ) );
		add_action( 'admin_post_' . self::ORIGINAL_ACTION, array( self::class, 'original' ) );
	}

	/**
	 * Builds a protected download link.
	 *
	 * @param string $action One of the class constants.
	 * @param array  $args   Filters or a scan ID.
	 */
	public static function url( string $action, array $args = array() ): string {
		$args = array_map( 'rawurlencode', array_filter( array_map( 'strval', $args ), 'strlen' ) );
		return wp_nonce_url( add_query_arg( array( 'action' => $action ) + $args, admin_url( 'admin-post.php' ) ), $action );
	}

	/**
	 * Sends the CSV report.
	 */
	public static function csv(): void {
		self::check( self::CSV_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$filters = Report::clean_filters( wp_unslash( $_GET ) );
		self::write_csv( self::stream( 'broken-images-' . wp_date( 'Y-m-d' ) . '.csv' ), $filters );
		exit;
	}

	/**
	 * Prepares a CSV download.
	 *
	 * @param string $name File name.
	 * @return resource Open stream.
	 */
	private static function stream( string $name ) {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- A large report can take longer than one page view.
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		self::headers( 'text/csv', $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- Streams to the browser, so memory use stays small.
		return fopen( 'php://output', 'w' );
	}

	/**
	 * Sends the results of one repair.
	 */
	public static function repair(): void {
		self::check( self::REPAIR_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$batch = Batches::get( isset( $_GET['repair'] ) ? absint( $_GET['repair'] ) : 0 );
		if ( ! $batch ) {
			wp_die( esc_html__( 'This repair no longer exists.', 'broken-image-fixer' ), '', array( 'response' => 404 ) );
		}
		self::write_repair( self::stream( 'repair-' . $batch['id'] . '.csv' ), $batch['id'] );
		exit;
	}

	/**
	 * Writes one line per change, in small groups.
	 *
	 * @param resource $out Open stream.
	 * @param int      $id  Batch ID.
	 */
	public static function write_repair( $out, int $id ): void {
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Lets spreadsheet programs read non-English text.
		self::line( $out, array( __( 'Item', 'broken-image-fixer' ), __( 'Item ID', 'broken-image-fixer' ), __( 'Image', 'broken-image-fixer' ), __( 'Changed', 'broken-image-fixer' ), __( 'Result', 'broken-image-fixer' ), __( 'Reason', 'broken-image-fixer' ), __( 'Before', 'broken-image-fixer' ), __( 'After', 'broken-image-fixer' ), __( 'Edit link', 'broken-image-fixer' ) ) );
		$after = 0;
		while ( true ) {
			$changes = Changes::describe( Operations::page( $id, '', $after, 200 ) );
			if ( ! $changes ) {
				break;
			}
			foreach ( $changes as $change ) {
				$after = $change['id'];
				self::line( $out, array( $change['title'], $change['object'] ? $change['object'] : '', $change['image'], $change['place'], $change['status_text'], $change['reason'], $change['before'], $change['after'], $change['edit'] ) );
			}
			flush();
		}
	}

	/**
	 * Sends one stored value as it was before a repair, for manual review.
	 */
	public static function original(): void {
		self::check( self::ORIGINAL_ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Checked above.
		$id     = isset( $_GET['change'] ) ? absint( $_GET['change'] ) : 0;
		$op     = Operations::by_id( array( $id ) )[ $id ] ?? null;
		$field  = $op ? Fields::find( $op['object_type'], $op['object_id'], $op['field_key'] ) : null;
		$backup = $field && in_array( $field->blocked(), array( '', 'being_edited' ), true ) ? Operations::backup( isset( $_GET['repair'] ) ? absint( $_GET['repair'] ) : 0, $op['object_type'], $op['object_id'], $op['field_key'] ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! $backup ) {
			wp_die( esc_html__( 'This backup no longer exists.', 'broken-image-fixer' ), '', array( 'response' => 404 ) );
		}
		self::headers( 'text/plain', 'original-' . $id . '.txt' );
		echo $backup->previous_value; // phpcs:ignore WordPress.Security.EscapeOutput -- A plain text download of the stored original, which must not be altered.
		exit;
	}

	/**
	 * Writes one line per place, in small groups.
	 *
	 * @param resource $out     Open stream.
	 * @param array    $filters Clean filters.
	 */
	public static function write_csv( $out, array $filters ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- Writes to an open stream.
		fwrite( $out, "\xEF\xBB\xBF" ); // Lets spreadsheet programs read non-English text.
		self::line(
			$out,
			array(
				__( 'File name', 'broken-image-fixer' ),
				__( 'Image address', 'broken-image-fixer' ),
				__( 'Problem', 'broken-image-fixer' ),
				__( 'Reason', 'broken-image-fixer' ),
				__( 'Attachment ID', 'broken-image-fixer' ),
				__( 'Last checked', 'broken-image-fixer' ),
				__( 'Found in', 'broken-image-fixer' ),
				__( 'Field or line', 'broken-image-fixer' ),
				__( 'Content type', 'broken-image-fixer' ),
				__( 'Content ID', 'broken-image-fixer' ),
				__( 'Title', 'broken-image-fixer' ),
				__( 'Address as written', 'broken-image-fixer' ),
				__( 'Edit link', 'broken-image-fixer' ),
			)
		);
		$sources  = Report::sources();
		$image_id = 0;
		while ( true ) {
			$images = Report::images_after( $filters, $image_id, 200 );
			if ( ! $images ) {
				break;
			}
			$labels = array();
			foreach ( $images as $image ) {
				$image_id            = (int) $image->id;
				$labels[ $image_id ] = array(
					$image->filename,
					$image->url,
					Image_Status::label( $image->check_status ),
					Image_Status::reason( $image->detail ),
					$image->attachment_id ? $image->attachment_id : '',
					Admin::date( (string) $image->last_checked ),
				);
			}
			$after = array( 0, 0 );
			while ( true ) {
				$places = Report::places_of( array_keys( $labels ), $after[0], $after[1], 2000 );
				if ( ! $places ) {
					break;
				}
				foreach ( $places as $place ) {
					self::line(
						$out,
						array_merge(
							$labels[ (int) $place->image_id ],
							array(
								$sources[ $place->source_type ] ?? $place->source_type,
								...self::place_cells( $place ),
							)
						)
					);
				}
				$after = array( (int) $place->image_id, (int) $place->id );
			}
			flush();
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * Describes where one image is used.
	 *
	 * @param object $place Place row with the post's title.
	 * @return array Field, content type, ID, title, address as written and edit link.
	 */
	private static function place_cells( $place ): array {
		$location = (array) json_decode( $place->location_data, true );
		if ( in_array( $place->object_type, array( 'post', 'attachment' ), true ) && ! in_array( $place->post_type, Fields::STYLE_TYPES, true ) ) {
			$edited = 'product_variation' === $place->post_type && $place->post_parent ? $place->post_parent : $place->object_id;
			return array( 'attachment' === $place->object_type ? $location['size'] ?? '' : $place->field_key, $place->post_type, $place->object_id, (string) $place->post_title, $place->raw_reference, admin_url( 'post.php?post=' . (int) $edited . '&action=edit' ) );
		}
		$item = Items::describe( $place->object_type, (int) $place->object_id, $place->field_key, $location );
		return array( $item['detail'] ?? '', $item['type'] ?? '', '', $item['title'] ?? '', $place->raw_reference, $item['edit'] ?? '' );
	}

	/**
	 * Sends one scan summary.
	 */
	public static function json(): void {
		self::check( self::JSON_ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$scan = Scans::get( isset( $_GET['scan'] ) ? absint( $_GET['scan'] ) : 0 );
		if ( ! $scan || ! in_array( $scan['status'], array( 'completed', 'cancelled' ), true ) ) {
			wp_die( esc_html__( 'This scan no longer exists.', 'broken-image-fixer' ), '', array( 'response' => 404 ) );
		}
		self::headers( 'application/json', 'scan-' . $scan['id'] . '.json' );
		echo wp_json_encode( self::describe( $scan ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Scan details for export. Leaves out users, locks and server details.
	 *
	 * @param array $scan Scan.
	 */
	public static function describe( array $scan ): array {
		$iso = static function ( $date ) {
			return $date ? gmdate( 'c', strtotime( $date . ' UTC' ) ) : null;
		};
		return array(
			'plugin_version'   => COBIF_VERSION,
			'site'             => home_url(),
			'scan'             => $scan['id'],
			'type'             => $scan['type'],
			'status'           => $scan['status'],
			'started'          => $iso( $scan['started_at'] ),
			'finished'         => $iso( $scan['finished_at'] ),
			'working_seconds'  => $scan['active_seconds'],
			'scanned'          => $scan['config'],
			'items_read'       => $scan['items_done'],
			'items_skipped'    => $scan['state']['skip_count'] ?? 0,
			'uses_found'       => $scan['images_found'],
			'images_checked'   => $scan['images_checked'],
			'broken_found'     => $scan['broken_found'],
			'site_totals_then' => $scan['summary'],
		);
	}

	/**
	 * Writes one safe line.
	 *
	 * @param resource $out   Open stream.
	 * @param array    $cells Values.
	 */
	private static function line( $out, array $cells ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- Writes to an open stream. An empty escape character gives standard CSV.
		fputcsv( $out, array_map( array( self::class, 'safe_cell' ), $cells ), ',', '"', '' );
	}

	/**
	 * Stops spreadsheet programs from running a cell as a formula.
	 *
	 * @param mixed $value Cell.
	 */
	public static function safe_cell( $value ): string {
		$value = (string) $value;
		return preg_match( '/^[\s\x00]*[=+\-@]|^[\t\r\n]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Stops anyone without permission or a valid link.
	 *
	 * @param string $action Action name.
	 */
	private static function check( string $action ): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'broken-image-fixer' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Sends download headers.
	 *
	 * @param string $type Content type.
	 * @param string $name File name.
	 */
	private static function headers( string $type, string $name ): void {
		nocache_headers();
		header( 'Content-Type: ' . $type . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
	}
}
