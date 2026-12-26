<?php
/**
 * Scan choices.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a scan type, or custom choices, into a checked list of what to read.
 */
final class Scan_Options {

	const TYPES = array( 'quick', 'full', 'custom' );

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
	 * Post types that can be scanned.
	 *
	 * @return array<string, string> Name and label.
	 */
	public static function post_types(): array {
		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			$is_content = in_array( $type->name, array( 'post', 'page' ), true );
			if ( $is_content || ( ! $type->_builtin && ( $type->public || $type->show_ui ) ) ) {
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
				'post_types' => $available,
				'statuses'   => array_merge( ...array_values( self::STATUS_GROUPS ) ),
				'sources'    => array( 'content', 'featured', 'media' ),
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
			'sources'    => array_values( array_intersect( array( 'content', 'featured', 'media' ), (array) ( $custom['sources'] ?? array() ) ) ),
		);
		$posts  = array_intersect( array( 'content', 'featured' ), $config['sources'] );
		if ( ! $config['sources'] ) {
			return new \WP_Error( 'cobif_scan_empty', __( 'Choose at least one place to scan.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		if ( $posts && ( ! $config['post_types'] || ! $config['statuses'] ) ) {
			return new \WP_Error( 'cobif_scan_empty', __( 'Choose at least one content type and one status.', 'broken-image-fixer' ), array( 'status' => 400 ) );
		}
		return $config;
	}
}
