<?php
/**
 * Database tables.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Validators\External_Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, upgrades and removes the plugin's tables. See docs/DATABASE.md.
 */
final class Database {

	const SCHEMA_VERSION = 4;
	const VERSION_OPTION = 'cobif_schema_version';
	const ERROR_OPTION   = 'cobif_schema_error';
	const TABLES         = array( 'scans', 'images', 'occurrences', 'batches', 'operations', 'backups', 'ignored' );

	/**
	 * Returns a full table name for the current site.
	 *
	 * @param string $name One of self::TABLES.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'cobif_' . $name;
	}

	/**
	 * Installs or upgrades the tables when the stored version is older.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::SCHEMA_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates all tables. Safe to run more than once.
	 *
	 * @return bool Whether every table exists afterwards.
	 */
	public static function install(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::schema() );

		$missing = self::missing_tables();
		if ( $missing ) {
			// The version stays unset, so the next dashboard visit tries again.
			update_option( self::ERROR_OPTION, $missing, false );
			return false;
		}

		delete_option( self::ERROR_OPTION );
		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
		return true;
	}

	/**
	 * Lists tables that do not exist on the current site.
	 *
	 * @return string[] Short table names.
	 */
	public static function missing_tables(): array {
		global $wpdb;
		$missing = array();
		foreach ( self::TABLES as $name ) {
			$table = self::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must see the live table list.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	/**
	 * Removes all plugin tables, options and events for the current site.
	 */
	public static function remove_all(): void {
		global $wpdb;
		Deactivator::clear_events();
		foreach ( self::TABLES as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removing the plugin's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) );
		}
		delete_option( self::VERSION_OPTION );
		delete_option( self::ERROR_OPTION );
		delete_option( Settings::OPTION );
		delete_option( Results::SUMMARY_OPTION );
		delete_option( Display::FLAG );
		delete_option( Display::MAP );
		delete_option( Protection::OPTION );
		delete_option( Scan_Options::BASELINE );
		delete_option( Schedule::NOTE );
		delete_option( Scheduler::TEST );
		delete_transient( External_Validator::PACE );
	}

	/**
	 * Lets WordPress drop the plugin's tables when a multisite site is deleted.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $site_id Site being deleted.
	 * @return string[]
	 */
	public static function add_to_dropped_tables( $tables, $site_id ) {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$tables[] = $wpdb->get_blog_prefix( (int) $site_id ) . 'cobif_' . $name;
		}
		return $tables;
	}

	/**
	 * Runs a callback on every site in the network, in small pages.
	 *
	 * @param callable $callback Called with no arguments, in each site's context.
	 */
	public static function for_each_site( callable $callback ): void {
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				call_user_func( $callback );
				restore_current_blog();
			}
			$offset += 100;
		} while ( $ids );
	}

	/**
	 * Table definitions, in the layout dbDelta() needs. All dates are UTC.
	 */
	private static function schema(): string {
		global $wpdb;
		$charset     = $wpdb->get_charset_collate();
		$scans       = self::table( 'scans' );
		$images      = self::table( 'images' );
		$occurrences = self::table( 'occurrences' );
		$batches     = self::table( 'batches' );
		$operations  = self::table( 'operations' );
		$backups     = self::table( 'backups' );
		$ignored     = self::table( 'ignored' );

		return "CREATE TABLE {$scans} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(20) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  active tinyint(1) unsigned DEFAULT NULL,
  phase varchar(20) NOT NULL DEFAULT '',
  config longtext NOT NULL,
  cursor_state longtext NOT NULL,
  items_done bigint(20) unsigned NOT NULL DEFAULT '0',
  items_total bigint(20) unsigned NOT NULL DEFAULT '0',
  images_found bigint(20) unsigned NOT NULL DEFAULT '0',
  images_checked bigint(20) unsigned NOT NULL DEFAULT '0',
  broken_found bigint(20) unsigned NOT NULL DEFAULT '0',
  active_seconds int(10) unsigned NOT NULL DEFAULT '0',
  lock_token char(36) NOT NULL DEFAULT '',
  lock_expires datetime DEFAULT NULL,
  started_by bigint(20) unsigned NOT NULL DEFAULT '0',
  started_at datetime DEFAULT NULL,
  updated_at datetime DEFAULT NULL,
  finished_at datetime DEFAULT NULL,
  last_error varchar(191) NOT NULL DEFAULT '',
  summary longtext DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY active (active),
  KEY status (status),
  KEY started_at (started_at)
) {$charset};
CREATE TABLE {$images} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ref_hash char(64) NOT NULL,
  url text NOT NULL,
  host varchar(191) NOT NULL DEFAULT '',
  filename varchar(191) NOT NULL DEFAULT '',
  attachment_id bigint(20) unsigned NOT NULL DEFAULT '0',
  check_status varchar(30) NOT NULL DEFAULT 'unverified',
  detail varchar(30) NOT NULL DEFAULT '',
  resolution varchar(20) NOT NULL DEFAULT 'open',
  display_mode varchar(20) NOT NULL DEFAULT 'normal',
  http_code smallint(5) unsigned NOT NULL DEFAULT '0',
  occurrence_count int(10) unsigned NOT NULL DEFAULT '0',
  content_count int(10) unsigned NOT NULL DEFAULT '0',
  last_scan_id bigint(20) unsigned NOT NULL DEFAULT '0',
  first_seen datetime DEFAULT NULL,
  last_checked datetime DEFAULT NULL,
  check_expires datetime DEFAULT NULL,
  was_broken tinyint(1) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY  (id),
  UNIQUE KEY ref_hash (ref_hash),
  KEY status_resolution (check_status,resolution,id),
  KEY host (host,id),
  KEY filename (filename,id),
  KEY attachment_id (attachment_id),
  KEY check_expires (check_expires)
) {$charset};
CREATE TABLE {$occurrences} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  occurrence_hash char(64) NOT NULL,
  image_id bigint(20) unsigned NOT NULL DEFAULT '0',
  last_scan_id bigint(20) unsigned NOT NULL DEFAULT '0',
  source_type varchar(30) NOT NULL DEFAULT '',
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT '0',
  post_type varchar(20) NOT NULL DEFAULT '',
  field_key varchar(191) NOT NULL DEFAULT '',
  location_data text NOT NULL,
  raw_reference text NOT NULL,
  content_hash char(64) NOT NULL DEFAULT '',
  repair_support varchar(10) NOT NULL DEFAULT 'manual',
  ignored tinyint(1) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY  (id),
  UNIQUE KEY occurrence_hash (occurrence_hash),
  KEY image_id (image_id,id),
  KEY object (object_type,object_id),
  KEY source_image (source_type,image_id),
  KEY post_type_image (post_type,image_id),
  KEY last_scan_id (last_scan_id),
  KEY ignored_image (ignored,image_id)
) {$charset};
CREATE TABLE {$batches} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_uuid char(36) NOT NULL,
  action varchar(30) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  params longtext NOT NULL,
  state longtext DEFAULT NULL,
  plan_hash char(64) NOT NULL DEFAULT '',
  total int(10) unsigned NOT NULL DEFAULT '0',
  succeeded int(10) unsigned NOT NULL DEFAULT '0',
  failed int(10) unsigned NOT NULL DEFAULT '0',
  skipped int(10) unsigned NOT NULL DEFAULT '0',
  cursor_id bigint(20) unsigned NOT NULL DEFAULT '0',
  lock_token char(36) NOT NULL DEFAULT '',
  lock_expires datetime DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT '0',
  created_at datetime DEFAULT NULL,
  updated_at datetime DEFAULT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY batch_uuid (batch_uuid),
  KEY status (status),
  KEY created_at (created_at)
) {$charset};
CREATE TABLE {$operations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_id bigint(20) unsigned NOT NULL DEFAULT '0',
  idempotency_key char(64) NOT NULL,
  image_id bigint(20) unsigned NOT NULL DEFAULT '0',
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT '0',
  field_key varchar(191) NOT NULL DEFAULT '',
  location_data text DEFAULT NULL,
  content_hash char(64) NOT NULL DEFAULT '',
  operation varchar(30) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  old_fragment longtext NOT NULL,
  new_fragment longtext NOT NULL,
  reversible tinyint(1) NOT NULL DEFAULT '0',
  message_code varchar(50) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT '0',
  created_at datetime DEFAULT NULL,
  applied_at datetime DEFAULT NULL,
  undone_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY batch_status (batch_id,status,id),
  KEY batch_object (batch_id,object_type,object_id),
  KEY image_id (image_id),
  KEY object (object_type,object_id)
) {$charset};
CREATE TABLE {$backups} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch_id bigint(20) unsigned NOT NULL DEFAULT '0',
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT '0',
  field_key varchar(191) NOT NULL DEFAULT '',
  previous_value longtext NOT NULL,
  previous_checksum char(64) NOT NULL DEFAULT '',
  applied_checksum char(64) NOT NULL DEFAULT '',
  created_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY batch_field (batch_id,object_type,object_id,field_key(100)),
  KEY expires_at (expires_at)
) {$charset};
CREATE TABLE {$ignored} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  rule_type varchar(20) NOT NULL DEFAULT '',
  rule_hash char(64) NOT NULL,
  rule_value text NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT '0',
  created_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY rule (rule_type,rule_hash)
) {$charset};";
	}
}
