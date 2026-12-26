<?php
/**
 * Widgets.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * One widget that is shown in a sidebar. Its key is "widget:" and WordPress's own widget ID.
 */
final class Widget_Field extends Field {

	const ID = 2;

	/**
	 * Core widgets that hold HTML, and the setting that holds it.
	 */
	const HTML = array(
		'block'       => 'content',
		'text'        => 'text',
		'custom_html' => 'content',
	);

	/**
	 * Kind of widget.
	 *
	 * @var string
	 */
	private $type = '';

	/**
	 * Number of this widget among its kind.
	 *
	 * @var int
	 */
	private $number = 0;

	/**
	 * Sets up a field.
	 *
	 * @param string $key Field name.
	 */
	public function __construct( string $key ) {
		parent::__construct( self::ID, $key );
		$this->object_type = 'site';
		$this->source      = 'widget';
		if ( preg_match( '/^widget:(.+)-(\d+)$/', $key, $match ) ) {
			$this->type   = $match[1];
			$this->number = (int) $match[2];
		}
		if ( ! isset( self::HTML[ $this->type ] ) && ! in_array( $this->type, array( 'media_image', 'media_gallery' ), true ) ) {
			$this->manual = 'manual_widget';
		}
	}

	/**
	 * Finds the widgets in the theme's sidebars.
	 *
	 * @return self[]
	 */
	public static function current(): array {
		$found = array();
		foreach ( self::sidebars() as $widgets ) {
			foreach ( $widgets as $id ) {
				if ( preg_match( '/^.+-\d+$/', $id ) ) {
					$found[] = new self( 'widget:' . $id );
				}
			}
		}
		return $found;
	}

	/**
	 * Name of the sidebar that shows a widget.
	 *
	 * @param string $key Field name.
	 * @return string Empty when it is not shown.
	 */
	public static function sidebar_of( string $key ): string {
		global $wp_registered_sidebars;
		foreach ( self::sidebars() as $sidebar => $widgets ) {
			if ( in_array( substr( $key, 7 ), $widgets, true ) ) {
				return (string) $wp_registered_sidebars[ $sidebar ]['name'];
			}
		}
		return '';
	}

	/**
	 * Reads the widget's settings.
	 *
	 * @return string|null
	 */
	public function read() {
		$all = $this->all();
		return is_array( $all ) && isset( $all[ $this->number ] ) && is_array( $all[ $this->number ] ) ? self::pack( $all[ $this->number ] ) : null;
	}

	/**
	 * Lists images.
	 *
	 * @param string $raw Stored settings.
	 * @return array[]
	 */
	public function references( string $raw ): array {
		$data = self::unpack( $raw );
		if ( ! is_array( $data ) ) {
			return array();
		}
		if ( 'media_image' === $this->type ) {
			$url = is_string( $data['url'] ?? null ) ? $data['url'] : '';
			$id  = (int) ( $data['attachment_id'] ?? 0 );
			return '' === $url && ! $id ? array() : array(
				array(
					'url'        => $url,
					'attachment' => $id,
					'location'   => array( 'p' => array( 'url' ) ),
				),
			);
		}
		if ( 'media_gallery' === $this->type ) {
			$found = array();
			foreach ( wp_parse_id_list( $data['ids'] ?? array() ) as $i => $id ) {
				if ( $id ) {
					$found[] = array(
						'url'        => '',
						'attachment' => $id,
						'location'   => array( 'p' => array( 'ids', $i ) ),
						'sizes'      => true,
					);
				}
			}
			return $found;
		}
		$found = array();
		$html  = self::HTML[ $this->type ] ?? '';
		foreach ( $data as $name => $value ) {
			if ( is_string( $value ) && false !== strpos( $value, '<' ) && ( '' === $html || $name === $html ) ) {
				$found = array_merge( $found, Structured::html_references( $value, array( $name ) ) );
			}
		}
		foreach ( '' === $html ? Content_Field::addresses( $data ) : array() as $path => $url ) {
			$found[] = array(
				'url'        => trim( $url ),
				'attachment' => 0,
				'location'   => array( 'p' => array( $path ) ),
			);
		}
		foreach ( $found as &$item ) {
			$item['base'] = home_url( '/' );
		}
		return $found;
	}

	/**
	 * Works out the new settings.
	 *
	 * @param string                                                  $raw       Stored settings.
	 * @param array[]                                                 $hits      References to change.
	 * @param \ContentOcean\BrokenImageFixer\Repairs\Replacement|null $new_image New image, or null to remove.
	 * @return array[]
	 */
	public function plan( string $raw, array $hits, $new_image ): array {
		$data = self::unpack( $raw );
		if ( '' !== $this->manual || ! is_array( $data ) ) {
			return self::by_hand( $hits, '' !== $this->manual ? $this->manual : 'manual_field' );
		}
		if ( isset( self::HTML[ $this->type ] ) ) {
			$path = array( self::HTML[ $this->type ] );
			return Elementor_Field::array_edits( $raw, $data, Structured::html_changes( (string) Structured::get( $data, $path ), $path, $hits, $new_image ), $hits );
		}
		$new = $data;
		if ( 'media_gallery' === $this->type ) {
			$old        = array_map( 'intval', array_column( $hits, 'attachment' ) );
			$ids        = Id_Field::swap( is_array( $data['ids'] ) ? $data['ids'] : wp_parse_id_list( $data['ids'] ), $old, $new_image ? $new_image->id : 0 );
			$new['ids'] = is_array( $data['ids'] ) ? $ids : implode( ',', $ids );
			return self::whole( $raw, self::pack( $new ), $hits, array( Id_Field::names( $old ), $new_image ? self::attachment_name( $new_image->id ) : '' ) );
		}
		$file    = $new_image ? $new_image->pick( (string) ( $data['size'] ?? '' ), 0 ) : null;
		$values  = array(
			'attachment_id' => $new_image ? $new_image->id : 0,
			'url'           => $file['url'] ?? '',
			'width'         => $file['width'] ?? 0,
			'height'        => $file['height'] ?? 0,
		);
		$old_url = $data['url'] ?? '';
		if ( $new_image && ! empty( $data['link_url'] ) && $old_url === $data['link_url'] ) {
			$values['link_url'] = $new_image->sizes['full']['url'];
		}
		foreach ( $values as $name => $value ) {
			if ( array_key_exists( $name, $new ) ) {
				$new[ $name ] = $value;
			}
		}
		return self::whole( $raw, self::pack( $new ), $hits, array( self::name( $hits[0] ), $file['url'] ?? '' ) );
	}

	/**
	 * Saves the settings.
	 *
	 * @param string $before Settings now stored.
	 * @param string $value  New settings.
	 */
	public function write( string $before, string $value ): string {
		$new = self::unpack( $value );
		if ( $this->read() !== $before ) {
			return 'changed_since_preview';
		}
		if ( ! is_array( $new ) ) {
			return 'manual_field';
		}
		$old                  = $this->all();
		$all                  = $old;
		$all[ $this->number ] = $new;
		update_option( 'widget_' . $this->type, $all );
		if ( $this->all() === $all ) {
			return '';
		}
		update_option( 'widget_' . $this->type, $old );
		return 'not_saved_exactly';
	}

	/**
	 * Whether the user may change widgets.
	 */
	public function blocked(): string {
		return current_user_can( 'edit_theme_options' ) ? '' : 'no_permission';
	}

	/**
	 * Settings of every widget of this kind, as stored.
	 *
	 * @return array|null
	 */
	private function all() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must see exactly what is stored.
		$all = self::unpack( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'widget_' . $this->type ) ) );
		return is_array( $all ) ? $all : null;
	}

	/**
	 * Widgets by sidebar, leaving out unused widgets and sidebars of other themes.
	 *
	 * @return array<string, string[]>
	 */
	private static function sidebars(): array {
		global $wp_registered_sidebars;
		$found = array();
		foreach ( (array) get_option( 'sidebars_widgets', array() ) as $sidebar => $widgets ) {
			if ( is_array( $widgets ) && 'wp_inactive_widgets' !== $sidebar && isset( $wp_registered_sidebars[ $sidebar ] ) ) {
				$found[ $sidebar ] = array_filter( $widgets, 'is_string' );
			}
		}
		return $found;
	}
}
