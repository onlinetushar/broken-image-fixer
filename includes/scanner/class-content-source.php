<?php
/**
 * Posts, pages and other content types.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repositories\Results;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads small groups directly, so large scans do not fill the object cache.
// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Joined parts hold only placeholders.

/**
 * Reads content and featured images in ID order.
 */
final class Content_Source {

	/**
	 * Counts items to read.
	 *
	 * @param array $config Scan configuration.
	 */
	public static function count( array $config ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . self::where( $config ), array_merge( array( $wpdb->posts ), $config['post_types'], $config['statuses'] ) ) );
	}

	/**
	 * Finds the next IDs.
	 *
	 * @param array $config Scan configuration.
	 * @param int   $after  Last ID handled.
	 * @param int   $limit  Most IDs to return.
	 * @return int[]
	 */
	public static function next_ids( array $config, int $after, int $limit ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE ' . self::where( $config ) . ' AND ID > %d ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts ), $config['post_types'], $config['statuses'], array( $after, $limit ) ) ) ) );
	}

	/**
	 * Reads and records a group of items.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param array    $config   Scan configuration.
	 * @param int      $scan_id  Scan ID.
	 * @param int[]    $ids      Post IDs.
	 * @return array{found: int, checked: int, broken: int}
	 * @throws Scan_Error When the database fails.
	 */
	public static function scan( Recorder $recorder, array $config, int $scan_id, array $ids ): array {
		global $wpdb;
		$marks   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sources = array_values( array_intersect( array( 'content', 'featured' ), $config['sources'] ) );
		if ( in_array( 'content', $sources, true ) ) {
			$sources[] = 'css'; // Read together with content, but listed separately.
		}
		$found  = array();
		$wanted = array();

		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_content FROM %i WHERE ID IN ($marks)", array_merge( array( $wpdb->posts ), $ids ) ) );
		if ( '' !== $wpdb->last_error ) {
			throw new Scan_Error( 'database' );
		}
		$types = array();
		foreach ( $posts as $post ) {
			$id           = (int) $post->ID;
			$types[ $id ] = $post->post_type;
			if ( ! in_array( 'content', $sources, true ) ) {
				continue;
			}
			$references = Html_Extractor::extract( $post->post_content );
			$hash       = $references ? hash( 'sha256', $post->post_content ) : '';
			foreach ( $references as $reference ) {
				$wanted[] = $reference['attachment'];
				$found[]  = $reference + array(
					'post'   => $id,
					'source' => 'style' === ( $reference['location']['attr'] ?? '' ) ? 'css' : 'content',
					'hash'   => $hash,
				);
			}
		}
		unset( $posts );

		if ( in_array( 'featured', $sources, true ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM %i WHERE meta_key = '_thumbnail_id' AND post_id IN ($marks)", array_merge( array( $wpdb->postmeta ), $ids ) ) );
			foreach ( $rows as $row ) {
				$attachment = (int) $row->meta_value;
				if ( $attachment > 0 && isset( $types[ (int) $row->post_id ] ) ) {
					$wanted[] = $attachment;
					$found[]  = array(
						'url'        => '',
						'attachment' => $attachment,
						'location'   => array( 'meta' => '_thumbnail_id' ),
						'post'       => (int) $row->post_id,
						'source'     => 'featured',
						'hash'       => '',
					);
				}
			}
		}

		$attachments = Attachments::load( $wanted );
		if ( '' !== $wpdb->last_error ) {
			throw new Scan_Error( 'database' );
		}
		$references = array();
		$bases      = array();
		$library    = array();
		foreach ( $found as $item ) {
			$attachment = $attachments[ $item['attachment'] ] ?? null;
			if ( '' !== $item['url'] ) {
				$base = '';
				if ( ! preg_match( '#^\s*(?:[a-z][a-z0-9+.\-]*:|/|\#)#i', $item['url'] ) ) {
					// Rare. The browser starts from the page's own address, so that address is needed.
					$bases[ $item['post'] ] = $bases[ $item['post'] ] ?? (string) get_permalink( $item['post'] );
					$base                   = $bases[ $item['post'] ];
				}
				$image = $recorder->resolver->resolve( $item['url'], $base );
			} else {
				$image = $attachment ? $recorder->attachment_image( $attachment ) : $recorder->resolver->from_attachment_id( $item['attachment'] );
			}
			if ( ! $image ) {
				continue;
			}
			if ( 'featured' === $item['source'] && $attachment ) {
				$library[ $attachment['id'] ] = $attachment;
			}
			$references[] = array(
				'image'      => $image,
				'attachment' => $attachment,
				'deleted'    => $item['attachment'] > 0 && ! $attachment,
				'use'        => array(
					'source'       => $item['source'],
					'object_type'  => 'post',
					'object_id'    => $item['post'],
					'post_type'    => $types[ $item['post'] ],
					'field'        => 'featured' === $item['source'] ? '_thumbnail_id' : 'post_content',
					'location'     => $item['location'],
					'raw'          => '' !== $item['url'] ? $item['url'] : (string) $item['attachment'],
					'content_hash' => $item['hash'],
					'repair'       => 'auto',
				),
			);
		}
		// Themes show generated sizes of featured images, so those files are checked too.
		foreach ( $library as $attachment ) {
			array_push( $references, ...$recorder->attachment_references( $attachment ) );
		}

		$counts = $recorder->record( $scan_id, $references );
		Results::remove_unseen( 'post', $ids, $sources, $scan_id );
		if ( $library ) {
			Results::remove_unseen( 'attachment', array_keys( $library ), array( 'media' ), $scan_id );
		}
		return $counts;
	}

	/**
	 * Filter shared by counting and reading.
	 *
	 * @param array $config Scan configuration.
	 */
	private static function where( array $config ): string {
		return 'post_type IN (' . implode( ',', array_fill( 0, count( $config['post_types'] ), '%s' ) ) . ') AND post_status IN (' . implode( ',', array_fill( 0, count( $config['statuses'] ), '%s' ) ) . ')';
	}
}
