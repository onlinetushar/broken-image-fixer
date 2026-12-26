<?php
/**
 * Changes inside structured data.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repairs\Content_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Changes chosen values in JSON or PHP data and proves that nothing else changed.
 *
 * A change is: "set" (list of path and value), "drop" (list of paths), "images", "message" and "show".
 * A path is a list of keys from the outside in.
 */
final class Structured {

	/**
	 * Turns changes into text swaps in JSON. Every other character stays as it was.
	 *
	 * @param string  $json    JSON text.
	 * @param array   $data    The same data, decoded.
	 * @param array[] $changes Changes.
	 * @return array[] Edits for Field::plan().
	 */
	public static function json_edits( string $json, array $data, array $changes ): array {
		$wanted = array();
		foreach ( $changes as $change ) {
			foreach ( $change['set'] ?? array() as $set ) {
				$wanted[] = $set[0];
			}
			foreach ( $change['drop'] ?? array() as $path ) {
				$wanted[] = $path;
			}
		}
		$spots = Json_Tokens::find( $json, $wanted );
		$flags = ( false === strpos( $json, '\\/' ) && false !== strpos( $json, '/' ) ? JSON_UNESCAPED_SLASHES : 0 ) | ( preg_match( '/[^\x00-\x7F]/', $json ) ? JSON_UNESCAPED_UNICODE : 0 );
		$edits = array();
		foreach ( $changes as $change ) {
			$swaps = array();
			if ( '' === ( $change['message'] ?? '' ) ) {
				foreach ( $change['set'] ?? array() as list( $path, $value ) ) {
					$spot    = $spots[ Json_Tokens::key( $path ) ] ?? null;
					$swaps[] = $spot ? array( $spot[0], $spot[1], (string) wp_json_encode( $value, $flags ) ) : null;
				}
				foreach ( $change['drop'] ?? array() as $path ) {
					$spot    = $spots[ Json_Tokens::key( $path ) ] ?? null;
					$swaps[] = $spot ? array( $spot[2], $spot[3], '' ) : null;
				}
			}
			$edit = array(
				'start'   => 0,
				'old'     => '',
				'new'     => '',
				'images'  => $change['images'],
				'message' => $change['message'] ?? '',
				'show'    => $change['show'],
			);
			if ( '' === $edit['message'] ) {
				$edit = self::join( $json, $swaps, $edit );
			}
			$edits[] = $edit;
		}
		$edits = self::merge_touching( $json, $edits );
		return self::proves( $json, $data, $changes, $edits ) ? $edits : self::refuse( $edits );
	}

	/**
	 * Applies changes to decoded data.
	 *
	 * @param array   $data    Data.
	 * @param array[] $changes Changes.
	 */
	public static function apply( array $data, array $changes ): array {
		$drops = array();
		foreach ( $changes as $change ) {
			if ( '' !== ( $change['message'] ?? '' ) ) {
				continue;
			}
			foreach ( $change['set'] ?? array() as list( $path, $value ) ) {
				self::put( $data, $path, $value );
			}
			$drops = array_merge( $drops, $change['drop'] ?? array() );
		}
		// The last list entries go first, so that earlier positions stay valid.
		usort(
			$drops,
			static function ( $a, $b ) {
				return strnatcmp( implode( '/', $b ), implode( '/', $a ) );
			}
		);
		foreach ( $drops as $path ) {
			self::remove( $data, $path );
		}
		return $data;
	}

	/**
	 * Builds one edit from several swaps close together.
	 *
	 * @param string       $json  JSON text.
	 * @param array[]|null $swaps Swaps: start, end, new text.
	 * @param array        $edit  Edit to complete.
	 */
	private static function join( string $json, array $swaps, array $edit ): array {
		if ( ! $swaps || in_array( null, $swaps, true ) ) {
			$edit['message'] = 'manual_field';
			return $edit;
		}
		sort( $swaps );
		$start = $swaps[0][0];
		$end   = max( array_column( $swaps, 1 ) );
		$new   = substr( $json, $start, $end - $start );
		foreach ( array_reverse( $swaps ) as $swap ) {
			$new = substr_replace( $new, $swap[2], $swap[0] - $start, $swap[1] - $swap[0] );
		}
		$edit['start'] = $start;
		$edit['old']   = substr( $json, $start, $end - $start );
		$edit['new']   = $new;
		if ( $edit['old'] === $edit['new'] ) {
			$edit['message'] = 'nothing_to_change';
		}
		return $edit;
	}

	/**
	 * Joins removals of neighbours, which share a comma.
	 *
	 * @param string  $json  JSON text.
	 * @param array[] $edits Edits.
	 * @return array[]
	 */
	private static function merge_touching( string $json, array $edits ): array {
		usort(
			$edits,
			static function ( $a, $b ) {
				return $a['start'] <=> $b['start'];
			}
		);
		$out = array();
		foreach ( $edits as $edit ) {
			$last = count( $out ) - 1;
			$end  = $last >= 0 ? $out[ $last ]['start'] + strlen( $out[ $last ]['old'] ) : 0;
			if ( $last >= 0 && '' === $edit['message'] && '' === $out[ $last ]['message'] && $edit['start'] < $end ) {
				if ( '' !== $edit['new'] || '' !== $out[ $last ]['new'] ) {
					$edit['message'] = 'manual_field';
					$out[]           = $edit;
					continue;
				}
				$start = $out[ $last ]['start'];
				$end   = max( $end, $edit['start'] + strlen( $edit['old'] ) );
				if ( preg_match( '/[\[{]\s*$/', substr( $json, max( 0, $start - 200 ), min( 200, $start ) ) ) && preg_match( '/\G\s*,\s*/', $json, $comma, 0, $end ) ) {
					$end += strlen( $comma[0] ); // Nothing is left before this comma.
				}
				$out[ $last ]['old']    = substr( $json, $start, $end - $start );
				$out[ $last ]['images'] = array_values( array_unique( array_merge( $out[ $last ]['images'], $edit['images'] ) ) );
				$out[ $last ]['show']   = array( $out[ $last ]['show'][0] . "\n" . $edit['show'][0], '' );
				continue;
			}
			$out[] = $edit;
		}
		return $out;
	}

	/**
	 * Whether the edited text decodes to exactly the wanted data.
	 *
	 * @param string  $json    JSON text.
	 * @param array   $data    Decoded data.
	 * @param array[] $changes Changes.
	 * @param array[] $edits   Edits.
	 */
	private static function proves( string $json, array $data, array $changes, array $edits ): bool {
		foreach ( array_reverse( $edits ) as $edit ) {
			if ( '' === $edit['message'] ) {
				$json = substr_replace( $json, $edit['new'], $edit['start'], strlen( $edit['old'] ) );
			}
		}
		return json_decode( $json, true ) === self::apply( $data, $changes );
	}

	/**
	 * Marks every edit as manual.
	 *
	 * @param array[] $edits Edits.
	 * @return array[]
	 */
	private static function refuse( array $edits ): array {
		foreach ( $edits as &$edit ) {
			$edit['message'] = '' === $edit['message'] ? 'manual_field' : $edit['message'];
		}
		return $edits;
	}

	/**
	 * Lists images in HTML stored inside other data.
	 *
	 * @param string $html HTML.
	 * @param array  $path Where the HTML is stored.
	 * @return array[]
	 */
	public static function html_references( string $html, array $path ): array {
		$found = array();
		foreach ( Html_Extractor::extract( $html ) as $item ) {
			$item['location'] = array(
				'p'  => $path,
				'in' => $item['location'],
			);
			$found[]          = $item;
		}
		return $found;
	}

	/**
	 * Works out changes to HTML stored inside other data.
	 *
	 * @param string                                                  $html      HTML.
	 * @param array                                                   $path      Where it is stored.
	 * @param array[]                                                 $hits      References from html_references().
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public static function html_changes( string $html, array $path, array $hits, $new_image ): array {
		foreach ( $hits as &$hit ) {
			$hit['location'] = $hit['location']['in'];
		}
		unset( $hit );
		$changes = array();
		$good    = array();
		foreach ( ( new Content_Editor( $html, $new_image ) )->plan( $hits ) as $edit ) {
			if ( '' === $edit['message'] ) {
				$good[] = $edit;
				continue;
			}
			$changes[] = array(
				'images'  => $edit['images'],
				'message' => $edit['message'],
				'show'    => array( $edit['old'], '' ),
			);
		}
		if ( $good ) {
			$changes[] = array(
				'set'    => array( array( $path, Content_Editor::apply( $html, $good ) ) ),
				'images' => array_values( array_unique( array_merge( ...array_column( $good, 'images' ) ) ) ),
				'show'   => array( implode( "\n", array_column( $good, 'old' ) ), implode( "\n", array_filter( array_column( $good, 'new' ) ) ) ),
			);
		}
		return $changes;
	}

	/**
	 * Reads a value.
	 *
	 * @param mixed $data Data.
	 * @param array $path Path.
	 * @return mixed Null when missing.
	 */
	public static function get( $data, array $path ) {
		foreach ( $path as $key ) {
			$data = is_object( $data ) ? (array) $data : $data;
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}
			$data = $data[ $key ];
		}
		return $data;
	}

	/**
	 * Changes a value that exists.
	 *
	 * @param array $data  Data, changed in place.
	 * @param array $path  Path.
	 * @param mixed $value New value.
	 */
	private static function put( array &$data, array $path, $value ): void {
		$here = &$data;
		foreach ( $path as $key ) {
			if ( ! is_array( $here ) || ! array_key_exists( $key, $here ) ) {
				return;
			}
			$here = &$here[ $key ];
		}
		$here = $value;
	}

	/**
	 * Removes a value. Lists keep counting from zero.
	 *
	 * @param array $data Data, changed in place.
	 * @param array $path Path.
	 */
	private static function remove( array &$data, array $path ): void {
		$last = array_pop( $path );
		$here = &$data;
		foreach ( $path as $key ) {
			if ( ! is_array( $here ) || ! array_key_exists( $key, $here ) ) {
				return;
			}
			$here = &$here[ $key ];
		}
		if ( is_array( $here ) ) {
			$is_list = array_keys( $here ) === range( 0, count( $here ) - 1 );
			unset( $here[ $last ] );
			$here = $is_list ? array_values( $here ) : $here;
		}
	}
}
