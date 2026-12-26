<?php
/**
 * Repairs in posts.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repositories\Ignore_Rules;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces or removes images in content and as featured images.
 */
final class Post_Repair {

	/**
	 * Plans the changes to one post, from its live content.
	 *
	 * @param Recorder         $recorder Shared tools.
	 * @param int              $post_id  Post ID.
	 * @param string           $action   replace or remove.
	 * @param Replacement|null $replace  New image.
	 * @param array            $images   Image ID by hash.
	 * @param array|null       $places   Occurrence hashes to limit the repair to, as keys.
	 * @return array[] Operations.
	 */
	public static function plan( Recorder $recorder, int $post_id, string $action, $replace, array $images, $places = null ): array {
		$base = array(
			'object_type' => 'post',
			'object_id'   => $post_id,
			'operation'   => $action,
			'image_id'    => (int) reset( $images ),
		);
		$skip = static function ( $reason ) use ( $base ) {
			return array(
				$base + array(
					'status'       => 'skipped',
					'message_code' => $reason,
					'reversible'   => 0,
					'key'          => 'skip',
				),
			);
		};

		$stop = Post_Writer::blocked( $post_id );
		if ( '' !== $stop && 'being_edited' !== $stop ) {
			return $skip( $stop );
		}
		$post       = Post_Writer::read( $post_id );
		$references = Html_Extractor::extract( $post['post_content'] );
		$featured   = (int) get_post_meta( $post_id, '_thumbnail_id', true );
		$records    = Attachments::load( array_merge( array_column( $references, 'attachment' ), array( $featured ) ) );

		$wanted = static function ( $hash, $field, $source, $location ) use ( $images, $places, $post_id ) {
			if ( ! isset( $images[ $hash ] ) ) {
				return false;
			}
			if ( null !== $places ) {
				return isset( $places[ hash( 'sha256', implode( '|', array( $source, 'post', $post_id, $field, wp_json_encode( $location ), $hash ) ) ) ] );
			}
			$rule = Ignore_Rules::place_hash( 'post', $post_id, $field, $hash );
			return ! Ignore_Rules::matching( 'place', array( $rule ) );
		};

		$ops = array();
		if ( $featured > 0 ) {
			$record = $records[ $featured ] ?? null;
			$image  = $record ? $recorder->attachment_image( $record ) : $recorder->resolver->from_attachment_id( $featured );
			if ( $wanted( $image['hash'], '_thumbnail_id', 'featured', array( 'meta' => '_thumbnail_id' ) ) ) {
				$ops[] = array(
					'image_id'     => $images[ $image['hash'] ],
					'field_key'    => '_thumbnail_id',
					'old_fragment' => (string) $featured,
					'new_fragment' => $replace ? (string) $replace->id : '',
					'content_hash' => hash( 'sha256', (string) $featured ),
					'location'     => array( 'images' => array( $images[ $image['hash'] ] ) ),
				) + $base;
			}
		}

		$hits = array();
		foreach ( $references as $reference ) {
			$image  = $recorder->reference_image( $reference, $records[ $reference['attachment'] ] ?? null, $post_id );
			$source = 'style' === ( $reference['location']['attr'] ?? '' ) ? 'css' : 'content';
			if ( $image && $wanted( $image['hash'], 'post_content', $source, $reference['location'] ) ) {
				$hits[] = $reference + array( 'image' => $images[ $image['hash'] ] );
			}
		}
		$hash = hash( 'sha256', $post['post_content'] );
		foreach ( $hits ? ( new Content_Editor( $post['post_content'], $replace ) )->plan( $hits ) : array() as $edit ) {
			$ops[] = array(
				'image_id'     => $edit['images'][0],
				'field_key'    => 'post_content',
				'status'       => '' === $edit['message'] ? 'planned' : 'skipped',
				'message_code' => $edit['message'],
				'reversible'   => '' === $edit['message'] ? 1 : 0,
				'old_fragment' => $edit['old'],
				'new_fragment' => $edit['new'],
				'content_hash' => $hash,
				'location'     => array(
					'start'  => $edit['start'],
					'images' => $edit['images'],
				),
				'key'          => (string) $edit['start'],
				'bytes'        => strlen( $post['post_content'] ),
			) + $base;
		}
		return $ops ? $ops : $skip( 'not_found' );
	}

	/**
	 * Applies planned changes to one post.
	 *
	 * @param array[] $ops Operations for the same post.
	 * @return array<int, array{0: string, 1: string}> Status and reason by operation ID.
	 */
	public static function apply( array $ops ): array {
		$post_id = $ops[0]['object_id'];
		$fields  = array();
		foreach ( $ops as $op ) {
			$fields[ $op['field_key'] ][] = $op;
		}
		$results = array();
		foreach ( $fields as $field => $list ) {
			$reason = Post_Writer::blocked( $post_id );
			if ( '' === $reason ) {
				$reason = '_thumbnail_id' === $field ? self::apply_featured( $list[0] ) : self::apply_content( $post_id, $list );
			}
			$status = '' === $reason ? 'applied' : ( in_array( $reason, array( 'changed_since_preview', 'being_edited' ), true ) ? 'conflict' : 'failed' );
			foreach ( $list as $op ) {
				$results[ $op['id'] ] = array( $status, $reason );
			}
		}
		return $results;
	}

	/**
	 * Turns stored operations into edits.
	 *
	 * @param array[] $ops Operations.
	 */
	public static function edits( array $ops ): array {
		return array_map(
			static function ( $op ) {
				return array(
					'start' => (int) $op['location']['start'],
					'old'   => $op['old_fragment'],
					'new'   => $op['new_fragment'],
				);
			},
			$ops
		);
	}

	/**
	 * Changes the content once for all its operations.
	 *
	 * @param int     $post_id Post ID.
	 * @param array[] $ops     Operations.
	 * @return string Reason code, or empty.
	 */
	private static function apply_content( int $post_id, array $ops ): string {
		$batch = $ops[0]['batch_id'];
		$row   = Post_Writer::read( $post_id );
		$live  = $row['post_content'];
		if ( hash( 'sha256', $live ) !== $ops[0]['content_hash'] ) {
			// An earlier try may have saved the change and stopped before recording it.
			$backup = Operations::backup( $batch, 'post', $post_id, 'post_content' );
			if ( $backup && Content_Editor::apply( $backup->previous_value, self::edits( $ops ) ) === $live ) {
				Operations::set_applied( $batch, 'post', $post_id, 'post_content', $live );
				return '';
			}
			return 'changed_since_preview';
		}
		$new = Content_Editor::apply( $live, self::edits( $ops ) );
		if ( null === $new ) {
			return 'changed_since_preview';
		}
		if ( ! Operations::back_up( $batch, 'post', $post_id, 'post_content', $live ) ) {
			return 'no_backup';
		}
		$reason = Post_Writer::save( $row, $new );
		if ( '' === $reason ) {
			Operations::set_applied( $batch, 'post', $post_id, 'post_content', $new );
		}
		return $reason;
	}

	/**
	 * Changes the featured image.
	 *
	 * @param array $op Operation.
	 * @return string Reason code, or empty.
	 */
	private static function apply_featured( array $op ): string {
		$id   = $op['object_id'];
		$live = (string) get_post_meta( $id, '_thumbnail_id', true );
		if ( $live === $op['new_fragment'] && Operations::backup( $op['batch_id'], 'post', $id, '_thumbnail_id' ) ) {
			return ''; // Already done by an interrupted try.
		}
		if ( $live !== $op['old_fragment'] ) {
			return 'changed_since_preview';
		}
		if ( ! Operations::back_up( $op['batch_id'], 'post', $id, '_thumbnail_id', $live ) ) {
			return 'no_backup';
		}
		return self::set_featured( $op['batch_id'], $id, $op['new_fragment'] );
	}

	/**
	 * Stores or removes a featured image and checks the result.
	 *
	 * @param int    $batch_id Batch whose backup records the new state.
	 * @param int    $post_id  Post ID.
	 * @param string $value    Attachment ID, or empty for none.
	 * @return string Reason code, or empty.
	 */
	public static function set_featured( int $batch_id, int $post_id, string $value ): string {
		if ( '' === $value ) {
			delete_post_meta( $post_id, '_thumbnail_id' );
		} else {
			update_post_meta( $post_id, '_thumbnail_id', (int) $value );
		}
		clean_post_cache( $post_id );
		if ( (string) get_post_meta( $post_id, '_thumbnail_id', true ) !== $value ) {
			return 'not_saved_exactly';
		}
		Operations::set_applied( $batch_id, 'post', $post_id, '_thumbnail_id', $value );
		return '';
	}
}
