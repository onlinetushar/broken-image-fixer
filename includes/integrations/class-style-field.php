<?php
/**
 * Additional CSS and Site Editor styles.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

use ContentOcean\BrokenImageFixer\Extractors\Css_Extractor;
use ContentOcean\BrokenImageFixer\Repairs\Post_Writer;

defined( 'ABSPATH' ) || exit;

/**
 * CSS that WordPress keeps as a post: plain for classic themes, inside JSON for block themes.
 */
final class Style_Field extends Field {

	/**
	 * Whether the CSS is stored inside JSON.
	 *
	 * @var bool
	 */
	private $is_json;

	/**
	 * Sets up a field.
	 *
	 * @param int  $object_id Post ID.
	 * @param bool $is_json   Whether these are Site Editor styles.
	 */
	public function __construct( int $object_id, bool $is_json ) {
		parent::__construct( $object_id, 'post_content' );
		$this->source  = 'theme';
		$this->is_json = $is_json;
	}

	/**
	 * Finds the style posts of the current theme.
	 *
	 * @return self[]
	 */
	public static function current(): array {
		$found = array();
		$css   = wp_get_custom_css_post();
		if ( $css ) {
			$found[] = new self( $css->ID, false );
		}
		// Reads only. WordPress's own helper would create the post when it is missing.
		$styles = get_posts(
			array(
				'post_type'   => 'wp_global_styles',
				'post_status' => 'publish',
				'numberposts' => 1,
				'tax_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- One row, once per scan.
					array(
						'taxonomy' => 'wp_theme',
						'field'    => 'name',
						'terms'    => get_stylesheet(),
					),
				),
			)
		);
		if ( $styles ) {
			$found[] = new self( $styles[0]->ID, true );
		}
		return $found;
	}

	/**
	 * Reads the CSS or JSON.
	 *
	 * @return string|null
	 */
	public function read() {
		return Post_Writer::read( $this->object_id )['post_content'] ?? null;
	}

	/**
	 * Lists images.
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		if ( ! $this->is_json ) {
			return self::in_css( $raw, array() );
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? self::in_styles( $data, array() ) : array();
	}

	/**
	 * Works out changes.
	 *
	 * @param string                                                  $raw       Stored value.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		if ( ! $this->is_json ) {
			if ( ! $new_image ) {
				return self::by_hand( $hits, 'manual_css' );
			}
			$tokens = Css_Extractor::images( $raw );
			$edits  = array();
			foreach ( $hits as $hit ) {
				$token   = $tokens[ $hit['location']['css'] ];
				$old     = substr( $raw, $token['start'], $token['length'] );
				$edits[] = array(
					'start'   => $token['start'],
					'old'     => $old,
					'new'     => Css_Extractor::replace( $old, array( $new_image->sizes['full']['url'] ) ),
					'images'  => array( $hit['image'] ),
					'message' => '',
				);
			}
			return $edits;
		}
		$data    = (array) json_decode( $raw, true );
		$changes = array();
		$css     = array();
		foreach ( $hits as $hit ) {
			$path   = $hit['location']['p'];
			$change = array(
				'images' => array( $hit['image'] ),
				'show'   => array( self::name( $hit ), $new_image ? $new_image->sizes['full']['url'] : '' ),
			);
			if ( isset( $hit['location']['css'] ) ) {
				if ( $new_image ) {
					$css[ Json_Tokens::key( $path ) ][] = $hit;
					continue;
				}
				$change['message'] = 'manual_css';
			} elseif ( $new_image ) {
				$change['set'] = array( array( array_merge( $path, array( 'url' ) ), $new_image->sizes['full']['url'] ) );
				if ( null !== Structured::get( $data, array_merge( $path, array( 'id' ) ) ) ) {
					$change['set'][] = array( array_merge( $path, array( 'id' ) ), $new_image->id );
				}
			} else {
				$change['drop'] = array( $path );
			}
			$changes[] = $change;
		}
		foreach ( $css as $list ) {
			$path      = $list[0]['location']['p'];
			$text      = (string) Structured::get( $data, $path );
			$swap      = array_fill_keys( array_column( array_column( $list, 'location' ), 'css' ), $new_image->sizes['full']['url'] );
			$changes[] = array(
				'set'    => array( array( $path, Css_Extractor::replace( $text, $swap ) ) ),
				'images' => self::images( $list ),
				'show'   => array( implode( "\n", array_map( array( self::class, 'name' ), $list ) ), $new_image->sizes['full']['url'] ),
			);
		}
		return Structured::json_edits( $raw, $data, $changes );
	}

	/**
	 * Saves the CSS or JSON.
	 *
	 * @param string $before Value now stored.
	 * @param string $value  New value.
	 */
	public function write( string $before, string $value ): string {
		$row = Post_Writer::read( $this->object_id );
		if ( ! $row || $row['post_content'] !== $before ) {
			return 'changed_since_preview';
		}
		$reason = Post_Writer::save( $row, $value );
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		}
		return $reason;
	}

	/**
	 * Lists images in Site Editor styles.
	 *
	 * @param array $data Styles.
	 * @param array $path Path so far.
	 * @return array[]
	 */
	private static function in_styles( array $data, array $path ): array {
		$found = array();
		foreach ( $data as $key => $value ) {
			$here = array_merge( $path, array( $key ) );
			if ( 'css' === $key && is_string( $value ) ) {
				$found = array_merge( $found, self::in_css( $value, $here ) );
			} elseif ( 'backgroundImage' === $key && is_array( $value ) && ! empty( $value['url'] ) && is_string( $value['url'] ) ) {
				$found[] = array(
					'url'        => $value['url'],
					'attachment' => (int) ( $value['id'] ?? 0 ),
					'location'   => array( 'p' => $here ),
					'base'       => home_url( '/' ),
				);
			} elseif ( is_array( $value ) ) {
				$found = array_merge( $found, self::in_styles( $value, $here ) );
			}
		}
		return $found;
	}

	/**
	 * Lists images in CSS.
	 *
	 * @param string $css  CSS.
	 * @param array  $path Where it is stored, for JSON.
	 * @return array[]
	 */
	private static function in_css( string $css, array $path ): array {
		$found = array();
		foreach ( Css_Extractor::images( $css ) as $i => $token ) {
			$found[] = array(
				'url'        => $token['url'],
				'attachment' => 0,
				'location'   => $path ? array(
					'p'   => $path,
					'css' => $i,
				) : array( 'css' => $i ),
				'base'       => home_url( '/' ),
			);
		}
		return $found;
	}
}
