<?php
/**
 * Tests for places outside post content.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Admin\Changes;
use ContentOcean\BrokenImageFixer\Admin\Places;
use ContentOcean\BrokenImageFixer\Integrations\Theme_Field;
use ContentOcean\BrokenImageFixer\Integrations\Widget_Field;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Settings;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and disk directly; names describe each test.

/**
 * Finds, replaces, removes and undoes images in products, Elementor, custom fields, theme settings and widgets.
 *
 * These use the stored formats. tests/compatibility/ repeats the main cases with the real plugins.
 */
class Integrations_Test extends Scan_Test_Case {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			define( 'ELEMENTOR_VERSION', 'test' );
		}
		require_once dirname( __DIR__ ) . '/acf-stub.php';
	}

	public function set_up() {
		parent::set_up();
		$this->sign_in();
		register_post_type( 'product', array( 'public' => true ) );
		register_post_type( 'product_variation', array( 'public' => false ) );
	}

	public function tear_down() {
		unregister_post_type( 'product' );
		unregister_post_type( 'product_variation' );
		parent::tear_down();
	}

	/**
	 * Reads stored bytes.
	 *
	 * @param int    $post Post ID.
	 * @param string $key  Meta name.
	 */
	private function raw( int $post, string $key ) {
		global $wpdb;
		// get_var() and get_col() cannot tell an empty value from a missing one.
		return $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = %s", $post, $key ), ARRAY_A )[0]['meta_value'] ?? null;
	}

	private function meta( int $post, string $key, string $value ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $post,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
		clean_post_cache( $post );
	}

	private function gone(): int {
		$id = $this->attachment( 'gone.png' );
		wp_delete_attachment( $id, true );
		return $id;
	}

	private function places( string $source ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . \ContentOcean\BrokenImageFixer\Database::table( 'occurrences' ) . ' WHERE source_type = %s ORDER BY id', $source ) );
	}

	/**
	 * Runs one repair and its undo, and proves that the stored value returns byte for byte.
	 *
	 * @param string   $action  replace or remove.
	 * @param array    $input   Chosen images.
	 * @param callable $read    Reads the stored value.
	 * @param callable $inspect Receives the value after the repair.
	 */
	private function round_trip( string $action, array $input, callable $read, callable $inspect ): void {
		$before = $read();
		$batch  = $this->repair( $action, $input );
		$this->assertSame( array(), array_column( array_merge( $this->ops( $batch['id'], 'failed' ), $this->ops( $batch['id'], 'conflict' ) ), 'message_code' ) );
		$this->assertGreaterThan( 0, $batch['succeeded'] );
		$this->assertNotContains( 'no_permission', array_column( $this->ops( $batch['id'], 'skipped' ), 'message_code' ) );
		$inspect( $read() );
		foreach ( Changes::describe( $this->ops( $batch['id'] ) ) as $change ) {
			$this->assertNotSame( '', $change['title'] . $change['place'] );
		}
		$undo = $this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( $batch['succeeded'], $undo['succeeded'] );
		$this->assertSame( $before, $read() );
	}

	public function test_product_gallery_description_and_variation() {
		$new     = $this->working();
		$gone    = $this->gone();
		$other   = $this->working( 'other.png' );
		$product = $this->post( 'x', array( 'post_type' => 'product' ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_excerpt' => '<p>Short</p><img src="' . $this->url( 'short.png' ) . '">' ), array( 'ID' => $product ) );
		$this->meta( $product, '_product_image_gallery', "$other,$gone" );
		$variation = $this->post( '', array( 'post_type' => 'product_variation', 'post_parent' => $product ) ); // phpcs:ignore WordPress.Arrays
		$this->meta( $variation, '_thumbnail_id', (string) $gone );
		$date = get_post( $product )->post_modified;

		$this->scan();
		$this->assertSame( 'missing_attachment', $this->status( '' ) );
		$this->assertSame( 'broken_local_url', $this->status( 'short.png' ) );
		$this->assertCount( 1, $this->places( 'featured' ) );
		$this->assertCount( 2, $this->places( 'product_gallery' ) );
		$this->assertCount( 2, Report::page( Report::clean_filters( array( 'source' => 'woocommerce' ) ), 'uses', true, 10, 0 ) );

		$read = function () use ( $product, $variation ) {
			return array( $this->raw( $product, '_product_image_gallery' ), $this->raw( $variation, '_thumbnail_id' ), $this->row( $product ) );
		};
		$both = array( 'images' => array( $this->id( '' ), $this->id( 'short.png' ) ) );
		$this->round_trip(
			'replace',
			$both + array( 'replacement' => $new ),
			$read,
			function ( $now ) use ( $other, $new ) {
				$this->assertSame( "$other,$new", $now[0] );
				$this->assertSame( (string) $new, $now[1] );
				$this->assertStringContainsString( $this->url( 'new.png' ), $now[2]['post_excerpt'] );
			}
		);
		$this->round_trip(
			'remove',
			$both,
			$read,
			function ( $now ) use ( $other ) {
				$this->assertSame( (string) $other, $now[0] );
				$this->assertNull( $now[1] );
				$this->assertSame( '<p>Short</p>', $now[2]['post_excerpt'] );
			}
		);
		$this->assertSame( $date, get_post( $product )->post_modified );
	}

	private function elementor_page(): array {
		$bad  = $this->url( 'el.png' );
		$data = array(
			array(
				'id'       => 'a1',
				'elType'   => 'container',
				'settings' => array(
					'background_background'          => 'classic',
					'background_image'               => array( 'url' => $bad, 'id' => 77001 ), // phpcs:ignore WordPress.Arrays
					'background_overlay_hover_image' => array( 'url' => $this->url( 'unused.png' ), 'id' => 5 ), // phpcs:ignore WordPress.Arrays
				),
				'elements' => array(
					array(
						'id'         => 'b1',
						'elType'     => 'widget',
						'widgetType' => 'image',
						'settings'   => array( 'image' => array( 'url' => $bad, 'id' => 77001, 'size' => '' ), 'caption' => 'Café "x" / y' ), // phpcs:ignore WordPress.Arrays
						'elements'   => array(),
					),
					array(
						'id'         => 'b2',
						'elType'     => 'widget',
						'widgetType' => 'image-gallery',
						'settings'   => array( 'wp_gallery' => array( array( 'id' => 77001, 'url' => $bad ), array( 'id' => 1, 'url' => home_url( '/keep.png' ) ), array( 'id' => 77001, 'url' => $bad ) ) ), // phpcs:ignore WordPress.Arrays
						'elements'   => array(),
					),
					array(
						'id'         => 'b3',
						'elType'     => 'widget',
						'widgetType' => 'text-editor',
						'settings'   => array( 'editor' => '<p>Text</p><img src="' . $bad . '" alt="é">' ),
						'elements'   => array(),
					),
					array(
						'id'         => 'b4',
						'elType'     => 'widget',
						'widgetType' => 'some-addon',
						'settings'   => array( 'photo' => array( 'url' => $bad, 'id' => 77001 ) ), // phpcs:ignore WordPress.Arrays
						'elements'   => array(),
					),
				),
			),
		);
		$post = $this->post( '<img src="' . $bad . '">', array( 'post_type' => 'page' ) );
		$this->meta( $post, '_elementor_data', wp_json_encode( $data ) );
		$this->meta( $post, '_elementor_page_settings', serialize( array( 'background_background' => 'classic', 'background_image' => array( 'url' => $bad, 'id' => 77001 ) ) ) ); // phpcs:ignore
		return array( $post, $data );
	}

	public function test_elementor_page() {
		$new                 = $this->working();
		list( $post, $data ) = $this->elementor_page();
		$this->scan();
		$this->assertCount( 8, $this->places( 'elementor' ) );
		$this->assertSame( 'not found', $this->status( 'unused.png' ) );
		$this->assertSame( array( 'manual' ), array_keys( array_count_values( array_column( array_slice( $this->places( 'elementor' ), 6, 1 ), 'repair_support' ) ) ) );
		$image = $this->id( 'el.png' );
		$read  = function () use ( $post ) {
			return array( $this->raw( $post, '_elementor_data' ), $this->raw( $post, '_elementor_page_settings' ), $this->row( $post ) );
		};

		$this->round_trip(
			'replace',
			array( 'images' => array( $image ), 'replacement' => $new ), // phpcs:ignore WordPress.Arrays
			$read,
			function ( $now ) use ( $data, $new ) {
				$url      = $this->url( 'new.png' );
				$expected = $data;
				$expected[0]['settings']['background_image']            = array( 'url' => $url, 'id' => $new ); // phpcs:ignore WordPress.Arrays
				$expected[0]['elements'][0]['settings']['image']['url'] = $url;
				$expected[0]['elements'][0]['settings']['image']['id']  = $new;
				foreach ( array( 0, 2 ) as $i ) {
					$expected[0]['elements'][1]['settings']['wp_gallery'][ $i ] = array( 'id' => $new, 'url' => $url ); // phpcs:ignore WordPress.Arrays
				}
				$stored = json_decode( $now[0], true );
				$this->assertStringContainsString( $url, $stored[0]['elements'][2]['settings']['editor'] );
				$expected[0]['elements'][2] = $stored[0]['elements'][2];
				$this->assertSame( $expected, $stored );
				$this->assertSame( $new, unserialize( $now[1] )['background_image']['id'] ); // phpcs:ignore
				$this->assertStringContainsString( $url, $now[2]['post_content'] );
			}
		);
		$this->round_trip(
			'remove',
			array( 'images' => array( $image ) ),
			$read,
			function ( $now ) {
				$stored = json_decode( $now[0], true );
				$this->assertSame( array( array( 'id' => 1, 'url' => home_url( '/keep.png' ) ) ), $stored[0]['elements'][1]['settings']['wp_gallery'] ); // phpcs:ignore WordPress.Arrays
				$this->assertSame( '', $stored[0]['elements'][0]['settings']['image']['url'] );
				$this->assertSame( '<p>Text</p>', $stored[0]['elements'][2]['settings']['editor'] );
			}
		);
	}

	public function test_elementor_undo_of_one_change_keeps_the_others() {
		$new          = $this->working();
		list( $post ) = $this->elementor_page();
		$this->scan();
		$batch = $this->repair( 'replace', array( 'images' => array( $this->id( 'el.png' ) ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		$ops   = array_values(
			array_filter(
				$this->ops( $batch['id'], 'applied' ),
				static function ( $op ) {
					return '_elementor_data' === $op['field_key'];
				}
			)
		);
		$this->assertGreaterThan( 3, count( $ops ) );
		$this->repair( 'undo', array( 'batch' => $batch['id'], 'operations' => array( $ops[1]['id'] ) ) ); // phpcs:ignore WordPress.Arrays
		$text = $this->raw( $post, '_elementor_data' );
		$this->assertNotNull( json_decode( $text ) );
		$this->assertSame( 2, substr_count( $text, 'el.png' ) ); // The undone one, and the add-on that was never changed.
	}

	public function test_acf_image_gallery_editor_and_repeater_row() {
		$new  = $this->working();
		$keep = $this->working( 'keep.png' );
		$gone = $this->gone();
		$post = $this->post( 'x' );
		$this->meta( $post, 'photo', (string) $gone );
		$this->meta( $post, '_photo', 'field_image' );
		$this->meta( $post, 'rows_0_photo', (string) $gone );
		$this->meta( $post, '_rows_0_photo', 'field_image' );
		$this->meta( $post, 'album', serialize( array( (string) $keep, (string) $gone ) ) ); // phpcs:ignore
		$this->meta( $post, '_album', 'field_gallery' );
		$this->meta( $post, 'story', 'A <img src="' . $this->url( 'story.png' ) . '"> \\ B' );
		$this->meta( $post, '_story', 'field_wysiwyg' );
		$this->meta( $post, 'amount', (string) $gone );
		$this->meta( $post, '_amount', 'field_number' );
		$this->scan();
		$this->assertCount( 5, $this->places( 'acf' ) );

		$read = function () use ( $post ) {
			return array_map(
				function ( $key ) use ( $post ) {
					return $this->raw( $post, $key );
				},
				array( 'photo', 'rows_0_photo', 'album', 'story', 'amount' )
			);
		};
		$both = array( 'images' => array( $this->id( '' ), $this->id( 'story.png' ) ) );
		$this->round_trip(
			'replace',
			$both + array( 'replacement' => $new ),
			$read,
			function ( $now ) use ( $new, $keep, $gone ) {
				$this->assertSame( array( (string) $new, (string) $new, serialize( array( (string) $keep, (string) $new ) ) ), array_slice( $now, 0, 3 ) ); // phpcs:ignore
				$this->assertStringContainsString( $this->url( 'new.png' ), $now[3] );
				$this->assertStringEndsWith( ' \\ B', $now[3] );
				$this->assertSame( (string) $gone, $now[4] );
			}
		);
		$this->round_trip(
			'remove',
			$both,
			$read,
			function ( $now ) use ( $keep ) {
				$this->assertSame( array( '', '', serialize( array( (string) $keep ) ) ), array_slice( $now, 0, 3 ) ); // phpcs:ignore
			}
		);
	}

	public function test_other_custom_fields_are_found_but_never_changed() {
		$this->set_setting( 'image_fields', array( 'hero_id' ) );
		$new  = $this->working();
		$gone = $this->gone();
		$post = $this->post( 'x' );
		$this->meta( $post, 'hero_id', (string) $gone );
		$this->meta( $post, 'cover_url', $this->url( 'cover.png' ) );
		$this->meta( $post, 'price', (string) $gone );
		$this->meta( $post, 'note', 'See ' . $this->url( 'inside.png' ) . ' for more' );
		$this->scan();
		$this->assertSame( array( 'hero_id', 'cover_url' ), array_column( $this->places( 'custom_field' ), 'field_key' ) );

		$image = $this->id( 'cover.png' );
		$this->assertFalse( Report::can_edit( $image ) );
		$this->assertFalse( Report::can_hide( $image ) );
		$batch = $this->plan( 'replace', array( 'images' => array( $image ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 0, $batch['total'] );
		$this->assertSame( array( 'manual_custom_field' ), array_column( $this->ops( $batch['id'] ), 'message_code' ) );
		$place = Places::page( $image, 5 )[0];
		$this->assertTrue( $place['manual'] );
		$this->assertSame( 'cover_url', $place['detail'] );
		$this->assertNotSame( '', $place['edit'] );
	}

	public function test_a_value_stored_twice_is_left_alone() {
		$gone = $this->gone();
		$post = $this->post( 'x' );
		$this->meta( $post, '_thumbnail_id', (string) $gone );
		$this->meta( $post, '_thumbnail_id', (string) $gone );
		$this->scan();
		$batch = $this->plan( 'remove', array( 'images' => array( $this->id( '' ) ) ) );
		$this->assertSame( array( 'several_copies' ), array_column( $this->ops( $batch['id'] ), 'message_code' ) );
	}

	public function test_logo_header_and_background() {
		$new   = $this->working();
		$gone  = $this->gone();
		$theme = get_stylesheet();
		$mods  = array(
			'custom_logo'            => $gone,
			'header_image'           => $this->url( 'head.png' ),
			'header_image_data'      => (object) array( 'attachment_id' => 77002, 'url' => $this->url( 'head.png' ), 'thumbnail_url' => $this->url( 'head.png' ), 'height' => 10, 'width' => 20 ), // phpcs:ignore WordPress.Arrays
			'background_image'       => $this->url( 'back.png' ),
			'background_image_thumb' => $this->url( 'back-150x150.png' ),
			'hero_picture'           => $this->url( 'hero.png' ),
			'other'                  => 'stay',
		);
		update_option( 'theme_mods_' . $theme, $mods );
		update_option( 'site_logo', (string) $gone );
		update_option( 'theme_mods_' . $theme, $mods );
		$this->scan();
		$this->assertSame( array( 'logo', 'header', 'background', 'mod:hero_picture' ), array_column( $this->places( 'theme' ), 'field_key' ) );
		$read = static function () use ( $theme ) {
			wp_cache_flush();
			$mods = get_option( 'theme_mods_' . $theme );
			unset( $mods['custom_css_post_id'] ); // WordPress adds this by itself.
			ksort( $mods );
			return array( $mods, get_option( 'site_logo' ) );
		};
		$pick = array( 'images' => array( $this->id( '' ), $this->id( 'head.png' ), $this->id( 'back.png' ), $this->id( 'hero.png' ) ) );

		$before = maybe_serialize( $read() );
		$batch  = $this->repair( 'replace', $pick + array( 'replacement' => $new ) );
		$this->assertSame( 3, $batch['succeeded'] );
		$this->assertSame( array( 'manual_theme' ), array_column( $this->ops( $batch['id'], 'skipped' ), 'message_code' ) );
		list( $now, $logo ) = $read();
		$this->assertSame( array( $new, (string) $new ), array( $now['custom_logo'], (string) $logo ) );
		$this->assertSame( $this->url( 'new.png' ), $now['header_image'] );
		$this->assertSame( $new, $now['header_image_data']->attachment_id );
		$this->assertSame( $this->url( 'new.png' ), $now['background_image'] );
		$this->assertSame( array( $this->url( 'hero.png' ), 'stay' ), array( $now['hero_picture'], $now['other'] ) );
		$this->assertSame( 'fixed', $this->image( 'head.png' )->resolution );
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( $before, maybe_serialize( $read() ) );
		$this->assertSame( 'open', $this->image( 'head.png' )->resolution );

		// Another theme has its own settings, so an undo there must not touch anything.
		$batch = $this->repair( 'remove', $pick );
		$this->assertSame( 'remove-header', $read()[0]['header_image'] );
		$stylesheet = static function () {
			return 'another-theme';
		};
		add_filter( 'stylesheet', $stylesheet );
		$undo = $this->plan( 'undo', array( 'batch' => $batch['id'] ) );
		remove_filter( 'stylesheet', $stylesheet );
		$this->assertSame( 0, $undo['total'] );
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( $before, maybe_serialize( $read() ) );
	}

	public function test_additional_css_and_site_editor_styles() {
		$new = $this->working();
		wp_update_custom_css_post( '.a{background:url("' . $this->url( 'css.png' ) . '")} @font-face{src:url(/none.svg)} .b{color:red}' );
		$styles = self::factory()->post->create( array( 'post_type' => 'wp_global_styles', 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays
		wp_set_object_terms( $styles, get_stylesheet(), 'wp_theme' );
		global $wpdb;
		$json = '{"version":3,"isGlobalStylesUserThemeJSON":true,"styles":{"background":{"backgroundImage":{"url":"' . $this->url( 'gs.png' ) . '","id":77003}},"css":".x{background:url(\'' . $this->url( 'css.png' ) . '\')}"}}';
		$wpdb->update( $wpdb->posts, array( 'post_content' => $json ), array( 'ID' => $styles ) );
		clean_post_cache( $styles );
		$css = wp_get_custom_css_post()->ID;
		$this->scan();
		$this->assertCount( 3, $this->places( 'theme' ) );
		$this->assertSame( 'not found', $this->status( 'none.svg' ) );

		$read = function () use ( $css, $styles ) {
			return array( $this->row( $css ), $this->row( $styles ) );
		};
		$pick = array( 'images' => array( $this->id( 'css.png' ), $this->id( 'gs.png' ) ) );
		$this->round_trip(
			'replace',
			$pick + array( 'replacement' => $new ),
			$read,
			function ( $now ) use ( $new ) {
				$this->assertStringContainsString( '.a{background:url("' . $this->url( 'new.png' ) . '")} @font-face', $now[0]['post_content'] );
				$data = json_decode( $now[1]['post_content'], true );
				$this->assertSame( array( $this->url( 'new.png' ), $new ), array_values( $data['styles']['background']['backgroundImage'] ) );
				$this->assertSame( ".x{background:url('" . $this->url( 'new.png' ) . "')}", $data['styles']['css'] );
			}
		);
		$batch = $this->plan( 'remove', array( 'images' => array( $this->id( 'css.png' ) ) ) );
		$this->assertSame( array( 'manual_css', 'manual_css' ), array_column( $this->ops( $batch['id'] ), 'message_code' ) );
	}

	public function test_widgets() {
		$new  = $this->working();
		$gone = $this->gone();
		register_sidebar( array( 'id' => 'cobif-side', 'name' => 'Side' ) ); // phpcs:ignore WordPress.Arrays
		$bad = $this->url( 'side.png' );
		update_option( 'widget_block', array( 2 => array( 'content' => '<!-- wp:image --><figure class="wp-block-image"><img src="' . $bad . '" alt=""/></figure><!-- /wp:image -->' ), 3 => array( 'content' => '<img src="' . $this->url( 'inactive.png' ) . '">' ), '_multiwidget' => 1 ) ); // phpcs:ignore WordPress.Arrays
		update_option( 'widget_text', array( 4 => array( 'title' => 'T', 'text' => 'Hi <img src="' . $bad . '">', 'filter' => true ), '_multiwidget' => 1 ) ); // phpcs:ignore WordPress.Arrays
		update_option( 'widget_media_image', array( 5 => array( 'attachment_id' => $gone, 'url' => $bad, 'size' => 'full', 'width' => 1, 'height' => 1, 'link_url' => '' ), '_multiwidget' => 1 ) ); // phpcs:ignore WordPress.Arrays
		update_option( 'widget_media_gallery', array( 6 => array( 'title' => '', 'ids' => array( $gone, $new ) ), '_multiwidget' => 1 ) ); // phpcs:ignore WordPress.Arrays
		update_option( 'widget_addon', array( 7 => array( 'pic' => $bad ), '_multiwidget' => 1 ) ); // phpcs:ignore WordPress.Arrays
		update_option( 'sidebars_widgets', array( 'wp_inactive_widgets' => array( 'block-3' ), 'cobif-side' => array( 'block-2', 'text-4', 'media_image-5', 'media_gallery-6', 'addon-7' ), 'array_version' => 3 ) ); // phpcs:ignore WordPress.Arrays
		$this->scan();
		$this->assertSame( 'not found', $this->status( 'inactive.png' ) );
		$this->assertCount( 6, $this->places( 'widget' ) );

		$read = static function () {
			wp_cache_flush();
			return array_map( 'get_option', array( 'widget_block', 'widget_text', 'widget_media_image', 'widget_media_gallery', 'widget_addon' ) );
		};
		$pick = array( 'images' => array( $this->id( 'side.png' ), $this->id( '' ) ) );
		$this->round_trip(
			'replace',
			$pick + array( 'replacement' => $new ),
			$read,
			function ( $now ) use ( $new, $bad ) {
				$url = $this->url( 'new.png' );
				$this->assertStringContainsString( $url, $now[0][2]['content'] );
				$this->assertStringContainsString( $url, $now[1][4]['text'] );
				$this->assertSame( array( $new, $url, 900 ), array( $now[2][5]['attachment_id'], $now[2][5]['url'], $now[2][5]['width'] ) );
				$this->assertSame( array( $new ), $now[3][6]['ids'] );
				$this->assertSame( $bad, $now[4][7]['pic'] );
			}
		);
		$this->round_trip(
			'remove',
			$pick,
			$read,
			function ( $now ) use ( $new ) {
				$this->assertSame( 0, $now[2][5]['attachment_id'] );
				$this->assertSame( array( $new ), $now[3][6]['ids'] );
				$this->assertSame( 1, $now[0]['_multiwidget'] );
			}
		);
		$place = array_column( Places::page( $this->id( 'side.png' ), 10 ), null, 'title' );
		$this->assertStringContainsString( 'Side', reset( $place )['detail'] );
		unregister_sidebar( 'cobif-side' );
	}

	public function test_a_widget_edited_after_the_preview_or_the_repair_is_left_alone() {
		$new = $this->working();
		register_sidebar( array( 'id' => 'cobif-side', 'name' => 'Side' ) ); // phpcs:ignore WordPress.Arrays
		$save = function ( $extra ) {
			update_option( 'widget_text', array( 4 => array( 'text' => '<img src="' . $this->url( 'side.png' ) . '">' . $extra ), '_multiwidget' => 1 ) ); // phpcs:ignore WordPress.Arrays
		};
		$save( '' );
		update_option( 'sidebars_widgets', array( 'cobif-side' => array( 'text-4' ) ) );
		$this->scan();
		$input = array( 'images' => array( $this->id( 'side.png' ) ), 'replacement' => $new ); // phpcs:ignore WordPress.Arrays
		$batch = $this->plan( 'replace', $input );
		$save( ' edited' );
		$this->approve( $batch );
		$this->assertSame( array( 'changed_since_preview' ), array_column( $this->ops( $batch['id'], 'conflict' ), 'message_code' ) );
		$batch = $this->repair( 'replace', $input );
		$save( ' newer' );
		$undo = $this->plan( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( 0, $undo['total'] );
		$this->assertStringContainsString( ' newer', get_option( 'widget_text' )[4]['text'] );
		unregister_sidebar( 'cobif-side' );
	}

	public function test_chosen_places_across_posts_and_settings() {
		$new  = $this->working();
		$bad  = $this->url( 'shared.png' );
		$one  = $this->post( '<img src="' . $bad . '">' );
		$two  = $this->post( '<img src="' . $bad . '">' );
		$mods = array( 'background_image' => $bad );
		update_option( 'theme_mods_' . get_stylesheet(), $mods );
		$this->scan();
		$image = $this->id( 'shared.png' );
		$this->assertSame( '3', $this->image( 'shared.png' )->content_count );
		$places = array_column( Report::places( $image, 10 ), 'id', 'object_id' );
		$this->repair( 'replace', array( 'places' => array( $places[ $one ], $places[ Theme_Field::ID ] ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		$this->assertStringContainsString( 'new.png', $this->content( $one ) );
		$this->assertStringContainsString( 'shared.png', $this->content( $two ) );
		$this->assertStringContainsString( 'new.png', get_theme_mod( 'background_image' ) );
		$this->assertSame( '1', $this->image( 'shared.png' )->content_count );

		// Ignoring one place keeps it out of the next repair.
		$this->repair( 'ignore', array( 'places' => array( $places[ $two ] ) ) );
		$this->assertSame( '0', $this->image( 'shared.png' )->content_count );
	}

	public function test_block_background_navigation_and_unknown_block_settings() {
		$new  = $this->working();
		$back = '<!-- wp:group {"style":{"background":{"backgroundImage":{"url":"' . $this->url( 'bg.png' ) . '","id":77004,"source":"file"}}}} --><div class="wp-block-group"></div><!-- /wp:group -->';
		$post = $this->post( $back . '<!-- wp:acme/card {"photo":"' . $this->url( 'card.png' ) . '"} /-->', array( 'post_type' => 'wp_block' ) );
		$this->scan();
		$this->assertSame( 'missing_attachment', $this->status( 'bg.png' ) );
		$this->assertFalse( Report::can_edit( $this->id( 'card.png' ) ) );
		$this->round_trip(
			'replace',
			array( 'images' => array( $this->id( 'bg.png' ), $this->id( 'card.png' ) ), 'replacement' => $new ), // phpcs:ignore WordPress.Arrays
			function () use ( $post ) {
				return $this->row( $post );
			},
			function ( $now ) use ( $new ) {
				$this->assertSame( array( $this->url( 'new.png' ), $new ), array_slice( array_values( parse_blocks( $now['post_content'] )[0]['attrs']['style']['background']['backgroundImage'] ), 0, 2 ) );
				$this->assertStringContainsString( 'card.png', $now['post_content'] );
			}
		);
	}

	public function test_theme_files_are_read_and_never_changed() {
		$theme = WP_CONTENT_DIR . '/themes/cobif-test-' . getmypid();
		wp_mkdir_p( $theme . '/patterns' );
		wp_mkdir_p( $theme . '/node_modules' );
		file_put_contents( $theme . '/ok.png', self::PNG );
		file_put_contents( $theme . '/style.css', "/* Theme Name: X */\n.a{background:url(ok.png)}\n.b{background:url('lost.png')}" );
		file_put_contents( $theme . '/node_modules/x.css', '.a{background:url(never.png)}' );
		file_put_contents( $theme . '/patterns/p.php', "<?php\n/**\n * Title: P\n */\n?>\n<img src=\"<?php echo esc_url( get_template_directory_uri() ); ?>/pattern.png\"><img src=\"<?php echo \$other; ?>/dyn.png\">" );
		$hash   = hash_file( 'sha256', $theme . '/style.css' );
		$name   = static function () use ( $theme ) {
			return basename( $theme );
		};
		$folder = static function () use ( $theme ) {
			return $theme;
		};
		add_filter( 'stylesheet', $name );
		add_filter( 'template', $name );
		add_filter( 'stylesheet_directory', $folder );
		add_filter( 'template_directory', $folder );
		$this->scan();
		$places = array_column( $this->places( 'file' ), 'location_data', 'raw_reference' );
		$found  = array( $this->status( 'lost.png' ), $this->status( 'pattern.png' ), $this->status( 'never.png' ), $this->status( 'dyn.png' ) );
		$batch  = $this->plan( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		$codes  = array_column( $this->ops( $batch['id'] ), 'message_code' );
		$text   = Changes::describe( $this->ops( $batch['id'] ) )[0];
		unlink( $theme . '/patterns/p.php' );
		$this->scan( 'custom', array( 'sources' => array( 'file' ) ) );
		$left = array_column( $this->places( 'file' ), 'raw_reference' );
		$same = hash_file( 'sha256', $theme . '/style.css' );
		remove_filter( 'stylesheet', $name );
		remove_filter( 'template', $name );
		remove_filter( 'stylesheet_directory', $folder );
		remove_filter( 'template_directory', $folder );
		foreach ( array( '/ok.png', '/style.css', '/node_modules/x.css' ) as $file ) {
			unlink( $theme . $file );
		}
		rmdir( $theme . '/patterns' );
		rmdir( $theme . '/node_modules' );
		rmdir( $theme );
		$this->assertSame( array( 'broken_local_url', 'broken_local_url', 'not found', 'not found' ), $found );
		$this->assertSame( '{"line":3}', $places['lost.png'] );
		$this->assertSame( array( 'manual_file' ), $codes );
		$this->assertStringEndsWith( 'style.css', $text['title'] );
		$this->assertStringContainsString( '3', $text['place'] );
		$this->assertSame( array( 'lost.png' ), $left );
		$this->assertSame( $hash, $same );
	}

	public function test_places_disappear_when_they_are_emptied_and_skipped_parts_stay() {
		$post = $this->post( 'x' );
		$this->meta( $post, 'cover_url', $this->url( 'cover.png' ) );
		update_option( 'theme_mods_' . get_stylesheet(), array( 'background_image' => $this->url( 'back.png' ) ) );
		$this->scan();
		delete_post_meta( $post, 'cover_url' );
		update_option( 'theme_mods_' . get_stylesheet(), array() );
		$this->scan( 'quick' );
		$this->assertCount( 1, $this->places( 'theme' ) );
		$this->set_setting( 'skip_sources', array( 'theme' ) );
		$this->assertNotContains( 'theme', Scan_Options::build( 'full' )['sources'] );
		$this->scan();
		$this->assertCount( 1, $this->places( 'theme' ) );
		$this->assertCount( 0, $this->places( 'custom_field' ) );
		$this->set_setting( 'skip_sources', array() );
		$this->scan();
		$this->assertCount( 0, $this->places( 'theme' ) );
		$this->assertSame( 0, Results::summary()['broken'] );
	}

	public function test_only_people_who_may_change_the_theme_can_repair_it() {
		update_option( 'theme_mods_' . get_stylesheet(), array( 'background_image' => $this->url( 'back.png' ) ) );
		$this->scan();
		$user = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$user->add_cap( \ContentOcean\BrokenImageFixer\Plugin::CAPABILITY );
		wp_set_current_user( $user->ID );
		$batch = $this->plan( 'remove', array( 'images' => array( $this->id( 'back.png' ) ) ) );
		$this->assertSame( array( 'no_permission' ), array_column( $this->ops( $batch['id'] ), 'message_code' ) );
	}

	public function test_own_cdn_domain_is_checked_on_this_server() {
		$path = str_replace( home_url(), 'https://cdn.example.net', $this->url( 'cdn.png' ) );
		$this->file( 'fine.png' );
		$this->post( '<img src="' . $path . '"><img src="' . str_replace( 'cdn.png', 'fine.png', $path ) . '">' );
		$this->scan( 'quick' );
		$this->assertSame( 'unverified', $this->status( 'cdn.png' ) );
		$this->set_setting( 'local_hosts', array( 'cdn.example.net' ) );
		$this->scan( 'quick' );
		$this->assertCount( 1, Report::page( Report::clean_filters( array() ), 'uses', true, 10, 0 ) );
		$this->assertSame( 1, Results::summary()['statuses']['healthy'] );
	}

	public function test_settings_lists_are_cleaned() {
		$clean = Settings::sanitize(
			array(
				'local_hosts'  => "https://CDN.example.com/path\n\nbad host\n<b>x</b>\nold.example.com",
				'image_fields' => "hero_id\r\n hero_id \nother, third",
				'skip_sources' => array( 'theme', 'nonsense', array( 'x' ) ),
				'skip_types'   => 'post',
				'ext_rate'     => '99999',
				'ext_timeout'  => 0,
			)
		);
		$this->assertSame( array( 'cdn.example.com', 'x', 'old.example.com' ), $clean['local_hosts'] );
		$this->assertSame( array( 'hero_id', 'other', 'third' ), $clean['image_fields'] );
		$this->assertSame( array( 'theme' ), $clean['skip_sources'] );
		$this->assertSame( array( 'post' ), $clean['skip_types'] );
		$this->assertSame( array( 300, 1, false ), array( $clean['ext_rate'], $clean['ext_timeout'], $clean['external'] ) );
		$this->assertSame( $clean, Settings::sanitize( $clean ) );
	}

	public function test_every_scan_source_has_a_name_in_the_report() {
		$this->assertSame( array(), array_diff( Scan_Options::SOURCES, array_keys( Report::sources() ), array( 'external' ) ) );
		$this->assertContains( 'product_variation', array_keys( Scan_Options::post_types() ) );
		$this->assertInstanceOf( Widget_Field::class, new Widget_Field( 'widget:block-2' ) );
		$this->assertTrue( class_exists( Repair_Runner::class ) );
	}
}
