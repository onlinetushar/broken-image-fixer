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
	const ACCESS_DENIED      = 'access_denied';
	const TIMEOUT            = 'timeout';
	const RATE_LIMITED       = 'rate_limited';
	const SERVER_ERROR       = 'server_error';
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
	 * Answers from other websites that do not prove an image is missing.
	 */
	const UNCLEAR = array( self::ACCESS_DENIED, self::TIMEOUT, self::RATE_LIMITED, self::SERVER_ERROR );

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
			self::BROKEN_EXTERNAL    => __( 'Missing on other websites', 'broken-image-fixer' ),
			self::ACCESS_DENIED      => __( 'Other website refused access', 'broken-image-fixer' ),
			self::TIMEOUT            => __( 'Other website did not answer in time', 'broken-image-fixer' ),
			self::RATE_LIMITED       => __( 'Other website asked us to slow down', 'broken-image-fixer' ),
			self::SERVER_ERROR       => __( 'Other website had an error', 'broken-image-fixer' ),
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
			self::ACCESS_DENIED      => __( 'Access refused', 'broken-image-fixer' ),
			self::TIMEOUT            => __( 'No answer in time', 'broken-image-fixer' ),
			self::RATE_LIMITED       => __( 'Asked to slow down', 'broken-image-fixer' ),
			self::SERVER_ERROR       => __( 'Error on the other website', 'broken-image-fixer' ),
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
			'external'           => __( 'On another website, which has not been contacted.', 'broken-image-fixer' ),
			'external_unsafe'    => __( 'The address leads to a private network or an unusual port, so it was not contacted.', 'broken-image-fixer' ),
			'external_no_server' => __( 'The website could not be found. It may be closed.', 'broken-image-fixer' ),
			'external_failed'    => __( 'A secure connection to the website was not possible.', 'broken-image-fixer' ),
			'external_blocked'   => __( 'This site is set up not to contact other websites.', 'broken-image-fixer' ),
			'external_redirects' => __( 'The website sent us on too many times.', 'broken-image-fixer' ),
			'external_page'      => __( 'The website sent something other than an image.', 'broken-image-fixer' ),
			'external_unclear'   => __( 'The website gave an unclear answer.', 'broken-image-fixer' ),
			'dynamic'            => __( 'Made by a script, so there is no file to check.', 'broken-image-fixer' ),
			'remote_storage'     => __( 'Your media may be stored on another service.', 'broken-image-fixer' ),
			'not_on_disk'        => __( 'The folder is not on this server. Another service may supply it.', 'broken-image-fixer' ),
			'outside_folders'    => __( 'The file leads outside the folders that may be checked.', 'broken-image-fixer' ),
			'unreadable'         => __( 'The server cannot read this file.', 'broken-image-fixer' ),
			'unknown_location'   => __( 'The address does not match a known folder.', 'broken-image-fixer' ),
			'no_file_record'     => __( 'The Media Library item has no file recorded.', 'broken-image-fixer' ),
			'before_scaling'     => __( 'This is the large upload from before WordPress resized it.', 'broken-image-fixer' ),
			'scaled'             => __( 'The resized main image is missing, but the larger upload exists.', 'broken-image-fixer' ),
			'old_size'           => __( 'An old size that the Media Library no longer lists.', 'broken-image-fixer' ),
			'empty'              => __( 'The file is empty.', 'broken-image-fixer' ),
			'invalid'            => __( 'The file contains something other than an image.', 'broken-image-fixer' ),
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
			self::ACCESS_DENIED      => __( 'Open the page and check the image yourself. The website may block automatic checks.', 'broken-image-fixer' ),
			self::TIMEOUT            => __( 'Check again later.', 'broken-image-fixer' ),
			self::RATE_LIMITED       => __( 'Check again later.', 'broken-image-fixer' ),
			self::SERVER_ERROR       => __( 'Check again later.', 'broken-image-fixer' ),
			self::UNVERIFIED         => __( 'Open the page and check the image yourself.', 'broken-image-fixer' ),
		);
		return $advice[ $status ] ?? '';
	}
}
