<?php
/**
 * Names and links for the things that use images.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Integrations\Elementor_Field;
use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Integrations\Theme_Field;
use ContentOcean\BrokenImageFixer\Integrations\Widget_Field;

defined( 'ABSPATH' ) || exit;

/**
 * Describes a post, widget, theme setting or file in words, with the best place to edit it.
 */
final class Items {

	/**
	 * Describes one item.
	 *
	 * @param string $object_type post, attachment, site or file.
	 * @param int    $id          Object ID.
	 * @param string $field       Field name.
	 * @param array  $location    Where the image is inside the field.
	 * @return array{title: string, type: string, status: string, edit: string, view: string, detail: string}|null Null when it no longer exists.
	 */
	public static function describe( string $object_type, int $id, string $field, array $location = array() ) {
		if ( 'site' === $object_type ) {
			return Theme_Field::ID === $id ? self::theme( $field ) : self::widget( $field );
		}
		if ( 'file' === $object_type ) {
			/* translators: %s: line number. */
			return self::item( $field, __( 'File', 'broken-image-fixer' ), empty( $location['line'] ) ? '' : sprintf( __( 'line %s', 'broken-image-fixer' ), number_format_i18n( $location['line'] ) ) );
		}
		$post = $id && in_array( $object_type, array( 'post', 'attachment' ), true ) ? get_post( $id ) : null;
		return $post ? self::post( $post, $field, $location ) : null;
	}

	/**
	 * Describes a post.
	 *
	 * @param \WP_Post $post     Post.
	 * @param string   $field    Field name.
	 * @param array    $location Location.
	 */
	private static function post( \WP_Post $post, string $field, array $location ): array {
		$type   = get_post_type_object( $post->post_type );
		$status = get_post_status_object( $post->post_status );
		$title  = html_entity_decode( trim( wp_strip_all_tags( $post->post_title ) ), ENT_QUOTES, 'UTF-8' );
		$item   = self::item( '' !== $title ? $title : __( '(no title)', 'broken-image-fixer' ), $type ? $type->labels->singular_name : $post->post_type, '' );
		if ( in_array( $post->post_type, Fields::STYLE_TYPES, true ) ) {
			$is_css         = 'custom_css' === $post->post_type;
			$item['title']  = $is_css ? __( 'Additional CSS', 'broken-image-fixer' ) : __( 'Site Editor styles', 'broken-image-fixer' );
			$item['edit']   = self::theme_link( $is_css ? 'autofocus[section]=custom_css' : '' );
			$item['detail'] = '';
			return $item;
		}
		$parent = 'product_variation' === $post->post_type ? $post->post_parent : 0; // Edited on the product's own screen.
		$link   = (string) get_edit_post_link( $parent ? $parent : $post, 'raw' );
		if ( in_array( $field, array( Elementor_Field::DATA, Elementor_Field::SETTINGS ), true ) && defined( 'ELEMENTOR_VERSION' ) && $link ) {
			$link = add_query_arg(
				array(
					'post'   => $post->ID,
					'action' => 'elementor',
				),
				admin_url( 'post.php' )
			);
		}
		$item['edit'] = $link;
		if ( 'attachment' === $post->post_type ) {
			$item['detail'] = (string) ( $location['size'] ?? '' );
			return $item;
		}
		$item['status'] = $status ? $status->label : '';
		$item['view']   = is_post_publicly_viewable( $post ) ? (string) get_permalink( $post ) : '';
		if ( ! in_array( $field, array( 'post_content', '_thumbnail_id', '_product_image_gallery', Elementor_Field::DATA, Elementor_Field::SETTINGS ), true ) ) {
			$item['detail'] = 'post_excerpt' === $field ? __( 'short description', 'broken-image-fixer' ) : $field;
		}
		return $item;
	}

	/**
	 * Describes a theme setting.
	 *
	 * @param string $field Field name.
	 */
	private static function theme( string $field ): array {
		$names = array(
			'logo'       => array( __( 'Site logo', 'broken-image-fixer' ), 'autofocus[control]=custom_logo' ),
			'header'     => array( __( 'Header image', 'broken-image-fixer' ), 'autofocus[section]=header_image' ),
			'background' => array( __( 'Background image', 'broken-image-fixer' ), 'autofocus[section]=background_image' ),
			'icon'       => array( __( 'Site icon', 'broken-image-fixer' ), '' ),
		);
		if ( isset( $names[ $field ] ) ) {
			$item = self::item( $names[ $field ][0], __( 'Theme setting', 'broken-image-fixer' ), '' );
			if ( current_user_can( 'edit_theme_options' ) ) {
				$item['edit'] = 'icon' === $field ? admin_url( 'options-general.php' ) : self::theme_link( $names[ $field ][1] );
			}
			return $item;
		}
		$item         = self::item( (string) preg_replace( '/^mod:/', '', $field ), __( 'Theme setting', 'broken-image-fixer' ), '' );
		$item['edit'] = self::theme_link( '' );
		return $item;
	}

	/**
	 * Describes a widget.
	 *
	 * @param string $field Field name.
	 */
	private static function widget( string $field ): array {
		global $wp_registered_widgets;
		$id   = substr( $field, 7 );
		$item = self::item( (string) ( $wp_registered_widgets[ $id ]['name'] ?? $id ), __( 'Widget', 'broken-image-fixer' ), Widget_Field::sidebar_of( $field ) );
		if ( current_user_can( 'edit_theme_options' ) ) {
			$item['edit'] = admin_url( 'widgets.php' );
		}
		return $item;
	}

	/**
	 * Link to the screen that changes the theme's look.
	 *
	 * @param string $focus Part of the Customizer to open.
	 */
	private static function theme_link( string $focus ): string {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return '';
		}
		$focus = str_replace( array( '[', ']' ), array( '%5B', '%5D' ), $focus );
		if ( wp_is_block_theme() && 'autofocus%5Bsection%5D=custom_css' !== $focus ) {
			return admin_url( 'site-editor.php' );
		}
		return admin_url( 'customize.php' . ( '' === $focus ? '' : '?' . $focus ) );
	}

	/**
	 * Builds a description.
	 *
	 * @param string $title  Title.
	 * @param string $type   Kind of item.
	 * @param string $detail Where inside the item.
	 */
	private static function item( string $title, string $type, string $detail ): array {
		return array(
			'title'  => $title,
			'type'   => $type,
			'status' => '',
			'edit'   => '',
			'view'   => '',
			'detail' => $detail,
		);
	}
}
