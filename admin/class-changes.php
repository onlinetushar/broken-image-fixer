<?php
/**
 * Repair details.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Repairs\Repair_Text;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;

defined( 'ABSPATH' ) || exit;

/**
 * Describes repairs and their changes for the screens and exports.
 */
final class Changes {

	/**
	 * Longest piece of content shown on screen.
	 */
	const MAX_SHOWN = 3000;

	/**
	 * Describes changes.
	 *
	 * @param array[] $ops Operations.
	 * @return array[] Keys: id, title, about, edit, view, place, is_code, before, after, status, status_text, reason, can_undo.
	 */
	public static function describe( array $ops ): array {
		$places = array();
		$images = array();
		foreach ( $ops as $op ) {
			$images[] = $op['image_id'];
			if ( 'place' === $op['object_type'] ) {
				$places[] = $op['object_id'];
			}
		}
		$places = array_column( Report::places_by_id( array_values( array_unique( $places ) ) ), null, 'id' );
		$images = array_column( Report::images( array_values( array_unique( array_filter( $images ) ) ) ), null, 'id' );
		$posts  = array();
		foreach ( $ops as $op ) {
			$posts[] = isset( $places[ $op['object_id'] ] ) && 'place' === $op['object_type'] ? (int) $places[ $op['object_id'] ]->object_id : ( 'image' === $op['object_type'] ? 0 : $op['object_id'] );
			if ( '_thumbnail_id' === $op['field_key'] ) {
				array_push( $posts, (int) $op['old_fragment'], (int) $op['new_fragment'] );
			}
		}
		_prime_post_caches( array_filter( $posts ), false );

		$found = array();
		foreach ( $ops as $op ) {
			$image   = $images[ $op['image_id'] ] ?? null;
			$post_id = 'image' === $op['object_type'] ? 0 : $op['object_id'];
			if ( 'place' === $op['object_type'] ) {
				$post_id = isset( $places[ $op['object_id'] ] ) ? (int) $places[ $op['object_id'] ]->object_id : 0;
			}
			$post = $post_id ? get_post( $post_id ) : null;
			$name = $image ? Images_Table::name( $image ) : '';
			if ( $post ) {
				$title = html_entity_decode( trim( wp_strip_all_tags( $post->post_title ) ), ENT_QUOTES, 'UTF-8' );
				$title = '' !== $title ? $title : __( '(no title)', 'broken-image-fixer' );
			} elseif ( 'image' === $op['object_type'] && $image ) {
				$title = $name;
			} else {
				$title = __( 'Item no longer exists', 'broken-image-fixer' );
			}
			$found[] = array(
				'id'          => $op['id'],
				'object'      => $post_id,
				'title'       => $title,
				'image'       => $name,
				'edit'        => $post ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
				'view'        => $post && 'attachment' !== $post->post_type && is_post_publicly_viewable( $post ) ? (string) get_permalink( $post ) : '',
				'place'       => self::place( $op['field_key'] ),
				'is_code'     => 'post_content' === $op['field_key'],
				'before'      => self::value( $op, $op['old_fragment'], false ),
				'after'       => 'skipped' === $op['status'] && '' === $op['new_fragment'] ? '' : self::value( $op, $op['new_fragment'], true ),
				'status'      => $op['status'],
				'status_text' => Repair_Text::statuses()[ $op['status'] ] ?? $op['status'],
				'reason'      => '' === $op['message_code'] ? '' : Repair_Text::reason( $op['message_code'] ),
				'can_undo'    => 'applied' === $op['status'] && $op['reversible'],
			);
		}
		return $found;
	}

	/**
	 * Names the thing that changes.
	 *
	 * @param string $field Field key.
	 */
	private static function place( string $field ): string {
		$names = array(
			'post_content'  => __( 'Content', 'broken-image-fixer' ),
			'_thumbnail_id' => __( 'Featured image', 'broken-image-fixer' ),
			'files'         => __( 'Image files', 'broken-image-fixer' ),
			'display_mode'  => __( 'What visitors see', 'broken-image-fixer' ),
			'resolution'    => __( 'Report', 'broken-image-fixer' ),
		);
		return $names[ $field ] ?? '';
	}

	/**
	 * Shows a stored value in words, or as code for content.
	 *
	 * @param array  $op       Operation.
	 * @param string $value    Stored value.
	 * @param bool   $is_after Whether this is the new value.
	 */
	private static function value( array $op, string $value, bool $is_after ): string {
		switch ( $op['field_key'] ) {
			case 'post_content':
				return $value;
			case '_thumbnail_id':
				if ( ! (int) $value ) {
					return __( 'No featured image', 'broken-image-fixer' );
				}
				$file = wp_basename( (string) get_post_meta( (int) $value, '_wp_attached_file', true ) );
				/* translators: 1: file name, 2: attachment ID. */
				return sprintf( __( '%1$s (ID %2$s)', 'broken-image-fixer' ), '' !== $file ? $file : __( 'Deleted Media Library item', 'broken-image-fixer' ), $value );
			case 'files':
				$files = json_decode( $value, true );
				$files = is_array( $files ) ? array_column( $files['files'] ?? array(), 'file' ) : array();
				if ( $files ) {
					return implode( "\n", $files );
				}
				if ( 'damaged' === $value ) {
					return __( 'Damaged file', 'broken-image-fixer' );
				}
				return $is_after && 'undo' !== $op['operation'] ? '' : __( 'Missing', 'broken-image-fixer' );
			case 'display_mode':
				$names = array(
					'normal'      => __( 'The image as it is stored', 'broken-image-fixer' ),
					'hide'        => __( 'Nothing', 'broken-image-fixer' ),
					'placeholder' => __( 'Your placeholder image', 'broken-image-fixer' ),
				);
				return $names[ $value ] ?? $value;
			case 'resolution':
				return 'ignored' === $value ? __( 'Ignored', 'broken-image-fixer' ) : __( 'Listed as a problem', 'broken-image-fixer' );
		}
		return '';
	}

	/**
	 * Prints one value, shortened when it is very long.
	 *
	 * @param array  $change From describe().
	 * @param string $key    before or after.
	 */
	public static function print_value( array $change, string $key ): void {
		$text = $change[ $key ];
		if ( '' === $text ) {
			echo '<span class="description">' . esc_html( 'after' === $key && $change['is_code'] && 'skipped' !== $change['status'] ? __( 'Removed', 'broken-image-fixer' ) : ( $change['is_code'] && 'before' === $key ? __( 'Nothing here', 'broken-image-fixer' ) : '—' ) ) . '</span>';
			return;
		}
		if ( mb_strlen( $text ) > self::MAX_SHOWN ) {
			$text = mb_substr( $text, 0, self::MAX_SHOWN ) . '…';
		}
		echo $change['is_code'] ? '<pre class="cobif-code"><code>' . esc_html( $text ) . '</code></pre>' : nl2br( esc_html( $text ) );
	}

	/**
	 * Prints a list of repairs.
	 *
	 * @param array[] $batches Batches.
	 */
	public static function print_history( array $batches ): void {
		?>
		<div class="cobif-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Repairs', 'broken-image-fixer' ); ?>">
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Repair', 'broken-image-fixer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Date', 'broken-image-fixer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'broken-image-fixer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Done', 'broken-image-fixer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Skipped or needs review', 'broken-image-fixer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Failed', 'broken-image-fixer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Approved by', 'broken-image-fixer' ); ?></th>
				</tr></thead>
				<tbody>
					<?php
					foreach ( $batches as $batch ) :
						$user = $batch['created_by'] ? get_userdata( $batch['created_by'] ) : false;
						?>
						<tr>
							<th scope="row"><a href="<?php echo esc_url( Admin::batch_url( $batch['id'] ) ); ?>"><?php echo esc_html( Repair_Text::action( $batch['action'] ) . ' #' . $batch['id'] ); ?></a></th>
							<td><?php echo esc_html( Admin::date( $batch['created_at'] ) ); ?></td>
							<td><?php echo esc_html( Repair_Text::batch_status( $batch['status'] ) ); ?></td>
							<?php foreach ( array( 'succeeded', 'skipped', 'failed' ) as $key ) : ?>
								<td><?php echo esc_html( number_format_i18n( $batch[ $key ] ) ); ?></td>
							<?php endforeach; ?>
							<td><?php echo esc_html( $user ? $user->display_name : __( 'Unknown', 'broken-image-fixer' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Lists the items in a batch whose original content can be downloaded.
	 *
	 * @param array   $batch   Batch.
	 * @param array[] $changes From describe().
	 * @return array<int, string> Download link by item ID.
	 */
	public static function originals( array $batch, array $changes ): array {
		$owner = 'undo' === $batch['action'] ? (int) $batch['params']['batch'] : $batch['id'];
		$links = array();
		$ids   = array_unique( array_column( array_filter( $changes, static function ( $change ) { return $change['is_code']; } ), 'object' ) ); // phpcs:ignore
		foreach ( Operations::backed_up( $owner, array_values( $ids ) ) as $id ) {
			$links[ $id ] = Exporter::url( Exporter::ORIGINAL_ACTION, array( 'repair' => $owner, 'post' => $id ) ); // phpcs:ignore WordPress.Arrays
		}
		return $links;
	}
}
