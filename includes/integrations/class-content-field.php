<?php
/**
 * Post content and short descriptions.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repairs\Content_Editor;
use ContentOcean\BrokenImageFixer\Repairs\Html_Tokens;
use ContentOcean\BrokenImageFixer\Repairs\Post_Writer;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * HTML and blocks stored in a post column.
 */
final class Content_Field extends Field {

	/**
	 * Setting that holds a block's background image. WordPress adds it to the page itself.
	 */
	const BACKGROUND = array( 'style', 'background', 'backgroundImage' );

	/**
	 * Reads the column.
	 *
	 * @return string|null
	 */
	public function read() {
		return Post_Writer::read( $this->object_id )[ $this->key ] ?? null;
	}

	/**
	 * Lists images in HTML and in block settings.
	 *
	 * @param string $raw Content.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		$found = Html_Extractor::extract( $raw );
		foreach ( $found as &$item ) {
			$item['source'] = 'style' === ( $item['location']['attr'] ?? '' ) ? 'css' : 'content';
		}
		unset( $item );
		return array_merge( $found, self::from_settings( $raw, $found ) );
	}

	/**
	 * Works out changes.
	 *
	 * @param string                                                  $raw       Content.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		$html  = array();
		$other = array();
		foreach ( $hits as $hit ) {
			if ( isset( $hit['location']['block'] ) ) {
				$other[] = $hit;
			} else {
				$html[] = $hit;
			}
		}
		$edits  = $html ? ( new Content_Editor( $raw, $new_image ) )->plan( $html ) : array();
		$blocks = $other ? Html_Tokens::blocks( $raw ) : array();
		foreach ( $other as $hit ) {
			$edit = self::background_edit( $raw, $blocks[ $hit['location']['block'] ] ?? null, $hit, $new_image );
			foreach ( $edits as $before ) {
				if ( '' === $before['message'] && '' === $edit['message'] && $edit['start'] < $before['start'] + strlen( $before['old'] ) && $before['start'] < $edit['start'] + strlen( $edit['old'] ) ) {
					$edit['message'] = 'manual_block'; // Two changes to the same text could damage each other.
				}
			}
			$edits[] = $edit;
		}
		return $edits;
	}

	/**
	 * Saves the column.
	 *
	 * @param string $before Value now stored.
	 * @param string $value  New value.
	 */
	public function write( string $before, string $value ): string {
		$row = Post_Writer::read( $this->object_id );
		if ( ! $row || $row[ $this->key ] !== $before ) {
			return 'changed_since_preview';
		}
		$reason = Post_Writer::save( $row, $value, $this->key );
		if ( '' === $reason ) {
			Meta_Field::clear_caches( $this->object_id );
		}
		return $reason;
	}

	/**
	 * Lists image addresses that exist only in block settings.
	 *
	 * @param string  $raw   Content.
	 * @param array[] $found References already found in HTML.
	 * @return array[]
	 */
	private static function from_settings( string $raw, array $found ): array {
		if ( ! preg_match( '/<!-- wp:[^>]*?\.(?:jpe?g|png|gif|webp|avif|svg)/i', $raw ) ) {
			return array();
		}
		$known = array();
		foreach ( $found as $item ) {
			$known[ self::file( $item['url'] ) ] = true;
		}
		$out = array();
		foreach ( Html_Tokens::blocks( $raw ) as $n => $block ) {
			$data = '' === $block['json'] ? null : json_decode( $block['json'], true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$background = Structured::get( $data, self::BACKGROUND );
			if ( is_array( $background ) && ! empty( $background['url'] ) && is_string( $background['url'] ) ) {
				$out[] = array(
					'url'        => $background['url'],
					'attachment' => (int) ( $background['id'] ?? 0 ),
					'location'   => array(
						'block' => $n,
						'p'     => 'background',
					),
					'source'     => 'css',
				);
				unset( $data['style']['background']['backgroundImage'] );
			}
			foreach ( self::addresses( $data ) as $path => $url ) {
				if ( isset( $known[ self::file( $url ) ] ) ) {
					continue; // The page shows the copy in the HTML, which is listed already.
				}
				$out[] = array(
					'url'        => $url,
					'attachment' => 0,
					'location'   => array(
						'block' => $n,
						'p'     => (string) $path,
					),
					'source'     => 'content',
					'manual'     => 'manual_block',
				);
			}
		}
		return $out;
	}

	/**
	 * Finds text values that are nothing but an image address.
	 *
	 * @param array  $data   Data.
	 * @param string $prefix Path so far.
	 * @return array<string, string> Address by path.
	 */
	public static function addresses( array $data, string $prefix = '' ): array {
		$found = array();
		foreach ( $data as $key => $value ) {
			$value = is_object( $value ) ? (array) $value : $value;
			if ( is_array( $value ) ) {
				$found += self::addresses( $value, $prefix . $key . '.' );
			} elseif ( is_string( $value ) && self::is_image_address( $value ) ) {
				$found[ $prefix . $key ] = $value;
			}
		}
		return $found;
	}

	/**
	 * Whether a value is one plain image address.
	 *
	 * @param string $value Value.
	 */
	public static function is_image_address( string $value ): bool {
		$value = trim( $value );
		if ( strlen( $value ) > 2000 || ! preg_match( '#^(?:https?:)?//[^\s<>"\']+$|^/[^\s<>"\']+$#i', $value ) ) {
			return false;
		}
		$path = (string) preg_replace( '/[?\#].*$/', '', $value );
		return in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), Url_Resolver::EXTENSIONS, true );
	}

	/**
	 * Changes a background image in one block's settings.
	 *
	 * @param string                                                  $raw       Content.
	 * @param array|null                                              $block     Block from Html_Tokens.
	 * @param array                                                   $hit       Reference.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null.
	 */
	private static function background_edit( string $raw, $block, array $hit, $new_image ): array {
		if ( ! $block || 'background' !== $hit['location']['p'] ) {
			return self::by_hand( array( $hit ), 'manual_block' )[0];
		}
		$data   = (array) json_decode( $block['json'], true );
		$old    = (array) Structured::get( $data, self::BACKGROUND );
		$change = array(
			'images' => array( $hit['image'] ),
			'show'   => array( self::name( $hit ), $new_image ? $new_image->sizes['full']['url'] : '' ),
		);
		if ( $new_image ) {
			$change['set'] = array( array( array_merge( self::BACKGROUND, array( 'url' ) ), $new_image->sizes['full']['url'] ) );
			if ( isset( $old['id'] ) ) {
				$change['set'][] = array( array_merge( self::BACKGROUND, array( 'id' ) ), $new_image->id );
			}
		} else {
			$change['drop'] = array( self::BACKGROUND );
		}
		$edit = Structured::json_edits( $block['json'], $data, array( $change ) )[0];
		if ( '' === $edit['message'] ) {
			$edit['start'] += (int) strpos( $raw, $block['json'], $block['start'] );
			unset( $edit['show'] ); // The exact text is short enough to show.
		}
		return $edit;
	}

	/**
	 * File name in an address, used to compare copies.
	 *
	 * @param string $url Address.
	 */
	private static function file( string $url ): string {
		return rawurldecode( wp_basename( (string) preg_replace( '/[?\#].*$/', '', $url ) ) );
	}
}
