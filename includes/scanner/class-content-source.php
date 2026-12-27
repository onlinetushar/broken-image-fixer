<?php
/**
 * Posts, pages and other content types.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Repositories\Results;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads small groups directly, so large scans do not fill the object cache.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders.

/**
 * Reads posts in ID order: content, featured images and what other plugins store beside them.
 */
final class Content_Source {

	/**
	 * Counts items to read.
	 *
	 * @param array $config Scan configuration.
	 */
	public static function count( array $config ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . self::where( $config ), array_merge( array( $wpdb->posts ), self::values( $config ) ) ) );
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
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE ' . self::where( $config ) . ' AND ID > %d ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts ), self::values( $config ), array( $after, $limit ) ) ) ) );
	}

	/**
	 * Reads and records a group of items.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param array    $config   Scan configuration.
	 * @param int      $scan_id  Scan ID.
	 * @param int[]    $ids      Post IDs.
	 * @return array{found: int, checked: int, broken: int, keys: string[]}
	 * @throws Scan_Error When the database fails.
	 */
	public static function scan( Recorder $recorder, array $config, int $scan_id, array $ids ): array {
		$sources = array_values( array_intersect( Fields::POST_SOURCES, $config['sources'] ) );
		$found   = array();
		$styles  = false;
		foreach ( Fields::of_posts( $ids, $sources ) as $post ) {
			$styles = $styles || in_array( $post['type'], Fields::STYLE_TYPES, true );
			foreach ( $post['fields'] as list( $field, $raw ) ) {
				$found = array_merge( $found, $recorder->read_field( $field, $raw, $post['type'] ) );
			}
		}
		if ( in_array( 'content', $sources, true ) ) {
			$sources[] = 'css'; // Read together with content, but listed separately.
		}
		if ( $styles ) { // Read again after a repair.
			$sources[] = 'theme';
		}
		list( $references, $library ) = $recorder->field_references( $found );

		$counts = $recorder->record( $scan_id, $references );
		if ( $recorder->is_refresh ) {
			Results::remove_except( 'post', $ids, $sources, $counts['keys'] );
			return $counts;
		}
		Results::remove_unseen( 'post', $ids, $sources, $scan_id );
		if ( $library ) {
			Results::remove_unseen( 'attachment', $library, array( 'media' ), $scan_id );
		}
		return $counts;
	}

	/**
	 * Filter shared by counting and reading.
	 *
	 * @param array $config Scan configuration.
	 */
	private static function where( array $config ): string {
		return 'post_type IN (' . implode( ',', array_fill( 0, count( $config['post_types'] ), '%s' ) ) . ') AND post_status IN (' . implode( ',', array_fill( 0, count( $config['statuses'] ), '%s' ) ) . ')'
			. ( empty( $config['changes'] ) ? '' : ' AND (post_modified_gmt >= %s OR ID > %d)' ); // Imported posts can have an old date, but always a new ID.
	}

	/**
	 * Values for the filter.
	 *
	 * @param array $config Scan configuration.
	 */
	private static function values( array $config ): array {
		return array_merge( $config['post_types'], $config['statuses'], empty( $config['changes'] ) ? array() : array( $config['changes']['since'], $config['changes']['post'] ) );
	}
}
