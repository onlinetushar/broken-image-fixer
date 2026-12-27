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
	const SUMMARY_OPTION = 'cobif_summary';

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
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, ref_hash, attachment_id, check_status, detail, resolution, last_scan_id, check_expires FROM %i WHERE ref_hash IN ($marks)", array_merge( array( Database::table( 'images' ) ), $chunk ) ), ARRAY_A );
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
			'(occurrence_hash, image_id, last_scan_id, source_type, object_type, object_id, post_type, field_key, location_data, raw_reference, content_hash, repair_support, ignored)',
			'(%s, %d, %d, %s, %s, %d, %s, %s, %s, %s, %s, %s, %d)',
			'image_id = VALUES(image_id), last_scan_id = VALUES(last_scan_id), post_type = VALUES(post_type), raw_reference = VALUES(raw_reference), content_hash = VALUES(content_hash), repair_support = VALUES(repair_support), ignored = VALUES(ignored)',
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
	 * Removes uses that were not found again in a source that has just been read in full.
	 *
	 * @param string $source  Source.
	 * @param int    $scan_id Scan ID.
	 */
	public static function remove_source( string $source, int $scan_id ): void {
		global $wpdb;
		$old = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE source_type = %s AND last_scan_id <> %d', Database::table( 'occurrences' ), $source, $scan_id ) );
		self::check_read();
		self::delete_occurrences( $old );
	}

	/**
	 * Removes uses that are gone from items read again after a repair.
	 *
	 * @param string   $object_type Object type.
	 * @param int[]    $ids         Objects read in full.
	 * @param string[] $sources     Sources read.
	 * @param string[] $keys        Hashes of the uses that remain.
	 */
	public static function remove_except( string $object_type, array $ids, array $sources, array $keys ): void {
		global $wpdb;
		$id_marks     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$source_marks = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT id, occurrence_hash FROM %i WHERE object_type = %s AND object_id IN ($id_marks) AND source_type IN ($source_marks)", array_merge( array( Database::table( 'occurrences' ), $object_type ), $ids, $sources ) ) );
		self::check_read();
		$keep = array_flip( $keys );
		$gone = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $keep[ $row->occurrence_hash ] ) ) {
				$gone[] = $row->id;
			}
		}
		self::delete_occurrences( $gone );
	}

	/**
	 * Lists images used by an item.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return int[]
	 */
	public static function images_in( string $object_type, int $object_id ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT image_id FROM %i WHERE object_type = %s AND object_id = %d', Database::table( 'occurrences' ), $object_type, $object_id ) ) );
	}

	/**
	 * Updates stored check results.
	 *
	 * @param int    $id         Image ID.
	 * @param array  $row        Row from Recorder::image_row().
	 * @param string $resolution New resolution.
	 */
	public static function save_check( int $id, array $row, string $resolution ): void {
		global $wpdb;
		$wpdb->update(
			Database::table( 'images' ),
			array(
				'check_status'  => $row['status'],
				'detail'        => $row['detail'],
				'attachment_id' => $row['attachment'],
				'resolution'    => $resolution,
				'last_checked'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Notes that images were checked and nothing changed.
	 *
	 * @param int[] $ids Image IDs.
	 */
	public static function mark_checked( array $ids ): void {
		global $wpdb;
		if ( $ids ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_checked = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Database::table( 'images' ), gmdate( 'Y-m-d H:i:s' ) ), $ids ) ) );
			self::check_read();
		}
	}

	/**
	 * Notes that images belong to a scan.
	 *
	 * @param int[] $ids     Image IDs.
	 * @param int   $scan_id Scan ID.
	 */
	public static function mark_seen( array $ids, int $scan_id ): void {
		global $wpdb;
		if ( $ids ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_scan_id = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Database::table( 'images' ), $scan_id ), $ids ) ) );
			self::check_read();
		}
	}

	/**
	 * Remembers which images are broken before a scan starts, to tell afterwards what is new.
	 */
	public static function note_broken(): void {
		global $wpdb;
		$rule = 'CASE WHEN occurrence_count > 0 AND ' . self::broken_rule() . ' THEN 1 ELSE 0 END';
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET was_broken = $rule WHERE was_broken <> $rule", array_merge( array( Database::table( 'images' ) ), Image_Status::BROKEN, Image_Status::BROKEN ) ) );
	}

	/**
	 * Counts what changed since note_broken().
	 *
	 * @return array{new_broken: int, now_working: int}
	 */
	public static function changes(): array {
		global $wpdb;
		$images = Database::table( 'images' );
		$rule   = Report::source_rule( 'i' );
		$counts = array(
			'new_broken'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i i WHERE was_broken = 0 AND occurrence_count > 0 AND ' . self::broken_rule() . $rule[0], array_merge( array( $images ), Image_Status::BROKEN, $rule[1] ) ) ),
			'now_working' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE was_broken = 1 AND check_status = %s', $images, Image_Status::HEALTHY ) ),
		);
		self::check_read();
		return $counts;
	}

	/**
	 * SQL for an image that needs attention. Its values are Image_Status::BROKEN.
	 */
	private static function broken_rule(): string {
		return "resolution = 'open' AND check_status IN (" . implode( ',', array_fill( 0, count( Image_Status::BROKEN ), '%s' ) ) . ')';
	}

	/**
	 * Counts stored images that should be checked again.
	 *
	 * @param array $config Scan configuration.
	 */
	public static function count_due( array $config ): int {
		global $wpdb;
		list( $where, $values ) = self::due( $config );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", array_merge( array( Database::table( 'images' ) ), $values ) ) );
	}

	/**
	 * Finds stored images that should be checked again and were not part of this scan yet.
	 *
	 * @param array $config  Scan configuration.
	 * @param int   $scan_id Scan ID.
	 * @param int   $after   Last image ID handled.
	 * @param int   $limit   Most to return.
	 * @return int[]
	 */
	public static function next_due( array $config, int $scan_id, int $after, int $limit ): array {
		global $wpdb;
		list( $where, $values ) = self::due( $config );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE $where AND last_scan_id <> %d AND id > %d ORDER BY id LIMIT %d", array_merge( array( Database::table( 'images' ) ), $values, array( $scan_id, $after, $limit ) ) ) ) );
	}

	/**
	 * Rule for images to check again: those with a problem, and in an incremental scan also those not checked for a while.
	 *
	 * @param array $config Scan configuration.
	 * @return array{0: string, 1: array} SQL with placeholders, and its values.
	 */
	private static function due( array $config ): array {
		$problems = array_merge( Image_Status::BROKEN, Image_Status::UNCLEAR );
		$where    = 'check_status IN (' . implode( ',', array_fill( 0, count( $problems ), '%s' ) ) . ')';
		$values   = $problems;
		if ( isset( $config['changes'] ) ) {
			$where   .= ' OR last_checked < %s';
			$values[] = $config['changes']['stale'];
			if ( in_array( 'external', $config['sources'], true ) ) {
				// Images on other websites whose answer is too old, or that were never asked about.
				$where   .= " OR check_expires < %s OR (check_expires IS NULL AND check_status = %s AND detail = 'external')";
				$values[] = gmdate( 'Y-m-d H:i:s' );
				$values[] = Image_Status::UNVERIFIED;
			}
		}
		return array( "occurrence_count > 0 AND ($where)", $values );
	}

	/**
	 * Saves what another website answered.
	 *
	 * @param int    $id     Image ID.
	 * @param string $status Condition.
	 * @param string $detail Reason code.
	 * @param int    $code   HTTP code.
	 * @param int    $keep   Seconds until the image may be checked again.
	 */
	public static function save_external( int $id, string $status, string $detail, int $code, int $keep ): void {
		global $wpdb;
		$wpdb->update(
			Database::table( 'images' ),
			array(
				'check_status'  => $status,
				'detail'        => $detail,
				'http_code'     => $code,
				'last_checked'  => gmdate( 'Y-m-d H:i:s' ),
				'check_expires' => gmdate( 'Y-m-d H:i:s', time() + $keep ),
			),
			array( 'id' => $id )
		);
		self::check_read();
	}

	/**
	 * Finds an image from this scan on another website that was never checked, or whose result is too old.
	 *
	 * @param int      $scan_id Scan ID.
	 * @param string[] $skip    Hosts to leave out.
	 * @return object|null
	 */
	public static function next_external( int $scan_id, array $skip ) {
		global $wpdb;
		$rule   = $skip ? ' AND host NOT IN (' . implode( ',', array_fill( 0, count( $skip ), '%s' ) ) . ')' : '';
		$values = array_merge( array( $scan_id ), $skip );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT id, url, host FROM %i WHERE check_status = %s AND resolution = 'open' AND detail = 'external' AND last_scan_id = %d$rule ORDER BY id LIMIT 1", array_merge( array( Database::table( 'images' ), Image_Status::UNVERIFIED ), $values ) ) );
		if ( ! $row ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, url, host FROM %i WHERE check_expires < %s AND resolution = 'open' AND last_scan_id = %d$rule ORDER BY check_expires LIMIT 1", array_merge( array( Database::table( 'images' ), gmdate( 'Y-m-d H:i:s' ) ), $values ) ) );
		}
		self::check_read();
		return $row;
	}

	/**
	 * Forgets when images on other websites were checked, so the next scan asks again.
	 *
	 * @param int[] $ids Image IDs, or none for all.
	 * @return int How many.
	 */
	public static function expire_external( array $ids = array() ): int {
		global $wpdb;
		$only = $ids ? ' AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')' : '';
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET check_expires = %s WHERE check_expires IS NOT NULL$only", array_merge( array( Database::table( 'images' ), '2000-01-01 00:00:00' ), $ids ) ) );
	}

	/**
	 * Changes one decision column of an image.
	 *
	 * @param int    $id     Image ID.
	 * @param string $column resolution or display_mode.
	 * @param string $value  New value.
	 */
	public static function set_choice( int $id, string $column, string $value ): void {
		global $wpdb;
		if ( in_array( $column, array( 'resolution', 'display_mode' ), true ) ) {
			$wpdb->update( Database::table( 'images' ), array( $column => $value ), array( 'id' => $id ) );
		}
	}

	/**
	 * Marks every use of an image in one field of an item as ignored, or not.
	 *
	 * @param object $place   Place row.
	 * @param bool   $ignored Whether to ignore.
	 */
	public static function set_place_ignored( $place, bool $ignored ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ignored = %d WHERE object_type = %s AND object_id = %d AND field_key = %s AND image_id = %d', Database::table( 'occurrences' ), $ignored ? 1 : 0, $place->object_type, $place->object_id, $place->field_key, $place->image_id ) );
		self::count_uses_of( array( (int) $place->image_id ) );
	}

	/**
	 * Brings the saved use counts of some images up to date.
	 *
	 * @param int[] $ids Image IDs.
	 */
	public static function count_uses_of( array $ids ): void {
		foreach ( array_unique( $ids ) as $id ) {
			self::count_uses( $id - 1, $id );
		}
	}

	/**
	 * Counts the uses of each image in one item, leaving out ignored places.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return array<int, int> Uses by image ID. Zero when every place is ignored.
	 */
	public static function uses_in( string $object_type, int $object_id ): array {
		global $wpdb;
		$found = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT image_id, SUM(ignored = 0) AS total FROM %i WHERE object_type = %s AND object_id = %d GROUP BY image_id', Database::table( 'occurrences' ), $object_type, $object_id ) ) as $row ) {
			$found[ (int) $row->image_id ] = (int) $row->total;
		}
		return $found;
	}

	/**
	 * Updates totals and marks images as fixed, or open again, after one item changed.
	 *
	 * Only the difference is added, because counting every use of a logo after each post would be very slow.
	 *
	 * @param array<int, int> $before From uses_in(), before the change.
	 * @param array<int, int> $after  From uses_in(), after the change.
	 */
	public static function settle( array $before, array $after ): void {
		global $wpdb;
		$images = Database::table( 'images' );
		$uses   = Database::table( 'occurrences' );
		$ids    = array();
		foreach ( array_keys( $before + $after ) as $id ) {
			$old = $before[ $id ] ?? 0;
			$new = $after[ $id ] ?? 0;
			if ( $old === $new && isset( $before[ $id ], $after[ $id ] ) ) {
				continue;
			}
			$ids[] = $id;
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET occurrence_count = GREATEST(0, CAST(occurrence_count AS SIGNED) + %d), content_count = GREATEST(0, CAST(content_count AS SIGNED) + %d) WHERE id = %d', $images, $new - $old, ( $new ? 1 : 0 ) - ( $old ? 1 : 0 ), $id ) );
		}
		if ( ! $ids ) {
			return;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// Counting a few uses is quick, and corrects any difference left by an interrupted worker.
		self::count_uses_of( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE id IN ($marks) AND occurrence_count < 50", array_merge( array( $images ), $ids ) ) ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET resolution = 'fixed' WHERE id IN ($marks) AND resolution = 'open' AND check_status <> %s AND occurrence_count = 0 AND NOT EXISTS (SELECT 1 FROM %i WHERE %i.image_id = %i.id)", array_merge( array( $images ), $ids, array( Image_Status::HEALTHY, $uses, $uses, $images ) ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET resolution = 'open' WHERE id IN ($marks) AND resolution = 'fixed' AND check_status <> %s AND occurrence_count > 0", array_merge( array( $images ), $ids, array( Image_Status::HEALTHY ) ) ) );
	}


	/**
	 * Works out the dashboard figures again and saves them.
	 */
	public static function refresh_summary(): array {
		$summary = self::summary();
		update_option( self::SUMMARY_OPTION, $summary, false );
		return $summary;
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
	 * Ignored places are left out, so an image ignored everywhere leaves the report.
	 *
	 * @param int $after First image ID, exclusive.
	 * @param int $end   Last image ID, inclusive.
	 */
	public static function count_uses( int $after, int $end ): void {
		global $wpdb;
		$images = Database::table( 'images' );
		$uses   = Database::table( 'occurrences' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET occurrence_count = (SELECT COUNT(*) FROM %i WHERE %i.image_id = %i.id AND ignored = 0), content_count = (SELECT COUNT(DISTINCT ' . self::item( '' ) . ") FROM %i WHERE %i.image_id = %i.id AND source_type <> 'media' AND ignored = 0) WHERE id > %d AND id <= %d", $images, $uses, $uses, $images, $uses, $uses, $images, $after, $end ) );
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
	 * @return array{ignored: int, fixed: int, external: int, images: int, uses: int, statuses: array<string, int>, broken: int, broken_uses: int, affected: int}
	 */
	public static function summary(): array {
		global $wpdb;
		$images   = Database::table( 'images' );
		$uses     = Database::table( 'occurrences' );
		$statuses = array();
		$rule     = Report::source_rule( 'i' );
		$groups   = array(
			'ignored' => 0,
			'fixed'   => 0,
		);
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT resolution, COUNT(*) AS total FROM %i WHERE resolution IN ('ignored', 'fixed') GROUP BY resolution", $images ) ) as $row ) {
			$groups[ $row->resolution ] = (int) $row->total;
		}
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT i.check_status, COUNT(*) AS total FROM %i i WHERE i.occurrence_count > 0 AND i.resolution = 'open'$rule[0] GROUP BY i.check_status", array_merge( array( $images ), $rule[1] ) ) ) as $row ) {
			$statuses[ $row->check_status ] = (int) $row->total;
		}
		$marks    = implode( ',', array_fill( 0, count( Image_Status::BROKEN ), '%s' ) );
		$affected = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS uses, COUNT(DISTINCT ' . self::item( 'o.' ) . ") AS items FROM %i i JOIN %i o ON o.image_id = i.id WHERE i.check_status IN ($marks) AND i.resolution = 'open' AND o.source_type <> 'media' AND o.ignored = 0$rule[2]", array_merge( array( $images, $uses ), Image_Status::BROKEN, $rule[3] ) ) );
		$total    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE source_type <> 'media'", $uses ) );
		$external = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i i WHERE i.check_status = %s AND i.resolution = 'open' AND i.occurrence_count > 0 AND i.detail = 'external'$rule[0]", array_merge( array( $images, Image_Status::UNVERIFIED ), $rule[1] ) ) );
		self::check_read();
		return $groups + array(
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
	 * SQL for one number per item, because SQLite cannot count two columns together.
	 *
	 * @param string $alias Table alias with a dot, or empty.
	 */
	private static function item( string $alias ): string {
		return "({$alias}object_id * 4 + CASE {$alias}object_type WHEN 'post' THEN 0 WHEN 'site' THEN 1 WHEN 'file' THEN 2 ELSE 3 END)";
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
