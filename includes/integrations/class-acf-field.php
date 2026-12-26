<?php
/**
 * Advanced Custom Fields.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repairs\Content_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Image, gallery and editor fields, also inside groups and repeating rows.
 *
 * ACF stores the key of the field beside each value, so its type is always known and never guessed.
 */
final class Acf_Field extends Meta_Field {

	const TYPES = array( 'image', 'gallery', 'wysiwyg' );

	/**
	 * ACF field key. Empty when ACF is not active, for example during an undo.
	 *
	 * @var string
	 */
	public $field_key;

	/**
	 * ACF field type.
	 *
	 * @var string
	 */
	public $type;

	/**
	 * Sets up a field.
	 *
	 * @param int    $object_id Post ID.
	 * @param string $key       Meta name.
	 * @param string $field_key ACF field key.
	 * @param string $type      ACF field type.
	 */
	public function __construct( int $object_id, string $key, string $field_key = '', string $type = '' ) {
		parent::__construct( $object_id, $key );
		$this->source    = 'acf';
		$this->field_key = $field_key;
		$this->type      = $type;
	}

	/**
	 * Type of an ACF field.
	 *
	 * @param string $field_key ACF field key.
	 * @return string Empty when unknown.
	 */
	public static function type_of( string $field_key ): string {
		$field = function_exists( 'acf_get_field' ) ? acf_get_field( $field_key ) : false;
		return is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
	}

	/**
	 * Lists images.
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		if ( 'wysiwyg' === $this->type ) {
			return Html_Extractor::extract( $raw );
		}
		$value = 'gallery' === $this->type ? self::unpack( $raw ) : array( $raw );
		$found = array();
		foreach ( is_array( $value ) ? array_values( $value ) : array() as $i => $id ) {
			if ( is_numeric( $id ) && $id > 0 ) {
				$found[] = array(
					'url'        => '',
					'attachment' => (int) $id,
					'location'   => array( 'i' => $i ),
					'sizes'      => true,
				);
			}
		}
		return $found;
	}

	/**
	 * Works out changes.
	 *
	 * @param string                                                  $raw       Stored value.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		if ( 'wysiwyg' === $this->type ) {
			return ( new Content_Editor( $raw, $new_image ) )->plan( $hits );
		}
		$old  = array_map( 'intval', array_column( $hits, 'attachment' ) );
		$id   = $new_image ? $new_image->id : 0;
		$show = array( Id_Field::names( $old ), $id ? self::attachment_name( $id ) : '' );
		if ( 'image' === $this->type ) {
			return self::whole( $raw, $id ? (string) $id : '', $hits, $show );
		}
		$list = self::unpack( $raw );
		if ( ! is_array( $list ) ) {
			return self::by_hand( $hits, 'manual_field' );
		}
		$list = Id_Field::swap( $list, $old, $id );
		return self::whole( $raw, $list ? self::pack( $list ) : '', $hits, $show );
	}

	/**
	 * Saves through ACF when the field stands alone, so its own checks and caches run.
	 *
	 * @param mixed $value Value.
	 */
	protected function store( $value ): void {
		$field = '' !== $this->field_key && function_exists( 'acf_get_field' ) ? acf_get_field( $this->field_key ) : false;
		if ( is_array( $field ) && $field['name'] === $this->key && 'wysiwyg' !== $this->type ) {
			update_field( $this->field_key, $value, $this->object_id );
			return;
		}
		// Rows in groups and repeaters have their own stored names, which update_field() cannot address.
		parent::store( $value );
	}

	/**
	 * Clears ACF's copy.
	 */
	protected function after_write(): void {
		if ( function_exists( 'acf_flush_value_cache' ) ) {
			acf_flush_value_cache( $this->object_id, $this->key );
		}
	}
}
