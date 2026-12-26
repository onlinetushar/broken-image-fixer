<?php
/**
 * Theme settings.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Must see exactly what is stored. Filters can show another logo.

/**
 * Logo, header image and background image of the current theme. Other settings are listed for manual repair.
 *
 * Settings that belong together, such as the two copies of the logo, are changed as one value.
 */
final class Theme_Field extends Field {

	const ID = 1;

	/**
	 * Settings that may be changed, and the stored parts of each.
	 */
	const KNOWN = array(
		'logo'       => array( 'mod:custom_logo', 'option:site_logo' ),
		'header'     => array( 'mod:header_image', 'mod:header_image_data' ),
		'background' => array( 'mod:background_image', 'mod:background_image_thumb' ),
	);

	/**
	 * Settings that never hold an image of their own.
	 */
	const SKIPPED = array( 'custom_logo', 'header_image', 'header_image_data', 'background_image', 'background_image_thumb', 'nav_menu_locations', 'sidebars_widgets', 'custom_css_post_id' );

	/**
	 * Stored parts.
	 *
	 * @var string[]
	 */
	private $parts;

	/**
	 * Sets up a field.
	 *
	 * @param string $key Name of a known setting, "icon", or "mod:" and a theme setting.
	 */
	public function __construct( string $key ) {
		parent::__construct( self::ID, $key );
		$this->object_type = 'site';
		$this->source      = 'theme';
		$this->parts       = self::KNOWN[ $key ] ?? array( 'icon' === $key ? 'option:site_icon' : $key );
		if ( ! isset( self::KNOWN[ $key ] ) ) {
			$this->manual = 'manual_theme';
		}
	}

	/**
	 * Finds all settings of the current theme that may hold images.
	 *
	 * @return self[]
	 */
	public static function current(): array {
		$found = array( new self( 'logo' ), new self( 'header' ), new self( 'background' ), new self( 'icon' ) );
		foreach ( array_keys( self::mods() ) as $name ) {
			if ( is_string( $name ) && ! in_array( $name, self::SKIPPED, true ) ) {
				$found[] = new self( 'mod:' . $name );
			}
		}
		return $found;
	}

	/**
	 * Reads the parts that are stored.
	 *
	 * @return string
	 */
	public function read() {
		$mods  = self::mods();
		$value = array();
		foreach ( $this->parts as $part ) {
			list( $kind, $name ) = explode( ':', $part, 2 );
			if ( 'option' === $kind ) {
				$stored = self::option( $name );
				if ( null !== $stored ) {
					$value[ $part ] = $stored;
				}
			} elseif ( array_key_exists( $name, $mods ) ) {
				$value[ $part ] = $mods[ $name ];
			}
		}
		return self::pack( $value );
	}

	/**
	 * Lists images.
	 *
	 * @param string $raw Stored parts.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		$value = self::unpack( $raw );
		$value = is_array( $value ) ? $value : array();
		if ( 'logo' === $this->key || 'icon' === $this->key ) {
			$found = array();
			foreach ( $value as $part => $id ) {
				// The block editor's copy wins when both exist, so an older second copy is not listed twice.
				if ( is_numeric( $id ) && $id > 0 && ( 'mod:custom_logo' !== $part || empty( $value['option:site_logo'] ) ) ) {
					$found[] = array(
						'url'        => '',
						'attachment' => (int) $id,
						'location'   => array( 'part' => $part ),
						'sizes'      => true,
					);
				}
			}
			return $found;
		}
		if ( isset( self::KNOWN[ $this->key ] ) ) {
			$part = $this->parts[0];
			$url  = $value[ $part ] ?? '';
			if ( ! is_string( $url ) || ! Content_Field::is_image_address( $url ) ) {
				return array(); // Empty, or a word such as "remove-header".
			}
			return array(
				array(
					'url'        => $url,
					'attachment' => (int) Structured::get( $value, array( 'mod:header_image_data', 'attachment_id' ) ),
					'location'   => array( 'part' => $part ),
				),
			);
		}
		$found = array();
		foreach ( Content_Field::addresses( $value ) as $path => $url ) {
			$found[] = array(
				'url'        => trim( $url ),
				'attachment' => 0,
				'location'   => array( 'part' => $path ),
				'base'       => home_url( '/' ),
			);
		}
		return $found;
	}

	/**
	 * Works out the new parts.
	 *
	 * @param string                                                  $raw       Stored parts.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		$value = self::unpack( $raw );
		if ( '' !== $this->manual || ! is_array( $value ) ) {
			return self::by_hand( $hits, '' !== $this->manual ? $this->manual : 'manual_field' );
		}
		$full = $new_image ? $new_image->sizes['full'] : null;
		$new  = $value;
		if ( 'logo' === $this->key ) {
			foreach ( $new as $part => $id ) {
				$new[ $part ] = $new_image ? ( is_string( $id ) ? (string) $new_image->id : $new_image->id ) : null;
			}
		} elseif ( 'header' === $this->key ) {
			$new['mod:header_image'] = $full ? $full['url'] : 'remove-header';
			if ( isset( $new['mod:header_image_data'] ) ) {
				$data = array(
					'attachment_id' => $new_image ? $new_image->id : 0,
					'url'           => $full['url'] ?? '',
					'thumbnail_url' => $full['url'] ?? '',
					'height'        => $full['height'] ?? 0,
					'width'         => $full['width'] ?? 0,
				);

				$new['mod:header_image_data'] = ! $full ? null : ( is_object( $new['mod:header_image_data'] ) ? (object) $data : $data );
			}
		} else {
			foreach ( array_keys( $new ) as $part ) {
				$new[ $part ] = ! $new_image ? null : ( 'mod:background_image' === $part ? $full['url'] : $new_image->pick( 'thumbnail', 150 )['url'] );
			}
		}
		$new = array_filter(
			$new,
			static function ( $part ) {
				return null !== $part;
			}
		);
		return self::whole( $raw, self::pack( $new ), $hits, array( implode( "\n", array_unique( array_map( array( self::class, 'name' ), $hits ) ) ), $new_image ? self::attachment_name( $new_image->id ) : '' ) );
	}

	/**
	 * Saves the parts.
	 *
	 * @param string $before Value now stored.
	 * @param string $value  New value.
	 */
	public function write( string $before, string $value ): string {
		$new = self::unpack( $value );
		$old = self::unpack( $before );
		if ( $this->read() !== $before ) {
			return 'changed_since_preview';
		}
		if ( ! is_array( $new ) || ! is_array( $old ) ) {
			return 'manual_field';
		}
		$others = $this->others( self::mods() );
		$this->store( $new );
		if ( $this->read() === $value && $this->others( self::mods() ) === $others ) {
			return '';
		}
		$this->store( $old );
		return 'not_saved_exactly';
	}

	/**
	 * Whether the user may change theme settings.
	 */
	public function blocked(): string {
		return current_user_can( 'edit_theme_options' ) ? '' : 'no_permission';
	}

	/**
	 * Stores the parts through WordPress.
	 *
	 * @param array $value Value by part. Missing parts are removed.
	 */
	private function store( array $value ): void {
		// WordPress copies one logo setting over the other. Both are set here, so that has to wait.
		$sync = has_filter( 'pre_set_theme_mod_custom_logo', '_sync_custom_logo_to_site_logo' );
		$drop = has_action( 'delete_option_site_logo', '_delete_custom_logo_on_remove_site_logo' );
		$hook = 'update_option_theme_mods_' . get_option( 'stylesheet' );
		$mods = has_action( $hook, '_delete_site_logo_on_remove_custom_logo' );
		remove_filter( 'pre_set_theme_mod_custom_logo', '_sync_custom_logo_to_site_logo', (int) $sync );
		remove_action( 'delete_option_site_logo', '_delete_custom_logo_on_remove_site_logo', (int) $drop );
		remove_action( $hook, '_delete_site_logo_on_remove_custom_logo', (int) $mods );
		foreach ( $this->parts as $part ) {
			list( $kind, $name ) = explode( ':', $part, 2 );
			$has                 = array_key_exists( $part, $value );
			if ( 'option' === $kind ) {
				$has ? update_option( $name, $value[ $part ] ) : delete_option( $name );
			} else {
				$has ? set_theme_mod( $name, $value[ $part ] ) : remove_theme_mod( $name );
			}
		}
		if ( false !== $sync ) {
			add_filter( 'pre_set_theme_mod_custom_logo', '_sync_custom_logo_to_site_logo', $sync );
		}
		if ( false !== $drop ) {
			add_action( 'delete_option_site_logo', '_delete_custom_logo_on_remove_site_logo', $drop );
		}
		if ( false !== $mods ) {
			add_action( $hook, '_delete_site_logo_on_remove_custom_logo', $mods, 2 );
		}
	}

	/**
	 * Settings outside this field, to prove they did not change.
	 *
	 * @param array $mods Theme settings.
	 */
	private function others( array $mods ): string {
		foreach ( $this->parts as $part ) {
			unset( $mods[ substr( $part, 4 ) ] );
		}
		return self::pack( $mods );
	}

	/**
	 * Theme settings as stored.
	 */
	private static function mods(): array {
		$mods = self::unpack( (string) self::option( 'theme_mods_' . get_option( 'stylesheet' ) ) );
		return is_array( $mods ) ? $mods : array();
	}

	/**
	 * One option as stored.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function option( string $name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
	}
}
