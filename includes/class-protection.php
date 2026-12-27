<?php
/**
 * Frontend Protection.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Loads one small script that hides or replaces images which fail in a visitor's browser. Off by default.
 *
 * It only covers the problem up. Stored content is never edited, and nothing is reported back.
 */
final class Protection {

	/**
	 * What the script needs. Exists, and is loaded by WordPress on every page, only while the feature is on.
	 */
	const OPTION = 'cobif_protection';

	const MODES = array( 'off', 'hide', 'placeholder', 'context' );

	/**
	 * Registers the script when the feature is on. When it is off, this adds no query, script or style.
	 */
	public static function register(): void {
		if ( ! is_admin() && isset( wp_load_alloptions()[ self::OPTION ] ) ) {
			add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		}
	}

	/**
	 * Adds the script to a public page.
	 */
	public static function enqueue(): void {
		$config = get_option( self::OPTION );
		if ( ! is_array( $config ) || ( function_exists( 'amp_is_request' ) && amp_is_request() ) ) {
			return;
		}
		$config['images'] = array_map( 'set_url_scheme', (array) ( $config['images'] ?? array() ) );
		wp_enqueue_script(
			'cobif-protect',
			plugins_url( 'public/protect.js', COBIF_FILE ),
			array(),
			COBIF_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( 'cobif-protect', 'window.cobifProtect=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Saves what the script needs, so that public pages do no work.
	 */
	public static function rebuild(): void {
		$mode = Settings::get( 'protect' );
		if ( 'off' === $mode ) {
			if ( false !== get_option( self::OPTION ) ) {
				delete_option( self::OPTION );
			}
			return;
		}
		$wanted = array(
			'hide'        => array(),
			'placeholder' => array( 'all' => 'placeholder_id' ),
			'context'     => array(
				'all'      => 'placeholder_id',
				'featured' => 'placeholder_featured_id',
				'product'  => 'placeholder_product_id',
			),
		)[ $mode ] ?? array();
		$images = array();
		foreach ( $wanted as $place => $setting ) {
			$id  = (int) Settings::get( $setting );
			$url = $id ? wp_get_attachment_image_url( $id, 'large' ) : '';
			if ( $url ) {
				$images[ $place ] = $url;
			}
		}
		update_option(
			self::OPTION,
			array(
				'images'  => $images,
				'skip'    => array_values( (array) Settings::get( 'protect_skip_css' ) ),
				'skipUrl' => array_values( (array) Settings::get( 'protect_skip_url' ) ),
			),
			true
		);
	}
}
