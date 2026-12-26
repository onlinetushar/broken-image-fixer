<?php
/**
 * Repair batches.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repositories;

use ContentOcean\BrokenImageFixer\Database;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables. Progress and locks must never be cached.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders. Every value goes through prepare().

/**
 * Stores one repair or undo job.
 *
 * Statuses: planning, ready (waiting for approval), running, paused, completed, cancelled, failed.
 */
final class Batches {

	/**
	 * Seconds before an unresponsive worker's lock can be taken over.
	 */
	const LOCK_SECONDS = 120;

	/**
	 * Creates a batch.
	 *
	 * @param string $action Action name.
	 * @param array  $params What to do and to which images.
	 * @param string $status First status.
	 * @return int Batch ID, or 0 when it could not be saved.
	 */
	public static function create( string $action, array $params, string $status = 'planning' ): int {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$saved = $wpdb->insert(
			Database::table( 'batches' ),
			array(
				'batch_uuid' => wp_generate_uuid4(),
				'action'     => $action,
				'status'     => $status,
				'params'     => wp_json_encode( $params ),
				'state'      => wp_json_encode( self::empty_state() ),
				'created_by' => get_current_user_id(),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return $saved ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Progress of a new batch.
	 */
	private static function empty_state(): array {
		return array(
			'image'   => 0,
			'object'  => 0,
			'kind'    => 0,
			'used'    => false,
			'tries'   => 0,
			'bytes'   => 0,
			'objects' => 0,
			'images'  => 0,
			'chain'   => '',
			'error'   => '',
		);
	}

	/**
	 * Reads one batch.
	 *
	 * @param int $id Batch ID.
	 * @return array|null
	 */
	public static function get( int $id ) {
		global $wpdb;
		return self::prepare_row( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Database::table( 'batches' ), $id ), ARRAY_A ) );
	}

	/**
	 * Reads the running batch.
	 *
	 * @return array|null
	 */
	public static function running() {
		global $wpdb;
		return self::prepare_row( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'running' ORDER BY id LIMIT 1", Database::table( 'batches' ) ), ARRAY_A ) );
	}

	/**
	 * Reads approved batches, newest first.
	 *
	 * @param int $limit  Rows.
	 * @param int $offset Rows to skip.
	 * @return array[]
	 */
	public static function history( int $limit, int $offset = 0 ): array {
		global $wpdb;
		return array_map( array( self::class, 'prepare_row' ), $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status NOT IN ('planning', 'ready') ORDER BY id DESC LIMIT %d OFFSET %d", Database::table( 'batches' ), $limit, $offset ), ARRAY_A ) );
	}

	/**
	 * Counts approved batches.
	 */
	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status NOT IN ('planning', 'ready')", Database::table( 'batches' ) ) );
	}

	/**
	 * Takes the lock when it is free or expired.
	 *
	 * @param int $id Batch ID.
	 * @return string Lock token, or empty when another worker has it.
	 */
	public static function lock( int $id ): string {
		global $wpdb;
		$token = wp_generate_uuid4();
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE %i SET lock_token = %s, lock_expires = %s WHERE id = %d AND (lock_token = '' OR lock_expires < %s)", Database::table( 'batches' ), $token, gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS ), $id, gmdate( 'Y-m-d H:i:s' ) ) );
		return $taken ? $token : '';
	}

	/**
	 * Releases the lock.
	 *
	 * @param int    $id    Batch ID.
	 * @param string $token Lock token.
	 */
	public static function unlock( int $id, string $token ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET lock_token = '', lock_expires = NULL WHERE id = %d AND lock_token = %s", Database::table( 'batches' ), $id, $token ) );
	}

	/**
	 * Saves progress and renews the lock.
	 *
	 * @param array  $batch Batch, as returned by get().
	 * @param string $token Lock token.
	 * @return string Current status, or empty when another worker has taken over.
	 */
	public static function save( array $batch, string $token ): string {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, plan_hash = %s, total = %d, succeeded = %d, failed = %d, skipped = %d, lock_expires = %s, updated_at = %s WHERE id = %d AND lock_token = %s',
				Database::table( 'batches' ),
				wp_json_encode( $batch['state'] ),
				$batch['plan_hash'],
				$batch['total'],
				$batch['succeeded'],
				$batch['failed'],
				$batch['skipped'],
				gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS ),
				$now,
				$batch['id'],
				$token
			)
		);
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d AND lock_token = %s', Database::table( 'batches' ), $batch['id'], $token ) );
	}

	/**
	 * Changes the status, but only from an expected one.
	 *
	 * @param int      $id   Batch ID.
	 * @param string[] $from Allowed current statuses.
	 * @param string   $to   New status.
	 * @return bool Whether it changed.
	 */
	public static function change_status( int $id, array $from, string $to ): bool {
		global $wpdb;
		$marks    = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		$now      = gmdate( 'Y-m-d H:i:s' );
		$finished = in_array( $to, array( 'completed', 'cancelled' ), true ) ? ', finished_at = %s' : '';
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, updated_at = %s$finished WHERE id = %d AND status IN ($marks)", array_merge( array( Database::table( 'batches' ), $to, $now ), $finished ? array( $now ) : array(), array( $id ), $from ) ) );
	}

	/**
	 * Deletes batches that were planned but never approved.
	 *
	 * @param int    $user_id Owner, or 0 for everyone.
	 * @param string $before  UTC date.
	 */
	public static function delete_drafts( int $user_id, string $before ): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('planning', 'ready') AND (created_by = %d OR 0 = %d) AND updated_at <= %s LIMIT 100", Database::table( 'batches' ), $user_id, $user_id, $before ) );
		foreach ( $ids as $id ) {
			$wpdb->delete( Database::table( 'operations' ), array( 'batch_id' => $id ) );
			$wpdb->delete( Database::table( 'batches' ), array( 'id' => $id ) );
		}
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
		foreach ( array( 'id', 'total', 'succeeded', 'failed', 'skipped', 'created_by' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		$row['params'] = (array) json_decode( $row['params'], true );
		$row['state']  = array_merge( self::empty_state(), (array) json_decode( (string) $row['state'], true ) );
		return $row;
	}
}
