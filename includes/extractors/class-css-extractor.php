<?php
/**
 * CSS image references.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Extractors;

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
		$urls   = array();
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
			$last   = end( $match );
			$urls[] = self::unescape( $last[0] );
		}
		return $urls;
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
