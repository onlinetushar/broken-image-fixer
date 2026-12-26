<?php
/**
 * Attachment records.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads small groups directly, so large scans do not fill the object cache.

/**
 * Loads the parts of attachment records that scans need.
 */
final class Attachments {

	/**
	 * Loads attachments.
	 *
	 * @param int[] $ids Attachment IDs.
	 * @return array<int, array{id: int, file: string, sizes: string[], original: string}> Keyed by ID. Missing records are absent.
	 */
	public static function load( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$marks   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$records = array();
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only placeholders.
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'attachment' AND ID IN ($marks)", array_merge( array( $wpdb->posts ), $ids ) ) ) as $id ) {
			$records[ (int) $id ] = array(
				'id'       => (int) $id,
				'file'     => '',
				'sizes'    => array(),
				'original' => '',
			);
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ($marks) AND meta_key IN ('_wp_attached_file', '_wp_attachment_metadata')", array_merge( array( $wpdb->postmeta ), $ids ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		foreach ( $rows as $row ) {
			$id = (int) $row->post_id;
			if ( ! isset( $records[ $id ] ) ) {
				continue;
			}
			if ( '_wp_attached_file' === $row->meta_key ) {
				$records[ $id ]['file'] = (string) $row->meta_value;
				continue;
			}
			$meta = self::decode( (string) $row->meta_value );
			foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $name => $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) && is_string( $size['file'] ) ) {
					$records[ $id ]['sizes'][ (string) $name ] = wp_basename( $size['file'] );
				}
			}
			if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
				$records[ $id ]['original'] = wp_basename( $meta['original_image'] );
			}
		}
		return $records;
	}

	/**
	 * Finds attachments by stored file path.
	 *
	 * WordPress has no index for this search, so call it with large groups.
	 *
	 * @param string[] $files Paths inside uploads.
	 * @return array<string, int> Path and attachment ID.
	 */
	public static function ids_by_file( array $files ): array {
		global $wpdb;
		$found = array();
		foreach ( array_chunk( array_values( array_unique( $files ) ), 2000 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only placeholders.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM %i WHERE meta_key = '_wp_attached_file' AND meta_value IN ($marks)", array_merge( array( $wpdb->postmeta ), $chunk ) ) );
			// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
			foreach ( $rows as $row ) {
				$found[ $row->meta_value ] = $found[ $row->meta_value ] ?? (int) $row->post_id;
			}
		}
		return $found;
	}

	/**
	 * Lists the attachment files that a file could belong to.
	 *
	 * These are only candidates. The attachment record must confirm the link.
	 *
	 * @param string $file Path inside uploads.
	 * @return string[]
	 */
	public static function possible_files( string $file ): array {
		$dot  = (int) strrpos( $file, '.' );
		$base = substr( $file, 0, $dot );
		$ext  = substr( $file, $dot );
		$out  = array( $file, $base . '-scaled' . $ext );
		if ( preg_match( '/^(.+)-\d+x\d+$/', $base, $match ) ) {
			$extensions = in_array( strtolower( $ext ), array( '.webp', '.avif' ), true ) ? array( $ext, '.jpg', '.jpeg', '.png' ) : array( $ext );
			foreach ( $extensions as $extension ) {
				$out[] = $match[1] . $extension;
				$out[] = $match[1] . '-scaled' . $extension;
			}
		}
		return $out;
	}

	/**
	 * Decodes stored metadata without creating objects.
	 *
	 * @param string $value Stored value.
	 */
	private static function decode( string $value ): array {
		if ( ! is_serialized( $value ) ) {
			return array();
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions -- WordPress stores this value serialized. Objects are blocked and damaged values are treated as empty.
		$meta = @unserialize( $value, array( 'allowed_classes' => false ) );
		return is_array( $meta ) ? $meta : array();
	}
}
