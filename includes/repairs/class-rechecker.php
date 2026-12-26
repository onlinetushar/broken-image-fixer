<?php
/**
 * Checks stored images again.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Content_Source;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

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
					$own = 'post' === $place->object_type ? (int) $place->raw_reference : (int) $place->object_id;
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
		$found   = array();
		foreach ( $rows as $row ) {
			$id                          = (int) $row->id;
			list( $image, $own, $tries ) = $images[ $id ];
			$record                      = $records[ $own ] ?? null;
			if ( $record && '' === $row->url && '' !== $record['file'] ) {
				$image = $this->recorder->attachment_image( $record );
			}
			$check = $this->recorder->validator->check( $image, $record, ( $own > 0 && ! $record ) || Image_Status::MISSING_ATTACHMENT === $row->check_status );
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
			Results::save_check( $id, $new, $resolution );
			$found[ $id ] = $check['status'];
		}
		return $found;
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
	 * Reads a post again after it changed and settles the images involved.
	 *
	 * @param int $post_id Post ID.
	 */
	public function post( int $post_id ): void {
		$before = Results::uses_in( 'post', $post_id );
		$scan   = Scans::active();
		$scan   = $scan ? $scan : Scans::latest_finished();

		$this->recorder->is_refresh = true;
		Content_Source::scan( $this->recorder, array( 'sources' => array( 'content', 'featured' ) ), $scan ? $scan['id'] : 0, array( $post_id ) );
		$this->recorder->is_refresh = false;
		Results::settle( $before, Results::uses_in( 'post', $post_id ) );
	}
}
