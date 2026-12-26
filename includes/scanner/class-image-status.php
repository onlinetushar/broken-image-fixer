<?php
/**
 * Image conditions.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * The condition of an image file. Ignored and fixed are stored separately, as a resolution.
 */
final class Image_Status {

	const HEALTHY            = 'healthy';
	const MISSING_ORIGINAL   = 'missing_original';
	const MISSING_THUMBNAIL  = 'missing_thumbnail';
	const MISSING_ATTACHMENT = 'missing_attachment';
	const BROKEN_LOCAL       = 'broken_local_url';
	const BROKEN_EXTERNAL    = 'broken_external_url';
	const INVALID            = 'invalid_image';
	const UNVERIFIED         = 'unverified';

	/**
	 * Conditions that are confirmed problems. Uncertain results never belong here.
	 */
	const BROKEN = array(
		self::MISSING_ORIGINAL,
		self::MISSING_THUMBNAIL,
		self::MISSING_ATTACHMENT,
		self::BROKEN_LOCAL,
		self::BROKEN_EXTERNAL,
		self::INVALID,
	);

	/**
	 * Labels for the conditions the scanner can report today.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::MISSING_ORIGINAL   => __( 'Missing original files', 'broken-image-fixer' ),
			self::MISSING_THUMBNAIL  => __( 'Missing thumbnails', 'broken-image-fixer' ),
			self::MISSING_ATTACHMENT => __( 'Deleted Media Library items', 'broken-image-fixer' ),
			self::BROKEN_LOCAL       => __( 'Other missing files on this site', 'broken-image-fixer' ),
			self::INVALID            => __( 'Files that are not valid images', 'broken-image-fixer' ),
			self::UNVERIFIED         => __( 'Could not be verified', 'broken-image-fixer' ),
		);
	}

	/**
	 * Label for one image.
	 *
	 * @param string $status Condition.
	 */
	public static function label( string $status ): string {
		$labels = array(
			self::HEALTHY            => __( 'Healthy', 'broken-image-fixer' ),
			self::MISSING_ORIGINAL   => __( 'Missing original file', 'broken-image-fixer' ),
			self::MISSING_THUMBNAIL  => __( 'Missing thumbnail', 'broken-image-fixer' ),
			self::MISSING_ATTACHMENT => __( 'Deleted from Media Library', 'broken-image-fixer' ),
			self::BROKEN_LOCAL       => __( 'Missing file', 'broken-image-fixer' ),
			self::BROKEN_EXTERNAL    => __( 'Missing on another website', 'broken-image-fixer' ),
			self::INVALID            => __( 'Not a valid image', 'broken-image-fixer' ),
			self::UNVERIFIED         => __( 'Could not be verified', 'broken-image-fixer' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Explains a reason code.
	 *
	 * @param string $detail Reason code.
	 * @return string Empty when the label says enough.
	 */
	public static function reason( string $detail ): string {
		$reasons = array(
			'external'         => __( 'On another website, which has not been contacted.', 'broken-image-fixer' ),
			'dynamic'          => __( 'Made by a script, so there is no file to check.', 'broken-image-fixer' ),
			'remote_storage'   => __( 'Your media may be stored on another service.', 'broken-image-fixer' ),
			'not_on_disk'      => __( 'The folder is not on this server. Another service may supply it.', 'broken-image-fixer' ),
			'outside_folders'  => __( 'The file leads outside the folders that may be checked.', 'broken-image-fixer' ),
			'unreadable'       => __( 'The server cannot read this file.', 'broken-image-fixer' ),
			'unknown_location' => __( 'The address does not match a known folder.', 'broken-image-fixer' ),
			'no_file_record'   => __( 'The Media Library item has no file recorded.', 'broken-image-fixer' ),
			'before_scaling'   => __( 'This is the large upload from before WordPress resized it.', 'broken-image-fixer' ),
			'scaled'           => __( 'The resized main image is missing, but the larger upload exists.', 'broken-image-fixer' ),
			'old_size'         => __( 'An old size that the Media Library no longer lists.', 'broken-image-fixer' ),
			'empty'            => __( 'The file is empty.', 'broken-image-fixer' ),
			'invalid'          => __( 'The file contains something other than an image.', 'broken-image-fixer' ),
		);
		return $reasons[ $detail ] ?? '';
	}

	/**
	 * Suggests a safe next step.
	 *
	 * @param string $status Condition.
	 * @param string $detail Reason code.
	 */
	public static function advice( string $status, string $detail ): string {
		if ( self::BROKEN_LOCAL === $status && 'old_size' === $detail ) {
			return __( 'Use a size that still exists for this image.', 'broken-image-fixer' );
		}
		$advice = array(
			self::MISSING_ORIGINAL   => __( 'Restore the file from a backup, or choose another image.', 'broken-image-fixer' ),
			self::MISSING_THUMBNAIL  => __( 'Rebuild the thumbnail. A larger version still exists.', 'broken-image-fixer' ),
			self::MISSING_ATTACHMENT => __( 'Choose another image, or remove this one.', 'broken-image-fixer' ),
			self::BROKEN_LOCAL       => __( 'Correct the address, restore the file or choose another image.', 'broken-image-fixer' ),
			self::BROKEN_EXTERNAL    => __( 'Choose another image, or remove this one.', 'broken-image-fixer' ),
			self::INVALID            => __( 'Restore a good copy of the file.', 'broken-image-fixer' ),
			self::UNVERIFIED         => __( 'Open the page and check the image yourself.', 'broken-image-fixer' ),
		);
		return $advice[ $status ] ?? '';
	}
}
