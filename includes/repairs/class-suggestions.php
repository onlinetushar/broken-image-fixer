<?php
/**
 * Replacement suggestions.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Finds working Media Library images that may match a broken one. Never chooses for the administrator.
 */
final class Suggestions {

	/**
	 * Finds suggestions.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param object   $image    Image row.
	 * @return array<int, array{id: int, reason: string, thumb: string, title: string}>
	 */
	public static function find( Recorder $recorder, $image ): array {
		global $wpdb;
		if ( Image_Status::HEALTHY === $image->check_status || Image_Status::MISSING_THUMBNAIL === $image->check_status ) {
			return array();
		}
		$why = array();
		if ( 'old_size' === $image->detail && $image->attachment_id ) {
			$why[ (int) $image->attachment_id ] = __( 'The same picture, in a size that still exists.', 'broken-image-fixer' );
		}
		$path = (string) wp_parse_url( $image->url, PHP_URL_PATH );
		if ( preg_match( '#/uploads/(?:sites/\d+/)?(.+)$#', $path, $match ) ) {
			// The same place in uploads, for example after the site moved to a new domain.
			foreach ( Attachments::ids_by_file( Attachments::possible_files( rawurldecode( $match[1] ) ) ) as $id ) {
				$why += array( $id => __( 'The same file name in the same folder on this site.', 'broken-image-fixer' ) );
			}
		}
		$stem = strtolower( (string) preg_replace( '/(?:-scaled|-\d+x\d+)?\.\w+$/', '', $image->filename ) );
		$slug = sanitize_title( $stem );
		if ( strlen( $slug ) > 2 ) {
			// WordPress names each upload's record after its file, and that column has an index.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'attachment' AND (post_name = %s OR post_name LIKE %s) ORDER BY ID DESC LIMIT 20", $wpdb->posts, $slug, $wpdb->esc_like( $slug ) . '-%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Shown on one screen only.
			foreach ( Attachments::load( $ids ) as $id => $record ) {
				$name = strtolower( (string) preg_replace( '/(?:-scaled)?\.\w+$/', '', wp_basename( $record['file'] ) ) );
				if ( $name === $stem || preg_replace( '/-\d+$/', '', $name ) === $stem ) {
					$why += array( $id => __( 'A similar file name. Check that it is the right picture.', 'broken-image-fixer' ) );
				}
			}
		}
		$out = array();
		foreach ( $why as $id => $reason ) {
			$found = Replacement::load( $id, $recorder );
			if ( is_wp_error( $found ) ) {
				continue;
			}
			$out[] = array(
				'id'     => $id,
				'reason' => $reason,
				'thumb'  => $found->pick( 'thumbnail', 150 )['url'],
				'title'  => wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) ),
			);
			if ( count( $out ) >= 6 ) {
				break;
			}
		}
		return $out;
	}
}
