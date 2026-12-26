<?php
/**
 * Values stored as post meta.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Must see exactly what is stored, not a cached or filtered copy.

/**
 * Reads and saves one meta value, checking the stored bytes afterwards.
 */
abstract class Meta_Field extends Field {

	/**
	 * Reads the value.
	 *
	 * @return string|null Empty when the post has no such value.
	 */
	public function read() {
		global $wpdb;
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->posts, $this->object_id ) ) ) {
			return null;
		}
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 2', $wpdb->postmeta, $this->object_id, $this->key ) );
		if ( count( $rows ) > 1 ) {
			$this->manual = 'several_copies';
		}
		return (string) ( $rows[0] ?? '' );
	}

	/**
	 * Saves the value.
	 *
	 * @param string $before Value now stored.
	 * @param string $value  New value.
	 */
	public function write( string $before, string $value ): string {
		if ( $this->read() !== $before ) {
			return 'changed_since_preview';
		}
		if ( '' !== $this->manual ) {
			return $this->manual;
		}
		$new = is_serialized( $before ) || is_serialized( $value ) ? self::unpack( $value ) : $value;
		if ( null === $new ) {
			return 'manual_field';
		}
		$this->store( $new );
		$reason = '';
		if ( $this->read() !== $value ) {
			$this->put_back( $before );
			$reason = 'not_saved_exactly';
		}
		self::clear_caches( $this->object_id );
		$this->after_write();
		return $reason;
	}

	/**
	 * Saves the unpacked value through WordPress.
	 *
	 * @param mixed $value Value.
	 */
	protected function store( $value ): void {
		update_metadata( 'post', $this->object_id, $this->key, wp_slash( $value ) );
	}

	/**
	 * Clears copies kept by the plugin that owns the value.
	 */
	protected function after_write(): void {}

	/**
	 * Writes the old bytes back without any filters.
	 *
	 * @param string $before Old value.
	 */
	private function put_back( string $before ): void {
		global $wpdb;
		$row = array(
			'post_id'  => $this->object_id,
			'meta_key' => $this->key,
		);
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $this->object_id, $this->key ) ) ) {
			$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $before ), $row );
		} elseif ( '' !== $before ) {
			$wpdb->insert( $wpdb->postmeta, $row + array( 'meta_value' => $before ) );
		}
		wp_cache_delete( $this->object_id, 'post_meta' );
	}

	/**
	 * Clears copies of a post kept by WordPress and WooCommerce.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function clear_caches( int $post_id ): void {
		clean_post_cache( $post_id );
		if ( function_exists( 'wc_delete_product_transients' ) && in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			wc_delete_product_transients( $post_id );
			$parent = wp_get_post_parent_id( $post_id );
			if ( $parent ) {
				wc_delete_product_transients( $parent );
			}
		}
	}
}
