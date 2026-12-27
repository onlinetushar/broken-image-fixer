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

	const TYPES = array( 'quick', 'full', 'incremental', 'broken', 'custom' );

	/**
	 * Remembers what the last complete scan covered, so the next incremental scan can read only changes.
	 */
	const BASELINE = 'cobif_baseline';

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
	 * Names of the scan types.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'quick'       => __( 'Quick scan', 'broken-image-fixer' ),
			'full'        => __( 'Full scan', 'broken-image-fixer' ),
			'incremental' => __( 'Changes only', 'broken-image-fixer' ),
			'broken'      => __( 'Known broken images', 'broken-image-fixer' ),
			'custom'      => __( 'Custom scan', 'broken-image-fixer' ),
		);
	}

	/**
	 * Builds the configuration for a scan.
	 *
	 * @param string $type   One of self::TYPES.
	 * @param array  $custom Choices for a custom scan.
	 * @return array{post_types: string[], statuses: string[], sources: string[], changes?: array}|\WP_Error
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
		if ( 'broken' === $type ) {
			return array(
				'post_types' => array(),
				'statuses'   => array(),
				'sources'    => self::allowed( array( 'external' ) ),
			);
		}
		if ( 'incremental' === $type ) {
			$config  = self::build( 'full' );
			$changes = self::changes( $config );
			return $changes ? $config + array( 'changes' => $changes ) : $config;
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
	 * Notes what a scan is about to cover. Saved as the baseline once the scan is complete.
	 *
	 * @param array $config Scan configuration.
	 */
	public static function coverage( array $config ): array {
		global $wpdb;
		return array(
			// A minute earlier, for posts that are being saved at this moment.
			'since'   => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			'post'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(ID) FROM %i', $wpdb->posts ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The newest ID must be current.
			'covers'  => array(
				'post_types' => $config['post_types'],
				'statuses'   => $config['statuses'],
				'sources'    => array_values( array_diff( $config['sources'], array( 'external' ) ) ),
				'fields'     => (array) Settings::get( 'image_fields' ),
			),
			'hosts'   => (array) Settings::get( 'local_hosts' ),
			'version' => COBIF_VERSION,
		);
	}

	/**
	 * Works out where an incremental scan starts.
	 *
	 * @param array $config Scan configuration.
	 * @return array{since: string, post: int, stale: string}|array{} Empty when everything must be read,
	 *               because no complete scan covers what the settings now ask for.
	 */
	public static function changes( array $config ): array {
		$last = get_option( self::BASELINE );
		if ( ! is_array( $last ) || ! isset( $last['covers'], $last['hosts'], $last['version'] ) ) {
			return array();
		}
		$now = self::coverage( $config );
		if ( $last['version'] !== $now['version'] || $last['hosts'] !== $now['hosts'] ) {
			return array();
		}
		foreach ( $now['covers'] as $part => $values ) {
			if ( array_diff( $values, (array) ( $last['covers'][ $part ] ?? array() ) ) ) {
				return array();
			}
		}
		return array(
			'since' => (string) $last['since'],
			'post'  => (int) $last['post'],
			'stale' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * (int) Settings::get( 'fresh_days' ) ),
		);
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
