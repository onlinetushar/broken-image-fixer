<?php
/**
 * HTML image references.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Extractors;

defined( 'ABSPATH' ) || exit;

/**
 * Finds images in post content, from both the block and classic editors.
 */
final class Html_Extractor {

	const ADDRESS_ATTRIBUTES = array( 'src', 'data-src', 'data-lazy-src', 'data-original' );
	const SRCSET_ATTRIBUTES  = array( 'srcset', 'data-srcset', 'data-lazy-srcset' );

	/**
	 * Extracts references.
	 *
	 * Each has the address as written, its position, and any attachment ID that WordPress
	 * recorded beside it. References from a gallery shortcode have an ID and no address.
	 *
	 * @param string $html Content.
	 * @return array<int, array{url: string, attachment: int, location: array<string, int|string>}>
	 */
	public static function extract( string $html ): array {
		return array_merge( self::from_tags( $html ), self::from_galleries( $html ) );
	}

	/**
	 * Reads tags. Comments, scripts and text are skipped by the WordPress HTML parser.
	 *
	 * @param string $html Content.
	 */
	private static function from_tags( string $html ): array {
		if ( ! preg_match( '/<(?:img|source|video)\b|url\s*(?:\(|&)/i', $html ) ) {
			return array();
		}

		$found = array();
		$index = -1;
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			++$index;
			$name  = $tags->get_tag();
			$place = array(
				'tag' => strtolower( $name ),
				'n'   => $index,
			);
			$id    = 0;

			if ( 'IMG' === $name ) {
				$class = $tags->get_attribute( 'class' );
				if ( is_string( $class ) && preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $class, $match ) ) {
					$id = (int) $match[1];
				}
				foreach ( self::ADDRESS_ATTRIBUTES as $attribute ) {
					self::add( $found, $tags->get_attribute( $attribute ), $id, $place + array( 'attr' => $attribute ) );
				}
			}
			if ( 'VIDEO' === $name ) {
				self::add( $found, $tags->get_attribute( 'poster' ), 0, $place + array( 'attr' => 'poster' ) );
			}
			if ( 'IMG' === $name || 'SOURCE' === $name ) {
				foreach ( self::SRCSET_ATTRIBUTES as $attribute ) {
					$value = $tags->get_attribute( $attribute );
					foreach ( is_string( $value ) ? self::srcset( $value ) : array() as $i => $url ) {
						self::add(
							$found,
							$url,
							$id,
							$place + array(
								'attr' => $attribute,
								'i'    => $i,
							)
						);
					}
				}
			}

			$style = $tags->get_attribute( 'style' );
			if ( is_string( $style ) && false !== stripos( $style, 'url(' ) ) {
				foreach ( Css_Extractor::urls( $style ) as $i => $url ) {
					self::add(
						$found,
						$url,
						$id,
						$place + array(
							'attr' => 'style',
							'i'    => $i,
						)
					);
				}
			}
		}
		return $found;
	}

	/**
	 * Lists the addresses in a srcset.
	 *
	 * @param string $value Attribute value.
	 * @return string[]
	 */
	public static function srcset( string $value ): array {
		return array_column( self::srcset_entries( $value ), 0 );
	}

	/**
	 * Splits srcset as browsers do. Addresses may contain commas.
	 *
	 * @param string $value Attribute value.
	 * @return array<int, array{0: string, 1: string}> Address and size.
	 */
	public static function srcset_entries( string $value ): array {
		$entries = array();
		$offset  = 0;
		while ( preg_match( '/\G[\s,]*([^\s,]\S*)/', $value, $match, 0, $offset ) ) {
			$offset += strlen( $match[0] );
			$url     = rtrim( $match[1], ',' );
			$size    = array( '' );
			if ( $url === $match[1] && preg_match( '/\G(?:[^,(]|\([^)]*\)?)*/', $value, $size, 0, $offset ) ) {
				$offset += strlen( $size[0] );
			}
			$entries[] = array( $url, trim( $size[0] ) );
		}
		return $entries;
	}

	/**
	 * Reads attachment IDs from gallery shortcodes without running them.
	 *
	 * @param string $html Content.
	 */
	private static function from_galleries( string $html ): array {
		if ( false === strpos( $html, '[gallery' ) ) {
			return array();
		}
		$found = array();
		preg_match_all( '/' . get_shortcode_regex( array( 'gallery' ) ) . '/s', $html, $matches, PREG_SET_ORDER );
		foreach ( $matches as $n => $match ) {
			// A doubled bracket means the shortcode is shown as text.
			if ( '[' === $match[1] && ']' === $match[6] ) {
				continue;
			}
			$attributes = shortcode_parse_atts( $match[3] );
			$attributes = is_array( $attributes ) ? $attributes : array();
			foreach ( wp_parse_id_list( $attributes['ids'] ?? $attributes['include'] ?? '' ) as $i => $id ) {
				if ( $id ) {
					$found[] = array(
						'url'        => '',
						'attachment' => $id,
						'location'   => array(
							'shortcode' => 'gallery',
							'n'         => $n,
							'i'         => $i,
						),
					);
				}
			}
		}
		return $found;
	}

	/**
	 * Adds one reference when the attribute has a value.
	 *
	 * @param array                     $found    List to add to.
	 * @param string|true|null          $url      Attribute value.
	 * @param int                       $id       Attachment ID, or 0.
	 * @param array<string, int|string> $location Position in the content.
	 */
	private static function add( array &$found, $url, int $id, array $location ): void {
		if ( is_string( $url ) && '' !== trim( $url ) ) {
			$found[] = array(
				'url'        => $url,
				'attachment' => $id,
				'location'   => $location,
			);
		}
	}
}
