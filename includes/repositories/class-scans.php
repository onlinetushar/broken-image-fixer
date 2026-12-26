<?php
/**
 * Scan records.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repositories;

use ContentOcean\BrokenImageFixer\Database;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables. Progress and locks must never be cached.

/**
 * Stores scans, their progress and the lock that keeps two workers apart.
 */
final class Scans {

	/**
	 * Seconds before an unresponsive worker's lock can be taken over. Renewed after every batch.
	 */
	const LOCK_SECONDS = 60;

	/**
	 * Creates a scan unless one is already active.
	 *
	 * The unique "active" column makes this safe when two people start a scan at once.
	 *
	 * @param string $type   Scan type.
	 * @param array  $config Scan configuration.
	 * @param array  $state  Starting state.
	 * @param int    $total  Items to read.
	 * @return int Scan ID, or 0 when another scan is active or the scan could not be saved.
	 */
	public static function create( string $type, array $config, array $state, int $total ): int {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (type, status, active, phase, config, cursor_state, items_total, started_by, started_at, updated_at) VALUES (%s, 'running', 1, %s, %s, %s, %d, %d, %s, %s)",
				Database::table( 'scans' ),
				$type,
				$state['phases'][0],
				wp_json_encode( $config ),
				wp_json_encode( $state ),
				$total,
				get_current_user_id(),
				$now,
				$now
			)
		);
		return $added ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Reads one scan.
	 *
	 * @param int $id Scan ID.
	 * @return array|null
	 */
	public static function get( int $id ) {
		global $wpdb;
		return self::prepare_row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Database::table( 'scans' ), $id ), ARRAY_A ) );
	}

	/**
	 * Reads the active scan: running, paused, stopping or waiting for a retry.
	 *
	 * @return array|null
	 */
	public static function active() {
		global $wpdb;
		return self::prepare_row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE active = 1', Database::table( 'scans' ) ), ARRAY_A ) );
	}

	/**
	 * Reads the newest finished scan.
	 *
	 * @return array|null
	 */
	public static function latest_finished() {
		global $wpdb;
		return self::prepare_row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE active IS NULL ORDER BY id DESC LIMIT 1', Database::table( 'scans' ) ), ARRAY_A ) );
	}

	/**
	 * Reads the newest finished scans.
	 *
	 * @param int $limit Most rows to return.
	 * @return array[]
	 */
	public static function history( int $limit ): array {
		global $wpdb;
		return array_map( array( self::class, 'prepare_row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE active IS NULL ORDER BY id DESC LIMIT %d', Database::table( 'scans' ), $limit ), ARRAY_A ) );
	}

	/**
	 * Takes the lock when it is free or expired.
	 *
	 * @param int $id Scan ID.
	 * @return string Lock token, or empty when another worker has it.
	 */
	public static function lock( int $id ): string {
		global $wpdb;
		$token = wp_generate_uuid4();
		$taken = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET lock_token = %s, lock_expires = %s WHERE id = %d AND status IN ('running', 'cancelling') AND (lock_token = '' OR lock_expires < %s)",
				Database::table( 'scans' ),
				$token,
				gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS ),
				$id,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return $taken ? $token : '';
	}

	/**
	 * Releases the lock.
	 *
	 * @param int    $id    Scan ID.
	 * @param string $token Lock token.
	 */
	public static function unlock( int $id, string $token ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET lock_token = '', lock_expires = NULL WHERE id = %d AND lock_token = %s", Database::table( 'scans' ), $id, $token ) );
	}

	/**
	 * Saves progress and renews the lock.
	 *
	 * @param array  $scan  Scan, as returned by get().
	 * @param string $token Lock token.
	 * @return string Current status, or empty when another worker has taken over.
	 */
	public static function save( array $scan, string $token ): string {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET phase = %s, cursor_state = %s, items_done = %d, images_found = %d, images_checked = %d, broken_found = %d, active_seconds = %d, last_error = %s, lock_expires = %s, updated_at = %s WHERE id = %d AND lock_token = %s',
				Database::table( 'scans' ),
				$scan['phase'],
				wp_json_encode( $scan['state'] ),
				$scan['items_done'],
				$scan['images_found'],
				$scan['images_checked'],
				$scan['broken_found'],
				(int) $scan['state']['seconds'],
				$scan['last_error'],
				gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS ),
				gmdate( 'Y-m-d H:i:s' ),
				$scan['id'],
				$token
			)
		);
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d AND lock_token = %s', Database::table( 'scans' ), $scan['id'], $token ) );
	}

	/**
	 * Changes the status, but only from an expected one.
	 *
	 * @param int      $id   Scan ID.
	 * @param string[] $from Allowed current statuses.
	 * @param string   $to   New status.
	 * @return bool Whether it changed.
	 */
	public static function change_status( int $id, array $from, string $to ): bool {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only placeholders.
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND active = 1 AND status IN ($marks)", array_merge( array( Database::table( 'scans' ), $to, gmdate( 'Y-m-d H:i:s' ), $id ), $from ) ) );
	}

	/**
	 * Closes a scan and stores its final figures.
	 *
	 * @param array  $scan    Scan.
	 * @param string $token   Lock token.
	 * @param string $status  completed or cancelled.
	 * @param array  $summary Final figures.
	 */
	public static function finish( array $scan, string $token, string $status, array $summary ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, active = NULL, phase = '', images_found = %d, images_checked = %d, broken_found = %d, summary = %s, lock_token = '', lock_expires = NULL, updated_at = %s, finished_at = %s WHERE id = %d AND lock_token = %s",
				Database::table( 'scans' ),
				$status,
				$scan['images_found'],
				$scan['images_checked'],
				$scan['broken_found'],
				wp_json_encode( $summary ),
				$now,
				$now,
				$scan['id'],
				$token
			)
		);
	}

	/**
	 * Decodes a database row.
	 *
	 * @param array|null $row Row.
	 * @return array|null
	 */
	private static function prepare_row( $row ) {
		if ( ! $row ) {
			return null;
		}
		foreach ( array( 'id', 'items_done', 'items_total', 'images_found', 'images_checked', 'broken_found', 'active_seconds', 'started_by' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		$row['config']  = (array) json_decode( $row['config'], true );
		$row['state']   = (array) json_decode( $row['cursor_state'], true );
		$row['summary'] = (array) json_decode( (string) $row['summary'], true );
		unset( $row['cursor_state'] );
		return $row;
	}
}
