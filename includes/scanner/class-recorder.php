<?php
/**
 * Saves what a batch found.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Repositories\Ignore_Rules;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Utilities\Text;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;
use ContentOcean\BrokenImageFixer\Validators\Local_Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Checks each unique image once per scan, then records the image and its uses.
 */
final class Recorder {

	/**
	 * Address resolver.
	 *
	 * @var Url_Resolver
	 */
	public $resolver;

	/**
	 * Image checks.
	 *
	 * @var Local_Validator
	 */
	public $validator;

	/**
	 * Addresses of posts that use relative references.
	 *
	 * @var array<int, string>
	 */
	private $bases = array();

	/**
	 * Whether items are being read again after a repair. Images already stored are then not checked again.
	 *
	 * @var bool
	 */
	public $is_refresh = false;

	/**
	 * Prepares the tools shared by all batches in one request.
	 */
	public function __construct() {
		$this->resolver  = new Url_Resolver();
		$this->validator = new Local_Validator( $this->resolver );
	}

	/**
	 * Records references.
	 *
	 * Each reference has:
	 * - image: result from Url_Resolver.
	 * - attachment: record from Attachments::load(), or null.
	 * - deleted: whether it names an attachment that no longer exists.
	 * - use: occurrence details, or null to check the image only.
	 *
	 * @param int     $scan_id    Scan ID.
	 * @param array[] $references References.
	 * @return array{found: int, checked: int, broken: int, keys: string[]}
	 * @throws Scan_Error When the database fails.
	 */
	public function record( int $scan_id, array $references ): array {
		$unique = array();
		foreach ( $references as $reference ) {
			$hash = $reference['image']['hash'];
			// Prefer the reference that knows its attachment.
			if ( ! isset( $unique[ $hash ] ) || ( ! $unique[ $hash ]['attachment'] && $reference['attachment'] ) ) {
				$unique[ $hash ] = $reference;
			}
		}

		$stored  = Results::images( array_keys( $unique ) );
		$changed = array();
		$checked = 0;
		$broken  = 0;
		foreach ( $unique as $hash => $reference ) {
			$old  = $stored[ $hash ] ?? null;
			$seen = $old && ( $this->is_refresh || (int) $old['last_scan_id'] === $scan_id );
			if ( $seen && ( (int) $old['attachment_id'] || ! $reference['attachment'] ) ) {
				continue;
			}
			$check = $this->validator->check( $reference['image'], $reference['attachment'], $reference['deleted'] );
			if ( $seen && ! $check['attachment'] ) {
				continue;
			}
			$is_broken = in_array( $check['status'], Image_Status::BROKEN, true );
			$checked  += $seen ? 0 : 1;
			$broken   += ( $is_broken ? 1 : 0 ) - ( $seen && in_array( $old['check_status'], Image_Status::BROKEN, true ) ? 1 : 0 );
			$changed[] = self::image_row( $reference['image'], $check, $old );
		}
		$changed = self::apply_ignore_rules( $changed );
		if ( $changed ) {
			Results::save_images( $changed, $scan_id );
			$stored = Results::images( array_keys( $unique ) );
		}

		$uses   = array();
		$places = array();
		foreach ( $references as $reference ) {
			$use = $reference['use'];
			if ( ! $use ) {
				continue;
			}
			$hash     = $reference['image']['hash'];
			$location = (string) wp_json_encode( $use['location'] );
			$key      = hash( 'sha256', implode( '|', array( $use['source'], $use['object_type'], $use['object_id'], $use['field'], $location, $hash ) ) );
			if ( ! isset( $stored[ $hash ] ) ) {
				throw new Scan_Error( 'database' );
			}
			$places[ $key ] = Ignore_Rules::place_hash( $use['object_type'], $use['object_id'], $use['field'], $hash );
			$uses[ $key ]   = array( $key, (int) $stored[ $hash ]['id'], $scan_id, $use['source'], $use['object_type'], $use['object_id'], $use['post_type'], $use['field'], $location, Text::clean( $use['raw'] ), $use['content_hash'], $use['repair'] );
		}
		$ignored = Ignore_Rules::matching( 'place', $places );
		foreach ( $uses as $key => $use ) {
			$uses[ $key ][] = isset( $ignored[ $places[ $key ] ] ) ? 1 : 0;
		}
		Results::save_occurrences( array_values( $uses ) );

		return array(
			'found'   => count( $uses ),
			'checked' => $checked,
			'broken'  => $broken,
			'keys'    => array_keys( $uses ),
		);
	}

	/**
	 * Finds the image behind one reference.
	 *
	 * @param array      $item       Reference from an extractor, with "url" and "attachment".
	 * @param array|null $attachment Record from Attachments::load().
	 * @param int        $post_id    Post it was found in.
	 * @return array|null
	 */
	public function reference_image( array $item, $attachment, int $post_id ) {
		if ( '' === $item['url'] ) {
			return $attachment ? $this->attachment_image( $attachment ) : $this->resolver->from_attachment_id( $item['attachment'] );
		}
		$base = '';
		if ( ! preg_match( '#^\s*(?:[a-z][a-z0-9+.\-]*:|/|\#)#i', $item['url'] ) ) {
			// Rare. The browser starts from the page's own address, so that address is needed.
			$this->bases[ $post_id ] = $this->bases[ $post_id ] ?? (string) get_permalink( $post_id );
			$base                    = $this->bases[ $post_id ];
		}
		return $this->resolver->resolve( $item['url'], $base );
	}

	/**
	 * Marks images that a rule tells us to leave alone.
	 *
	 * @param array[] $rows Image rows.
	 * @return array[]
	 */
	private static function apply_ignore_rules( array $rows ): array {
		$urls  = Ignore_Rules::matching( 'url', array_column( $rows, 'hash' ) );
		$hosts = array();
		foreach ( $rows as $row ) {
			$hosts[ $row['host'] ] = hash( 'sha256', $row['host'] );
		}
		$domains = Ignore_Rules::matching( 'domain', $hosts );
		foreach ( $rows as &$row ) {
			if ( isset( $urls[ $row['hash'] ] ) || isset( $domains[ $hosts[ $row['host'] ] ] ) ) {
				$row['resolution'] = 'ignored';
			}
		}
		return $rows;
	}

	/**
	 * References for one attachment: its main file, and any generated file that is missing.
	 *
	 * Healthy generated files are not stored, which keeps large Media Libraries small.
	 *
	 * @param array $attachment Record from Attachments::load().
	 * @return array[]
	 */
	public function attachment_references( array $attachment ): array {
		$main       = $this->attachment_image( $attachment );
		$references = array( $this->attachment_reference( $main, $attachment, 'full' ) );
		if ( false !== strpos( $main['path'], '://' ) ) {
			return $references; // Stored on another service. Checking each file would be a slow remote request.
		}
		if ( '' !== $main['path'] && ! file_exists( $main['path'] ) && ( '' === $attachment['original'] || ! file_exists( dirname( $main['path'] ) . '/' . $attachment['original'] ) ) ) {
			return $references; // Nothing is left to rebuild sizes from, so listing each one adds no information.
		}
		foreach ( $this->validator->missing_sizes( $attachment ) as $size => $file ) {
			$references[] = $this->attachment_reference( $this->resolver->from_upload( $file ), $attachment, $size );
		}
		return $references;
	}

	/**
	 * Resolves an attachment's main file.
	 *
	 * @param array $attachment Record from Attachments::load().
	 */
	public function attachment_image( array $attachment ): array {
		$file = $attachment['file'];
		if ( '' !== $file && $this->validator->is_absolute( $file ) ) {
			$url   = (string) wp_get_attachment_url( $attachment['id'] );
			$image = $this->resolver->resolve( $url );
			return $image ? $image : $this->resolver->from_attachment_id( $attachment['id'] );
		}
		return '' === $file ? $this->resolver->from_attachment_id( $attachment['id'] ) : $this->resolver->from_upload( $file );
	}

	/**
	 * Builds an image row, keeping what is still true from the stored one.
	 *
	 * @param array      $image Resolved image.
	 * @param array      $check Check result.
	 * @param array|null $old   Stored row.
	 */
	public static function image_row( array $image, array $check, $old ): array {
		$resolution = $old['resolution'] ?? 'open';
		return array_merge(
			$image,
			array(
				'status'     => $check['status'],
				'detail'     => $check['detail'],
				'attachment' => ! $check['attachment'] && Image_Status::HEALTHY === $check['status'] ? (int) ( $old['attachment_id'] ?? 0 ) : $check['attachment'],
				// A repaired image that is used again and still does not work needs attention again.
				'resolution' => 'fixed' === $resolution && Image_Status::HEALTHY !== $check['status'] ? 'open' : $resolution,
			)
		);
	}

	/**
	 * Builds one Media Library reference.
	 *
	 * @param array  $image      Resolved image.
	 * @param array  $attachment Attachment record.
	 * @param string $size       Size name.
	 */
	private function attachment_reference( array $image, array $attachment, string $size ): array {
		return array(
			'image'      => $image,
			'attachment' => $attachment,
			'deleted'    => false,
			'use'        => array(
				'source'       => 'media',
				'object_type'  => 'attachment',
				'object_id'    => $attachment['id'],
				'post_type'    => 'attachment',
				'field'        => 'file',
				'location'     => array( 'size' => Text::shorten( $size ) ),
				'raw'          => $image['upload'],
				'content_hash' => '',
				'repair'       => 'auto',
			),
		);
	}
}
