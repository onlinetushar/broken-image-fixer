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
 * Removes old backups, repair logs and unapproved plans in small groups.
 */
final class Cleanup {

	/**
	 * Runs one cleanup.
	 */
	public static function run(): void {
		global $wpdb;
		$end = microtime( true ) + 20;
		$now = time();
		$sql = function ( $seconds ) use ( $now ) {
			return gmdate( 'Y-m-d H:i:s', $now - $seconds );
		};
		Batches::delete_drafts( 0, $sql( DAY_IN_SECONDS ) );
		self::delete( 'backups', 'expires_at < %s', $sql( 0 ), $end );

		$old = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('completed', 'cancelled') AND finished_at < %s ORDER BY id LIMIT 200", Database::table( 'batches' ), $sql( DAY_IN_SECONDS * (int) Settings::get( 'log_days' ) ) ) );
		foreach ( $old as $id ) {
			foreach ( array( 'backups', 'operations' ) as $table ) {
				self::delete( $table, 'batch_id = %d', $id, $end );
			}
			if ( microtime( true ) >= $end ) {
				return; // The rest is removed tomorrow.
			}
			$wpdb->delete( Database::table( 'batches' ), array( 'id' => $id ) );
		}
	}

	/**
	 * Deletes matching rows a few at a time.
	 *
	 * @param string     $table Short table name.
	 * @param string     $where Fixed condition with one placeholder.
	 * @param string|int $value Value.
	 * @param float      $end   Time to stop.
	 */
	private static function delete( string $table, string $where, $value, float $end ): void {
		global $wpdb;
		do {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE $where LIMIT 500", Database::table( $table ), $value ) );
			if ( $ids ) {
				$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($marks)", array_merge( array( Database::table( $table ) ), $ids ) ) );
			}
		} while ( $ids && microtime( true ) < $end );
	}
}
