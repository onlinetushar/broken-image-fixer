<?php
/**
 * One stored value that can hold images.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Repairs\Post_Writer;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, plans and saves one value, such as a post's content or a widget.
 *
 * Every kind of place works through this class, so preview, backup, conflict checks and undo
 * are the same everywhere. A plan is a list of exact text swaps in the stored value.
 */
abstract class Field {

	/**
	 * Longest field name that can be backed up without doubt, because the index holds 100 characters.
	 */
	const MAX_KEY = 100;

	/**
	 * What the value belongs to: post or site.
	 *
	 * @var string
	 */
	public $object_type = 'post';

	/**
	 * Object ID.
	 *
	 * @var int
	 */
	public $object_id;

	/**
	 * Name of the value.
	 *
	 * @var string
	 */
	public $key;

	/**
	 * Kind of place, from Report::sources().
	 *
	 * @var string
	 */
	public $source = 'content';

	/**
	 * Reason why it can only be changed by hand, or empty.
	 *
	 * @var string
	 */
	public $manual = '';

	/**
	 * Sets up a field.
	 *
	 * @param int    $object_id Object ID.
	 * @param string $key       Name of the value.
	 */
	public function __construct( int $object_id, string $key ) {
		$this->object_id = $object_id;
		$this->key       = $key;
		if ( strlen( $key ) > self::MAX_KEY ) {
			$this->manual = 'manual_field';
		}
	}

	/**
	 * Reads the stored value, straight from the database.
	 *
	 * @return string|null Null when the item no longer exists.
	 */
	abstract public function read();

	/**
	 * Lists the images in a value.
	 *
	 * Each has "url", "attachment" and "location". Optional: "source", "manual" (a reason),
	 * "base" (page address for relative references) and "sizes" (the site shows generated sizes).
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	abstract public function references( string $raw ): array;

	/**
	 * Works out changes.
	 *
	 * @param string                                                  $raw  Stored value.
	 * @param array[]                                                 $hits References to change, each with an "image" ID added.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array<int, array{start: int, old: string, new: string, images: int[], message: string}>
	 *         Optional "show" holds readable text for the preview: before, after.
	 */
	abstract public function plan( string $raw, array $hits, $new_image ): array;

	/**
	 * Saves a new value, checks it, and puts the old one back when the result is not exact.
	 *
	 * @param string $before Value now stored.
	 * @param string $value  New value.
	 * @return string Reason code, or empty.
	 */
	abstract public function write( string $before, string $value ): string;

	/**
	 * Explains why the current user may not change this now.
	 *
	 * @return string Reason code, or empty.
	 */
	public function blocked(): string {
		return Post_Writer::blocked( $this->object_id );
	}

	/**
	 * Builds one change that only a person can make.
	 *
	 * @param array[] $hits   References.
	 * @param string  $reason Reason code.
	 * @return array[]
	 */
	public static function by_hand( array $hits, string $reason ): array {
		$shown = array_unique( array_map( array( self::class, 'name' ), $hits ) );
		return array(
			array(
				'start'   => 0,
				'old'     => '',
				'new'     => '',
				'images'  => self::images( $hits ),
				'message' => $reason,
				'show'    => array( implode( "\n", $shown ), '' ),
			),
		);
	}

	/**
	 * Builds one change that swaps the whole value.
	 *
	 * @param string   $raw   Stored value.
	 * @param string   $value New value.
	 * @param array[]  $hits  References.
	 * @param string[] $show  Readable text: before, after.
	 * @return array[]
	 */
	protected static function whole( string $raw, string $value, array $hits, array $show ): array {
		return array(
			array(
				'start'   => 0,
				'old'     => $raw,
				'new'     => $value,
				'images'  => self::images( $hits ),
				'message' => $raw === $value ? 'nothing_to_change' : '',
				'show'    => $show,
			),
		);
	}

	/**
	 * Image IDs in some references.
	 *
	 * @param array[] $hits References.
	 * @return int[]
	 */
	protected static function images( array $hits ): array {
		return array_values( array_unique( array_map( 'intval', array_column( $hits, 'image' ) ) ) );
	}

	/**
	 * Readable name of a reference.
	 *
	 * @param array $hit Reference.
	 */
	public static function name( array $hit ): string {
		if ( '' === $hit['url'] ) {
			return self::attachment_name( $hit['attachment'] );
		}
		return $hit['url'];
	}

	/**
	 * Readable name of a Media Library item.
	 *
	 * @param int $id Attachment ID.
	 */
	public static function attachment_name( int $id ): string {
		$file = wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		/* translators: 1: file name, 2: attachment ID. */
		return sprintf( __( '%1$s (ID %2$s)', 'broken-image-fixer' ), '' !== $file ? $file : __( 'Deleted Media Library item', 'broken-image-fixer' ), $id );
	}

	/**
	 * Unpacks a stored PHP value without ever creating plugin objects.
	 *
	 * @param string $raw Stored value.
	 * @return mixed Null when it cannot be changed with certainty.
	 */
	public static function unpack( string $raw ) {
		if ( ! is_serialized( $raw ) ) {
			return $raw;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors -- Damaged data must not stop a scan. Only plain data is accepted.
		$value = @unserialize( $raw, array( 'allowed_classes' => array( 'stdClass' ) ) );
		if ( false === $value || self::has_object( $value ) ) {
			return null;
		}
		// Packing it again must give the same bytes, or saving could alter something else.
		return self::pack( $value ) === $raw ? $value : null;
	}

	/**
	 * Packs a value the way WordPress stores it.
	 *
	 * @param mixed $value Value.
	 */
	public static function pack( $value ): string {
		return (string) maybe_serialize( $value );
	}

	/**
	 * Whether a value contains an object other than plain data.
	 *
	 * @param mixed $value Value.
	 */
	private static function has_object( $value ): bool {
		if ( is_object( $value ) && 'stdClass' !== get_class( $value ) ) {
			return true;
		}
		foreach ( is_object( $value ) || is_array( $value ) ? (array) $value : array() as $part ) {
			if ( self::has_object( $part ) ) {
				return true;
			}
		}
		return false;
	}
}
