<?php
/**
 * Safe post saving.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Must compare what is really stored, not a cached copy.

/**
 * Saves changed content and proves that nothing else changed.
 */
final class Post_Writer {

	/**
	 * Reads a post straight from the database.
	 *
	 * @param int $id Post ID.
	 * @return array|null
	 */
	public static function read( int $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d', $wpdb->posts, $id ), ARRAY_A );
	}

	/**
	 * Explains why the current user may not change a post now.
	 *
	 * @param int $id Post ID.
	 * @return string Reason code, or empty when it is fine.
	 */
	public static function blocked( int $id ): string {
		if ( ! get_post( $id ) || 'trash' === get_post_status( $id ) ) {
			return 'missing_item';
		}
		// WordPress has its own permission for Additional CSS and never answers "yes" to edit_post for it.
		if ( ! ( 'custom_css' === get_post_type( $id ) ? current_user_can( 'edit_css' ) : current_user_can( 'edit_post', $id ) ) ) {
			return 'no_permission';
		}
		require_once ABSPATH . 'wp-admin/includes/post.php';
		return wp_check_post_lock( $id ) ? 'being_edited' : '';
	}

	/**
	 * Whether WordPress would store this content unchanged for the current user.
	 *
	 * @param int    $id      Post ID.
	 * @param string $content Content.
	 * @param string $column  post_content or post_excerpt.
	 */
	public static function survives( int $id, string $content, string $column = 'post_content' ): bool {
		return wp_unslash( sanitize_post_field( $column, wp_slash( $content ), $id, 'db' ) ) === $content;
	}

	/**
	 * Saves new content through WordPress, keeping every other column, including the modified date.
	 *
	 * @param array  $before Row from read().
	 * @param string $content New content.
	 * @param string $column  post_content or post_excerpt.
	 * @return string Reason code, or empty when saved and verified.
	 */
	public static function save( array $before, string $content, string $column = 'post_content' ): string {
		$id = (int) $before['ID'];
		if ( ! self::survives( $id, $content, $column ) ) {
			return 'would_change_more';
		}
		$guard = static function ( $data, $postarr ) use ( $before, $id, $column ) {
			if ( (int) ( $postarr['ID'] ?? 0 ) !== $id ) {
				return $data;
			}
			$now = self::read( $id );
			if ( ! $now || $now[ $column ] !== $before[ $column ] ) {
				throw new Repair_Conflict( 'changed_since_preview' );
			}
			foreach ( array_keys( $data ) as $name ) {
				if ( $name !== $column && isset( $before[ $name ] ) ) {
					$data[ $name ] = wp_slash( $before[ $name ] );
				}
			}
			return $data;
		};
		// Updating an old post would otherwise send pingbacks to every site it links to.
		$pings = has_action( 'publish_post', '_publish_post_hook' );
		if ( false !== $pings ) {
			remove_action( 'publish_post', '_publish_post_hook', $pings );
		}
		clean_post_cache( $id );
		add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
		try {
			$saved = wp_update_post(
				array(
					'ID'            => $id,
					$column         => wp_slash( $content ),
					// WordPress would otherwise reset a template that the current theme does not have.
					'page_template' => '',
				),
				true
			);
		} catch ( Repair_Conflict $conflict ) {
			return $conflict->getMessage();
		} finally {
			remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
			if ( false !== $pings ) {
				add_action( 'publish_post', '_publish_post_hook', $pings, 1 );
			}
		}

		$after = self::read( $id );
		if ( ! is_wp_error( $saved ) && $saved && $after ) {
			$expected            = $before;
			$expected[ $column ] = $content;
			if ( $after === $expected ) {
				return '';
			}
		}
		if ( $after && $after !== $before ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, $before, array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		return 'not_saved_exactly';
	}
}
