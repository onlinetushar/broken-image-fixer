<?php
/**
 * Hide and placeholder choices on the public site.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;
use ContentOcean\BrokenImageFixer\Validators\Local_Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Applies choices while a page is shown. Stored content is never edited.
 *
 * Without any choices this adds one small check of an option WordPress has already loaded.
 */
final class Display {

	const FLAG = 'cobif_display_on';
	const MAP  = 'cobif_display_map';

	/**
	 * Most images that can be hidden, which keeps the list small on every page view.
	 */
	const LIMIT = 5000;

	/**
	 * Choices by short image hash, or "a" and an attachment ID.
	 *
	 * @var array<string, string>|null
	 */
	private static $map = null;

	/**
	 * Address resolver.
	 *
	 * @var Url_Resolver|null
	 */
	private static $resolver = null;

	/**
	 * Whether WordPress is building a featured image now.
	 *
	 * @var bool
	 */
	private static $is_featured = false;

	/**
	 * Registers filters, only when at least one image has a choice.
	 */
	public static function register(): void {
		// Reads the options WordPress has loaded already. Asking for a missing option would cost a query on every page.
		if ( is_admin() || empty( wp_load_alloptions()[ self::FLAG ] ) ) {
			return;
		}
		// Late, so that responsive sizes have been added and page builders have finished.
		foreach ( array( 'the_content', 'widget_text_content', 'widget_block_content' ) as $filter ) {
			add_filter( $filter, array( self::class, 'filter' ), 100000 );
		}
		add_filter( 'post_thumbnail_html', array( self::class, 'filter_featured' ), 100000, 5 );
		add_filter( 'wp_get_attachment_image', array( self::class, 'filter_attachment' ), 100000, 2 );
		add_action( 'begin_fetch_post_thumbnail_html', array( self::class, 'begin_featured' ) );
		add_action( 'end_fetch_post_thumbnail_html', array( self::class, 'end_featured' ) );
	}

	/**
	 * Notes that a featured image is being built.
	 */
	public static function begin_featured(): void {
		self::$is_featured = true;
	}

	/**
	 * Notes that a featured image has been built.
	 */
	public static function end_featured(): void {
		self::$is_featured = false;
	}

	/**
	 * Counts images with a choice.
	 */
	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE display_mode <> 'normal'", Database::table( 'images' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/**
	 * Saves the current choices in a compact form.
	 */
	public static function rebuild(): void {
		global $wpdb;
		$map = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ref_hash, attachment_id, check_status, url, display_mode FROM %i WHERE display_mode <> 'normal' LIMIT %d", Database::table( 'images' ), self::LIMIT ) ) as $row ) {
			$mode                                   = 'placeholder' === $row->display_mode ? 'p' : 'h';
			$map[ substr( $row->ref_hash, 0, 16 ) ] = $mode;
			if ( $row->attachment_id && Image_Status::MISSING_ORIGINAL === $row->check_status ) {
				$map[ 'a' . (int) $row->attachment_id ] = $mode;
			}
		}
		if ( $map ) {
			update_option( self::MAP, $map, false );
			update_option( self::FLAG, 1, true );
		} elseif ( get_option( self::FLAG ) ) {
			delete_option( self::FLAG );
			delete_option( self::MAP );
		}
		self::$map = null;
	}

	/**
	 * Applies choices to content.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function filter( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
			return $html;
		}
		return self::apply( $html, 0, 'placeholder_id' );
	}

	/**
	 * Applies choices to a featured image.
	 *
	 * @param string       $html          HTML, empty when the attachment was deleted.
	 * @param int          $post_id       Post ID.
	 * @param int          $attachment_id Attachment ID.
	 * @param string|int[] $size          Requested size.
	 * @param string|array $attr          Attributes.
	 * @return string
	 */
	public static function filter_featured( $html, $post_id, $attachment_id, $size, $attr ) {
		if ( ! is_string( $html ) ) {
			return $html;
		}
		$setting = in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ? 'placeholder_product_id' : 'placeholder_featured_id';
		if ( '' === $html ) {
			$mode        = self::map()[ substr( hash( 'sha256', 'attachment:' . (int) $attachment_id ), 0, 16 ) ] ?? '';
			$placeholder = 'p' === $mode ? self::placeholder( $setting ) : 0;
			return $placeholder ? wp_get_attachment_image( $placeholder, $size, false, $attr ) : $html;
		}
		return self::apply( $html, (int) $attachment_id, $setting );
	}

	/**
	 * Applies choices to other Media Library images, such as those in a theme.
	 *
	 * @param string $html          HTML.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public static function filter_attachment( $html, $attachment_id ) {
		// Featured images have their own placeholder and are handled a moment later.
		return is_string( $html ) && '' !== $html && ! self::$is_featured ? self::apply( $html, (int) $attachment_id, 'placeholder_id' ) : $html;
	}

	/**
	 * Changes matching images.
	 *
	 * @param string $html          HTML.
	 * @param int    $attachment_id Attachment shown, when known.
	 * @param string $setting       Placeholder setting.
	 */
	private static function apply( string $html, int $attachment_id, string $setting ): string {
		$map = self::map();
		if ( ! $map ) {
			return $html;
		}
		$tags   = new \WP_HTML_Tag_Processor( $html );
		$figure = false;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$name = $tags->get_tag();
			if ( 'FIGURE' === $name || 'DIV' === $name ) {
				$class = $tags->is_tag_closer() ? '' : (string) $tags->get_attribute( 'class' );
				if ( preg_match( '/(?:^|\s)(?:wp-block-image|wp-caption)(?:\s|$)/', $class ) ) {
					$figure = $tags->set_bookmark( 'figure' );
				} elseif ( 'FIGURE' === $name || $tags->is_tag_closer() ) {
					$figure = false;
				}
				continue;
			}
			if ( $tags->is_tag_closer() || ( 'IMG' !== $name && 'SOURCE' !== $name ) ) {
				continue;
			}
			self::drop_candidates( $tags );
			$mode = 'IMG' === $name ? self::mode( $tags, $attachment_id ) : '';
			if ( '' === $mode ) {
				continue;
			}
			foreach ( array_merge( Html_Extractor::ADDRESS_ATTRIBUTES, Html_Extractor::SRCSET_ATTRIBUTES, array( 'sizes', 'data-sizes' ) ) as $attribute ) {
				$tags->remove_attribute( $attribute );
			}
			$placeholder = 'p' === $mode ? self::placeholder( $setting ) : 0;
			$src         = $placeholder ? wp_get_attachment_image_src( $placeholder, 'large' ) : false;
			if ( $src ) {
				$tags->set_attribute( 'src', $src[0] );
				continue;
			}
			// Without an address nothing is requested. The caption goes too, as it would describe nothing.
			self::hide( $tags );
			if ( $figure && $tags->set_bookmark( 'image' ) && $tags->seek( 'figure' ) ) {
				self::hide( $tags );
				$tags->seek( 'image' );
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Finds the choice for an image tag. A file that has come back is shown normally.
	 *
	 * @param \WP_HTML_Tag_Processor $tags          Reader at the tag.
	 * @param int                    $attachment_id Attachment shown, when known.
	 * @return string h, p or empty.
	 */
	private static function mode( \WP_HTML_Tag_Processor $tags, int $attachment_id ): string {
		foreach ( Html_Extractor::ADDRESS_ATTRIBUTES as $attribute ) {
			$url   = $tags->get_attribute( $attribute );
			$image = is_string( $url ) ? self::resolver()->resolve( $url ) : null;
			if ( ! $image ) {
				continue;
			}
			$mode = self::map()[ substr( $image['hash'], 0, 16 ) ] ?? ( $attachment_id ? self::map()[ 'a' . $attachment_id ] ?? '' : '' );
			if ( '' !== $mode && ( '' === $image['path'] || ! self::works( $image['path'] ) ) ) {
				return $mode;
			}
		}
		return '';
	}

	/**
	 * Takes chosen images out of responsive lists, so the browser uses another size.
	 *
	 * @param \WP_HTML_Tag_Processor $tags Reader at the tag.
	 */
	private static function drop_candidates( \WP_HTML_Tag_Processor $tags ): void {
		foreach ( Html_Extractor::SRCSET_ATTRIBUTES as $attribute ) {
			$value = $tags->get_attribute( $attribute );
			if ( ! is_string( $value ) ) {
				continue;
			}
			$entries = Html_Extractor::srcset_entries( $value );
			$left    = array();
			foreach ( $entries as $entry ) {
				$image = self::resolver()->resolve( $entry[0] );
				if ( ! $image || ! isset( self::map()[ substr( $image['hash'], 0, 16 ) ] ) || ( '' !== $image['path'] && self::works( $image['path'] ) ) ) {
					$left[] = trim( $entry[0] . ' ' . $entry[1] );
				}
			}
			if ( ! $left ) {
				$tags->remove_attribute( $attribute );
			} elseif ( count( $left ) < count( $entries ) ) {
				$tags->set_attribute( $attribute, implode( ', ', $left ) );
			}
		}
	}

	/**
	 * Hides the current tag.
	 *
	 * @param \WP_HTML_Tag_Processor $tags Reader at the tag.
	 */
	private static function hide( \WP_HTML_Tag_Processor $tags ): void {
		$style = $tags->get_attribute( 'style' );
		$tags->set_attribute( 'style', ( is_string( $style ) && '' !== trim( $style ) ? rtrim( trim( $style ), ';' ) . ';' : '' ) . 'display:none!important' );
		$tags->set_attribute( 'hidden', true );
	}

	/**
	 * Placeholder to use, or 0 when none works. A missing placeholder is never shown.
	 *
	 * @param string $setting Setting name.
	 */
	private static function placeholder( string $setting ): int {
		static $known = array();
		if ( ! isset( $known[ $setting ] ) ) {
			$known[ $setting ] = 0;
			foreach ( array( $setting, 'placeholder_id' ) as $key ) {
				$id   = (int) Settings::get( $key );
				$file = $id ? get_attached_file( $id ) : '';
				if ( ! $known[ $setting ] && $file && ( self::resolver()->uploads_are_remote() || self::works( $file ) ) ) {
					$known[ $setting ] = $id;
				}
			}
		}
		return $known[ $setting ];
	}

	/**
	 * Whether a file exists and is an image.
	 *
	 * @param string $path Full path.
	 */
	private static function works( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- Reads only the first bytes of a local file.
		return is_file( $path ) && is_readable( $path ) && Local_Validator::looks_like_image( (string) file_get_contents( $path, false, null, 0, 1024 ) );
	}

	/**
	 * Saved choices.
	 *
	 * @return array<string, string>
	 */
	private static function map(): array {
		if ( null === self::$map ) {
			self::$map = (array) get_option( self::MAP, array() );
		}
		return self::$map;
	}

	/**
	 * Address resolver, made only when needed.
	 */
	private static function resolver(): Url_Resolver {
		if ( ! self::$resolver ) {
			self::$resolver = new Url_Resolver();
		}
		return self::$resolver;
	}
}
