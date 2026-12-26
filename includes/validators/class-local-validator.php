<?php
/**
 * Local image checks.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Validators;

use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Decides the condition of an image from the disk and its attachment record.
 *
 * Anything uncertain is reported as unverified, never as broken.
 */
final class Local_Validator {

	/**
	 * Address resolver.
	 *
	 * @var Url_Resolver
	 */
	private $resolver;

	/**
	 * Real paths that files may be read from.
	 *
	 * @var string[]
	 */
	private $roots = array();

	/**
	 * Whether the whole uploads folder may live on another service.
	 *
	 * @var bool
	 */
	private $offloaded;

	/**
	 * Prepares the approved folders.
	 *
	 * @param Url_Resolver $resolver Address resolver.
	 */
	public function __construct( Url_Resolver $resolver ) {
		$this->resolver = $resolver;
		foreach ( $resolver->folders() as $folder ) {
			$real = realpath( $folder );
			if ( $real ) {
				$this->roots[] = trailingslashit( wp_normalize_path( $real ) );
			}
		}
		$known = function_exists( 'as3cf_init' ) || function_exists( 'ud_get_stateless_media' ) || function_exists( 'S3_Uploads\init' );

		/**
		 * Filters whether uploads may be stored outside this server.
		 *
		 * When true, a file absent from the disk is reported as unverified.
		 *
		 * @param bool $offloaded Detected value.
		 */
		$this->offloaded = (bool) apply_filters( 'cobif_media_offloaded', $known || $resolver->uploads_are_remote() );
	}

	/**
	 * Checks one image.
	 *
	 * @param array      $image      Result from Url_Resolver.
	 * @param array|null $attachment Record from Attachments::load(), when known.
	 * @param bool       $deleted    Whether the content names an attachment that no longer exists.
	 * @return array{status: string, detail: string, attachment: int}
	 */
	public function check( array $image, $attachment = null, bool $deleted = false ): array {
		if ( '' === $image['path'] ) {
			if ( '' === $image['url'] ) {
				return $deleted ? $this->result( Image_Status::MISSING_ATTACHMENT ) : $this->result( Image_Status::MISSING_ORIGINAL, 'no_file_record', $attachment );
			}
			$reasons = array(
				Url_Resolver::EXTERNAL => 'external',
				Url_Resolver::DYNAMIC  => 'dynamic',
			);
			return $this->result( Image_Status::UNVERIFIED, $reasons[ $image['kind'] ] ?? 'unknown_location' );
		}
		if ( false !== strpos( $image['path'], '://' ) ) {
			return $this->result( Image_Status::UNVERIFIED, 'remote_storage', $attachment );
		}

		$state = $this->file_state( $image['path'] );
		if ( 'ok' === $state ) {
			return $this->result( Image_Status::HEALTHY, '', $this->owns( $attachment, $image ) ? $attachment : null );
		}
		if ( 'invalid' === $state || 'empty' === $state ) {
			return $this->result( Image_Status::INVALID, $state, $this->owns( $attachment, $image ) ? $attachment : null );
		}
		if ( 'missing' !== $state ) {
			return $this->result( Image_Status::UNVERIFIED, $state );
		}
		if ( '' === $image['upload'] ) {
			// An absent folder may be served by a rewrite rule or image service instead.
			return is_dir( dirname( $image['path'] ) ) ? $this->result( Image_Status::BROKEN_LOCAL ) : $this->result( Image_Status::UNVERIFIED, 'not_on_disk' );
		}
		if ( $this->offloaded ) {
			return $this->result( Image_Status::UNVERIFIED, 'remote_storage', $attachment );
		}
		if ( $attachment && $this->owns( $attachment, $image ) ) {
			return $this->check_attachment_file( $image, $attachment );
		}
		return $this->result( $deleted ? Image_Status::MISSING_ATTACHMENT : Image_Status::BROKEN_LOCAL );
	}

	/**
	 * Lists generated files that an attachment records but the disk does not have.
	 *
	 * @param array $attachment Record from Attachments::load().
	 * @return array<string, string> Size name and path inside uploads.
	 */
	public function missing_sizes( array $attachment ): array {
		$missing = array();
		if ( '' === $attachment['file'] || $this->is_absolute( $attachment['file'] ) || false !== strpos( $this->resolver->upload_dir(), '://' ) ) {
			return $missing;
		}
		$folder = $this->folder( $attachment['file'] );
		foreach ( array_unique( $attachment['sizes'] ) as $name => $file ) {
			if ( ! file_exists( $this->resolver->upload_dir() . '/' . $folder . $file ) ) {
				$missing[ $name ] = $folder . $file;
			}
		}
		return $missing;
	}

	/**
	 * Whether a stored path is a full path, used by a few old imports.
	 *
	 * @param string $file Stored path.
	 */
	public function is_absolute( string $file ): bool {
		return (bool) preg_match( '#^(?:/|[a-z]:[\\\\/])#i', $file );
	}

	/**
	 * Classifies a missing file that belongs to an attachment.
	 *
	 * @param array $image      Resolved image.
	 * @param array $attachment Attachment record.
	 */
	private function check_attachment_file( array $image, array $attachment ): array {
		$public = wp_get_attachment_url( $attachment['id'] );
		if ( $public && ! $this->resolver->is_own_host( $public ) ) {
			return $this->result( Image_Status::UNVERIFIED, 'remote_storage', $attachment );
		}

		$name   = wp_basename( $image['path'] );
		$folder = dirname( $image['path'] ) . '/';
		$main   = wp_basename( $attachment['file'] );
		$source = '' !== $attachment['original'] && file_exists( $folder . $attachment['original'] );

		if ( $name === $main ) {
			$filtered = get_attached_file( $attachment['id'] );
			if ( $filtered && wp_normalize_path( $filtered ) !== $image['path'] && 'ok' === $this->file_state( wp_normalize_path( $filtered ) ) ) {
				return $this->result( Image_Status::HEALTHY, '', $attachment );
			}
			// WordPress makes the "-scaled" file from the larger upload, so it can be rebuilt.
			return $source ? $this->result( Image_Status::MISSING_THUMBNAIL, 'scaled', $attachment ) : $this->result( Image_Status::MISSING_ORIGINAL, '', $attachment );
		}
		if ( $name === $attachment['original'] ) {
			return $this->result( Image_Status::MISSING_ORIGINAL, 'before_scaling', $attachment );
		}
		if ( in_array( $name, $attachment['sizes'], true ) ) {
			$rebuildable = $source || file_exists( $folder . $main );
			return $this->result( $rebuildable ? Image_Status::MISSING_THUMBNAIL : Image_Status::MISSING_ORIGINAL, 'size', $attachment );
		}
		return $this->result( Image_Status::BROKEN_LOCAL, 'old_size', $attachment );
	}

	/**
	 * Whether a file belongs to an attachment. IDs saved in content can be out of date.
	 *
	 * @param array|null $attachment Attachment record.
	 * @param array      $image      Resolved image.
	 */
	private function owns( $attachment, array $image ): bool {
		if ( ! $attachment || '' === $attachment['file'] || '' === $image['upload'] ) {
			return false;
		}
		$name = wp_basename( $image['upload'] );
		$main = wp_basename( $attachment['file'] );
		if ( $this->folder( $attachment['file'] ) !== $this->folder( $image['upload'] ) ) {
			return false;
		}
		if ( $name === $main || $name === $attachment['original'] || in_array( $name, $attachment['sizes'], true ) ) {
			return true;
		}
		// A size the record no longer lists, for example after a theme change.
		$stem = preg_replace( '/-scaled$/', '', pathinfo( $main, PATHINFO_FILENAME ) );
		return (bool) preg_match( '/^' . preg_quote( $stem, '/' ) . '-\d+x\d+$/', pathinfo( $name, PATHINFO_FILENAME ) );
	}

	/**
	 * Looks at a file.
	 *
	 * @param string $path Full path.
	 * @return string ok, missing, empty, invalid, unreadable or outside_folders.
	 */
	private function file_state( string $path ): string {
		$found = $this->locate( $path );
		if ( '' === $found ) {
			return 'missing';
		}
		$real = realpath( $found );
		$real = $real ? wp_normalize_path( $real ) : '';
		$safe = false;
		foreach ( $this->roots as $root ) {
			$safe = $safe || 0 === strpos( $real, $root );
		}
		if ( ! $safe ) {
			return 'outside_folders';
		}
		if ( ! is_file( $real ) || ! is_readable( $real ) ) {
			return 'unreadable';
		}
		if ( 0 === filesize( $real ) ) {
			return 'empty';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- Reads only the first bytes of a local file.
		$start = file_get_contents( $real, false, null, 0, 1024 );
		if ( false === $start ) {
			return 'unreadable';
		}
		return self::looks_like_image( $start ) ? 'ok' : 'invalid';
	}

	/**
	 * Finds a file, allowing for the ways a non-English or encoded name can be stored.
	 *
	 * @param string $path Full path.
	 * @return string Empty when missing.
	 */
	private function locate( string $path ): string {
		if ( file_exists( $path ) ) {
			return $path;
		}
		$name  = wp_basename( $path );
		$tries = array( rawurlencode( $name ), strtolower( rawurlencode( $name ) ) );
		if ( class_exists( 'Normalizer' ) && preg_match( '/[^\x00-\x7F]/', $name ) ) {
			$tries[] = \Normalizer::normalize( $name, \Normalizer::FORM_C );
			$tries[] = \Normalizer::normalize( $name, \Normalizer::FORM_D );
		}
		foreach ( $tries as $try ) {
			if ( $try && $try !== $name && file_exists( dirname( $path ) . '/' . $try ) ) {
				return dirname( $path ) . '/' . $try;
			}
		}
		return '';
	}

	/**
	 * Recognises image formats by their first bytes. This catches error pages saved as images.
	 *
	 * @param string $start First bytes of the file.
	 */
	public static function looks_like_image( string $start ): bool {
		return (bool) preg_match( '/^(?:\xFF\xD8\xFF|\x89PNG\r\n|GIF8[79]a|RIFF.{4}WEBP|.{4}ftyp(?:avi[fs]|mif1|msf1|hei[cxms]|hev[cx])|BM|\x00\x00\x01\x00|II\x2A\x00|MM\x00\x2A)/s', $start )
			|| ( false !== stripos( $start, '<svg' ) && false === stripos( $start, '<html' ) )
			// A long licence comment can come before the svg tag.
			|| (bool) preg_match( '/^\s*(?:\xEF\xBB\xBF)?(?:<\?xml|<!--|<!DOCTYPE svg)/i', $start );
	}

	/**
	 * Folder part of a path inside uploads.
	 *
	 * @param string $file Path.
	 * @return string With a trailing slash, or empty.
	 */
	private function folder( string $file ): string {
		$folder = dirname( $file );
		return '.' === $folder ? '' : $folder . '/';
	}

	/**
	 * Builds a result.
	 *
	 * @param string     $status     Image_Status value.
	 * @param string     $detail     Short reason code.
	 * @param array|null $attachment Attachment record.
	 */
	private function result( string $status, string $detail = '', $attachment = null ): array {
		return array(
			'status'     => $status,
			'detail'     => $detail,
			'attachment' => $attachment['id'] ?? 0,
		);
	}
}
