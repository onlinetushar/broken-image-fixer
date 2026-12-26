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
		$posts  = array();
		foreach ( $ops as $op ) {
			$images[] = $op['image_id'];
			if ( 'place' === $op['object_type'] ) {
				$places[] = $op['object_id'];
			} elseif ( in_array( $op['object_type'], array( 'post', 'attachment' ), true ) ) {
				$posts[] = $op['object_id'];
			}
		}
		$places = array_column( Report::places_by_id( array_values( array_unique( $places ) ) ), null, 'id' );
		$images = array_column( Report::images( array_values( array_unique( array_filter( $images ) ) ) ), null, 'id' );
		foreach ( $places as $place ) {
			$posts[] = 'site' === $place->object_type || 'file' === $place->object_type ? 0 : (int) $place->object_id;
		}
		_prime_post_caches( array_filter( $posts ), false );

		$found = array();
		foreach ( $ops as $op ) {
			$image  = $images[ $op['image_id'] ] ?? null;
			$name   = $image ? Images_Table::name( $image ) : '';
			$target = array( $op['object_type'], $op['object_id'], $op['field_key'] );
			if ( 'place' === $op['object_type'] && isset( $places[ $op['object_id'] ] ) ) {
				$place  = $places[ $op['object_id'] ];
				$target = array( $place->object_type, (int) $place->object_id, $place->field_key );
			}
			$item    = Items::describe( $target[0], $target[1], $target[2], $op['location'] );
			$title   = $item['title'] ?? ( 'image' === $op['object_type'] && $image ? $name : __( 'Item no longer exists', 'broken-image-fixer' ) );
			$is_edit = in_array( $op['location']['was'] ?? $op['operation'], array( 'replace', 'remove' ), true ) && 'image' !== $op['object_type'];
			$found[] = array(
				'id'          => $op['id'],
				'key'         => implode( '|', array( $op['object_type'], $op['object_id'], $op['field_key'] ) ),
				'object'      => in_array( $target[0], array( 'post', 'attachment' ), true ) ? $target[1] : 0,
				'object_id'   => $op['object_id'],
				'title'       => $title,
				'image'       => $name,
				'edit'        => $item['edit'] ?? '',
				'view'        => $item['view'] ?? '',
				'place'       => self::place( $op, $item ),
				'is_edit'     => $is_edit,
				'is_code'     => $is_edit && ! isset( $op['location']['show'] ),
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
	 * @param array      $op   Operation.
	 * @param array|null $item From Items::describe().
	 */
	private static function place( array $op, $item ): string {
		$names = array(
			'post_content'             => __( 'Content', 'broken-image-fixer' ),
			'post_excerpt'             => __( 'Short description', 'broken-image-fixer' ),
			'_thumbnail_id'            => __( 'Featured image', 'broken-image-fixer' ),
			'_product_image_gallery'   => __( 'Product gallery', 'broken-image-fixer' ),
			'_elementor_data'          => __( 'Elementor', 'broken-image-fixer' ),
			'_elementor_page_settings' => __( 'Elementor page settings', 'broken-image-fixer' ),
			'files'                    => __( 'Image files', 'broken-image-fixer' ),
			'display_mode'             => __( 'What visitors see', 'broken-image-fixer' ),
			'resolution'               => __( 'Report', 'broken-image-fixer' ),
		);
		if ( isset( $names[ $op['field_key'] ] ) ) {
			return $names[ $op['field_key'] ];
		}
		$detail = $item['detail'] ?? '';
		if ( 'post' === $op['object_type'] && '' !== $detail ) {
			/* translators: %s: name of a custom field. */
			return sprintf( __( 'Custom field “%s”', 'broken-image-fixer' ), $detail );
		}
		return implode( ', ', array_filter( array( $item['type'] ?? '', $detail ) ) );
	}

	/**
	 * Shows a stored value in words, or as code for content.
	 *
	 * @param array  $op       Operation.
	 * @param string $value    Stored value.
	 * @param bool   $is_after Whether this is the new value.
	 */
	private static function value( array $op, string $value, bool $is_after ): string {
		if ( isset( $op['location']['show'] ) ) {
			return (string) ( $op['location']['show'][ $is_after ? 1 : 0 ] ?? '' );
		}
		switch ( $op['field_key'] ) {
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
		return $value;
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
			echo '<span class="description">' . esc_html( 'after' === $key && $change['is_edit'] && 'skipped' !== $change['status'] ? __( 'Removed', 'broken-image-fixer' ) : ( $change['is_edit'] && 'before' === $key ? __( 'Nothing here', 'broken-image-fixer' ) : '—' ) ) . '</span>';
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
	 * Lists the changes whose original value can be downloaded.
	 *
	 * @param array   $batch   Batch.
	 * @param array[] $changes From describe().
	 * @return array<int, string> Download link by change ID, once for each field.
	 */
	public static function originals( array $batch, array $changes ): array {
		$owner = 'undo' === $batch['action'] ? (int) $batch['params']['batch'] : $batch['id'];
		$known = Operations::backed_up( $owner, array_values( array_unique( array_column( $changes, 'object_id' ) ) ) );
		$links = array();
		foreach ( $changes as $change ) {
			if ( $change['is_edit'] && isset( $known[ $change['key'] ] ) ) {
				$args = array(
					'repair' => $owner,
					'change' => $change['id'],
				);

				$links[ $change['id'] ] = Exporter::url( Exporter::ORIGINAL_ACTION, $args );
				unset( $known[ $change['key'] ] );
			}
		}
		return $links;
	}
}
