<?php
/**
 * Stand-in for the one Advanced Custom Fields function that scans need. The real plugin is tested separately.
 *
 * @package ContentOcean\BrokenImageFixer
 */

if ( ! function_exists( 'acf_get_field' ) ) {
	/**
	 * Returns a field whose type is part of its key.
	 *
	 * @param string $key Field key.
	 */
	function acf_get_field( $key ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Named like the real one.
		return array(
			'key'  => $key,
			'name' => '',
			'type' => str_replace( 'field_', '', $key ),
		);
	}
}
