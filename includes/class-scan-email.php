<?php
/**
 * Email about a scheduled scan.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Writes and sends one short plain-text email.
 */
final class Scan_Email {

	/**
	 * Address that receives the email.
	 */
	public static function address(): string {
		$chosen = (string) Settings::get( 'email_to' );
		return '' !== $chosen ? $chosen : (string) get_option( 'admin_email' );
	}

	/**
	 * Sends the email.
	 *
	 * @param array $scan Scan.
	 * @return bool Whether WordPress accepted it for sending.
	 */
	public static function send( array $scan ): bool {
		list( $subject, $text ) = self::text( $scan );
		return (bool) wp_mail( self::address(), $subject, $text );
	}

	/**
	 * Writes the email.
	 *
	 * @param array $scan Scan.
	 * @return array{0: string, 1: string} Subject and text.
	 */
	public static function text( array $scan ): array {
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		if ( 'failed' === $scan['status'] ) {
			return array(
				/* translators: %s: site name. */
				sprintf( __( '[%s] The scheduled image scan stopped', 'broken-image-fixer' ), $site ),
				implode(
					"\n\n",
					array(
						__( 'The scheduled scan for broken images stopped because of an error. Everything found so far is kept, and the next scheduled scan goes on from the same place.', 'broken-image-fixer' ),
						/* translators: %s: link. */
						sprintf( __( 'You can also continue now: %s', 'broken-image-fixer' ), Admin\Admin::url( 'scan' ) ),
					)
				) . "\n",
			);
		}
		$new = (int) ( $scan['summary']['new_broken'] ?? 0 );
		/* translators: 1: site name, 2: number of images. */
		$subject = $new ? sprintf( _n( '[%1$s] %2$s new broken image', '[%1$s] %2$s new broken images', $new, 'broken-image-fixer' ), $site, number_format_i18n( $new ) ) : sprintf( /* translators: %s: site name. */ __( '[%s] No new broken images', 'broken-image-fixer' ), $site );
		$lines   = array(
			array( __( 'Scan finished', 'broken-image-fixer' ), Admin\Admin::date( (string) $scan['finished_at'] ) ),
			array( __( 'Images checked', 'broken-image-fixer' ), number_format_i18n( $scan['images_checked'] ) ),
			array( __( 'New broken images', 'broken-image-fixer' ), number_format_i18n( $new ) ),
			array( __( 'Broken before, working now', 'broken-image-fixer' ), number_format_i18n( $scan['summary']['now_working'] ?? 0 ) ),
			array( __( 'Broken images on the site now', 'broken-image-fixer' ), number_format_i18n( $scan['summary']['broken'] ?? 0 ) ),
		);
		$text    = '';
		foreach ( $lines as $line ) {
			$text .= $line[0] . ': ' . $line[1] . "\n";
		}
		$text .= "\n" . __( 'See the report:', 'broken-image-fixer' ) . "\n" . Admin\Admin::url( 'images' ) . "\n";
		$text .= "\n" . __( 'Nothing on your site was changed. You can turn this email off in the settings of Broken Image Fixer.', 'broken-image-fixer' ) . "\n";
		return array( $subject, $text );
	}
}
