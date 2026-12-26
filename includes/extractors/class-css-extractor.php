<?php
/**
 * CSS image references.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Extractors;

use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Reads url() values, respecting comments, strings and escapes.
 */
final class Css_Extractor {

	/**
	 * Lists every url() value in order.
	 *
	 * @param string $css CSS text.
	 * @return string[]
	 */
	public static function urls( string $css ): array {
		return array_column( self::tokens( $css ), 'url' );
	}

	/**
	 * Swaps url() values, leaving everything else as written.
	 *
	 * @param string                  $css     CSS text.
	 * @param array<int, string|null> $changes New address by position. Null puts "none" in place of the whole url().
	 */
	public static function replace( string $css, array $changes ): string {
		$tokens = self::tokens( $css );
		krsort( $changes );
		foreach ( $changes as $i => $url ) {
			if ( ! isset( $tokens[ $i ] ) ) {
				continue;
			}
			$token = $tokens[ $i ];
			// Encoding these characters keeps the address valid inside any kind of quotes, or none.
			$css = null === $url
				? substr_replace( $css, 'none', $token['start'], $token['length'] )
				: substr_replace( $css, strtr( $url, array( '(' => '%28', ')' => '%29', "'" => '%27', '"' => '%22', ' ' => '%20', '\\' => '%5C' ) ), $token['value_start'], $token['value_length'] ); // phpcs:ignore WordPress.Arrays
		}
		return $css;
	}

	/**
	 * Lists the images in a stylesheet, leaving out fonts, imported stylesheets and script links.
	 *
	 * @param string $css CSS text.
	 * @return array<int, array{url: string, start: int, length: int, value_start: int, value_length: int}> By position among all url() values.
	 */
	public static function images( string $css ): array {
		if ( false === stripos( $css, 'url(' ) ) {
			return array();
		}
		$fonts = array();
		if ( preg_match_all( '/@font-face\s*\{[^}]*+\}/i', $css, $blocks, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $blocks[0] as $block ) {
				$fonts[] = array( $block[1], $block[1] + strlen( $block[0] ) );
			}
		}
		$found = array();
		foreach ( self::tokens( $css ) as $i => $token ) {
			$path = (string) preg_replace( '/[?#].*$/s', '', $token['url'] );
			if ( ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), Url_Resolver::EXTENSIONS, true ) || 0 === strncasecmp( trim( $token['url'] ), 'data:', 5 ) ) {
				continue;
			}
			foreach ( $fonts as $font ) {
				if ( $token['start'] > $font[0] && $token['start'] < $font[1] ) {
					continue 2;
				}
			}
			$found[ $i ] = $token;
		}
		return $found;
	}

	/**
	 * Finds every url() with its position.
	 *
	 * @param string $css CSS text.
	 * @return array<int, array{url: string, start: int, length: int, value_start: int, value_length: int}>
	 */
	private static function tokens( string $css ): array {
		$found  = array();
		$offset = 0;
		$length = strlen( $css );
		// Each step consumes one whole comment, string or url(), so text inside them is never misread.
		// Possessive repeats keep very long data URIs within PCRE limits.
		$double = '"((?:[^"\\\\]++|\\\\.)*+)"';
		$single = "'((?:[^'\\\\\\\\]++|\\\\\\\\.)*+)'";
		$bare   = '((?:[^\s"\'()\\\\]++|\\\\[0-9a-f]{1,6}\s?|\\\\.)*+)';
		$token  = '~/\*.*?(?:\*/|$)|(?<![\w-])url\(\s*+(?:' . $double . '|' . $single . '|' . $bare . ')\s*+\)|' . $double . '|' . $single . '~is';

		while ( $offset < $length && preg_match( $token, $css, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$offset = $match[0][1] + max( 1, strlen( $match[0][0] ) );
			if ( 0 !== strncasecmp( $match[0][0], 'url', 3 ) ) {
				continue;
			}
			$last    = end( $match );
			$found[] = array(
				'url'          => self::unescape( $last[0] ),
				'start'        => $match[0][1],
				'length'       => strlen( $match[0][0] ),
				'value_start'  => $last[1],
				'value_length' => strlen( $last[0] ),
			);
		}
		return $found;
	}

	/**
	 * Decodes CSS escapes.
	 *
	 * @param string $value Raw value.
	 */
	private static function unescape( string $value ): string {
		return (string) preg_replace_callback(
			'/\\\\(?:([0-9a-f]{1,6})\s?|(.))/is',
			static function ( $found ) {
				if ( '' === $found[1] ) {
					return $found[2];
				}
				$code = hexdec( $found[1] );
				return $code > 0 && $code < 0x110000 ? (string) mb_convert_encoding( pack( 'N', $code ), 'UTF-8', 'UTF-32BE' ) : '';
			},
			$value
		);
	}
}
