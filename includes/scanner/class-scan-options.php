<?php
/**
 * Scan choices.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a scan type, or custom choices, into a checked list of what to read.
 */
final class Scan_Options {

	const TYPES = array( 'quick', 'full', 'custom' );

	/**
	 * Everything that can be read. Each must also be a source in Report::sources(), except external.
	 */
	const SOURCES = array( 'content', 'featured', 'product_gallery', 'elementor', 'acf', 'custom_field', 'media', 'theme', 'widget', 'file', 'external' );

	/**
	 * Content groups and the post statuses in each.
	 */
	const STATUS_GROUPS = array(
		'published' => array( 'publish' ),
		'drafts'    => array( 'draft', 'pending' ),
		'private'   => array( 'private' ),
		'scheduled' => array( 'future' ),
	);

	/**
	 * Places that exist on this site, for choosing what to scan.
	 *
	 * @return array<string, string> Name and label.
	 */
	public static function sources(): array {
		$labels = array(
			'content'         => __( 'Images inside content', 'broken-image-fixer' ),
			'featured'        => __( 'Featured images', 'broken-image-fixer' ),
			'product_gallery' => __( 'WooCommerce product galleries', 'broken-image-fixer' ),
			'elementor'       => __( 'Elementor pages', 'broken-image-fixer' ),
			'acf'             => __( 'Advanced Custom Fields', 'broken-image-fixer' ),
			'custom_field'    => __( 'Other custom fields', 'broken-image-fixer' ),
			'media'           => __( 'Media Library', 'broken-image-fixer' ),
			'theme'           => __( 'Theme settings and Additional CSS', 'broken-image-fixer' ),
			'widget'          => __( 'Widgets', 'broken-image-fixer' ),
			'file'            => __( 'Theme and plugin files (stylesheets and templates)', 'broken-image-fixer' ),
			'external'        => __( 'Check images on other websites', 'broken-image-fixer' ),
		);
		$absent = array_filter(
			array(
				'product_gallery' => ! post_type_exists( 'product' ),
				'elementor'       => ! defined( 'ELEMENTOR_VERSION' ),
				'acf'             => ! function_exists( 'acf_get_field' ),
				'external'        => ! Settings::get( 'external' ),
			)
		);
		return array_diff_key( $labels, $absent );
	}

	/**
	 * Post types that can be scanned.
	 *
	 * @return array<string, string> Name and label.
	 */
	public static function post_types(): array {
		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			$is_content = in_array( $type->name, array( 'post', 'page', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'product_variation' ), true );
			$is_setup   = preg_match( '/^(?:acf-|shop_(?:order|coupon)|scheduled-action$)/', $type->name ); // Records of other plugins, never shown to visitors.
			if ( $is_content || ( ! $type->_builtin && ! $is_setup && ( $type->public || $type->show_ui ) ) ) {
				$types[ $type->name ] = $type->labels->name;
			}
		}
		return $types;
	}

	/**
	 * Builds the configuration for a scan.
	 *
	 * @param string $type   One of self::TYPES.
	 * @param array  $custom Choices for a custom scan.
	 * @return array{post_types: string[], statuses: string[], sources: string[]}|\WP_Error
	 */
	public static function build( string $type, array $custom = array() ) {
		$available = array_keys( self::post_types() );
		if ( 'quick' === $type ) {
			return array(
				'post_types' => array_values( array_intersect( array( 'post', 'page' ), $available ) ),
				'statuses'   => array( 'publish' ),
				'sources'    => array( 'content', 'featured' ),
			);
		}
		if ( 'full' === $type ) {
			return array(
				'post_types' => array_values( array_diff( $available, (array) Settings::get( 'skip_types' ) ) ),
				'statuses'   => array_merge( ...array_values( self::STATUS_GROUPS ) ),
				'sources'    => self::allowed( array_diff( self::SOURCES, (array) Settings::get( 'skip_sources' ) ) ),
			);
		}
		if ( 'custom' !== $type ) {
			return new \WP_Error( 'cobif_scan_type', __( 'Choose a valid scan type.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}

		$statuses = array();
		foreach ( (array) ( $custom['statuses'] ?? array() ) as $group ) {
			$statuses = array_merge( $statuses, is_string( $group ) ? self::STATUS_GROUPS[ $group ] ?? array() : array() );
		}
		$config = array(
			'post_types' => array_values( array_intersect( $available, (array) ( $custom['post_types'] ?? array() ) ) ),
			'statuses'   => $statuses,
			'sources'    => self::allowed( array_intersect( self::SOURCES, (array) ( $custom['sources'] ?? array() ) ) ),
		);
		$posts  = array_intersect( Fields::POST_SOURCES, $config['sources'] );
		if ( ! array_diff( $config['sources'], array( 'external' ) ) ) {
			return new \WP_Error( 'cobif_scan_empty', __( 'Choose at least one place to scan.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		if ( $posts && ( ! $config['post_types'] || ! $config['statuses'] ) ) {
			return new \WP_Error( 'cobif_scan_empty', __( 'Choose at least one content type and one status.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		return $config;
	}

	/**
	 * Leaves out checks of other websites unless they are allowed under Settings.
	 *
	 * @param string[] $sources Sources.
	 * @return string[]
	 */
	private static function allowed( array $sources ): array {
		return array_values( Settings::get( 'external' ) ? $sources : array_diff( $sources, array( 'external' ) ) );
	}
}
