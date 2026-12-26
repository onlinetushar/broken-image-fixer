<?php
/**
 * Repair planning.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a request into a stored list of exact changes, a few at a time. Changes nothing itself.
 */
final class Planner {

	/**
	 * Shared tools.
	 *
	 * @var Recorder
	 */
	private $recorder;

	/**
	 * New image, for replacements.
	 *
	 * @var Replacement|null
	 */
	private $replace;

	/**
	 * Sets up a planner.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $batch    Batch.
	 * @throws Repair_Conflict When the chosen image no longer works.
	 */
	public function __construct( Recorder $recorder, array $batch ) {
		$this->recorder = $recorder;
		if ( 'replace' === $batch['action'] ) {
			$loaded = Replacement::load( (int) $batch['params']['replacement'], $recorder );
			if ( is_wp_error( $loaded ) ) {
				throw new Repair_Conflict( 'replacement_broken' );
			}
			$this->replace = $loaded;
		}
	}

	/**
	 * Plans the next piece.
	 *
	 * @param array $batch Batch, updated in place.
	 * @return bool Whether the plan is complete.
	 */
	public function step( array &$batch ): bool {
		if ( 'undo' === $batch['action'] ) {
			return $this->plan_undo( $batch );
		}
		if ( ! empty( $batch['params']['places'] ) ) {
			return $this->plan_places( $batch );
		}
		$is_content = in_array( $batch['action'], array( 'replace', 'remove' ), true );
		$images     = self::images( $batch, $is_content ? 1 : 50 );
		if ( ! $images ) {
			return true;
		}
		if ( $is_content ) {
			$this->plan_image( $batch, $images[0] );
			return false;
		}
		foreach ( $images as $image ) {
			$op = 'regenerate' === $batch['action'] ? Image_Files::plan( $this->recorder, $image ) : Image_Choices::plan( $batch['action'], $image );
			$this->add( $batch, $op );
			$batch['state']['image'] = (int) $image->id;
			++$batch['state']['images'];
		}
		return false;
	}

	/**
	 * Reads the next chosen images.
	 *
	 * @param array $batch Batch.
	 * @param int   $limit Most to return.
	 * @return object[]
	 */
	public static function images( array $batch, int $limit ): array {
		$after = $batch['state']['image'];
		if ( isset( $batch['params']['filters'] ) ) {
			return Report::images_after( $batch['params']['filters'], $after, $limit );
		}
		$ids = array_filter(
			$batch['params']['images'] ?? array(),
			static function ( $id ) use ( $after ) {
				return $id > $after;
			}
		);
		sort( $ids );
		// Deleted images leave gaps, so look a little further than the limit.
		return array_slice( Report::images( array_slice( $ids, 0, $limit + 200 ) ), 0, $limit );
	}

	/**
	 * Plans the posts that use one image.
	 *
	 * @param array  $batch Batch, updated in place.
	 * @param object $image Image row.
	 */
	private function plan_image( array &$batch, $image ): void {
		$id    = (int) $image->id;
		$posts = Report::posts_using( $id, $batch['state']['object'], 10 );
		if ( ! $posts ) {
			if ( ! $batch['state']['object'] ) {
				$this->add(
					$batch,
					array(
						'object_type'  => 'image',
						'object_id'    => $id,
						'image_id'     => $id,
						'operation'    => $batch['action'],
						'status'       => 'skipped',
						'message_code' => 'media_only',
						'reversible'   => 0,
					)
				);
			}
			$batch['state']['image']  = $id;
			$batch['state']['object'] = 0;
			++$batch['state']['images'];
			return;
		}
		$done = Operations::planned_objects( $batch['id'], 'post', $posts );
		foreach ( array_diff( $posts, $done ) as $post_id ) {
			$this->plan_post( $batch, $post_id, $this->chosen_in( $batch, $post_id ), null );
		}
		$batch['state']['object'] = end( $posts );
	}

	/**
	 * Lists the chosen images in one post. All of them are changed together.
	 *
	 * @param array $batch   Batch.
	 * @param int   $post_id Post ID.
	 * @return array<string, int> Image ID by hash.
	 */
	private function chosen_in( array $batch, int $post_id ): array {
		$ids = Results::images_in( 'post', $post_id );
		$ids = isset( $batch['params']['filters'] ) ? Report::matching( $batch['params']['filters'], $ids ) : array_values( array_intersect( $ids, $batch['params']['images'] ) );
		return array_map( 'intval', array_column( Report::images( $ids ), 'id', 'ref_hash' ) );
	}

	/**
	 * Plans chosen places only.
	 *
	 * @param array $batch Batch, updated in place.
	 */
	private function plan_places( array &$batch ): bool {
		$places                   = Report::places_by_id( $batch['params']['places'] );
		$batch['state']['images'] = 1;
		if ( in_array( $batch['action'], array( 'ignore', 'unignore' ), true ) ) {
			foreach ( $places as $place ) {
				$this->add( $batch, Image_Choices::plan_place( $batch['action'], $place ) );
			}
			return true;
		}
		$posts = array();
		foreach ( $places as $place ) {
			if ( 'post' === $place->object_type ) {
				$posts[ (int) $place->object_id ][ $place->occurrence_hash ] = (int) $place->image_id;
			}
		}
		ksort( $posts );
		$left = 10;
		foreach ( $posts as $post_id => $chosen ) {
			if ( $post_id <= $batch['state']['object'] ) {
				continue;
			}
			if ( ! $left-- ) {
				return false;
			}
			$images = array_map( 'intval', array_column( Report::images( array_values( array_unique( $chosen ) ) ), 'id', 'ref_hash' ) );
			$this->plan_post( $batch, $post_id, $images, $chosen );
			$batch['state']['object'] = $post_id;
		}
		return true;
	}

	/**
	 * Plans one post.
	 *
	 * @param array      $batch   Batch, updated in place.
	 * @param int        $post_id Post ID.
	 * @param int[]      $images  Image ID by hash.
	 * @param array|null $places  Occurrence hashes as keys, or null for all.
	 */
	private function plan_post( array &$batch, int $post_id, array $images, $places ): void {
		if ( ! $images ) {
			return;
		}
		$bytes = 0;
		foreach ( Post_Repair::plan( $this->recorder, $post_id, $batch['action'], $this->replace, $images, $places ) as $op ) {
			if ( 'planned' === ( $op['status'] ?? 'planned' ) ) {
				$bytes = max( $bytes, $op['bytes'] ?? 0 );
			}
			$this->add( $batch, $op );
		}
		$batch['state']['bytes'] += $bytes;
		++$batch['state']['objects'];
	}

	/**
	 * Plans an undo.
	 *
	 * @param array $batch Batch, updated in place.
	 */
	private function plan_undo( array &$batch ): bool {
		$after = $batch['state']['object'];
		if ( ! empty( $batch['params']['operations'] ) ) {
			$targets = $after ? array() : Operations::by_id( $batch['params']['operations'] );
		} else {
			$targets = Operations::page( $batch['params']['batch'], 'applied', $after, 50 );
		}
		foreach ( $targets as $target ) {
			if ( (int) $batch['params']['batch'] === $target['batch_id'] ) {
				$this->add( $batch, Undo::plan( $target ) );
			}
			$batch['state']['object'] = max( $batch['state']['object'], $target['id'] );
		}
		return ! $targets;
	}

	/**
	 * Stores an operation and adds it to the plan's fingerprint.
	 *
	 * @param array $batch Batch, updated in place.
	 * @param array $op    Operation.
	 */
	private function add( array &$batch, array $op ): void {
		if ( ! Operations::add( $batch['id'], $op ) ) {
			return;
		}
		$parts = array( $batch['state']['chain'], $op['object_type'], $op['object_id'], $op['field_key'] ?? '', $op['status'] ?? 'planned', $op['old_fragment'] ?? '', $op['new_fragment'] ?? '' );

		$batch['state']['chain'] = hash( 'sha256', implode( "\n", $parts ) );
		if ( 'planned' === ( $op['status'] ?? 'planned' ) ) {
			++$batch['total'];
		} else {
			++$batch['skipped'];
		}
	}
}
