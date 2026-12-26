<?php
/**
 * Theme settings, styles and widgets.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Integrations\Style_Field;
use ContentOcean\BrokenImageFixer\Integrations\Theme_Field;
use ContentOcean\BrokenImageFixer\Repositories\Results;

defined( 'ABSPATH' ) || exit;

/**
 * Reads settings that belong to the whole site. Each kind is small, so it is read in one step.
 */
final class Site_Source {

	/**
	 * Counts the kinds to read.
	 *
	 * @param array $config Scan configuration.
	 */
	public static function count( array $config ): int {
		return count( self::next_ids( $config, 0 ) );
	}

	/**
	 * Finds the next kinds.
	 *
	 * @param array $config Scan configuration.
	 * @param int   $after  Last ID handled.
	 * @return int[]
	 */
	public static function next_ids( array $config, int $after ): array {
		return array_values(
			array_filter(
				array_intersect_key( Fields::SITE_SOURCES, array_flip( $config['sources'] ) ),
				static function ( $id ) use ( $after ) {
					return $id > $after;
				}
			)
		);
	}

	/**
	 * Reads and records one kind.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param int      $scan_id  Scan ID.
	 * @param int      $id       One of Fields::SITE_SOURCES.
	 * @return array{found: int, checked: int, broken: int, keys: string[]}
	 */
	public static function scan( Recorder $recorder, int $scan_id, int $id ): array {
		$source = (string) array_search( $id, Fields::SITE_SOURCES, true );
		$fields = Fields::of_site( $id );
		if ( Theme_Field::ID === $id && ! $recorder->is_refresh ) {
			$fields = array_merge( $fields, Style_Field::current() );
		}
		$found = array();
		foreach ( $fields as $field ) {
			$found = array_merge( $found, $recorder->read_field( $field, null, 'post' === $field->object_type ? (string) get_post_type( $field->object_id ) : '' ) );
		}
		$counts = $recorder->record( $scan_id, $recorder->field_references( $found )[0] );
		if ( $recorder->is_refresh ) {
			Results::remove_except( 'site', array( $id ), array( $source ), $counts['keys'] );
		} else {
			Results::remove_source( $source, $scan_id );
		}
		return $counts;
	}
}
