<?php
/**
 * Ignored domains and places.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Plugin;
use ContentOcean\BrokenImageFixer\Repositories\Ignore_Rules;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the ignore choices made under Tools.
 */
final class Ignore_Form {

	const ACTION = 'cobif_ignore';

	/**
	 * Registers the hook.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'save' ) );
	}

	/**
	 * Saves and returns to Tools.
	 */
	public static function save(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'broken-image-fixer' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$input = array();
		if ( isset( $_POST['remove_domain'] ) ) {
			$input['remove_domain'] = sanitize_text_field( wp_unslash( $_POST['remove_domain'] ) );
		} elseif ( isset( $_POST['save_sources'] ) ) {
			$input['save_sources'] = '1';
			$input['sources']      = isset( $_POST['sources'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['sources'] ) ) : array();
		} elseif ( isset( $_POST['domain'] ) ) {
			$input['domain'] = sanitize_text_field( wp_unslash( $_POST['domain'] ) );
		}
		$done = self::apply( $input );
		wp_safe_redirect( add_query_arg( 'ignore', $done ? 'saved' : 'invalid', Admin::url( 'tools' ) ) . '#cobif-ignored' );
		exit;
	}

	/**
	 * Applies submitted choices.
	 *
	 * @param array $input Form values.
	 * @return bool Whether they were valid.
	 */
	public static function apply( array $input ): bool {
		if ( isset( $input['remove_domain'] ) && is_string( $input['remove_domain'] ) ) {
			Ignore_Rules::restore_domain( sanitize_text_field( $input['remove_domain'] ) );
		} elseif ( isset( $input['save_sources'] ) ) {
			$chosen = array_map( 'strval', array_filter( (array) ( $input['sources'] ?? array() ), 'is_scalar' ) );
			foreach ( array_keys( Report::sources() ) as $source ) {
				if ( in_array( $source, $chosen, true ) ) {
					Ignore_Rules::add( 'source', hash( 'sha256', $source ), $source );
				} else {
					Ignore_Rules::remove( 'source', hash( 'sha256', $source ) );
				}
			}
		} else {
			$host = Report::clean_filters( array( 'domain' => $input['domain'] ?? '' ) )['domain'];
			if ( ! preg_match( '/^[a-z0-9.-]+(?::\d+)?$/', $host ) || (string) wp_parse_url( home_url(), PHP_URL_HOST ) === $host ) {
				return false;
			}
			Ignore_Rules::ignore_domain( $host );
		}
		Results::refresh_summary();
		return true;
	}
}
