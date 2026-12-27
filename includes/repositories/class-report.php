<?php
/**
 * Broken image report queries.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repositories;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Utilities\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own tables. A report must show current results.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts are fixed text and placeholders. Every value goes through prepare().

/**
 * Finds images and the places that use them. The screen and the exports share these rules.
 */
final class Report {

	const EXTERNAL = 'external';

	/**
	 * Filter for every kind of place in products.
	 */
	const WOOCOMMERCE = 'woocommerce';

	/**
	 * Lists based on what the administrator did, not on the file's condition.
	 */
	const DECISIONS = array( 'ignored', 'fixed', 'hidden' );

	/**
	 * Sort choices and their columns. Nothing else can reach ORDER BY.
	 */
	const SORT = array(
		'uses'     => 'content_count',
		'filename' => 'filename',
		'problem'  => 'check_status',
		'checked'  => 'last_checked',
	);

	/**
	 * Where an image can be used.
	 *
	 * @return array<string, string>
	 */
	public static function sources(): array {
		return array(
			'content'         => __( 'Image in content', 'broken-image-fixer' ),
			'css'             => __( 'CSS background in content', 'broken-image-fixer' ),
			'featured'        => __( 'Featured image', 'broken-image-fixer' ),
			'product_gallery' => __( 'WooCommerce product gallery', 'broken-image-fixer' ),
			'elementor'       => __( 'Elementor', 'broken-image-fixer' ),
			'acf'             => __( 'Advanced Custom Fields', 'broken-image-fixer' ),
			'custom_field'    => __( 'Other custom field', 'broken-image-fixer' ),
			'media'           => __( 'Media Library', 'broken-image-fixer' ),
			'theme'           => __( 'Theme settings and styles', 'broken-image-fixer' ),
			'widget'          => __( 'Widget', 'broken-image-fixer' ),
			'file'            => __( 'Theme or plugin file', 'broken-image-fixer' ),
		);
	}

	/**
	 * Search choices.
	 *
	 * @return array<string, string>
	 */
	public static function search_fields(): array {
		return array(
			'file'       => __( 'File name or address', 'broken-image-fixer' ),
			'title'      => __( 'Post title', 'broken-image-fixer' ),
			'attachment' => __( 'Attachment ID', 'broken-image-fixer' ),
			'post'       => __( 'Post ID', 'broken-image-fixer' ),
		);
	}

	/**
	 * Reads the filters of the current page address. Nothing else in the request is touched.
	 *
	 * @return array<string, string>
	 */
	public static function requested_filters(): array {
		$input = array();
		foreach ( array( 'problem', 'source', 'post_type', 'domain', 'from', 'to', 's', 'by' ) as $key ) {
			// phpcs:ignore WordPress.Security -- Only narrows a list that is shown. clean_filters() checks each value.
			$input[ $key ] = isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : '';
		}
		return self::clean_filters( $input );
	}

	/**
	 * Keeps only known filters with valid values.
	 *
	 * @param array $input Unslashed request values.
	 * @return array<string, string>
	 */
	public static function clean_filters( array $input ): array {
		$text = static function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : '';
		};
		$pick = static function ( $key, $allowed ) use ( $text ) {
			return in_array( $text( $key ), $allowed, true ) ? $text( $key ) : '';
		};
		$day  = static function ( $key ) use ( $text ) {
			$parts = array_map( 'intval', explode( '-', $text( $key ) ) );
			return preg_match( '/^\d{4}-\d\d-\d\d$/', $text( $key ) ) && checkdate( $parts[1], $parts[2], $parts[0] ) ? $text( $key ) : '';
		};

		// People often paste a full address, so keep only its host.
		$host = strtolower( $text( 'domain' ) );
		$host = (string) preg_replace( '#^(?:https?:)?//|[/?\#].*$#', '', $host );
		$by   = $pick( 'by', array_keys( self::search_fields() ) );
		return array(
			'problem'   => $pick( 'problem', array_merge( Image_Status::BROKEN, Image_Status::UNCLEAR, array( Image_Status::UNVERIFIED, self::EXTERNAL ), self::DECISIONS ) ),
			'source'    => $pick( 'source', array_merge( array_keys( self::sources() ), array( self::WOOCOMMERCE ) ) ),
			'post_type' => sanitize_key( $text( 'post_type' ) ),
			'domain'    => $host,
			'from'      => $day( 'from' ),
			'to'        => $day( 'to' ),
			's'         => isset( $input['s'] ) && is_string( $input['s'] ) ? trim( Text::repair_utf8( $input['s'] ) ) : '',
			'by'        => $by ? $by : 'file',
		);
	}

	/**
	 * Counts matching images.
	 *
	 * @param array $filters Clean filters.
	 */
	public static function count( array $filters ): int {
		global $wpdb;
		list( $where, $values ) = self::where( $filters );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i i WHERE $where", array_merge( array( Database::table( 'images' ) ), $values ) ) );
	}

	/**
	 * Reads one page of images.
	 *
	 * @param array  $filters Clean filters.
	 * @param string $sort    Key of self::SORT.
	 * @param bool   $down    Whether to sort downwards.
	 * @param int    $limit   Rows.
	 * @param int    $offset  Rows to skip.
	 * @return object[]
	 */
	public static function page( array $filters, string $sort, bool $down, int $limit, int $offset ): array {
		global $wpdb;
		list( $where, $values ) = self::where( $filters );
		$column                 = self::SORT[ $sort ] ?? self::SORT['uses'];
		$direction              = $down ? 'DESC' : 'ASC';
		return $wpdb->get_results( $wpdb->prepare( "SELECT i.* FROM %i i WHERE $where ORDER BY i.$column $direction, i.id $direction LIMIT %d OFFSET %d", array_merge( array( Database::table( 'images' ) ), $values, array( $limit, $offset ) ) ) );
	}

	/**
	 * Reads matching images in ID order, for exports.
	 *
	 * @param array $filters Clean filters.
	 * @param int   $after   Last ID handled.
	 * @param int   $limit   Rows.
	 * @return object[]
	 */
	public static function images_after( array $filters, int $after, int $limit ): array {
		global $wpdb;
		list( $where, $values ) = self::where( $filters );
		return $wpdb->get_results( $wpdb->prepare( "SELECT i.* FROM %i i WHERE $where AND i.id > %d ORDER BY i.id LIMIT %d", array_merge( array( Database::table( 'images' ) ), $values, array( $after, $limit ) ) ) );
	}

	/**
	 * Reads one image.
	 *
	 * @param int $id Image ID.
	 * @return object|null
	 */
	public static function image( int $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Database::table( 'images' ), $id ) );
	}

	/**
	 * Counts the uses of some images by source, with one example of each.
	 *
	 * @param int[] $ids Image IDs.
	 * @return array<int, array<string, object>> Keyed by image ID and source.
	 */
	public static function uses( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$found = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT image_id, source_type, COUNT(*) AS total, MIN(id) AS example FROM %i WHERE image_id IN ($marks) GROUP BY image_id, source_type", array_merge( array( Database::table( 'occurrences' ) ), $ids ) ) ) as $row ) {
			$found[ (int) $row->image_id ][ $row->source_type ] = $row;
		}
		return $found;
	}

	/**
	 * Counts every place recorded for an image.
	 *
	 * @param int $image_id Image ID.
	 */
	public static function count_places( int $image_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE image_id = %d', Database::table( 'occurrences' ), $image_id ) );
	}

	/**
	 * Reads places in order.
	 *
	 * @param int $image_id Image ID.
	 * @param int $limit    Rows.
	 * @param int $offset   Rows to skip.
	 * @return object[]
	 */
	public static function places( int $image_id, int $limit, int $offset = 0 ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE image_id = %d ORDER BY id LIMIT %d OFFSET %d', Database::table( 'occurrences' ), $image_id, $limit, $offset ) );
	}

	/**
	 * Reads the places of several images in order, for exports.
	 *
	 * @param int[] $image_ids   Image IDs.
	 * @param int   $after_image Image of the last place handled.
	 * @param int   $after_place Last place handled.
	 * @param int   $limit       Rows.
	 * @return object[]
	 */
	public static function places_of( array $image_ids, int $after_image, int $after_place, int $limit ): array {
		global $wpdb;
		$image_ids = array_filter(
			$image_ids,
			static function ( $id ) use ( $after_image ) {
				return $id >= $after_image;
			}
		);
		if ( ! $image_ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $image_ids ), '%d' ) );
		return $wpdb->get_results( $wpdb->prepare( "SELECT o.*, p.post_title, p.post_parent FROM (SELECT id, image_id, source_type, post_type, object_type, object_id, field_key, location_data, raw_reference FROM %i WHERE image_id IN ($marks) AND (image_id > %d OR id > %d) ORDER BY image_id, id LIMIT %d) o LEFT JOIN %i p ON p.ID = o.object_id AND o.object_type IN ('post', 'attachment') ORDER BY o.image_id, o.id", array_merge( array( Database::table( 'occurrences' ) ), array_values( $image_ids ), array( $after_image, $after_place, $limit, $wpdb->posts ) ) ) );
	}

	/**
	 * Finds posts by title. Remembered, because the count and the page both need it.
	 *
	 * @param string $like Escaped pattern.
	 * @return int[]|null Null when there are too many to list.
	 */
	private static function posts_by_title( string $like ) {
		global $wpdb;
		static $known = array();
		$key          = $wpdb->posts . $like;
		if ( ! array_key_exists( $key, $known ) ) {
			$ids           = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type NOT IN ('revision', 'attachment') AND post_title LIKE %s LIMIT 2001", $wpdb->posts, $like ) );
			$known[ $key ] = count( $ids ) > 2000 ? null : array_map( 'intval', $ids );
		}
		return $known[ $key ];
	}

	/**
	 * Leaves out images found only in kinds of place that the administrator ignores.
	 *
	 * @param string $images Table alias for images.
	 * @return array{0: string, 1: array, 2: string, 3: array} SQL and values for images, then for a joined "o" table of places.
	 */
	public static function source_rule( string $images ): array {
		$sources = Ignore_Rules::sources();
		if ( ! $sources ) {
			return array( '', array(), '', array() );
		}
		$marks = implode( ',', array_fill( 0, count( $sources ), '%s' ) );
		return array( " AND EXISTS (SELECT 1 FROM %i s WHERE s.image_id = $images.id AND s.ignored = 0 AND s.source_type NOT IN ($marks))", array_merge( array( Database::table( 'occurrences' ) ), $sources ), " AND o.source_type NOT IN ($marks)", $sources );
	}

	/**
	 * Keeps the images that match the filters.
	 *
	 * @param array $filters Clean filters.
	 * @param int[] $ids     Image IDs.
	 * @return int[]
	 */
	public static function matching( array $filters, array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		list( $where, $values ) = self::where( $filters );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT i.id FROM %i i WHERE $where AND i.id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Database::table( 'images' ) ), $values, $ids ) ) ) );
	}

	/**
	 * Reads images by ID, in order.
	 *
	 * @param int[] $ids Image IDs.
	 * @return object[]
	 */
	public static function images( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id', array_merge( array( Database::table( 'images' ) ), $ids ) ) );
	}

	/**
	 * Reads places by ID.
	 *
	 * @param int[] $ids Place IDs.
	 * @return object[]
	 */
	public static function places_by_id( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id', array_merge( array( Database::table( 'occurrences' ) ), $ids ) ) );
	}

	/**
	 * Lists the items that use an image, leaving out ignored places.
	 *
	 * @param int    $image_id    Image ID.
	 * @param string $object_type post, site or file.
	 * @param int    $after       Last item handled.
	 * @param int    $limit       Most to return.
	 * @return int[]
	 */
	public static function items_using( int $image_id, string $object_type, int $after, int $limit ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT object_id FROM %i WHERE image_id = %d AND object_type = %s AND ignored = 0 AND object_id > %d ORDER BY object_id LIMIT %d', Database::table( 'occurrences' ), $image_id, $object_type, $after, $limit ) ) );
	}

	/**
	 * Reads one place of an image in one item.
	 *
	 * @param int    $image_id    Image ID.
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return object|null
	 */
	public static function place_in( int $image_id, string $object_type, int $object_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE image_id = %d AND object_type = %s AND object_id = %d ORDER BY id LIMIT 1', Database::table( 'occurrences' ), $image_id, $object_type, $object_id ) );
	}

	/**
	 * Whether the plugin can change at least one use of an image.
	 *
	 * @param int $image_id Image ID.
	 */
	public static function can_edit( int $image_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE image_id = %d AND object_type IN ('post', 'site') AND repair_support = 'auto' LIMIT 1", Database::table( 'occurrences' ), $image_id ) );
	}

	/**
	 * Whether hiding or the placeholder can have any effect, because WordPress shows the image in a place it lets plugins change.
	 *
	 * @param int $image_id Image ID.
	 */
	public static function can_hide( int $image_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE image_id = %d AND source_type NOT IN ('acf', 'custom_field', 'theme', 'file') LIMIT 1", Database::table( 'occurrences' ), $image_id ) );
	}

	/**
	 * Builds the shared filter.
	 *
	 * @param array $filters Clean filters.
	 * @return array{0: string, 1: array} SQL with placeholders, and its values.
	 */
	private static function where( array $filters ): array {
		global $wpdb;
		$uses   = Database::table( 'occurrences' );
		$where  = array( "i.resolution = 'open'", 'i.occurrence_count > 0' );
		$values = array();

		if ( in_array( $filters['problem'], self::DECISIONS, true ) ) {
			$where  = array(
				array(
					'ignored' => "(i.resolution = 'ignored' OR i.id IN (SELECT image_id FROM %i WHERE ignored = 1))",
					'fixed'   => "i.resolution = 'fixed'",
					'hidden'  => "i.display_mode <> 'normal'",
				)[ $filters['problem'] ],
			);
			$values = 'ignored' === $filters['problem'] ? array( $uses ) : array();
		} elseif ( self::EXTERNAL === $filters['problem'] || Image_Status::UNVERIFIED === $filters['problem'] ) {
			$where[]  = 'i.check_status = %s AND i.detail ' . ( self::EXTERNAL === $filters['problem'] ? '=' : '<>' ) . " 'external'";
			$values[] = Image_Status::UNVERIFIED;
		} else {
			$statuses = '' === $filters['problem'] ? Image_Status::BROKEN : array( $filters['problem'] );
			$where[]  = 'i.check_status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$values   = $statuses;
		}

		if ( ! in_array( $filters['problem'], self::DECISIONS, true ) ) {
			$rule      = self::source_rule( 'i' );
			$where[0] .= $rule[0];
			$values    = array_merge( $rule[1], $values );
		}
		if ( '' !== $filters['source'] || '' !== $filters['post_type'] ) {
			$match = 'SELECT 1 FROM %i o WHERE o.image_id = i.id';
			array_push( $values, $uses );
			if ( self::WOOCOMMERCE === $filters['source'] ) {
				$match .= " AND o.post_type IN ('product', 'product_variation')";
			} elseif ( '' !== $filters['source'] ) {
				$match   .= ' AND o.source_type = %s';
				$values[] = $filters['source'];
			}
			if ( '' !== $filters['post_type'] ) {
				$match   .= ' AND o.post_type = %s';
				$values[] = $filters['post_type'];
			}
			$where[] = "EXISTS ($match)";
		}
		if ( '' !== $filters['domain'] ) {
			$where[]  = 'i.host = %s';
			$values[] = $filters['domain'];
		}
		if ( '' !== $filters['from'] ) {
			$where[]  = 'i.first_seen >= %s';
			$values[] = get_gmt_from_date( $filters['from'] . ' 00:00:00' );
		}
		if ( '' !== $filters['to'] ) {
			$where[]  = 'i.first_seen <= %s';
			$values[] = get_gmt_from_date( $filters['to'] . ' 23:59:59' );
		}

		$search = $filters['s'];
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			if ( 'attachment' === $filters['by'] ) {
				$where[]  = 'i.attachment_id = %d AND i.attachment_id > 0';
				$values[] = absint( $search );
			} elseif ( 'post' === $filters['by'] ) {
				$where[] = "i.id IN (SELECT o.image_id FROM %i o WHERE o.object_type = 'post' AND o.object_id = %d)";
				array_push( $values, $uses, absint( $search ) );
			} elseif ( 'title' === $filters['by'] && is_array( self::posts_by_title( $like ) ) ) {
				$posts   = array_merge( self::posts_by_title( $like ), array( 0 ) );
				$where[] = "i.id IN (SELECT o.image_id FROM %i o WHERE o.object_type = 'post' AND o.object_id IN (" . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . '))';
				array_push( $values, $uses, ...$posts );
			} elseif ( 'title' === $filters['by'] ) {
				$where[] = "i.id IN (SELECT o.image_id FROM %i p JOIN %i o ON o.object_type = 'post' AND o.object_id = p.ID WHERE p.post_type NOT IN ('revision', 'attachment') AND p.post_title LIKE %s)";
				array_push( $values, $wpdb->posts, $uses, $like );
			} else {
				// Stored addresses are encoded, so a name such as "café" is matched in both forms.
				$encoded = '%' . $wpdb->esc_like( str_replace( array( '%2F', '%3A', '%3F', '%3D', '%26', '%25' ), array( '/', ':', '?', '=', '&', '%' ), rawurlencode( $search ) ) ) . '%';
				$where[] = '(i.filename LIKE %s OR i.url LIKE %s)';
				array_push( $values, $like, $encoded );
			}
		}
		return array( implode( ' AND ', $where ), $values );
	}
}
