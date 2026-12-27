<?php
/**
 * Media Library.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Repositories\Results;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads small groups directly, so large scans do not fill the object cache.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders. Every value goes through prepare().

/**
 * Reads image attachments in ID order.
 */
final class Media_Source {

	/**
	 * Counts image attachments.
	 *
	 * @param array $config Scan configuration.
	 */
	public static function count( array $config ): int {
		global $wpdb;
		list( $where, $values ) = self::where( $config );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i p WHERE $where", $values ) );
	}

	/**
	 * Finds the next IDs.
	 *
	 * @param array $config Scan configuration.
	 * @param int   $after  Last ID handled.
	 * @param int   $limit  Most IDs to return.
	 * @return int[]
	 */
	public static function next_ids( array $config, int $after, int $limit ): array {
		global $wpdb;
		list( $where, $values ) = self::where( $config );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p WHERE $where AND p.ID > %d ORDER BY p.ID LIMIT %d", array_merge( $values, array( $after, $limit ) ) ) ) );
	}

	/**
	 * Filter shared by counting and reading.
	 *
	 * An incremental scan reads new and edited items, and those whose files were broken or not looked at for a while.
	 * That finds files deleted straight from the server.
	 *
	 * @param array $config Scan configuration.
	 * @return array{0: string, 1: array} SQL with placeholders, and values that start with the table.
	 */
	private static function where( array $config ): array {
		global $wpdb;
		$where  = "p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.post_mime_type LIKE %s";
		$values = array( $wpdb->posts, 'image/%' );
		if ( ! empty( $config['changes'] ) ) {
			$where .= " AND (p.post_modified_gmt >= %s OR p.ID > %d OR EXISTS (SELECT 1 FROM %i o JOIN %i i ON i.id = o.image_id WHERE o.object_type = 'attachment' AND o.object_id = p.ID AND (i.last_checked < %s OR i.check_status <> 'healthy')))";
			array_push( $values, $config['changes']['since'], $config['changes']['post'], Database::table( 'occurrences' ), Database::table( 'images' ), $config['changes']['stale'] );
		}
		return array( $where, $values );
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
