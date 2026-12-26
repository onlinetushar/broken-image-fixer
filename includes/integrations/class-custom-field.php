<?php
/**
 * Other custom fields.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Finds plain image addresses, and IDs in fields chosen under Settings. Never changes them,
 * because only the plugin that owns the field knows what else depends on it.
 */
final class Custom_Field extends Meta_Field {

	/**
	 * Whether the value holds attachment IDs.
	 *
	 * @var bool
	 */
	private $holds_ids;

	/**
	 * Sets up a field.
	 *
	 * @param int    $object_id Post ID.
	 * @param string $key       Meta name.
	 * @param bool   $holds_ids Whether the administrator said it holds attachment IDs.
	 */
	public function __construct( int $object_id, string $key, bool $holds_ids = false ) {
		parent::__construct( $object_id, $key );
		$this->source    = 'custom_field';
		$this->manual    = 'manual_custom_field';
		$this->holds_ids = $holds_ids;
	}

	/**
	 * Lists images.
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		$found = array();
		if ( Content_Field::is_image_address( $raw ) ) {
			$found[] = array(
				'url'        => trim( $raw ),
				'attachment' => 0,
				'location'   => array( 'i' => 0 ),
			);
		} elseif ( $this->holds_ids && preg_match( '/^\s*\d+(?:\s*,\s*\d+)*\s*$/', $raw ) ) {
			foreach ( wp_parse_id_list( $raw ) as $i => $id ) {
				if ( $id ) {
					$found[] = array(
						'url'        => '',
						'attachment' => $id,
						'location'   => array( 'i' => $i ),
					);
				}
			}
		}
		return $found;
	}

	/**
	 * Explains that this needs a person.
	 *
	 * @param string                                                  $raw       Stored value.
	 * @param array[]                                                 $hits      References.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		unset( $new_image );
		return self::by_hand( $hits, $this->manual );
	}
}
