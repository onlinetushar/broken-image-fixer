<?php
/**
 * Elementor.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor page data (JSON) and page settings (a PHP array).
 *
 * Elementor's own save changes the "last modified" date and rewrites the whole page, so only the
 * image values are swapped here, and Elementor's copies of the page are cleared afterwards.
 */
final class Elementor_Field extends Meta_Field {

	const DATA     = '_elementor_data';
	const SETTINGS = '_elementor_page_settings';

	/**
	 * Sets up a field.
	 *
	 * @param int    $object_id Post ID.
	 * @param string $key       One of the class constants.
	 */
	public function __construct( int $object_id, string $key ) {
		parent::__construct( $object_id, $key );
		$this->source = 'elementor';
	}

	/**
	 * Lists images.
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		$data = $this->decode( $raw );
		if ( ! is_array( $data ) ) {
			return array();
		}
		return self::DATA === $this->key ? Elementor_Data::in_elements( $data ) : Elementor_Data::in_settings( $data, array(), true );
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
		$data = $this->decode( $raw );
		if ( ! is_array( $data ) ) {
			return self::by_hand( $hits, 'manual_field' );
		}
		$changes = Elementor_Data::changes( $data, $hits, $new_image );
		if ( self::DATA === $this->key ) {
			return Structured::json_edits( $raw, $data, $changes );
		}
		return self::array_edits( $raw, $data, $changes, $hits );
	}

	/**
	 * Turns changes to a PHP array into one swap of the whole value, plus any that need a person.
	 *
	 * @param string  $raw     Stored value.
	 * @param array   $data    Unpacked value.
	 * @param array[] $changes Changes for Structured.
	 * @param array[] $hits    References.
	 * @return array[]
	 */
	public static function array_edits( string $raw, array $data, array $changes, array $hits ): array {
		$edits  = array();
		$before = array();
		$after  = array();
		$images = array();
		foreach ( $changes as $change ) {
			if ( '' !== ( $change['message'] ?? '' ) ) {
				$edits[] = array(
					'start'   => count( $edits ) + 1,
					'old'     => '',
					'new'     => '',
					'images'  => $change['images'],
					'message' => $change['message'],
					'show'    => $change['show'],
				);
				continue;
			}
			$before[] = $change['show'][0];
			$after[]  = $change['show'][1];
			$images   = array_merge( $images, $change['images'] );
		}
		if ( $before ) {
			$done              = self::whole( $raw, self::pack( Structured::apply( $data, $changes ) ), $hits, array( implode( "\n", $before ), implode( "\n", array_filter( $after ) ) ) );
			$done[0]['images'] = array_values( array_unique( $images ) );
			$edits             = array_merge( $done, $edits );
		}
		return $edits;
	}

	/**
	 * Clears Elementor's saved styles and HTML, which it builds again on the next visit.
	 */
	protected function after_write(): void {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->files_manager ) ) {
			return;
		}
		if ( 'elementor_library' === get_post_type( $this->object_id ) ) {
			// Other pages can contain this template, so Elementor's own "clear files" is used.
			\Elementor\Plugin::$instance->files_manager->clear_cache();
			return;
		}
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			\Elementor\Core\Files\CSS\Post::create( $this->object_id )->delete();
		}
		delete_post_meta( $this->object_id, '_elementor_element_cache' );
		do_action( 'elementor/atomic-widgets/styles/clear', array( 'local', $this->object_id ) ); // phpcs:ignore WordPress.NamingConventions -- Elementor's own action.
	}

	/**
	 * Decodes a stored value.
	 *
	 * @param string $raw Stored value.
	 * @return mixed
	 */
	private function decode( string $raw ) {
		return self::DATA === $this->key ? json_decode( $raw, true ) : self::unpack( $raw );
	}
}
