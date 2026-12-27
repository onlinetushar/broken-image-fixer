<?php
/**
 * Data retention.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repositories\Batches;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders.

/**
 * Removes old backups, repair logs, unapproved plans, scan records and results that no content uses, in small groups.
 */
final class Cleanup {

	/**
	 * Runs one cleanup. What does not fit in 20 seconds is removed the next day.
	 */
	public static function run(): void {
		global $wpdb;
		$end = microtime( true ) + 20;
		Batches::delete_drafts( 0, self::ago( 1 ) );
		foreach ( self::rules() as $name => list( $table, $where, $values ) ) {
			if ( 'repairs' !== $name ) {
				self::delete( $table, $where, $values, $end );
				continue;
			}
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE $where ORDER BY id LIMIT 200", array_merge( array( Database::table( $table ) ), $values ) ) ) as $id ) {
				foreach ( array( 'backups', 'operations' ) as $part ) {
					self::delete( $part, 'batch_id = %d', array( $id ), $end );
				}
				if ( microtime( true ) >= $end ) {
					return;
				}
				$wpdb->delete( Database::table( $table ), array( 'id' => $id ) );
			}
		}
	}

	/**
	 * Counts what a cleanup would remove now.
	 *
	 * @return array<string, int> Keys: backups, repairs, scans, images.
	 */
	public static function preview(): array {
		global $wpdb;
		$counts = array();
		foreach ( self::rules() as $name => list( $table, $where, $values ) ) {
			$counts[ $name ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", array_merge( array( Database::table( $table ) ), $values ) ) );
		}
		return $counts;
	}

	/**
	 * Names of what a cleanup removes.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'backups' => __( 'Backups past their date', 'broken-image-fixer' ),
			'repairs' => __( 'Old repairs in Fix History', 'broken-image-fixer' ),
			'scans'   => __( 'Old scans in Scan history', 'broken-image-fixer' ),
			'images'  => __( 'Old results that no content uses', 'broken-image-fixer' ),
		);
	}

	/**
	 * What may be removed.
	 *
	 * @return array<string, array{0: string, 1: string, 2: array}> Table, condition and values.
	 */
	private static function rules(): array {
		global $wpdb;
		$logs = self::ago( (int) Settings::get( 'log_days' ) );
		$keep = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE active IS NULL ORDER BY id DESC LIMIT 1 OFFSET %d', Database::table( 'scans' ), (int) Settings::get( 'scan_history' ) - 1 ) );
		return array(
			'backups' => array( 'backups', 'expires_at < %s', array( self::ago( 0 ) ) ),
			'repairs' => array( 'batches', "status IN ('completed', 'cancelled') AND finished_at < %s", array( $logs ) ),
			'scans'   => array( 'scans', 'active IS NULL AND id < %d', array( $keep ) ),
			// Images that are ignored or hidden are kept, because someone decided that.
			'images'  => array( 'images', "occurrence_count = 0 AND last_checked < %s AND resolution <> 'ignored' AND display_mode = 'normal' AND id NOT IN (SELECT image_id FROM %i)", array( $logs, Database::table( 'occurrences' ) ) ),
		);
	}

	/**
	 * UTC date some days ago.
	 *
	 * @param int $days Days.
	 */
	private static function ago( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/**
	 * Deletes matching rows a few at a time.
	 *
	 * @param string $table  Short table name.
	 * @param string $where  Fixed condition with placeholders.
	 * @param array  $values Values.
	 * @param float  $end    Time to stop.
	 */
	private static function delete( string $table, string $where, array $values, float $end ): void {
		global $wpdb;
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE $where LIMIT 500", array_merge( array( Database::table( $table ) ), $values ) ) );
			if ( $ids ) {
				$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($marks)", array_merge( array( Database::table( $table ) ), $ids ) ) );
			}
		} while ( $ids && microtime( true ) < $end );
	}
}
