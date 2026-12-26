<?php
/**
 * Places that use an image.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Repositories\Report;

defined( 'ABSPATH' ) || exit;

/**
 * Describes places for the details page and the expandable rows.
 */
final class Places {

	/**
	 * Reads one page of places, ready to show.
	 *
	 * @param int $image_id Image ID.
	 * @param int $limit    Rows.
	 * @param int $offset   Rows to skip.
	 * @return array<int, array{id: int, place: int, is_post: bool, ignored: bool, title: string, type: string, source: string, size: string, status: string, edit: string, view: string}>
	 */
	public static function page( int $image_id, int $limit, int $offset = 0 ): array {
		$rows = Report::places( $image_id, $limit, $offset );
		_prime_post_caches( array_map( 'intval', wp_list_pluck( $rows, 'object_id' ) ) );
		return array_map( array( self::class, 'describe' ), $rows );
	}

	/**
	 * Describes one place.
	 *
	 * @param object $row Place row.
	 */
	private static function describe( $row ): array {
		$id       = (int) $row->object_id;
		$type     = get_post_type_object( $row->post_type );
		$status   = get_post_status_object( (string) $row->post_status );
		$sources  = Report::sources();
		$location = (array) json_decode( $row->location_data, true );
		$title    = trim( wp_strip_all_tags( (string) $row->post_title ) );
		return array(
			'id'      => $id,
			'place'   => (int) $row->id,
			'is_post' => 'post' === $row->object_type,
			'ignored' => (bool) (int) $row->ignored,
			'title'   => '' !== $title ? html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) : __( '(no title)', 'broken-image-fixer' ),
			'type'    => $type ? $type->labels->singular_name : $row->post_type,
			'source'  => $sources[ $row->source_type ] ?? $row->source_type,
			'size'    => 'media' === $row->source_type ? (string) ( $location['size'] ?? '' ) : '',
			'status'  => $status && 'attachment' !== $row->object_type ? $status->label : '',
			'edit'    => (string) get_edit_post_link( $id, 'raw' ),
			'view'    => $status && $status->public && 'attachment' !== $row->object_type ? (string) get_permalink( $id ) : '',
		);
	}
}
