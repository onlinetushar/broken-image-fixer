<?php
/**
 * Repair operations and backups.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repositories;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables. Repairs must see current rows.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders. Every value goes through prepare().

/**
 * Stores each planned change and what became of it.
 *
 * Statuses: planned, applied, skipped, conflict, failed, cancelled, undone.
 */
final class Operations {

	const STATUSES = array( 'planned', 'applied', 'skipped', 'conflict', 'failed', 'cancelled', 'undone' );

	/**
	 * Saves a planned operation. The unique key makes repeating this safe.
	 *
	 * @param int   $batch_id Batch ID.
	 * @param array $op       Operation, with location as an array.
	 * @return bool Whether it is new.
	 */
	public static function add( int $batch_id, array $op ): bool {
		global $wpdb;
		$op += array(
			'image_id'     => 0,
			'field_key'    => '',
			'status'       => 'planned',
			'old_fragment' => '',
			'new_fragment' => '',
			'reversible'   => 1,
			'message_code' => '',
			'content_hash' => '',
			'location'     => array(),
			'key'          => '',
		);
		$key = hash( 'sha256', implode( '|', array( $batch_id, $op['object_type'], $op['object_id'], $op['field_key'], $op['key'] ) ) );
		return (bool) $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (batch_id, idempotency_key, image_id, object_type, object_id, field_key, location_data, content_hash, operation, status, old_fragment, new_fragment, reversible, message_code, created_by, created_at, applied_at) VALUES (%d, %s, %d, %s, %d, %s, %s, %s, %s, %s, %s, %s, %d, %s, %d, %s, NULL)',
				Database::table( 'operations' ),
				$batch_id,
				$key,
				$op['image_id'],
				$op['object_type'],
				$op['object_id'],
				$op['field_key'],
				wp_json_encode( $op['location'] ),
				$op['content_hash'],
				$op['operation'],
				$op['status'],
				$op['old_fragment'],
				$op['new_fragment'],
				$op['reversible'],
				$op['message_code'],
				get_current_user_id(),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * Reads the next planned operations. Changes to the same item are returned together, so it is saved once.
	 *
	 * @param int $batch_id Batch ID.
	 * @return array[]
	 */
	public static function next_group( int $batch_id ): array {
		global $wpdb;
		$table = Database::table( 'operations' );
		$first = $wpdb->get_row( $wpdb->prepare( "SELECT object_type, object_id FROM %i WHERE batch_id = %d AND status = 'planned' ORDER BY id LIMIT 1", $table, $batch_id ) );
		if ( ! $first ) {
			return array();
		}
		return self::decode( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE batch_id = %d AND object_type = %s AND object_id = %d AND status = 'planned' ORDER BY id", $table, $batch_id, $first->object_type, $first->object_id ), ARRAY_A ) );
	}

	/**
	 * Reads every operation on one item in a batch.
	 *
	 * @param int    $batch_id    Batch ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return array[]
	 */
	public static function for_object( int $batch_id, string $object_type, int $object_id ): array {
		global $wpdb;
		return self::decode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE batch_id = %d AND object_type = %s AND object_id = %d ORDER BY id', Database::table( 'operations' ), $batch_id, $object_type, $object_id ), ARRAY_A ) );
	}

	/**
	 * Reads operations by ID.
	 *
	 * @param int[] $ids Operation IDs.
	 * @return array[] Keyed by ID.
	 */
	public static function by_id( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return array_column( self::decode( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ($marks) ORDER BY id", array_merge( array( Database::table( 'operations' ) ), $ids ) ), ARRAY_A ) ), null, 'id' );
	}

	/**
	 * Reads the applied changes to one field in a batch, in planned order.
	 *
	 * @param int    $batch_id    Batch ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $field       Field name.
	 * @return array[]
	 */
	public static function applied_to( int $batch_id, string $object_type, int $object_id, string $field ): array {
		global $wpdb;
		return self::decode( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE batch_id = %d AND object_type = %s AND object_id = %d AND field_key = %s AND status = 'applied' ORDER BY id", Database::table( 'operations' ), $batch_id, $object_type, $object_id, $field ), ARRAY_A ) );
	}

	/**
	 * Lists a batch's operations.
	 *
	 * @param int    $batch_id Batch ID.
	 * @param string $status   Status, or empty for all.
	 * @param int    $after    Last ID handled.
	 * @param int    $limit    Rows.
	 * @param int    $offset   Rows to skip.
	 * @return array[]
	 */
	public static function page( int $batch_id, string $status, int $after, int $limit, int $offset = 0 ): array {
		global $wpdb;
		$filter = '' === $status ? '' : ' AND status = %s';
		return self::decode( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE batch_id = %d$filter AND id > %d ORDER BY id LIMIT %d OFFSET %d", array_merge( array( Database::table( 'operations' ), $batch_id ), '' === $status ? array() : array( $status ), array( $after, $limit, $offset ) ) ), ARRAY_A ) );
	}

	/**
	 * Counts a batch's operations by status.
	 *
	 * @param int $batch_id Batch ID.
	 * @return array<string, int>
	 */
	public static function counts( int $batch_id ): array {
		global $wpdb;
		$found = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE batch_id = %d GROUP BY status', Database::table( 'operations' ), $batch_id ) ) as $row ) {
			$found[ $row->status ] = (int) $row->total;
		}
		return $found;
	}

	/**
	 * Which of these objects already have operations in a batch.
	 *
	 * @param int    $batch_id    Batch ID.
	 * @param string $object_type Object type.
	 * @param int[]  $ids         Object IDs.
	 * @return int[]
	 */
	public static function planned_objects( int $batch_id, string $object_type, array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM %i WHERE batch_id = %d AND object_type = %s AND object_id IN ($marks)", array_merge( array( Database::table( 'operations' ), $batch_id, $object_type ), $ids ) ) ) );
	}

	/**
	 * Records what happened to a group of operations, in one step.
	 *
	 * @param int[]  $ids     Operation IDs.
	 * @param string $status  New status.
	 * @param string $message Reason code.
	 */
	public static function mark( array $ids, string $status, string $message = '' ): void {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$date  = array(
			'applied' => ', applied_at = %s',
			'undone'  => ', undone_at = %s',
		)[ $status ] ?? '';
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, message_code = %s$date WHERE id IN ($marks)", array_merge( array( Database::table( 'operations' ), $status, $message ), $date ? array( gmdate( 'Y-m-d H:i:s' ) ) : array(), $ids ) ) );
	}

	/**
	 * Saves what an operation really produced, when that is known only afterwards.
	 *
	 * @param int    $id    Operation ID.
	 * @param string $value New value.
	 */
	public static function set_result( int $id, string $value ): void {
		global $wpdb;
		$wpdb->update( Database::table( 'operations' ), array( 'new_fragment' => $value ), array( 'id' => $id ) );
	}

	/**
	 * Marks operations that were never started.
	 *
	 * @param int $batch_id Batch ID.
	 */
	public static function cancel_planned( int $batch_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled' WHERE batch_id = %d AND status = 'planned'", Database::table( 'operations' ), $batch_id ) );
	}

	/**
	 * Saves an original value before it is changed. An existing backup from an interrupted try is kept.
	 *
	 * @param int    $batch_id    Batch ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $field       Field name.
	 * @param string $value       Original value.
	 * @return bool Whether the stored copy matches the original exactly.
	 */
	public static function back_up( int $batch_id, string $object_type, int $object_id, string $field, string $value ): bool {
		global $wpdb;
		$now = time();
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (batch_id, object_type, object_id, field_key, previous_value, previous_checksum, created_at, expires_at) VALUES (%d, %s, %d, %s, %s, %s, %s, %s)', Database::table( 'backups' ), $batch_id, $object_type, $object_id, $field, $value, hash( 'sha256', $value ), gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now + DAY_IN_SECONDS * (int) Settings::get( 'backup_days' ) ) ) );
		$saved = self::backup( $batch_id, $object_type, $object_id, $field );
		return $saved && $saved->previous_value === $value;
	}

	/**
	 * Reads a backup.
	 *
	 * @param int    $batch_id    Batch ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $field       Field name.
	 * @return object|null
	 */
	public static function backup( int $batch_id, string $object_type, int $object_id, string $field ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE batch_id = %d AND object_type = %s AND object_id = %d AND field_key = %s', Database::table( 'backups' ), $batch_id, $object_type, $object_id, $field ) );
	}

	/**
	 * Which fields of some objects still have a copy of their original value.
	 *
	 * @param int   $batch_id Batch ID.
	 * @param int[] $ids      Object IDs.
	 * @return array<string, bool> Keys are "type|ID|field".
	 */
	public static function backed_up( int $batch_id, array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return array_fill_keys( $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT_WS('|', object_type, object_id, field_key) FROM %i WHERE batch_id = %d AND object_id IN ($marks)", array_merge( array( Database::table( 'backups' ), $batch_id ), $ids ) ) ), true );
	}

	/**
	 * Records the checksum of a field after the plugin changed it. Undo needs this to notice newer edits.
	 *
	 * @param int    $batch_id    Batch ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $field       Field name.
	 * @param string $value       Value now stored.
	 */
	public static function set_applied( int $batch_id, string $object_type, int $object_id, string $field, string $value ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET applied_checksum = %s WHERE batch_id = %d AND object_type = %s AND object_id = %d AND field_key = %s', Database::table( 'backups' ), hash( 'sha256', $value ), $batch_id, $object_type, $object_id, $field ) );
	}

	/**
	 * Decodes rows.
	 *
	 * @param array[] $rows Rows.
	 * @return array[]
	 */
	private static function decode( array $rows ): array {
		foreach ( $rows as &$row ) {
			foreach ( array( 'id', 'batch_id', 'image_id', 'object_id', 'reversible', 'created_by' ) as $key ) {
				$row[ $key ] = (int) $row[ $key ];
			}
			$row['location'] = (array) json_decode( (string) $row['location_data'], true );
			unset( $row['location_data'] );
		}
		return $rows;
	}
}
