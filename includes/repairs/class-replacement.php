<?php
/**
 * Replacement image.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * A Media Library image chosen by the administrator, and its working sizes.
 */
final class Replacement {

	/**
	 * Attachment ID.
	 *
	 * @var int
	 */
	public $id;

	/**
	 * Working files by size name. "full" is always present.
	 *
	 * @var array<string, array{url: string, width: int, height: int}>
	 */
	public $sizes = array();

	/**
	 * Loads an image and checks that it works.
	 *
	 * @param int      $id       Attachment ID.
	 * @param Recorder $recorder Shared tools.
	 * @return self|\WP_Error
	 */
	public static function load( int $id, Recorder $recorder ) {
		$record = Attachments::load( array( $id ) )[ $id ] ?? null;
		if ( ! $record || ! wp_attachment_is_image( $id ) || 'trash' === get_post_status( $id ) || ! current_user_can( 'read_post', $id ) ) {
			return new \WP_Error( 'cobif_replacement', __( 'Choose an image from the Media Library.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		$check  = $recorder->validator->check( $recorder->attachment_image( $record ), $record );
		$remote = Image_Status::UNVERIFIED === $check['status'] && 'remote_storage' === $check['detail'];
		$full   = wp_get_attachment_image_src( $id, 'full' );
		if ( ! $full || ( Image_Status::HEALTHY !== $check['status'] && ! $remote ) ) {
			return new \WP_Error( 'cobif_replacement', __( 'That image is broken too. Choose another one.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}

		$new     = new self();
		$new->id = $id;
		$add     = static function ( $name, $src ) use ( $new ) {
			$new->sizes[ $name ] = array(
				'url'    => $src[0],
				'width'  => (int) $src[1],
				'height' => (int) $src[2],
			);
		};
		$add( 'full', $full );
		$missing = $remote ? array() : $recorder->validator->missing_sizes( $record );
		foreach ( array_keys( $record['sizes'] ) as $name ) {
			$src = isset( $missing[ $name ] ) || in_array( $record['sizes'][ $name ], array_map( 'wp_basename', $missing ), true ) ? false : wp_get_attachment_image_src( $id, $name );
			if ( $src && ! empty( $src[3] ) ) {
				// The editor may limit the reported size to the theme's width, so read the true one.
				$real = image_get_intermediate_size( $id, $name );
				$add( $name, array( $src[0], $real['width'] ?? $src[1], $real['height'] ?? $src[2] ) );
			}
		}
		return $new;
	}

	/**
	 * Picks a file for a place in content.
	 *
	 * @param string $name  Size name used before, when known.
	 * @param int    $width Width needed, or 0 when unknown.
	 * @return array{url: string, width: int, height: int}
	 */
	public function pick( string $name, int $width ): array {
		if ( isset( $this->sizes[ $name ] ) ) {
			return $this->sizes[ $name ];
		}
		$best = $this->sizes['full'];
		foreach ( $width ? $this->sizes : array() as $size ) {
			// Cropped sizes have another shape and could cut off part of the picture.
			$same_shape = $best['height'] && $size['height'] && abs( $size['width'] / $size['height'] - $this->sizes['full']['width'] / max( 1, $this->sizes['full']['height'] ) ) < 0.02;
			if ( $same_shape && $size['width'] >= $width && $size['width'] < $best['width'] ) {
				$best = $size;
			}
		}
		return $best;
	}
}
