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
		$text = str_replace( "\0", '', wp_check_invalid_utf8( $text, true ) );
		if ( 'utf8mb4' !== $wpdb->charset ) {
			$text = (string) preg_replace( '/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $text );
		}
		return $text;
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
