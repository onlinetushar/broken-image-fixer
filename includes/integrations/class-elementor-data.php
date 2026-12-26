<?php
/**
 * Images in Elementor data.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Extractors\Css_Extractor;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Understands how Elementor stores images: single images, galleries, backgrounds and the newer typed values.
 */
final class Elementor_Data {

	/**
	 * Widgets in the free Elementor plugin whose images may be changed. Anything else is reported for manual repair.
	 */
	const WIDGETS = array( 'image', 'image-box', 'image-carousel', 'image-gallery', 'testimonial', 'text-editor', 'html', 'video', 'icon-box', 'icon-list', 'tabs', 'accordion', 'toggle', 'alert', 'e-image' );

	/**
	 * Element kinds that hold other elements.
	 */
	const CONTAINERS = array( 'container', 'section', 'column', 'e-div-block', 'e-flexbox' );

	/**
	 * Settings that are not images even when they look like one.
	 */
	const SKIPPED = array( '__dynamic__', '__globals__', 'link', 'hosted_url' );

	/**
	 * Lists images in a list of elements, including nested ones.
	 *
	 * @param array $elements Elements.
	 * @param array $path     Path of the list.
	 * @return array[]
	 */
	public static function in_elements( array $elements, array $path = array() ): array {
		$found = array();
		foreach ( $elements as $i => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$here  = array_merge( $path, array( $i ) );
			$type  = (string) ( $element['elType'] ?? '' );
			$name  = (string) ( $element['widgetType'] ?? $type );
			$known = in_array( $name, 'widget' === $type ? self::WIDGETS : self::CONTAINERS, true );
			if ( is_array( $element['settings'] ?? null ) ) {
				$found = array_merge( $found, self::in_settings( $element['settings'], array_merge( $here, array( 'settings' ) ), $known ) );
			}
			if ( is_array( $element['styles'] ?? null ) ) {
				$found = array_merge( $found, self::in_settings( $element['styles'], array_merge( $here, array( 'styles' ) ), $known ) );
			}
			if ( is_array( $element['elements'] ?? null ) ) {
				$found = array_merge( $found, self::in_elements( $element['elements'], array_merge( $here, array( 'elements' ) ) ) );
			}
		}
		return $found;
	}

	/**
	 * Lists images in settings.
	 *
	 * @param array $settings Settings.
	 * @param array $path     Path of the settings.
	 * @param bool  $known    Whether the element is one that may be changed.
	 * @return array[]
	 */
	public static function in_settings( array $settings, array $path, bool $known ): array {
		$found = array();
		foreach ( $settings as $key => $value ) {
			$name = (string) $key;
			$here = array_merge( $path, array( $key ) );
			if ( in_array( $name, self::SKIPPED, true ) || self::is_unused( $name, $settings ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$found = array_merge( $found, self::in_text( $name, $value, $here, $known ) );
				continue;
			}
			if ( ! is_array( $value ) ) {
				continue;
			}
			$typed = $value['$$type'] ?? '';
			if ( 'image-src' === $typed || 'svg-src' === $typed ) {
				$item = self::typed( $value, $here );
				if ( $item ) {
					$found[] = $item + self::note( $known && 'svg-src' !== $typed );
				}
				continue;
			}
			if ( array_key_exists( 'url', $value ) && array_key_exists( 'id', $value ) ) {
				$item = self::media( $value, $here, is_int( $key ) && ! isset( $value['_id'] ) );
				if ( $item ) {
					// Elementor prints uploaded SVG icons as code, so another picture cannot take their place.
					$found[] = $item + self::note( ( $known || 0 === strpos( $name, '_background' ) ) && 'svg' !== ( $settings['library'] ?? '' ) );
				}
				continue;
			}
			if ( isset( $value['is_external'] ) ) {
				continue; // A link, not a picture.
			}
			$found = array_merge( $found, self::in_settings( $value, $here, $known || 0 === strpos( $name, '_background' ) ) );
		}
		return $found;
	}

	/**
	 * Works out changes.
	 *
	 * @param array                                                   $data      Decoded data.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[] Changes for Structured.
	 */
	public static function changes( array $data, array $hits, $new_image ): array {
		$changes = array();
		$html    = array();
		foreach ( $hits as $hit ) {
			$path = $hit['location']['p'];
			if ( isset( $hit['location']['in'] ) && empty( $hit['manual'] ) ) {
				$html[ Json_Tokens::key( $path ) ][] = $hit;
				continue;
			}
			$change = array(
				'images' => array( $hit['image'] ),
				'show'   => array( Field::name( $hit ), $new_image ? $new_image->sizes['full']['url'] : '' ),
			);
			$kind   = $hit['location']['kind'] ?? '';
			if ( ! empty( $hit['manual'] ) || ( ! $new_image && 'typed' === $kind ) ) {
				$change['message'] = $hit['manual'] ?? 'manual_elementor';
			} elseif ( 'typed' === $kind ) {
				$change['set'] = self::typed_values( $data, $path, $new_image );
			} elseif ( 'item' === $kind && ! $new_image ) {
				$change['drop'] = array( $path );
			} else {
				$old_id        = Structured::get( $data, array_merge( $path, array( 'id' ) ) );
				$change['set'] = array(
					array( array_merge( $path, array( 'url' ) ), $new_image ? $new_image->sizes['full']['url'] : '' ),
					array( array_merge( $path, array( 'id' ) ), $new_image ? ( is_string( $old_id ) && '' !== $old_id ? (string) $new_image->id : $new_image->id ) : '' ),
				);
				if ( $new_image && 'url' === Structured::get( $data, array_merge( $path, array( 'source' ) ) ) ) {
					$change['set'][] = array( array_merge( $path, array( 'source' ) ), 'library' );
				}
			}
			$changes[] = $change;
		}
		foreach ( $html as $list ) {
			$path    = $list[0]['location']['p'];
			$changes = array_merge( $changes, Structured::html_changes( (string) Structured::get( $data, $path ), $path, $list, $new_image ) );
		}
		return $changes;
	}

	/**
	 * Whether a background image is saved but switched off. Elementor keeps old choices.
	 *
	 * @param string $name     Setting name.
	 * @param array  $settings Settings beside it.
	 */
	private static function is_unused( string $name, array $settings ): bool {
		if ( preg_match( '/^(.*background.*?)_slideshow_gallery$/', $name, $match ) ) {
			return 'slideshow' !== ( $settings[ $match[1] . '_background' ] ?? '' );
		}
		return preg_match( '/^(.*background.*?)_image(?:_(?:widescreen|laptop|tablet_extra|tablet|mobile_extra|mobile))?$/', $name, $match )
			&& 'classic' !== ( $settings[ $match[1] . '_background' ] ?? '' );
	}

	/**
	 * Lists images in a text setting.
	 *
	 * @param string $name  Setting name.
	 * @param string $value Text.
	 * @param array  $path  Path.
	 * @param bool   $known Whether the element may be changed.
	 * @return array[]
	 */
	private static function in_text( string $name, string $value, array $path, bool $known ): array {
		if ( 'custom_css' === $name ) {
			$found = array();
			foreach ( Css_Extractor::images( $value ) as $i => $token ) {
				$found[] = array(
					'url'        => $token['url'],
					'attachment' => 0,
					'location'   => array(
						'p'   => $path,
						'css' => $i,
					),
				) + self::note( false );
			}
			return $found;
		}
		if ( Content_Field::is_image_address( $value ) ) {
			return 'url' === $name ? array() : array(
				array(
					'url'        => $value,
					'attachment' => 0,
					'location'   => array( 'p' => $path ),
				) + self::note( false ),
			);
		}
		$found = false === strpos( $value, '<' ) ? array() : Structured::html_references( $value, $path );
		foreach ( $found as &$item ) {
			$item += self::note( $known );
		}
		return $found;
	}

	/**
	 * Reads an image setting.
	 *
	 * @param array $value   Setting with "url" and "id".
	 * @param array $path    Path.
	 * @param bool  $is_item Whether it is one entry in a gallery.
	 * @return array|null
	 */
	private static function media( array $value, array $path, bool $is_item ) {
		$url = is_string( $value['url'] ) ? trim( $value['url'] ) : '';
		$id  = is_numeric( $value['id'] ) ? (int) $value['id'] : 0;
		$ext = strtolower( pathinfo( (string) preg_replace( '/[?\#].*$/', '', $url ), PATHINFO_EXTENSION ) );
		if ( ( '' === $url && $id < 1 ) || ( '' !== $url && ! in_array( $ext, Url_Resolver::EXTENSIONS, true ) && ( '' !== $ext || $id < 1 ) ) ) {
			return null;
		}
		return array(
			'url'        => $url,
			'attachment' => $id,
			'location'   => array(
				'p'    => $path,
				'kind' => $is_item ? 'item' : 'media',
			),
		);
	}

	/**
	 * Reads a typed image from Elementor's newer editor. It holds either an ID or an address.
	 *
	 * @param array $value Typed value.
	 * @param array $path  Path.
	 * @return array|null
	 */
	private static function typed( array $value, array $path ) {
		$id  = $value['value']['id']['value'] ?? $value['value']['id'] ?? 0;
		$url = $value['value']['url']['value'] ?? $value['value']['url'] ?? '';
		$id  = is_numeric( $id ) ? (int) $id : 0;
		$url = is_string( $url ) ? trim( $url ) : '';
		return $id < 1 && '' === $url ? null : array(
			'url'        => $url,
			'attachment' => $id,
			'location'   => array(
				'p'    => $path,
				'kind' => 'typed',
			),
			'sizes'      => '' === $url,
		);
	}

	/**
	 * New values for a typed image: an ID, and no address.
	 *
	 * @param array                                              $data      Decoded data.
	 * @param array                                              $path      Path.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement $new_image New image.
	 */
	private static function typed_values( array $data, array $path, $new_image ): array {
		$typed = array(
			'$$type' => 'image-attachment-id',
			'value'  => $new_image->id,
		);
		$inner = array_merge( $path, array( 'value' ) );
		$now   = (array) Structured::get( $data, $inner );
		$set   = array();
		if ( array_key_exists( 'id', $now ) && array_key_exists( 'url', $now ) ) {
			$set[] = array( array_merge( $inner, array( 'id' ) ), $typed );
			$set[] = array( array_merge( $inner, array( 'url' ) ), null );
			return $set;
		}
		$new = array_diff_key( $now, array( 'url' => 1 ) );
		return array( array( $inner, array( 'id' => $typed ) + $new ) );
	}

	/**
	 * Marks a reference that only a person may change.
	 *
	 * @param bool $can_change Whether the plugin may change it.
	 */
	private static function note( bool $can_change ): array {
		return $can_change ? array() : array( 'manual' => 'manual_elementor' );
	}
}
