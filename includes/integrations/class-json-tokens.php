<?php
/**
 * Positions in JSON.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Finds where chosen values start and end in JSON text, so they can be changed alone.
 */
final class Json_Tokens {

	/**
	 * Finds values. Reads one piece at a time, so large pages do not need much memory.
	 *
	 * @param string  $json  JSON text.
	 * @param array[] $paths Paths to find.
	 * @return array<string, int[]> By path key: start and end of the value, then start and end of what to cut to remove it.
	 */
	public static function find( string $json, array $paths ): array {
		$wanted = array();
		foreach ( $paths as $path ) {
			$wanted[ self::key( $path ) ] = true;
		}
		$found  = array();
		$stack  = array(); // Each open object or list: is_list, current key, key start, end of the previous entry, path key.
		$depth  = -1;
		$offset = 0;
		$token  = '/\G[\s,:]*+(?:("(?:[^"\\\\]++|\\\\.)*+")|([{}\[\]])|([^\s,:{}\[\]"]++))/s';
		$close  = static function ( $path, $start, $end, $frame ) use ( &$found, $wanted, $json ) {
			if ( ! isset( $wanted[ $path ] ) ) {
				return;
			}
			$cut_start = $frame ? ( $frame['is_list'] ? $start : $frame['key_start'] ) : $start;
			$cut_end   = $end;
			if ( $frame && $frame['previous'] >= 0 ) {
				$cut_start = $frame['previous']; // Takes the comma before it.
			} elseif ( preg_match( '/\G\s*,\s*/', $json, $comma, 0, $end ) ) {
				$cut_end = $end + strlen( $comma[0] );
			}
			$found[ $path ] = array( $start, $end, $cut_start, $cut_end );
		};

		$total = count( $wanted );
		// phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops -- The list grows inside the loop.
		while ( count( $found ) < $total && preg_match( $token, $json, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$last   = end( $match );
			$text   = $last[0];
			$start  = $last[1];
			$offset = $start + strlen( $text );
			$is_end = '}' === $text || ']' === $text;
			if ( $is_end ) {
				$frame = array_pop( $stack );
				--$depth;
				if ( ! $frame ) {
					break;
				}
				$start = $frame['start'];
				$path  = $frame['path'];
			} else {
				$parent = $depth >= 0 ? $stack[ $depth ] : null;
				if ( $parent && ! $parent['is_list'] && null === $parent['key'] ) {
					$stack[ $depth ]['key']       = json_decode( $text );
					$stack[ $depth ]['key_start'] = $start;
					continue;
				}
				$path = $parent ? ltrim( $parent['path'] . "\x1f" . $parent['key'], "\x1f" ) : '';
				if ( '{' === $text || '[' === $text ) {
					$stack[] = array(
						'is_list'   => '[' === $text,
						'key'       => '[' === $text ? 0 : null,
						'key_start' => 0,
						'previous'  => -1,
						'path'      => $path,
						'start'     => $start,
					);
					++$depth;
					continue;
				}
			}
			$close( $path, $start, $offset, $depth >= 0 ? $stack[ $depth ] : null );
			if ( $depth >= 0 ) {
				$stack[ $depth ]['previous'] = $offset;
				$stack[ $depth ]['key']      = $stack[ $depth ]['is_list'] ? $stack[ $depth ]['key'] + 1 : null;
			}
		}
		return $found;
	}

	/**
	 * Turns a path into one key.
	 *
	 * @param array $path Path.
	 */
	public static function key( array $path ): string {
		return implode( "\x1f", $path );
	}
}
