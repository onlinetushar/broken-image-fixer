<?php
/**
 * Image file repairs.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- Needs exact, local, never-overwrite file handling that WP_Filesystem cannot give. Failures are checked.

/**
 * Rebuilds missing thumbnails and restores missing files.
 *
 * Writes only inside the uploads folder and never replaces a file without separate approval.
 */
final class Image_Files {

	/**
	 * Largest damaged file kept in the database so that an overwrite can be undone.
	 */
	const MAX_KEPT_BYTES = 1048576;

	/**
	 * Files that can be restored. SVG files can contain scripts, so they are never accepted.
	 */
	const TYPES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
		'avif'         => 'image/avif',
	);

	/**
	 * Plans rebuilding the missing files of one attachment.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param object   $image    Image row.
	 * @return array Operation.
	 */
	public static function plan( Recorder $recorder, $image ): array {
		$id     = (int) $image->attachment_id;
		$op     = array(
			'object_type' => 'attachment',
			'object_id'   => $id,
			'image_id'    => (int) $image->id,
			'field_key'   => 'files',
			'operation'   => 'regenerate',
		);
		$reason = Image_Status::MISSING_THUMBNAIL !== $image->check_status || ! $id ? 'not_a_thumbnail' : ( current_user_can( 'edit_post', $id ) && current_user_can( 'upload_files' ) ? '' : 'no_permission' );
		$record = Attachments::load( array( $id ) )[ $id ] ?? null;
		$files  = '' === $reason && $record ? self::missing( $recorder, $record ) : array();
		if ( '' === $reason && ! $files ) {
			$reason = 'nothing_missing';
		}
		if ( '' === $reason && is_string( self::source( $recorder, $record ) ) ) {
			$reason = 'no_source';
		}
		if ( '' !== $reason ) {
			return $op + array(
				'status'       => 'skipped',
				'message_code' => $reason,
				'reversible'   => 0,
				'key'          => $id ? '' : 'image' . $image->id,
			);
		}
		return $op + array( 'new_fragment' => wp_json_encode( array( 'files' => array_values( $files ) ) ) );
	}

	/**
	 * Rebuilds the planned files.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $op       Operation.
	 * @return array{0: string, 1: string} Status and reason.
	 */
	public static function regenerate( Recorder $recorder, array $op ): array {
		$id = $op['object_id'];
		if ( ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'upload_files' ) ) {
			return array( 'failed', 'no_permission' );
		}
		$record = Attachments::load( array( $id ) )[ $id ] ?? null;
		if ( ! $record ) {
			return array( 'failed', 'missing_item' );
		}
		$wanted = array_column( (array) ( json_decode( $op['new_fragment'], true )['files'] ?? array() ), null, 'file' );
		$made   = array_filter( $wanted, static function ( $file ) { return isset( $file['sha256'] ); } ); // phpcs:ignore
		$result = self::build( $recorder, $record, array_diff_key( $wanted, $made ) );
		Operations::set_result( $op['id'], wp_json_encode( array( 'files' => array_merge( array_values( $made ), $result['made'] ), 'failed' => $result['failed'] ) ) ); // phpcs:ignore WordPress.Arrays
		if ( ! $result['made'] && ! $made ) {
			return array( 'failed', $result['reason'] );
		}
		return array( 'applied', $result['failed'] ? 'some_sizes_failed' : '' );
	}

	/**
	 * Lists the recorded files that are missing, with their sizes.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $record   Attachment record.
	 * @return array<string, array{file: string, size: string, width: int, height: int}>
	 */
	private static function missing( Recorder $recorder, array $record ): array {
		$meta  = wp_get_attachment_metadata( $record['id'], true );
		$found = array();
		$main  = $recorder->attachment_image( $record );
		if ( '' !== $main['path'] && '' !== $record['original'] && ! file_exists( $main['path'] ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) ) {
			$found[ $record['file'] ] = array(
				'file'   => $record['file'],
				'size'   => 'full',
				'width'  => (int) $meta['width'],
				'height' => (int) $meta['height'],
			);
		}
		foreach ( $recorder->validator->missing_sizes( $record ) as $name => $file ) {
			$size = $meta['sizes'][ $name ] ?? array();
			if ( ! empty( $size['width'] ) && ! empty( $size['height'] ) ) {
				$found[ $file ] = array(
					'file'   => $file,
					'size'   => (string) $name,
					'width'  => (int) $size['width'],
					'height' => (int) $size['height'],
				);
			}
		}
		return $found;
	}

	/**
	 * Finds the best file to rebuild from.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $record   Attachment record.
	 * @return array{path: string}|string Reason code when there is none.
	 */
	private static function source( Recorder $recorder, array $record ) {
		$main = $recorder->attachment_image( $record );
		if ( '' === $main['path'] || '' === $main['upload'] ) {
			return 'no_source';
		}
		if ( self::is_inside_uploads( $recorder, $main['path'] ) && is_file( $main['path'] ) && wp_getimagesize( $main['path'] ) ) {
			return array( 'path' => $main['path'] );
		}
		$original = dirname( $main['path'] ) . '/' . $record['original'];
		// An image cropped or rotated in WordPress differs from its first upload, so that upload is no use.
		if ( '' === $record['original'] || preg_match( '/-e\d{10,}/', wp_basename( $main['path'] ) ) || ! self::is_inside_uploads( $recorder, $original ) || ! is_file( $original ) || ! wp_getimagesize( $original ) ) {
			return 'no_source';
		}
		return array( 'path' => $original );
	}

	/**
	 * Builds files.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $record   Attachment record.
	 * @param array[]  $wanted   Files from missing().
	 * @return array{made: array[], failed: string[], reason: string}
	 */
	private static function build( Recorder $recorder, array $record, array $wanted ): array {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_raise_memory_limit( 'image' );
		$out    = array(
			'made'   => array(),
			'failed' => array(),
			'reason' => '',
		);
		$source = self::source( $recorder, $record );
		if ( is_string( $source ) ) {
			return array(
				'failed' => array_column( $wanted, 'size' ),
				'reason' => $source,
			) + $out;
		}
		$registered = wp_get_registered_image_subsizes();
		foreach ( $wanted as $file ) {
			$target = $recorder->resolver->upload_dir() . '/' . $file['file'];
			$crop   = $registered[ $file['size'] ]['crop'] ?? true;
			$reason = self::make( $recorder, $source['path'], $target, $file['width'], $file['height'], is_array( $crop ) ? $crop : true );
			if ( '' !== $reason ) {
				$out['failed'][] = $file['size'];
				$out['reason']   = $reason;
				continue;
			}
			$out['made'][] = $file + array( 'sha256' => hash_file( 'sha256', $target ) );
		}
		if ( $out['made'] ) {
			self::update_file_sizes( $record['id'], $out['made'], $recorder->resolver->upload_dir() );
		}
		return $out;
	}

	/**
	 * Makes one resized file with an exact name and size.
	 *
	 * @param Recorder   $recorder Shared tools.
	 * @param string     $source   Full path to read.
	 * @param string     $target   Full path to write.
	 * @param int        $width    Width.
	 * @param int        $height   Height.
	 * @param bool|array $crop     Crop position.
	 * @return string Reason code, or empty.
	 */
	private static function make( Recorder $recorder, string $source, string $target, int $width, int $height, $crop ): string {
		if ( ! self::is_inside_uploads( $recorder, $target ) ) {
			return 'unsafe_path';
		}
		if ( file_exists( $target ) ) {
			return 'file_exists';
		}
		$type   = wp_check_filetype( $target );
		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) || ! $type['type'] || ! $editor->supports_mime_type( $type['type'] ) ) {
			return 'format_not_supported';
		}
		if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
			$editor->maybe_exif_rotate();
		}
		$size = $editor->get_size();
		if ( $size['width'] < $width || $size['height'] < $height ) {
			return 'source_too_small';
		}
		if ( ( $size['width'] !== $width || $size['height'] !== $height ) && is_wp_error( $editor->resize( $width, $height, $crop ) ) ) {
			return 'resize_failed';
		}
		// Another plugin may turn new images into WebP, which would not match the recorded name.
		$same_format = static function () {
			return array();
		};
		$temporary   = dirname( $target ) . '/cobif-' . wp_generate_password( 12, false ) . '.' . $type['ext'];
		add_filter( 'image_editor_output_format', $same_format, PHP_INT_MAX );
		$saved = $editor->save( $temporary, $type['type'] );
		remove_filter( 'image_editor_output_format', $same_format, PHP_INT_MAX );
		$written = is_wp_error( $saved ) ? '' : $saved['path'];
		$real    = $written ? wp_getimagesize( $written ) : false;
		$reason  = '';
		if ( ! $real ) {
			$reason = 'not_writable';
		} elseif ( $real[0] !== $width || $real[1] !== $height || $real['mime'] !== $type['type'] ) {
			$reason = 'resize_failed';
		} elseif ( ! self::place( $written, $target ) ) {
			$reason = file_exists( $target ) ? 'file_exists' : 'not_writable';
		}
		foreach ( array_unique( array_filter( array( $written, $temporary ) ) ) as $leftover ) {
			if ( file_exists( $leftover ) ) {
				unlink( $leftover );
			}
		}
		return $reason;
	}

	/**
	 * Puts a finished file in place without ever replacing one.
	 *
	 * @param string $from Full path.
	 * @param string $to   Full path.
	 */
	private static function place( string $from, string $to ): bool {
		// Making a second name for the file fails when the target exists, even if it appeared a moment ago.
		$done = function_exists( 'link' ) && @link( $from, $to );
		if ( ! $done && ! file_exists( $to ) ) {
			$out  = @fopen( $to, 'x' );
			$in   = $out ? fopen( $from, 'r' ) : false;
			$done = $in && stream_copy_to_stream( $in, $out ) === filesize( $from );
			if ( $in ) {
				fclose( $in );
			}
			if ( $out ) {
				fclose( $out );
				if ( ! $done ) {
					unlink( $to );
				}
			}
		}
		if ( $done ) {
			$mode = stat( dirname( $to ) )['mode'] & 0000666;
			@chmod( $to, $mode );
			clearstatcache( true, $to );
		}
		return $done;
	}

	/**
	 * Whether a path stays inside uploads once links are followed.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param string   $path     Full path.
	 */
	private static function is_inside_uploads( Recorder $recorder, string $path ): bool {
		if ( false !== strpos( $path, "\0" ) ) {
			return false;
		}
		$base   = $recorder->resolver->upload_dir();
		$inside = 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path; // WP-CLI may be given a WordPress folder with ".." in it.
		$root   = realpath( $base );
		$folder = realpath( dirname( $path ) );
		$file   = file_exists( $path ) || is_link( $path ) ? realpath( $path ) : null;
		if ( ! $root || ! $folder || false === $file || preg_match( '#(?:^|/)\.\.(?:/|$)#', $inside ) ) {
			return false;
		}
		$root = trailingslashit( wp_normalize_path( $root ) );
		return 0 === strpos( trailingslashit( wp_normalize_path( $folder ) ), $root ) && ( null === $file || 0 === strpos( wp_normalize_path( $file ), $root ) );
	}

	/**
	 * Updates recorded file sizes where WordPress keeps them. Names and dimensions stay as they were.
	 *
	 * @param int     $id     Attachment ID.
	 * @param array[] $made   New files.
	 * @param string  $folder Uploads folder.
	 */
	private static function update_file_sizes( int $id, array $made, string $folder ): void {
		$meta    = wp_get_attachment_metadata( $id, true );
		$changed = false;
		foreach ( $made as $file ) {
			$bytes = (int) filesize( $folder . '/' . $file['file'] );
			if ( isset( $meta['sizes'][ $file['size'] ]['filesize'] ) && $meta['sizes'][ $file['size'] ]['filesize'] !== $bytes ) {
				$meta['sizes'][ $file['size'] ]['filesize'] = $bytes;
				$changed                                    = true;
			}
		}
		if ( $changed ) {
			self::save_meta( $id, $meta );
		}
	}

	/**
	 * Saves attachment details exactly as given.
	 *
	 * @param int   $id   Attachment ID.
	 * @param array $meta Details.
	 */
	private static function save_meta( int $id, array $meta ): void {
		// WordPress takes away one level of backslashes, which only a few photo descriptions have.
		$has_slashes = false !== strpos( maybe_serialize( $meta ), '\\' );
		wp_update_attachment_metadata( $id, $has_slashes ? wp_slash( $meta ) : $meta );
	}

	/**
	 * Describes where a file for a broken image would be restored.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param object   $image    Image row.
	 * @return array{file: string, path: string, exists: bool, attachment: int, width: int, height: int, kept: bool}|null Null when it cannot be restored.
	 */
	public static function restore_target( Recorder $recorder, $image ) {
		if ( ! in_array( $image->check_status, array( Image_Status::MISSING_ORIGINAL, Image_Status::BROKEN_LOCAL, Image_Status::MISSING_ATTACHMENT, Image_Status::INVALID ), true ) ) {
			return null;
		}
		$id     = (int) $image->attachment_id;
		$record = $id ? Attachments::load( array( $id ) )[ $id ] ?? null : null;
		$found  = '' !== $image->url ? $recorder->resolver->resolve( $image->url ) : null;
		$file   = $found ? $found['upload'] : '';
		$width  = 0;
		$height = 0;
		if ( $record && 'old_size' === $image->detail ) {
			return null; // The full image still exists, so this only needs a different size.
		}
		if ( $record && Image_Status::INVALID !== $image->check_status && wp_basename( $file ) !== $record['original'] ) {
			$file = $record['file']; // Thumbnails are rebuilt from the main file.
		}
		if ( '' === $file || $recorder->validator->is_absolute( $file ) || validate_file( $file ) || false !== strpos( $recorder->resolver->upload_dir(), '://' ) || $recorder->resolver->uploads_are_remote() ) {
			return null;
		}
		$type = wp_check_filetype( $file );
		if ( ! in_array( $type['type'], self::TYPES, true ) ) {
			return null;
		}
		if ( $record && $file === $record['file'] ) {
			$meta   = wp_get_attachment_metadata( $id, true );
			$width  = (int) ( $meta['width'] ?? 0 );
			$height = (int) ( $meta['height'] ?? 0 );
		}
		$path   = $recorder->resolver->upload_dir() . '/' . $file;
		$exists = file_exists( $path );
		return array(
			'file'       => $file,
			'path'       => $path,
			'exists'     => $exists,
			'attachment' => $record ? $id : 0,
			'width'      => $width,
			'height'     => $height,
			'kept'       => ! $exists || filesize( $path ) <= self::MAX_KEPT_BYTES,
		);
	}

	/**
	 * Restores a file from an upload that WordPress has already accepted.
	 *
	 * @param Recorder $recorder  Shared tools.
	 * @param object   $image     Image row.
	 * @param string   $upload    Full path of the accepted upload. The caller removes it.
	 * @param bool     $overwrite Whether replacing a damaged file was approved.
	 * @return int|\WP_Error Batch ID.
	 */
	public static function restore( Recorder $recorder, $image, string $upload, bool $overwrite ) {
		$fail   = static function ( $text ) {
			return new \WP_Error( 'cobif_restore', $text, array( 'status' => 400 ) );
		};
		$target = self::restore_target( $recorder, $image );
		if ( ! $target ) {
			return $fail( __( 'This image cannot be restored from a file. Choose another image instead.', 'broken-image-fixer' ) );
		}
		if ( ! current_user_can( 'upload_files' ) || ( $target['attachment'] && ! current_user_can( 'edit_post', $target['attachment'] ) ) ) {
			return $fail( __( 'You are not allowed to change this image.', 'broken-image-fixer' ) );
		}
		$type  = wp_check_filetype( $target['file'] )['type'];
		$real  = wp_getimagesize( $upload );
		$check = wp_check_filetype_and_ext( $upload, wp_basename( $target['file'] ) );
		if ( ! $real || $real['mime'] !== $type || $check['type'] !== $type || $check['proper_filename'] ) {
			/* translators: %s: file extension. */
			return $fail( sprintf( __( 'The file must be a real %s image, because that is the type the site expects.', 'broken-image-fixer' ), strtoupper( pathinfo( $target['file'], PATHINFO_EXTENSION ) ) ) );
		}
		$editor = wp_get_image_editor( $upload );
		if ( is_wp_error( $editor ) && 'image_no_editor' !== $editor->get_error_code() ) {
			return $fail( __( 'The file is damaged or is not an image.', 'broken-image-fixer' ) );
		}
		unset( $editor );
		if ( ! wp_mkdir_p( dirname( $target['path'] ) ) || ! self::is_inside_uploads( $recorder, $target['path'] ) ) {
			return $fail( __( 'The uploads folder for this image cannot be used.', 'broken-image-fixer' ) );
		}
		$exists = file_exists( $target['path'] );
		if ( $exists && ( ! $overwrite || 'invalid_image' !== $image->check_status ) ) {
			return $fail( __( 'A file already exists there. Confirm that it may be replaced.', 'broken-image-fixer' ) );
		}

		$damaged = $exists && $target['kept'] ? file_get_contents( $target['path'] ) : '';
		if ( false === $damaged ) {
			return $fail( __( 'The damaged file cannot be read, so it could not be backed up. Nothing was changed.', 'broken-image-fixer' ) );
		}

		$id    = $target['attachment'];
		$batch = Batches::create( 'restore', array( 'image' => (int) $image->id ), 'running' );
		$meta  = $id ? wp_get_attachment_metadata( $id, true ) : false;
		$old   = wp_json_encode(
			array(
				'meta' => $meta,
				'file' => base64_encode( $damaged ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Binary data stored as text.
			)
		);
		$op    = array(
			'object_type'  => $id ? 'attachment' : 'image',
			'object_id'    => $id ? $id : (int) $image->id,
			'image_id'     => (int) $image->id,
			'field_key'    => 'files',
			'operation'    => 'restore',
			'old_fragment' => $exists ? 'damaged' : '',
			'reversible'   => $exists && ! $target['kept'] ? 0 : 1,
		);
		if ( ! $batch || ! Operations::back_up( $batch, $op['object_type'], $op['object_id'], 'files', $old ) || ! Operations::add( $batch, $op ) ) {
			return $fail( __( 'The repair record could not be saved, so nothing was changed.', 'broken-image-fixer' ) );
		}
		$ops = Operations::page( $batch, '', 0, 1 );
		$op  = $ops[0];

		if ( $exists ) {
			$ready  = $target['path'] . '.' . wp_generate_password( 8, false ) . '.tmp';
			$placed = self::place( $upload, $ready ) && rename( $ready, $target['path'] );
		} else {
			$placed = self::place( $upload, $target['path'] );
		}
		if ( ! $placed || hash_file( 'sha256', $target['path'] ) !== hash_file( 'sha256', $upload ) ) {
			Operations::mark( array( $op['id'] ), 'failed', 'not_writable' );
			self::finish( $batch, 0, 1 );
			return $fail( __( 'The file could not be saved. Check that the uploads folder is writable.', 'broken-image-fixer' ) );
		}
		$files = array(
			array(
				'file'     => $target['file'],
				'size'     => 'full',
				'sha256'   => hash_file( 'sha256', $target['path'] ),
				'replaced' => $exists,
			),
		);
		$note  = '';
		if ( $id ) {
			$record = Attachments::load( array( $id ) )[ $id ];
			if ( is_array( $meta ) && $target['file'] === $record['file'] ) {
				$meta['width']  = $real[0];
				$meta['height'] = $real[1];
				if ( isset( $meta['filesize'] ) ) {
					$meta['filesize'] = filesize( $target['path'] );
				}
				self::save_meta( $id, $meta );
			}
			$built = self::build( $recorder, $record, self::missing( $recorder, $record ) );
			$files = array_merge( $files, $built['made'] );
			$note  = $built['failed'] ? 'some_sizes_failed' : '';
		}
		Operations::set_result( $op['id'], wp_json_encode( array( 'files' => $files, 'meta' => $id ? md5( maybe_serialize( wp_get_attachment_metadata( $id, true ) ) ) : '' ) ) ); // phpcs:ignore WordPress.Arrays
		Operations::mark( array( $op['id'] ), 'applied', $note );
		self::finish( $batch, 1, 0 );
		( new Rechecker( $recorder ) )->attachment_or_image( $id, (int) $image->id );
		return $batch;
	}

	/**
	 * Undoes a rebuild or a restore. Only files that are still exactly as we made them are removed.
	 *
	 * @param Recorder $recorder Shared tools.
	 * @param array    $op       Applied operation.
	 * @return string Reason code, or empty.
	 */
	public static function undo( Recorder $recorder, array $op ): string {
		$result = (array) json_decode( $op['new_fragment'], true );
		$folder = $recorder->resolver->upload_dir();
		$is_new = 'regenerate' === $op['operation'];
		$backup = $is_new ? null : Operations::backup( $op['batch_id'], $op['object_type'], $op['object_id'], 'files' );
		$old    = $backup ? json_decode( $backup->previous_value, true ) : array();
		if ( ! $is_new && ! $backup ) {
			return 'backup_expired';
		}
		if ( 'attachment' === $op['object_type'] && ! current_user_can( 'edit_post', $op['object_id'] ) ) {
			return 'no_permission';
		}
		foreach ( $result['files'] as $file ) {
			$path = $folder . '/' . $file['file'];
			if ( ! self::is_inside_uploads( $recorder, $path ) || ( file_exists( $path ) && hash_file( 'sha256', $path ) !== $file['sha256'] ) ) {
				return 'changed_after_repair';
			}
		}
		$has_meta = ! $is_new && 'attachment' === $op['object_type'];
		if ( $has_meta && md5( maybe_serialize( wp_get_attachment_metadata( $op['object_id'], true ) ) ) !== $result['meta'] ) {
			return 'changed_after_repair';
		}
		foreach ( $result['files'] as $file ) {
			$path = $folder . '/' . $file['file'];
			if ( ! empty( $file['replaced'] ) ) {
				// Written beside it first, so a full disk cannot leave half a file.
				$data  = base64_decode( $old['file'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Binary data stored as text.
				$ready = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
				if ( @file_put_contents( $ready, $data ) !== strlen( $data ) || ! @rename( $ready, $path ) ) {
					if ( file_exists( $ready ) ) {
						@unlink( $ready );
					}
					return 'not_writable';
				}
			} elseif ( file_exists( $path ) && ! unlink( $path ) ) {
				return 'not_writable';
			}
			clearstatcache( true, $path );
		}
		if ( $has_meta && is_array( $old['meta'] ) ) {
			self::save_meta( $op['object_id'], $old['meta'] );
		}
		return '';
	}

	/**
	 * Closes a restore batch, which has one operation.
	 *
	 * @param int $id        Batch ID.
	 * @param int $succeeded Successes.
	 * @param int $failed    Failures.
	 */
	private static function finish( int $id, int $succeeded, int $failed ): void {
		$token = Batches::lock( $id );
		$batch = Batches::get( $id );
		Batches::save( array_merge( $batch, array( 'total' => 1, 'succeeded' => $succeeded, 'failed' => $failed ) ), $token ); // phpcs:ignore WordPress.Arrays
		Batches::change_status( $id, array( 'running' ), 'completed' );
		Batches::unlock( $id, $token );
	}
}
