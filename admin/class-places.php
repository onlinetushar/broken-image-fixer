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
	 * @return array<int, array{id: int, place: int, is_use: bool, ignored: bool, manual: bool, title: string, type: string, source: string, detail: string, status: string, edit: string, view: string}>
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
		$sources = Report::sources();
		$item    = Items::describe( $row->object_type, (int) $row->object_id, $row->field_key, (array) json_decode( $row->location_data, true ) );
		$item    = $item ? $item : array(
			'title'  => __( 'Item no longer exists', 'broken-image-fixer' ),
			'type'   => $row->post_type,
			'status' => '',
			'edit'   => '',
			'view'   => '',
			'detail' => '',
		);
		return $item + array(
			'id'      => in_array( $row->object_type, array( 'post', 'attachment' ), true ) ? (int) $row->object_id : 0,
			'place'   => (int) $row->id,
			'is_use'  => 'attachment' !== $row->object_type,
			'ignored' => (bool) (int) $row->ignored,
			'source'  => $sources[ $row->source_type ] ?? $row->source_type,
			'manual'  => 'manual' === $row->repair_support,
		);
	}
}
