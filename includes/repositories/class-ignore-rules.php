<?php
/**
 * Ignore rules.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repositories;

use ContentOcean\BrokenImageFixer\Database;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders. Every value goes through prepare().

/**
 * Remembers what the administrator chose to leave alone, so later scans respect it.
 *
 * Types: url (one image), place (one image in one item), domain, and source (a kind of place).
 */
final class Ignore_Rules {

	const TYPES = array( 'url', 'place', 'domain', 'source' );

	/**
	 * Rule types in use, read once per site and request.
	 *
	 * @var array<string, array<string, int>>
	 */
	private static $totals = array();

	/**
	 * Counts rules by type.
	 *
	 * @return array<string, int>
	 */
	public static function totals(): array {
		global $wpdb;
		$table = Database::table( 'ignored' );
		if ( ! isset( self::$totals[ $table ] ) ) {
			$found = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT rule_type, COUNT(*) AS total FROM %i GROUP BY rule_type', $table ) ) as $row ) {
				$found[ $row->rule_type ] = (int) $row->total;
			}
			self::$totals[ $table ] = $found;
		}
		return self::$totals[ $table ];
	}

	/**
	 * Forgets remembered totals.
	 */
	public static function refresh(): void {
		self::$totals = array();
	}

	/**
	 * Finds which values have a rule.
	 *
	 * @param string   $type   Rule type.
	 * @param string[] $hashes Rule hashes.
	 * @return array<string, bool> Keyed by hash.
	 */
	public static function matching( string $type, array $hashes ): array {
		global $wpdb;
		if ( ! $hashes || empty( self::totals()[ $type ] ) ) {
			return array();
		}
		$found = array();
		foreach ( array_chunk( array_values( array_unique( $hashes ) ), 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT rule_hash FROM %i WHERE rule_type = %s AND rule_hash IN ($marks)", array_merge( array( Database::table( 'ignored' ), $type ), $chunk ) ) ) as $hash ) {
				$found[ $hash ] = true;
			}
		}
		return $found;
	}

	/**
	 * Adds a rule. Adding it twice is harmless.
	 *
	 * @param string $type  Rule type.
	 * @param string $hash  Rule hash.
	 * @param string $value Text shown to people.
	 */
	public static function add( string $type, string $hash, string $value ): bool {
		global $wpdb;
		$saved = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (rule_type, rule_hash, rule_value, created_by, created_at) VALUES (%s, %s, %s, %d, %s)', Database::table( 'ignored' ), $type, $hash, $value, get_current_user_id(), gmdate( 'Y-m-d H:i:s' ) ) );
		self::refresh();
		return false !== $saved;
	}

	/**
	 * Removes a rule.
	 *
	 * @param string $type Rule type.
	 * @param string $hash Rule hash.
	 */
	public static function remove( string $type, string $hash ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE rule_type = %s AND rule_hash = %s', Database::table( 'ignored' ), $type, $hash ) );
		self::refresh();
	}

	/**
	 * Lists rules that cover many images.
	 *
	 * @return object[]
	 */
	public static function wide(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE rule_type IN ('domain', 'source') ORDER BY rule_type, rule_value LIMIT 500", Database::table( 'ignored' ) ) );
	}

	/**
	 * Lists ignored kinds of place.
	 *
	 * @return string[]
	 */
	public static function sources(): array {
		global $wpdb;
		if ( empty( self::totals()['source'] ) ) {
			return array();
		}
		return $wpdb->get_col( $wpdb->prepare( "SELECT rule_value FROM %i WHERE rule_type = 'source'", Database::table( 'ignored' ) ) );
	}

	/**
	 * Hash for one image in one item. It does not depend on the exact position, so editing the text around it is fine.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $field       Field name.
	 * @param string $image_hash  Image hash.
	 */
	public static function place_hash( string $object_type, int $object_id, string $field, string $image_hash ): string {
		return hash( 'sha256', implode( '|', array( $object_type, $object_id, $field, $image_hash ) ) );
	}

	/**
	 * Ignores a domain now and in later scans.
	 *
	 * @param string $host Host name.
	 */
	public static function ignore_domain( string $host ): bool {
		global $wpdb;
		$added = self::add( 'domain', hash( 'sha256', $host ), $host );
		if ( $added ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET resolution = 'ignored' WHERE host = %s", Database::table( 'images' ), $host ) );
		}
		return $added;
	}

	/**
	 * Stops ignoring a domain. Images ignored one by one stay ignored.
	 *
	 * @param string $host Host name.
	 */
	public static function restore_domain( string $host ): void {
		global $wpdb;
		self::remove( 'domain', hash( 'sha256', $host ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET resolution = 'open' WHERE host = %s AND resolution = 'ignored' AND ref_hash NOT IN (SELECT rule_hash FROM %i WHERE rule_type = 'url')", Database::table( 'images' ), $host, Database::table( 'ignored' ) ) );
	}
}
