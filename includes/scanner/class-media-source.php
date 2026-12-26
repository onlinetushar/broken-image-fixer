<?php
/**
 * Media Library.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Repositories\Results;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads small groups directly, so large scans do not fill the object cache.

/**
 * Reads image attachments in ID order.
 */
final class Media_Source {

	/**
	 * Counts image attachments.
	 */
	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type LIKE %s", $wpdb->posts, 'image/%' ) );
	}

	/**
	 * Finds the next IDs.
	 *
	 * @param int $after Last ID handled.
	 * @param int $limit Most IDs to return.
	 * @return int[]
	 */
	public static function next_ids( int $after, int $limit ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'attachment' AND post_status <> 'trash' AND post_mime_type LIKE %s AND ID > %d ORDER BY ID LIMIT %d", $wpdb->posts, 'image/%', $after, $limit ) ) );
	}

	/**
	 * Checks and records a group of attachments.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param int      $scan_id  Scan ID.
	 * @param int[]    $ids      Attachment IDs.
	 * @return array{found: int, checked: int, broken: int}
	 * @throws Scan_Error When the database fails.
	 */
	public static function scan( Recorder $recorder, int $scan_id, array $ids ): array {
		global $wpdb;
		$attachments = Attachments::load( $ids );
		if ( '' !== $wpdb->last_error ) {
			throw new Scan_Error( 'database' );
		}
		$references = array();
		foreach ( $attachments as $attachment ) {
			array_push( $references, ...$recorder->attachment_references( $attachment ) );
		}
		$counts = $recorder->record( $scan_id, $references );

		// A file restored since the last scan may still be marked broken where content uses it.
		$again = array();
		foreach ( Results::earlier_problems( $ids, $scan_id ) as $url ) {
			$image = $recorder->resolver->resolve( $url );
			if ( $image ) {
				$again[] = array(
					'image'      => $image,
					'attachment' => null,
					'deleted'    => false,
					'use'        => null,
				);
			}
		}
		if ( $again ) {
			$extra              = $recorder->record( $scan_id, $again );
			$counts['checked'] += $extra['checked'];
			$counts['broken']  += $extra['broken'];
		}

		Results::remove_unseen( 'attachment', $ids, array( 'media' ), $scan_id );
		return $counts;
	}
}
