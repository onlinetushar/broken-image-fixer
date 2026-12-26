<?php
/**
 * List of places that can hold images.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Scanner\Scan_Error;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Reads small groups by post ID directly, so large scans do not fill the object cache.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders.

/**
 * Finds the fields of posts and of the site, for scans, repairs and undo.
 */
final class Fields {

	/**
	 * Sources read from posts.
	 */
	const POST_SOURCES = array( 'content', 'featured', 'product_gallery', 'elementor', 'acf', 'custom_field' );

	/**
	 * Post types that hold only styles.
	 */
	const STYLE_TYPES = array( 'custom_css', 'wp_global_styles' );

	/**
	 * Sources read from site settings, and the object ID that stands for each.
	 */
	const SITE_SOURCES = array(
		'theme'  => Theme_Field::ID,
		'widget' => Widget_Field::ID,
	);

	/**
	 * Finds the fields of some posts, a few queries for the whole group.
	 *
	 * @param int[]    $ids     Post IDs.
	 * @param string[] $sources Some of self::POST_SOURCES.
	 * @return array<int, array{type: string, fields: array<int, array{0: Field, 1: string|null}>}> Each field with its value, or null when it should be read later.
	 * @throws Scan_Error When the database fails.
	 */
	public static function of_posts( array $ids, array $sources ): array {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$found = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_content, IF(post_type = 'product', post_excerpt, '') AS post_excerpt FROM %i WHERE ID IN ($marks)", array_merge( array( $wpdb->posts ), $ids ) ) ) as $post ) {
			$id           = (int) $post->ID;
			$found[ $id ] = array(
				'type'   => $post->post_type,
				'fields' => array(),
			);
			$style        = self::style( $id, $post->post_type );
			if ( $style ) {
				$found[ $id ]['fields'][] = array( $style, $post->post_content );
			} elseif ( in_array( 'content', $sources, true ) ) {
				foreach ( array( 'post_content', 'post_excerpt' ) as $column ) {
					if ( '' !== $post->$column ) {
						$found[ $id ]['fields'][] = array( new Content_Field( $id, $column ), $post->$column );
					}
				}
			}
		}
		self::check();

		$names = array();
		if ( in_array( 'featured', $sources, true ) ) {
			$names[] = Id_Field::FEATURED;
		}
		if ( in_array( 'product_gallery', $sources, true ) && post_type_exists( 'product' ) ) {
			$names[] = Id_Field::GALLERY;
		}
		foreach ( $names ? self::meta( $ids, $names ) : array() as $row ) {
			self::add( $found, $row, new Id_Field( (int) $row->post_id, $row->meta_key ) );
		}
		if ( in_array( 'elementor', $sources, true ) && defined( 'ELEMENTOR_VERSION' ) ) {
			// Only names are read here. One page can be very large, so each value is read when its turn comes.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT post_id, meta_key FROM %i WHERE post_id IN ($marks) AND meta_key IN (%s, %s)", array_merge( array( $wpdb->postmeta ), $ids, array( Elementor_Field::DATA, Elementor_Field::SETTINGS ) ) ) );
			foreach ( $rows as $row ) {
				if ( isset( $found[ (int) $row->post_id ] ) ) {
					$found[ (int) $row->post_id ]['fields'][] = array( new Elementor_Field( (int) $row->post_id, $row->meta_key ), null );
				}
			}
		}
		$acf = array();
		if ( array_intersect( array( 'acf', 'custom_field' ), $sources ) ) {
			$acf = self::add_acf( $found, $ids, in_array( 'acf', $sources, true ) );
		}
		if ( in_array( 'custom_field', $sources, true ) ) {
			self::add_custom( $found, $ids, $acf );
		}
		self::check();
		return $found;
	}

	/**
	 * Finds the fields of the site's settings.
	 *
	 * @param int $object_id One of self::SITE_SOURCES.
	 * @return Field[]
	 */
	public static function of_site( int $object_id ): array {
		return Theme_Field::ID === $object_id ? Theme_Field::current() : Widget_Field::current();
	}

	/**
	 * Finds one field by name. Works without the plugin that made it, so an undo is always possible.
	 *
	 * @param string $object_type post or site.
	 * @param int    $object_id   Object ID.
	 * @param string $key         Field name.
	 * @return Field|null
	 */
	public static function find( string $object_type, int $object_id, string $key ) {
		if ( 'site' === $object_type ) {
			return Theme_Field::ID === $object_id ? new Theme_Field( $key ) : new Widget_Field( $key );
		}
		if ( 'post' !== $object_type ) {
			return null;
		}
		switch ( $key ) {
			case 'post_content':
			case 'post_excerpt':
				$style = self::style( $object_id, (string) get_post_type( $object_id ) );
				return $style ? $style : new Content_Field( $object_id, $key );
			case Id_Field::FEATURED:
			case Id_Field::GALLERY:
				return new Id_Field( $object_id, $key );
			case Elementor_Field::DATA:
			case Elementor_Field::SETTINGS:
				return new Elementor_Field( $object_id, $key );
		}
		$field_key = (string) get_post_meta( $object_id, '_' . $key, true );
		return new Acf_Field( $object_id, $key, $field_key, Acf_Field::type_of( $field_key ) );
	}

	/**
	 * Field for a style post.
	 *
	 * @param int    $id   Post ID.
	 * @param string $type Post type.
	 * @return Style_Field|null
	 */
	private static function style( int $id, string $type ) {
		return in_array( $type, self::STYLE_TYPES, true ) ? new Style_Field( $id, 'wp_global_styles' === $type ) : null;
	}

	/**
	 * Adds ACF fields.
	 *
	 * @param array $found Posts, changed in place.
	 * @param int[] $ids   Post IDs.
	 * @param bool  $add   Whether to add them, or only list them.
	 * @return array<string, bool> Known fields, as "post ID|name".
	 */
	private static function add_acf( array &$found, array $ids, bool $add ): array {
		global $wpdb;
		if ( ! function_exists( 'acf_get_field' ) ) {
			return array();
		}
		static $types = array();
		$marks        = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ($marks) AND meta_key LIKE %s AND meta_value LIKE %s", array_merge( array( $wpdb->postmeta ), $ids, array( '\_%', 'field\_%' ) ) ) );
		$known        = array();
		$wanted       = array();
		foreach ( $rows as $row ) {
			$key = $row->meta_value;
			if ( empty( $types[ $key ] ) ) {
				$types[ $key ] = Acf_Field::type_of( $key );
			}
			if ( in_array( $types[ $key ], Acf_Field::TYPES, true ) ) {
				$name = substr( $row->meta_key, 1 );

				$known[ $row->post_id . '|' . $name ] = $key;
				$wanted[]                             = $name;
			}
		}
		foreach ( $add && $wanted ? self::meta( $ids, array_values( array_unique( $wanted ) ) ) : array() as $row ) {
			$key = $known[ $row->post_id . '|' . $row->meta_key ] ?? '';
			if ( '' !== $key ) {
				self::add( $found, $row, new Acf_Field( (int) $row->post_id, $row->meta_key, $key, $types[ $key ] ) );
			}
		}
		return $known;
	}

	/**
	 * Adds other custom fields that hold a plain image address, or IDs in fields chosen under Settings.
	 *
	 * @param array $found Posts, changed in place.
	 * @param int[] $ids   Post IDs.
	 * @param array $acf   ACF fields, which are listed on their own.
	 */
	private static function add_custom( array &$found, array $ids, array $acf ): void {
		global $wpdb;
		$marks  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$chosen = array_diff( (array) Settings::get( 'image_fields' ), array( Id_Field::FEATURED, Id_Field::GALLERY ) );
		$extra  = $chosen ? ' OR meta_key IN (' . implode( ',', array_fill( 0, count( $chosen ), '%s' ) ) . ')' : '';
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ($marks) AND LENGTH(meta_value) < 2000 AND (meta_value REGEXP %s$extra)", array_merge( array( $wpdb->postmeta ), $ids, array( '^[[:space:]]*(https?:)?/[^[:space:]]+[.](jpe?g|jpe|jfif|png|gif|webp|avif|svg|bmp|ico|tiff?|heic|heif)([?#][^[:space:]]*)?[[:space:]]*$' ), $chosen ) ) );
		foreach ( $rows as $row ) {
			if ( ! isset( $acf[ $row->post_id . '|' . $row->meta_key ] ) ) {
				self::add( $found, $row, new Custom_Field( (int) $row->post_id, $row->meta_key, in_array( $row->meta_key, $chosen, true ) ) );
			}
		}
	}

	/**
	 * Adds a field that was read. A second copy of the same value makes both unsafe to change.
	 *
	 * @param array  $found Posts, changed in place.
	 * @param object $row   Meta row.
	 * @param Field  $field Field.
	 */
	private static function add( array &$found, $row, Field $field ): void {
		$id = (int) $row->post_id;
		if ( ! isset( $found[ $id ] ) || '' === $row->meta_value ) {
			return;
		}
		foreach ( $found[ $id ]['fields'] as $other ) {
			if ( $other[0]->key === $row->meta_key ) {
				$other[0]->manual = '' === $other[0]->manual ? 'several_copies' : $other[0]->manual;
				return; // WordPress uses the first one.
			}
		}
		$found[ $id ]['fields'][] = array( $field, $row->meta_value );
	}

	/**
	 * Reads meta rows by name.
	 *
	 * @param int[]    $ids   Post IDs.
	 * @param string[] $names Meta names.
	 * @return object[]
	 */
	private static function meta( array $ids, array $names ): array {
		global $wpdb;
		$found = array();
		foreach ( array_chunk( $names, 200 ) as $chunk ) {
			$sql   = 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') ORDER BY meta_id';
			$found = array_merge( $found, $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $wpdb->postmeta ), $ids, $chunk ) ) ) );
		}
		return $found;
	}

	/**
	 * Stops when a query failed, so an error is never read as "nothing found".
	 *
	 * @throws Scan_Error When it failed.
	 */
	private static function check(): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new Scan_Error( 'database' );
		}
	}
}
