<?php
/**
 * Undo.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Reverses applied operations, unless the item was changed afterwards.
 */
final class Undo {

	/**
	 * Plans undoing one operation.
	 *
	 * @param array $target Applied operation.
	 * @return array Operation.
	 */
	public static function plan( array $target ): array {
		$reason = '';
		$hash   = '';
		if ( 'applied' !== $target['status'] || ! $target['reversible'] ) {
			$reason = 'not_reversible';
		} elseif ( 'post' === $target['object_type'] ) {
			$live   = self::live( $target );
			$hash   = hash( 'sha256', (string) $live );
			$reason = self::check( $target, $live );
		}
		return array(
			'object_type'  => $target['object_type'],
			'object_id'    => $target['object_id'],
			'image_id'     => $target['image_id'],
			'field_key'    => $target['field_key'],
			'operation'    => 'undo',
			'old_fragment' => $target['new_fragment'],
			'new_fragment' => $target['old_fragment'],
			'content_hash' => $hash,
			'reversible'   => 0,
			'status'       => '' === $reason ? 'planned' : ( 'changed_after_repair' === $reason ? 'conflict' : 'skipped' ),
			'message_code' => $reason,
			'location'     => array(
				'undoes' => $target['id'],
				'was'    => $target['operation'],
				'images' => $target['location']['images'] ?? array( $target['image_id'] ),
			),
			'key'          => 'undo' . $target['id'],
		);
	}

	/**
	 * Undoes operations on one item.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array[]  $ops      Undo operations for the same item.
	 * @return array<int, array{0: string, 1: string}> Status and reason by operation ID.
	 */
	public static function apply( Recorder $recorder, array $ops ): array {
		$results = array();
		$content = array();
		foreach ( $ops as $op ) {
			if ( 'post_content' === $op['field_key'] ) {
				$content[] = $op;
				continue;
			}
			$target = Operations::by_id( array( $op['location']['undoes'] ) )[ $op['location']['undoes'] ] ?? null;
			if ( ! $target || 'undone' === $target['status'] ) {
				$results[ $op['id'] ] = $target ? array( 'applied', '' ) : array( 'failed', 'not_reversible' );
				continue;
			}
			$reason               = self::undo_one( $recorder, $target );
			$results[ $op['id'] ] = self::result( $reason, array( $target['id'] ) );
		}
		if ( $content ) {
			$ids    = array_map(
				static function ( $op ) {
					return $op['location']['undoes'];
				},
				$content
			);
			$result = self::result( self::undo_content( $ids ), $ids );
			foreach ( $content as $op ) {
				$results[ $op['id'] ] = $result;
			}
		}
		return $results;
	}

	/**
	 * Records the outcome.
	 *
	 * @param string $reason  Reason code, or empty.
	 * @param int[]  $targets Operations that were undone.
	 */
	private static function result( string $reason, array $targets ): array {
		if ( '' === $reason ) {
			Operations::mark( $targets, 'undone' );
			return array( 'applied', '' );
		}
		return array( in_array( $reason, array( 'changed_after_repair', 'being_edited', 'changed_since_preview' ), true ) ? 'conflict' : 'failed', $reason );
	}

	/**
	 * Reads the current value of a field.
	 *
	 * @param array $target Applied operation.
	 * @return string|null
	 */
	private static function live( array $target ) {
		if ( 'post_content' === $target['field_key'] ) {
			return Post_Writer::read( $target['object_id'] )['post_content'] ?? null;
		}
		return get_post( $target['object_id'] ) ? (string) get_post_meta( $target['object_id'], '_thumbnail_id', true ) : null;
	}

	/**
	 * Checks that a field is still exactly as the repair left it.
	 *
	 * @param array       $target Applied operation.
	 * @param string|null $live   Current value.
	 * @return string Reason code, or empty.
	 */
	private static function check( array $target, $live ): string {
		$backup = Operations::backup( $target['batch_id'], 'post', $target['object_id'], $target['field_key'] );
		if ( ! $backup ) {
			return 'backup_expired';
		}
		if ( null === $live ) {
			return 'missing_item';
		}
		return hash( 'sha256', $live ) === $backup->applied_checksum ? '' : 'changed_after_repair';
	}

	/**
	 * Undoes one change that is not in content.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $target   Applied operation.
	 * @return string Reason code, or empty.
	 */
	private static function undo_one( Recorder $recorder, array $target ): string {
		switch ( $target['operation'] ) {
			case 'regenerate':
			case 'restore':
				return Image_Files::undo( $recorder, $target );
			case 'replace':
			case 'remove':
				$blocked = Post_Writer::blocked( $target['object_id'] );
				$live    = self::live( $target );
				if ( $live === $target['old_fragment'] ) {
					return ''; // Already back, for example after an interrupted try.
				}
				$reason = '' !== $blocked ? $blocked : self::check( $target, $live );
				return '' !== $reason ? $reason : Post_Repair::set_featured( $target['batch_id'], $target['object_id'], $target['old_fragment'] );
			default:
				return Image_Choices::undo( $target );
		}
	}

	/**
	 * Undoes changes in one post's content. Other changes from the same repair stay.
	 *
	 * @param int[] $ids Applied operations.
	 * @return string Reason code, or empty.
	 */
	private static function undo_content( array $ids ): string {
		$first  = array_values( Operations::by_id( array_slice( $ids, 0, 1 ) ) )[0] ?? null;
		$reason = $first ? Post_Writer::blocked( $first['object_id'] ) : 'not_reversible';
		if ( '' !== $reason ) {
			return $reason;
		}
		$post    = $first['object_id'];
		$applied = Operations::applied_to( $first['batch_id'], 'post', $post, 'post_content' );
		$row     = Post_Writer::read( $post );
		$backup  = Operations::backup( $first['batch_id'], 'post', $post, 'post_content' );
		$is_all  = ! array_diff( array_column( $applied, 'id' ), $ids );
		if ( $backup && $is_all && $applied && $backup->previous_value === $row['post_content'] ) {
			return ''; // Already back, for example after an interrupted try.
		}
		$reason = self::check( $first, $row['post_content'] );
		if ( '' !== $reason ) {
			return $reason;
		}

		// Positions were recorded before the repair, so shift them by the changes that come first.
		usort(
			$applied,
			static function ( $a, $b ) {
				return $a['location']['start'] <=> $b['location']['start'];
			}
		);
		$shift = 0;
		$edits = array();
		foreach ( $applied as $op ) {
			if ( in_array( $op['id'], $ids, true ) ) {
				$edits[] = array(
					'start' => $op['location']['start'] + $shift,
					'old'   => $op['new_fragment'],
					'new'   => $op['old_fragment'],
				);
			}
			$shift += strlen( $op['new_fragment'] ) - strlen( $op['old_fragment'] );
		}
		$new = $edits ? Content_Editor::apply( $row['post_content'], $edits ) : null;
		// A complete undo must give back the backup, byte for byte.
		if ( null === $new || ( $is_all && $backup->previous_value !== $new && count( $applied ) === self::planned_changes( $first ) ) ) {
			return 'changed_after_repair';
		}
		$reason = Post_Writer::save( $row, $new );
		if ( '' === $reason ) {
			Operations::set_applied( $first['batch_id'], 'post', $post, 'post_content', $new );
		}
		return $reason;
	}

	/**
	 * Counts all changes that a repair made to one post, including those undone since.
	 *
	 * @param array $op Applied operation.
	 */
	private static function planned_changes( array $op ): int {
		$total = 0;
		foreach ( Operations::for_object( $op['batch_id'], $op['object_type'], $op['object_id'] ) as $other ) {
			$total += $other['field_key'] === $op['field_key'] && in_array( $other['status'], array( 'applied', 'undone' ), true ) ? 1 : 0;
		}
		return $total;
	}
}
