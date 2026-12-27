<?php
/**
 * Checks stored images again.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Content_Source;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Scanner\Site_Source;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;
use ContentOcean\BrokenImageFixer\Validators\External_Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Brings results up to date without a full scan.
 */
final class Rechecker {

	/**
	 * Shared tools.
	 *
	 * @var Recorder
	 */
	private $recorder;

	/**
	 * Sets up the checker.
	 *
	 * @param Recorder $recorder Shared tools.
	 */
	public function __construct( Recorder $recorder ) {
		$this->recorder = $recorder;
	}

	/**
	 * Checks images again.
	 *
	 * @param object[] $rows     Image rows.
	 * @param bool     $repaired Whether a repair has just been made, so working images count as fixed.
	 * @return array<int, string> New condition by image ID.
	 */
	public function check( array $rows, bool $repaired = false ): array {
		$found = array();
		if ( External_Validator::is_on() ) {
			$external = array_filter( $rows, array( $this, 'is_external' ) );
			foreach ( $external ? $this->recorder->external()->recheck( $external ) : array() as $id => $result ) {
				$found[ $id ] = $result['status'];
			}
			foreach ( $external as $row ) {
				$found += array( (int) $row->id => $row->check_status );
			}
			$rows = array_diff_key( $rows, $external );
		}
		$same   = array();
		$images = array();
		$files  = array();
		$ids    = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row->id;
			$image = '' !== $row->url ? $this->recorder->resolver->resolve( $row->url ) : null;
			$own   = (int) $row->attachment_id;
			if ( ! $image ) {
				// Only the attachment ID is known, for example a featured image that was deleted.
				foreach ( Report::places( $id, 1 ) as $place ) {
					$own = 'attachment' === $place->object_type ? (int) $place->object_id : (int) $place->raw_reference;
				}
				$image = $this->recorder->resolver->from_attachment_id( $own );
			}
			$images[ $id ] = array( $image, $own, array() );
			$ids[]         = $own;
			if ( ! $own && '' !== $image['upload'] ) {
				$images[ $id ][2] = Attachments::possible_files( $image['upload'] );
				array_push( $files, ...$images[ $id ][2] );
			}
		}
		$by_file = $files ? Attachments::ids_by_file( $files ) : array();
		$records = Attachments::load( array_merge( $ids, array_values( $by_file ) ) );
		foreach ( $rows as $row ) {
			$id                          = (int) $row->id;
			list( $image, $own, $tries ) = $images[ $id ];
			$record                      = $records[ $own ] ?? null;
			if ( $record && '' === $row->url && '' !== $record['file'] ) {
				$image = $this->recorder->attachment_image( $record );
			}
			$check = $this->recorder->check( $image, $record, ( $own > 0 && ! $record ) || Image_Status::MISSING_ATTACHMENT === $row->check_status, (array) $row );
			foreach ( $check['attachment'] ? array() : $tries as $file ) {
				$other = isset( $by_file[ $file ] ) ? $records[ $by_file[ $file ] ] ?? null : null;
				$again = $other ? $this->recorder->validator->check( $image, $other ) : null;
				if ( $again && $again['attachment'] ) {
					$check = $again;
					break;
				}
			}
			$new        = Recorder::image_row( $image, $check, (array) $row );
			$resolution = $new['resolution'];
			if ( $repaired && 'open' === $row->resolution && Image_Status::HEALTHY !== $row->check_status && Image_Status::HEALTHY === $check['status'] ) {
				$resolution = 'fixed';
			}
			$found[ $id ] = $check['status'];
			if ( $check['status'] === $row->check_status && $new['detail'] === $row->detail && (int) $new['attachment'] === (int) $row->attachment_id && $resolution === $row->resolution ) {
				$same[] = $id;
			} else {
				Results::save_check( $id, $new, $resolution );
			}
		}
		Results::mark_checked( $same );
		return $found;
	}

	/**
	 * Checks stored images as part of a scan. Images on other websites are only marked, for the step that asks them.
	 *
	 * @param int[] $ids     Image IDs.
	 * @param int   $scan_id Scan ID.
	 * @param bool  $ask     Whether to ask other websites even if their last answer is still fresh.
	 * @return array{found: int, checked: int, broken: int}
	 */
	public function for_scan( array $ids, int $scan_id, bool $ask ): array {
		$rows   = Report::images( $ids );
		$counts = array(
			'found'   => 0,
			'checked' => count( $rows ),
			'broken'  => 0,
		);
		if ( External_Validator::is_on() ) {
			$external = array_filter( $rows, array( $this, 'is_external' ) );
			$rows     = array_diff_key( $rows, $external );
			if ( $ask && $external ) {
				Results::expire_external( array_map( 'intval', array_column( $external, 'id' ) ) );
			}
			$counts['checked'] -= count( $external );
		}
		foreach ( $this->check( $rows ) as $status ) {
			$counts['broken'] += in_array( $status, Image_Status::BROKEN, true ) ? 1 : 0;
		}
		Results::mark_seen( $ids, $scan_id );
		return $counts;
	}

	/**
	 * Whether an image is on another website.
	 *
	 * @param object $row Image row.
	 */
	public function is_external( $row ): bool {
		$image = '' !== $row->url ? $this->recorder->resolver->resolve( $row->url ) : null;
		return $image && Url_Resolver::EXTERNAL === $image['kind'];
	}

	/**
	 * Checks every stored image of an attachment, or one image without an attachment.
	 *
	 * @param int  $attachment Attachment ID, or 0.
	 * @param int  $image      Image ID.
	 * @param bool $repaired   Whether a repair has just been made.
	 */
	public function attachment_or_image( int $attachment, int $image, bool $repaired = true ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		$ids = $attachment ? array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE attachment_id = %d LIMIT 500', Database::table( 'images' ), $attachment ) ) ) : array();
		$this->check( Report::images( array_unique( array_merge( $ids, array( $image ) ) ) ), $repaired );
		Results::refresh_summary();
	}

	/**
	 * Reads an item again after it changed and settles the images involved.
	 *
	 * @param string $object_type post or site.
	 * @param int    $id          Object ID.
	 */
	public function item( string $object_type, int $id ): void {
		$before = Results::uses_in( $object_type, $id );
		$scan   = Scans::active();
		$scan   = $scan ? $scan : Scans::latest_finished();
		$scan   = $scan ? $scan['id'] : 0;

		$this->recorder->is_refresh = true;
		if ( 'site' === $object_type ) {
			Site_Source::scan( $this->recorder, $scan, $id );
		} else {
			Content_Source::scan( $this->recorder, array( 'sources' => Fields::POST_SOURCES ), $scan, array( $id ) );
		}
		$this->recorder->is_refresh = false;
		Results::settle( $before, Results::uses_in( $object_type, $id ) );
	}
}
