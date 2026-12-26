<?php
/**
 * Values that hold attachment IDs.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Featured images and WooCommerce product galleries: one ID, or several with commas.
 */
final class Id_Field extends Meta_Field {

	const FEATURED = '_thumbnail_id';
	const GALLERY  = '_product_image_gallery';

	/**
	 * Sets up a field.
	 *
	 * @param int    $object_id Post ID.
	 * @param string $key       One of the class constants.
	 */
	public function __construct( int $object_id, string $key ) {
		parent::__construct( $object_id, $key );
		$this->source = self::GALLERY === $key ? 'product_gallery' : 'featured';
	}

	/**
	 * Lists the IDs.
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		$found = array();
		foreach ( self::GALLERY === $this->key ? wp_parse_id_list( $raw ) : array( (int) $raw ) as $i => $id ) {
			if ( $id > 0 ) {
				$found[] = array(
					'url'        => '',
					'attachment' => $id,
					'location'   => self::GALLERY === $this->key ? array( 'i' => $i ) : array( 'meta' => $this->key ),
					'sizes'      => true,
				);
			}
		}
		return $found;
	}

	/**
	 * Works out the new list.
	 *
	 * @param string                                                  $raw       Stored value.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		$old = array_map( 'intval', array_column( $hits, 'attachment' ) );
		$ids = self::swap( wp_parse_id_list( $raw ), $old, $new_image ? $new_image->id : 0 );
		return self::whole( $raw, implode( ',', $ids ), $hits, array( self::names( $old ), $new_image ? self::attachment_name( $new_image->id ) : '' ) );
	}

	/**
	 * Swaps or removes IDs in a list, without repeating the new one.
	 *
	 * @param array $ids List.
	 * @param int[] $old IDs to change.
	 * @param int   $new_id New ID, or 0 to remove.
	 * @return array Kept entries stay exactly as they were.
	 */
	public static function swap( array $ids, array $old, int $new_id ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! in_array( (int) $id, $old, true ) ) {
				$out[] = $id;
			} elseif ( $new_id && ! in_array( $new_id, array_map( 'intval', array_merge( $out, $ids ) ), true ) ) {
				$out[] = is_string( $id ) ? (string) $new_id : $new_id;
			}
		}
		return $out;
	}

	/**
	 * Readable names, one per line.
	 *
	 * @param int[] $ids Attachment IDs.
	 */
	public static function names( array $ids ): string {
		return implode( "\n", array_map( array( self::class, 'attachment_name' ), array_unique( $ids ) ) );
	}

	/**
	 * Saves the value. A post without a featured image has no stored value at all.
	 *
	 * @param mixed $value Value.
	 */
	protected function store( $value ): void {
		if ( self::FEATURED === $this->key && '' === $value ) {
			delete_post_meta( $this->object_id, $this->key );
			return;
		}
		parent::store( self::FEATURED === $this->key ? (int) $value : $value );
	}
}
