<?php
/**
 * Scan results.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repositories;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Error;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables, written in bulk during scans.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders. Every value goes through prepare().

/**
 * Stores each unique image once, and every place it is used.
 *
 * Unique keys make every write safe to repeat after an interruption.
 */
final class Results {

	const ROWS_PER_QUERY = 200;

	/**
	 * Finds stored images.
	 *
	 * @param string[] $hashes Image hashes.
	 * @return array<string, array> Rows keyed by hash.
	 */
	public static function images( array $hashes ): array {
		global $wpdb;
		$found = array();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, ref_hash, attachment_id, check_status, detail, resolution, last_scan_id FROM %i WHERE ref_hash IN ($marks)", array_merge( array( Database::table( 'images' ) ), $chunk ) ), ARRAY_A );
			self::check_read();
			foreach ( $rows as $row ) {
				$found[ $row['ref_hash'] ] = $row;
			}
		}
		return $found;
	}

	/**
	 * Adds or updates images.
	 *
	 * Each counts as used until the scan adds up exact figures, so results can be viewed early.
	 *
	 * @param array[] $images  Rows with hash, url, host, filename, attachment, status, detail and resolution.
	 * @param int     $scan_id Scan ID.
	 */
	public static function save_images( array $images, int $scan_id ): void {
		$now  = gmdate( 'Y-m-d H:i:s' );
		$rows = array();
		foreach ( $images as $image ) {
			$rows[] = array( $image['hash'], $image['url'], $image['host'], $image['filename'], $image['attachment'], $image['status'], $image['detail'], $image['resolution'], $scan_id, $now, $now );
		}
		self::upsert(
			'images',
			'(ref_hash, url, host, filename, attachment_id, check_status, detail, resolution, last_scan_id, first_seen, last_checked, occurrence_count)',
			'(%s, %s, %s, %s, %d, %s, %s, %s, %d, %s, %s, 1)',
			'attachment_id = VALUES(attachment_id), check_status = VALUES(check_status), detail = VALUES(detail), resolution = VALUES(resolution), last_scan_id = VALUES(last_scan_id), last_checked = VALUES(last_checked), occurrence_count = CASE WHEN occurrence_count = 0 THEN 1 ELSE occurrence_count END',
			$rows
		);
	}

	/**
	 * Adds or updates places where images are used.
	 *
	 * @param array[] $rows Values in column order.
	 */
	public static function save_occurrences( array $rows ): void {
		self::upsert(
			'occurrences',
			'(occurrence_hash, image_id, last_scan_id, source_type, object_type, object_id, post_type, field_key, location_data, raw_reference, content_hash, repair_support)',
			'(%s, %d, %d, %s, %s, %d, %s, %s, %s, %s, %s, %s)',
			'image_id = VALUES(image_id), last_scan_id = VALUES(last_scan_id), post_type = VALUES(post_type), raw_reference = VALUES(raw_reference), content_hash = VALUES(content_hash), repair_support = VALUES(repair_support)',
			$rows
		);
	}

	/**
	 * Removes uses that were not found again in items that have just been read.
	 *
	 * @param string   $object_type Object type.
	 * @param int[]    $ids         Objects read in full.
	 * @param string[] $sources     Sources read. Uses from other sources are kept.
	 * @param int      $scan_id     Scan ID.
	 */
	public static function remove_unseen( string $object_type, array $ids, array $sources, int $scan_id ): void {
		global $wpdb;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$id_marks     = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$source_marks = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
			$old          = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE object_type = %s AND object_id IN ($id_marks) AND source_type IN ($source_marks) AND last_scan_id <> %d", array_merge( array( Database::table( 'occurrences' ), $object_type ), $chunk, $sources, array( $scan_id ) ) ) );
			self::check_read();
			self::delete_occurrences( $old );
		}
	}

	/**
	 * Addresses of images that an earlier scan found broken for these attachments, not yet checked in this scan.
	 *
	 * @param int[] $attachments Attachment IDs.
	 * @param int   $scan_id     Scan ID.
	 * @return string[]
	 */
	public static function earlier_problems( array $attachments, int $scan_id ): array {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $attachments ), '%d' ) );
		$urls  = $wpdb->get_col( $wpdb->prepare( "SELECT url FROM %i WHERE attachment_id IN ($marks) AND last_scan_id <> %d AND check_status <> %s AND url <> ''", array_merge( array( Database::table( 'images' ) ), $attachments, array( $scan_id, Image_Status::HEALTHY ) ) ) );
		self::check_read();
		return $urls;
	}

	/**
	 * Missing local files from this scan that are not linked to an attachment yet.
	 *
	 * @param int $scan_id Scan ID.
	 * @param int $after   Last image ID handled.
	 * @param int $limit   Most rows to return.
	 * @return array[]
	 */
	public static function unlinked( int $scan_id, int $after, int $limit ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, resolution FROM %i WHERE check_status = %s AND id > %d AND attachment_id = 0 AND last_scan_id = %d ORDER BY id LIMIT %d', Database::table( 'images' ), Image_Status::BROKEN_LOCAL, $after, $scan_id, $limit ), ARRAY_A );
		self::check_read();
		return $rows;
	}

	/**
	 * Finds the end of the next group of rows, which stays small even when IDs have large gaps.
	 *
	 * @param string $table Short table name.
	 * @param int    $after Last ID handled.
	 * @param int    $limit Group size.
	 * @return int 0 when nothing is left.
	 */
	public static function group_end( string $table, int $after, int $limit ): int {
		global $wpdb;
		$end = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM (SELECT id FROM %i WHERE id > %d ORDER BY id LIMIT %d) next_rows', Database::table( $table ), $after, $limit ) );
		self::check_read();
		return $end;
	}

	/**
	 * Removes uses in content that was deleted or moved to the bin.
	 *
	 * @param int $after   First ID, exclusive.
	 * @param int $end     Last ID, inclusive.
	 * @param int $scan_id Scan ID.
	 */
	public static function remove_deleted_content( int $after, int $end, int $scan_id ): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT o.id FROM %i o LEFT JOIN %i p ON p.ID = o.object_id WHERE o.id > %d AND o.id <= %d AND o.last_scan_id <> %d AND o.object_type IN ('post', 'attachment') AND (p.ID IS NULL OR p.post_status IN ('trash', 'auto-draft'))", Database::table( 'occurrences' ), $wpdb->posts, $after, $end, $scan_id ) );
		self::check_read();
		self::delete_occurrences( $ids );
	}

	/**
	 * Saves how often each image in a group is used. Media Library records are not uses in content.
	 *
	 * @param int $after First image ID, exclusive.
	 * @param int $end   Last image ID, inclusive.
	 */
	public static function count_uses( int $after, int $end ): void {
		global $wpdb;
		$images = Database::table( 'images' );
		$uses   = Database::table( 'occurrences' );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET occurrence_count = (SELECT COUNT(*) FROM %i WHERE %i.image_id = %i.id), content_count = (SELECT COUNT(DISTINCT object_id) FROM %i WHERE %i.image_id = %i.id AND source_type <> 'media') WHERE id > %d AND id <= %d", $images, $uses, $uses, $images, $uses, $uses, $images, $after, $end ) );
		self::check_read();
	}

	/**
	 * Counts what one scan covered.
	 *
	 * @param int $scan_id Scan ID.
	 * @return array{images_found: int, images_checked: int, broken_found: int}
	 */
	public static function scan_counts( int $scan_id ): array {
		global $wpdb;
		$marks  = implode( ',', array_fill( 0, count( Image_Status::BROKEN ), '%s' ) );
		$counts = array(
			'images_found'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_scan_id = %d', Database::table( 'occurrences' ), $scan_id ) ),
			'images_checked' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE last_scan_id = %d', Database::table( 'images' ), $scan_id ) ),
			'broken_found'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE last_scan_id = %d AND check_status IN ($marks)", array_merge( array( Database::table( 'images' ), $scan_id ), Image_Status::BROKEN ) ) ),
		);
		self::check_read();
		return $counts;
	}

	/**
	 * Current figures for the dashboard, from every image still in use.
	 *
	 * @return array{external: int, images: int, uses: int, statuses: array<string, int>, broken: int, broken_uses: int, affected: int}
	 */
	public static function summary(): array {
		global $wpdb;
		$images   = Database::table( 'images' );
		$uses     = Database::table( 'occurrences' );
		$statuses = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT check_status, COUNT(*) AS total FROM %i WHERE occurrence_count > 0 AND resolution = 'open' GROUP BY check_status", $images ) ) as $row ) {
			$statuses[ $row->check_status ] = (int) $row->total;
		}
		$marks    = implode( ',', array_fill( 0, count( Image_Status::BROKEN ), '%s' ) );
		$affected = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS uses, COUNT(DISTINCT o.object_id) AS items FROM %i i JOIN %i o ON o.image_id = i.id WHERE i.check_status IN ($marks) AND i.resolution = 'open' AND o.source_type <> 'media'", array_merge( array( $images, $uses ), Image_Status::BROKEN ) ) );
		$total    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE source_type <> 'media'", $uses ) );
		$external = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE check_status = %s AND resolution = 'open' AND occurrence_count > 0 AND detail = 'external'", $images, Image_Status::UNVERIFIED ) );
		self::check_read();
		return array(
			'external'    => $external,
			'images'      => array_sum( $statuses ),
			'uses'        => $total,
			'statuses'    => $statuses,
			'broken'      => array_sum( array_intersect_key( $statuses, array_flip( Image_Status::BROKEN ) ) ),
			'broken_uses' => (int) $affected->uses,
			'affected'    => (int) $affected->items,
		);
	}

	/**
	 * Deletes uses by ID.
	 *
	 * @param array $ids Occurrence IDs.
	 */
	private static function delete_occurrences( array $ids ): void {
		global $wpdb;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($marks)", array_merge( array( Database::table( 'occurrences' ) ), $chunk ) ) );
			self::check_read();
		}
	}

	/**
	 * Inserts rows in groups and updates those that exist.
	 *
	 * @param string  $table   Short table name.
	 * @param string  $columns Fixed column list.
	 * @param string  $marks   Fixed placeholders for one row.
	 * @param string  $update  Fixed update rule.
	 * @param array[] $rows    Values in column order.
	 * @throws Scan_Error When rows could not be saved.
	 */
	private static function upsert( string $table, string $columns, string $marks, string $update, array $rows ): void {
		global $wpdb;
		foreach ( array_chunk( $rows, self::ROWS_PER_QUERY ) as $chunk ) {
			$values = implode( ', ', array_fill( 0, count( $chunk ), $marks ) );
			$saved  = $wpdb->query( $wpdb->prepare( "INSERT INTO %i $columns VALUES $values ON DUPLICATE KEY UPDATE $update", array_merge( array( Database::table( $table ) ), ...$chunk ) ) );
			if ( false === $saved ) {
				throw new Scan_Error( 'database' );
			}
		}
	}

	/**
	 * Stops the batch when the last query failed, so an error is never read as "nothing found".
	 *
	 * @throws Scan_Error When it failed.
	 */
	private static function check_read(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new Scan_Error( 'database' );
		}
	}
}
