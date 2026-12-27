<?php
/**
 * Text helpers.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Utilities;

defined( 'ABSPATH' ) || exit;

/**
 * Makes text safe to store. One bad character would otherwise reject a whole batch.
 */
final class Text {

	/**
	 * Removes bytes the database cannot store.
	 *
	 * @param string $text Any text.
	 */
	public static function clean( string $text ): string {
		global $wpdb;
		if ( ! preg_match( '/[^\x01-\x7F]/', $text ) ) {
			return $text;
		}
		$text = str_replace( "\0", '', self::repair_utf8( $text ) );
		if ( 'utf8mb4' !== $wpdb->charset ) {
			$text = (string) preg_replace( '/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $text );
		}
		return $text;
	}

	/**
	 * Marks damaged characters. The WordPress function for this returns nothing at all on older versions.
	 *
	 * @param string $text Any text.
	 */
	public static function repair_utf8( string $text ): string {
		if ( preg_match( '//u', $text ) ) {
			return $text;
		}
		$valid = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
			. '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';
		return (string) preg_replace_callback(
			"/((?:$valid){1,100})|./s",
			static function ( $part ) {
				return isset( $part[1] ) ? $part[1] : "\u{FFFD}";
			},
			$text
		);
	}

	/**
	 * Cleans text and fits it into an indexed column.
	 *
	 * @param string $text Any text.
	 */
	public static function shorten( string $text ): string {
		return mb_substr( self::clean( $text ), 0, 191 );
	}
}
