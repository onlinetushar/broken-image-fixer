<?php
/**
 * Repair tests.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Admin\Ignore_Form;
use ContentOcean\BrokenImageFixer\Cleanup;
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Display;
use ContentOcean\BrokenImageFixer\Repairs\Image_Files;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repairs\Suggestions;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Settings;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and disk directly; names describe each test.

/**
 * Whole repairs: preview, approval, change, check and undo.
 */
class Repair_Test extends Scan_Test_Case {

	public function set_up() {
		parent::set_up();
		$this->sign_in();
	}

	private function img( string $file ): string {
		return '<p>Before</p><img src="' . $this->url( $file ) . '" alt="x"><p>After</p>';
	}

	public function test_replace_changes_only_the_image_and_undo_gives_the_original() {
		$new  = $this->working();
		$post = $this->post(
			$this->img( 'lost.png' ),
			array(
				'post_status' => 'publish',
				'post_date'   => '2019-03-01 10:00:00',
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified' => '2019-03-02 10:00:00', 'post_modified_gmt' => '2019-03-02 10:00:00' ), array( 'ID' => $post ) ); // phpcs:ignore WordPress.Arrays
		update_post_meta( $post, '_wp_page_template', 'gone-theme.php' );
		$this->scan();
		$before = $this->row( $post );

		$plan = $this->plan( 'replace', array( 'images' => array( $this->id( 'lost.png' ) ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 1, $plan['total'] );
		$this->assertSame( $before, $this->row( $post ), 'A preview changes nothing.' );

		wp_clear_scheduled_hook( 'do_pings' ); // Left by creating the post.
		$batch = $this->approve( $plan );
		$this->assertSame( array( 1, 0 ), array( $batch['succeeded'], $batch['failed'] ) );
		$after = $this->row( $post );
		$this->assertStringContainsString( $this->url( 'new.png' ), $after['post_content'] );
		$this->assertSame( array_diff_key( $before, array( 'post_content' => 1 ) ), array_diff_key( $after, array( 'post_content' => 1 ) ), 'The modified date and all other columns stay.' );
		$this->assertStringStartsWith( '<p>Before</p><img ', $after['post_content'] );
		$this->assertStringEndsWith( 'alt="x"><p>After</p>', $after['post_content'] );
		$this->assertSame( 'gone-theme.php', get_post_meta( $post, '_wp_page_template', true ) );
		$this->assertFalse( wp_next_scheduled( 'do_pings' ) );
		$this->assertNotFalse( has_action( 'publish_post', '_publish_post_hook' ) );
		$this->assertSame( 'fixed', $this->image( 'lost.png' )->resolution );
		$this->assertSame( 0, Report::count( Report::clean_filters( array() ) ) );
		$this->assertSame( 1, Report::count( Report::clean_filters( array( 'problem' => 'fixed' ) ) ) );

		$undo = $this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( 1, $undo['succeeded'] );
		$this->assertSame( $before, $this->row( $post ) );
		$this->assertCount( 1, $this->ops( $batch['id'], 'undone' ) );
		$this->assertSame( 'open', $this->image( 'lost.png' )->resolution );
		$this->assertSame( 0, $this->plan( 'undo', array( 'batch' => $batch['id'] ) )['total'], 'Nothing is left to undo.' );
	}

	public function test_remove_and_edits_made_after_the_preview() {
		$one = $this->post( $this->img( 'lost.png' ) );
		$two = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$plan = $this->plan( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		$this->assertSame( 2, $plan['total'] );
		wp_update_post( array( 'ID' => $two, 'post_content' => 'New words ' . $this->img( 'lost.png' ) ) ); // phpcs:ignore WordPress.Arrays
		$newer = $this->content( $two );
		$batch = $this->approve( $plan );
		$this->assertSame( '<p>Before</p><p>After</p>', $this->content( $one ) );
		$this->assertSame( $newer, $this->content( $two ) );
		$this->assertSame( array( 1, 1 ), array( $batch['succeeded'], $batch['skipped'] ) );
		$this->assertSame( 'changed_since_preview', $this->ops( $batch['id'], 'conflict' )[0]['message_code'] );
		$this->assertSame( 'open', $this->image( 'lost.png' )->resolution );
	}

	public function test_undo_keeps_newer_work() {
		$post = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$batch = $this->repair( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		wp_update_post( array( 'ID' => $post, 'post_content' => $this->content( $post ) . 'Newer' ) ); // phpcs:ignore WordPress.Arrays
		$plan = $this->plan( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( 0, $plan['total'] );
		$this->assertSame( 'changed_after_repair', $this->ops( $plan['id'] )[0]['message_code'] );
		$this->assertTrue( is_wp_error( Repair_Runner::approve( $plan['id'], $plan['plan_hash'] ) ) );
		$this->assertStringEndsWith( 'Newer', $this->content( $post ) );
	}

	public function test_part_of_a_repair_can_be_undone_in_any_order() {
		$one    = $this->img( 'one.png' );
		$two    = $this->img( 'two.png' );
		$three  = $this->img( 'three.png' );
		$post   = $this->post( $one . 'A' . $two . 'B' . $three );
		$text   = '<p>Before</p><p>After</p>';
		$images = array();
		$this->scan();
		foreach ( array( 'one', 'two', 'three' ) as $name ) {
			$images[] = $this->id( $name . '.png' );
		}
		$batch = $this->repair( 'remove', array( 'images' => $images ) );
		$this->assertSame( $text . 'A' . $text . 'B' . $text, $this->content( $post ) );
		$this->assertSame( 1, $this->count_rows( 'backups' ), 'One backup for one post.' );
		$ops = $this->ops( $batch['id'] );
		$this->repair( 'undo', array( 'batch' => $batch['id'], 'operations' => array( $ops[1]['id'] ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( $text . 'A' . $two . 'B' . $text, $this->content( $post ) );
		$this->repair( 'undo', array( 'batch' => $batch['id'], 'operations' => array( $ops[0]['id'] ) ) ); // phpcs:ignore WordPress.Arrays
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( $one . 'A' . $two . 'B' . $three, $this->content( $post ) );
	}

	public function test_featured_images() {
		$old  = $this->attachment( 'lost.png' );
		$new  = $this->working();
		$post = $this->post( 'x' );
		$gone = $this->post( 'y' );
		update_post_meta( $post, '_thumbnail_id', $old );
		update_post_meta( $gone, '_thumbnail_id', 999999 );
		$this->scan( 'quick' );
		$batch = $this->repair( 'replace', array( 'images' => array( $this->id( 'lost.png' ) ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( (string) $new, get_post_meta( $post, '_thumbnail_id', true ) );
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( (string) $old, get_post_meta( $post, '_thumbnail_id', true ) );

		$deleted = $this->repair( 'remove', array( 'images' => array( $this->id( '' ) ) ) );
		$this->assertSame( 1, $deleted['succeeded'] );
		$this->assertFalse( metadata_exists( 'post', $gone, '_thumbnail_id' ) );
		$this->repair( 'undo', array( 'batch' => $deleted['id'] ) );
		$this->assertSame( '999999', get_post_meta( $gone, '_thumbnail_id', true ) );
	}

	public function test_chosen_places_only() {
		$one = $this->post( $this->img( 'lost.png' ) . $this->img( 'lost.png' ) );
		$two = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$places = Report::places( $this->id( 'lost.png' ), 10 );
		$this->assertCount( 3, $places );
		$this->repair( 'remove', array( 'places' => array( $places[1]->id ) ) );
		$this->assertSame( $this->img( 'lost.png' ) . '<p>Before</p><p>After</p>', $this->content( $one ) );
		$this->assertSame( $this->img( 'lost.png' ), $this->content( $two ) );
	}

	public function test_bulk_repair_by_filter_leaves_other_images() {
		$posts = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$posts[] = $this->post( $this->img( "bulk$i.png" ) . $this->img( 'other.jpg' ) );
		}
		$this->scan();
		$batch = $this->repair( 'remove', array( 'filters' => array( 's' => 'bulk' ) ) );
		$this->assertSame( 25, $batch['succeeded'] );
		foreach ( $posts as $post ) {
			$this->assertSame( '<p>Before</p><p>After</p>' . $this->img( 'other.jpg' ), $this->content( $post ) );
		}
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( $this->img( 'bulk7.png' ) . $this->img( 'other.jpg' ), $this->content( $posts[7] ) );
	}

	public function test_rebuilds_missing_thumbnails_only() {
		$this->picture( 'pic.png' );
		$this->file( 'pic-150x150.png', 'keep me' );
		$id = $this->attachment( 'pic.png', array( 'medium' => 'pic-300x200.png', 'thumbnail' => 'pic-150x150.png' ) ); // phpcs:ignore WordPress.Arrays
		$this->scan();
		$this->assertSame( 'missing_thumbnail', $this->status( 'pic-300x200.png' ) );
		$meta  = wp_get_attachment_metadata( $id );
		$batch = $this->repair( 'regenerate', array( 'images' => array( $this->id( 'pic-300x200.png' ) ) ) );
		$this->assertSame( 1, $batch['succeeded'] );
		$size = getimagesize( $this->dir() . '/pic-300x200.png' );
		$this->assertSame( array( 300, 200, 'image/png' ), array( $size[0], $size[1], $size['mime'] ) );
		$this->assertSame( 'keep me', file_get_contents( $this->dir() . '/pic-150x150.png' ) );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );
		$this->assertSame( 'fixed', $this->image( 'pic-300x200.png' )->resolution );
		$this->assertSame( array(), glob( $this->dir() . '/cobif-*' ), 'No temporary files are left.' );

		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertFileDoesNotExist( $this->dir() . '/pic-300x200.png' );
		$this->assertFileExists( $this->dir() . '/pic.png' );
	}

	public function test_modern_formats_are_rebuilt_in_their_own_format() {
		$made = 0;
		foreach ( array( 'webp', 'avif' ) as $format ) {
			if ( ! function_exists( 'image' . $format ) || ! wp_image_editor_supports( array( 'mime_type' => 'image/' . $format ) ) ) {
				continue;
			}
			$image = imagecreatetruecolor( 900, 600 );
			imagefilledrectangle( $image, 0, 0, 450, 600, imagecolorallocate( $image, 20, 90, 200 ) );
			( 'image' . $format )( $image, $this->dir() . "/modern.$format" );
			$this->attachment( "modern.$format", array( 'medium' => "modern-300x200.$format" ) );
			$this->post( $this->img( "modern-300x200.$format" ) );
			$this->scan();
			$this->assertSame( 'missing_thumbnail', $this->status( "modern-300x200.$format" ) );
			$batch = $this->repair( 'regenerate', array( 'images' => array( $this->id( "modern-300x200.$format" ) ) ) );
			$this->assertSame( 1, $batch['succeeded'], $format );
			$size = wp_getimagesize( $this->dir() . "/modern-300x200.$format" );
			$this->assertSame( array( 300, 200, 'image/' . $format ), array( $size[0], $size[1], $size['mime'] ) );
			++$made;
		}
		if ( ! $made ) {
			$this->markTestSkipped( 'This server has no support for modern formats.' );
		}
	}

	public function test_uploads_in_a_custom_folder_with_its_own_address() {
		$old = $this->dir();
		$top = ABSPATH . 'cobif-media-' . getmypid();
		update_option( 'upload_path', $top );
		update_option( 'upload_url_path', 'https://media.example.test/files' );
		wp_upload_dir( null, false, true );
		$this->assertStringStartsWith( $top, $this->dir() );
		$this->assertStringStartsWith( 'https://media.example.test/files', $this->url( 'a.png' ) );
		wp_mkdir_p( $this->dir() );
		$this->picture( 'pic.png' );
		$this->picture( 'fine é.png' );
		$this->attachment( 'pic.png', array( 'medium' => 'pic-300x200.png' ) );
		$post = $this->post( $this->img( 'pic-300x200.png' ) . $this->img( 'gone.png' ) . $this->img( 'fine%20%C3%A9.png' ) );
		$this->scan();
		$this->assertSame( 'unverified', $this->status( 'gone.png' ), 'Another address may be a different server.' );
		$this->set_setting( 'local_hosts', array( 'media.example.test' ) );
		$this->scan();
		$this->assertSame( 'missing_thumbnail', $this->status( 'pic-300x200.png' ) );
		$this->assertSame( 'broken_local_url', $this->status( 'gone.png' ) );
		$this->assertSame( 'healthy', $this->status( 'fine é.png' ) );

		$rebuilt = $this->repair( 'regenerate', array( 'images' => array( $this->id( 'pic-300x200.png' ) ) ) );
		$this->assertSame( 1, $rebuilt['succeeded'] );
		$this->assertFileExists( $this->dir() . '/pic-300x200.png' );
		$before  = $this->row( $post );
		$removed = $this->repair( 'remove', array( 'images' => array( $this->id( 'gone.png' ) ) ) );
		$this->assertStringNotContainsString( 'gone.png', $this->content( $post ) );
		$this->repair( 'undo', array( 'batch' => $removed['id'] ) );
		$this->assertSame( $before, $this->row( $post ) );
		$this->repair( 'undo', array( 'batch' => $rebuilt['id'] ) );
		$this->assertFileDoesNotExist( $this->dir() . '/pic-300x200.png' );

		array_map( 'unlink', glob( $this->dir() . '/*' ) );
		$folder = $this->dir();
		while ( 0 === strpos( $folder, $top ) ) {
			rmdir( $folder );
			$folder = dirname( $folder );
		}
		delete_option( 'upload_path' );
		delete_option( 'upload_url_path' );
		wp_upload_dir( null, false, true );
		$this->assertSame( $old, $this->dir() );
	}

	public function test_unsafe_or_impossible_rebuilds_are_refused() {
		$this->picture( 'small.png', 100, 80 );
		$this->attachment( 'small.png', array( 'medium' => 'small-300x200.png' ) );
		$this->picture( 'bad.png' );
		$this->attachment( 'bad.png', array( 'medium' => '../../../bad-300x200.png' ) );
		$outside = get_temp_dir() . 'cobif-outside-' . getmypid();
		wp_mkdir_p( $outside );
		symlink( $outside, $this->dir() . '/linked' );
		$this->picture( 'linked/out.png' );
		$this->attachment( 'linked/out.png', array( 'medium' => 'out-300x200.png' ) );
		$this->scan();
		$plan = $this->plan( 'regenerate', array( 'filters' => array( 'problem' => 'missing_thumbnail' ) ) );
		$plan['total'] ? $this->approve( $plan ) : null;
		$codes = array_column( $this->ops( $plan['id'] ), 'message_code' );
		$files = glob( $outside . '/*' );
		array_map( 'unlink', $files );
		rmdir( $outside );
		unlink( $this->dir() . '/linked' );

		$this->assertContains( 'source_too_small', $codes );
		$this->assertCount( 1, $files, 'Nothing is written through a link that leaves uploads.' );
		// A folder in a stored size name is dropped, so the file stays beside its original.
		$this->assertFileExists( $this->dir() . '/bad-300x200.png' );
		$this->assertCount( 1, $this->ops( $plan['id'], 'applied' ) );
	}

	public function test_restore_a_missing_original_and_undo() {
		$id = $this->attachment( 'photo.png', array( 'medium' => 'photo-300x200.png' ) );
		$this->post( $this->img( 'photo.png' ) );
		$this->scan();
		$this->assertSame( 'missing_original', $this->status( 'photo.png' ) );
		$meta  = wp_get_attachment_metadata( $id );
		$tools = new Recorder();
		$image = $this->image( 'photo.png' );

		$fake = $this->dir() . '/upload.tmp';
		file_put_contents( $fake, '<?php echo 1;' );
		$this->assertTrue( is_wp_error( Image_Files::restore( $tools, $image, $fake, false ) ), 'Only real images are accepted.' );
		$this->assertTrue( is_wp_error( Image_Files::restore( $tools, $image, $this->picture( 'wrong.jpg' ), false ) ), 'The type must match.' );
		$this->assertFileDoesNotExist( $this->dir() . '/photo.png' );

		$batch = Image_Files::restore( $tools, $image, $this->picture( 'source.png', 600, 400 ), false );
		$this->assertIsInt( $batch );
		$this->assertFileEquals( $this->dir() . '/source.png', $this->dir() . '/photo.png' );
		$this->assertSame( array( 300, 200 ), array_slice( getimagesize( $this->dir() . '/photo-300x200.png' ), 0, 2 ) );
		$this->assertSame( array( 600, 400 ), array( wp_get_attachment_metadata( $id )['width'], wp_get_attachment_metadata( $id )['height'] ) );
		$this->assertSame( 'fixed', $this->image( 'photo.png' )->resolution );

		$this->repair( 'undo', array( 'batch' => $batch ) );
		$this->assertFileDoesNotExist( $this->dir() . '/photo.png' );
		$this->assertFileDoesNotExist( $this->dir() . '/photo-300x200.png' );
		$this->assertSame( $meta, wp_get_attachment_metadata( $id ) );
		$this->assertSame( 'missing_original', $this->status( 'photo.png' ) );
	}

	public function test_restore_replaces_a_damaged_file_only_when_approved() {
		$this->file( 'bad.png', 'not an image' );
		$this->attachment( 'bad.png' );
		$this->post( $this->img( 'bad.png' ) );
		$this->scan();
		$this->assertSame( 'invalid_image', $this->status( 'bad.png' ) );
		$source = $this->picture( 'source.png' );
		$this->assertTrue( is_wp_error( Image_Files::restore( new Recorder(), $this->image( 'bad.png' ), $source, false ) ) );
		$this->assertSame( 'not an image', file_get_contents( $this->dir() . '/bad.png' ) );
		$batch = Image_Files::restore( new Recorder(), $this->image( 'bad.png' ), $source, true );
		$this->assertFileEquals( $source, $this->dir() . '/bad.png' );
		$this->repair( 'undo', array( 'batch' => $batch ) );
		$this->assertSame( 'not an image', file_get_contents( $this->dir() . '/bad.png' ) );
	}

	public function test_hide_and_placeholder_never_edit_content() {
		$post = $this->post( $this->img( 'lost.png' ) . '<img src="/keep.png">', array( 'post_status' => 'publish' ) );
		$this->scan();
		$before = $this->row( $post );
		$image  = $this->id( 'lost.png' );
		$this->assertTrue( is_wp_error( Repair_Runner::create( 'placeholder', array( 'images' => array( $image ) ) ) ), 'A placeholder must be chosen first.' );
		$hide = $this->repair( 'hide', array( 'images' => array( $image ) ) );
		Display::register();
		$shown = Display::filter( $before['post_content'] );
		$this->assertStringNotContainsString( 'lost.png', $shown );
		$this->assertStringContainsString( 'hidden', $shown );
		$this->assertStringContainsString( '<img src="/keep.png">', $shown );
		$this->assertSame( $before, $this->row( $post ) );

		$this->set_setting( 'placeholder_id', $this->working( 'holder.png' ) );
		$swap = $this->repair( 'placeholder', array( 'images' => array( $image ) ) );
		$this->assertStringContainsString( $this->url( 'holder.png' ), Display::filter( $before['post_content'] ) );
		$this->assertSame( 'changed_after_repair', $this->ops( $this->repair( 'undo', array( 'batch' => $hide['id'] ) )['id'] )[0]['message_code'], 'A newer choice wins.' );
		$this->repair( 'undo', array( 'batch' => $swap['id'] ) );
		$this->assertStringContainsString( 'hidden', Display::filter( $before['post_content'] ) );

		$this->picture( 'lost.png' );
		$this->assertSame( $before['post_content'], Display::filter( $before['post_content'] ), 'A file that came back is shown.' );
		$this->repair( 'show', array( 'images' => array( $image ) ) );
		$this->assertFalse( get_option( Display::FLAG ) );
	}

	public function test_ignored_images_stay_out_of_later_scans() {
		$one = $this->post( $this->img( 'lost.png' ) );
		$two = $this->post( $this->img( 'lost.png' ) );
		$this->post( $this->img( 'more.png' ) );
		$this->scan();
		$batch = $this->repair( 'ignore', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		$count = static function ( $filters = array() ) {
			return Report::count( Report::clean_filters( $filters ) );
		};
		$this->assertSame( array( 1, 1 ), array( $count(), $count( array( 'problem' => 'ignored' ) ) ) );
		$this->scan();
		$this->assertSame( array( 1, 1 ), array( $count(), $count( array( 'problem' => 'ignored' ) ) ) );
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( 2, $count() );

		foreach ( Report::places( $this->id( 'lost.png' ), 5 ) as $place ) {
			if ( (int) $place->object_id === $one ) {
				$this->repair( 'ignore', array( 'places' => array( $place->id ) ) );
			}
		}
		$this->scan();
		$this->assertSame( '1', $this->image( 'lost.png' )->occurrence_count );
		$this->repair( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		$this->assertSame( $this->img( 'lost.png' ), $this->content( $one ), 'Ignored places are not repaired.' );
		$this->assertSame( '<p>Before</p><p>After</p>', $this->content( $two ) );
	}

	public function test_check_again_finds_files_that_came_back() {
		$this->post( $this->img( 'back.png' ) . $this->img( 'lost.png' ) );
		$this->scan();
		$this->picture( 'back.png' );
		$id = Repair_Runner::create( 'recheck', array( 'filters' => array() ) );
		$this->assertIsInt( $id );
		$batch = $this->work( $id );
		$this->assertSame( array( 'completed', 1, 1 ), array( $batch['status'], $batch['succeeded'], $batch['skipped'] ) );
		$this->assertSame( 'healthy', $this->status( 'back.png' ) );
		$this->assertSame( 1, Report::count( Report::clean_filters( array() ) ) );
	}

	public function test_only_the_plan_that_was_shown_can_be_approved_by_its_maker() {
		$this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$input = array( 'images' => array( $this->id( 'lost.png' ) ) );
		$plan  = $this->plan( 'remove', $input );
		$this->assertTrue( is_wp_error( Repair_Runner::approve( $plan['id'], 'wrong' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( is_wp_error( Repair_Runner::approve( $plan['id'], $plan['plan_hash'] ) ) );
		wp_set_current_user( $this->admin );
		$this->assertTrue( is_wp_error( Repair_Runner::resume( $plan['id'] ) ), 'Resuming cannot skip approval.' );
		$newer = $this->plan( 'remove', $input );
		$this->assertNull( Batches::get( $plan['id'] ), 'A newer preview replaces the old one.' );
		$this->assertTrue( Repair_Runner::approve( $newer['id'], $newer['plan_hash'] ) );
		$this->assertTrue( is_wp_error( Repair_Runner::approve( $newer['id'], $newer['plan_hash'] ) ) );
		$this->assertTrue( is_wp_error( Runner::start( 'quick', array() ) ), 'A scan waits for the repair.' );
	}

	public function test_a_failed_preview_cannot_be_resumed() {
		$this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$new = $this->working();
		$id  = Repair_Runner::create( 'replace', array( 'images' => array( $this->id( 'lost.png' ) ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		unlink( $this->dir() . '/new.png' );
		Repair_Runner::run( $id, 5 );
		$this->assertSame( array( 'failed', 'replacement_broken' ), array( Batches::get( $id )['status'], Batches::get( $id )['state']['error'] ) );
		$this->assertTrue( is_wp_error( Repair_Runner::resume( $id ) ) );
	}

	public function test_interrupted_repairs_continue_without_repeating() {
		$post = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$plan = $this->plan( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		Repair_Runner::approve( $plan['id'], $plan['plan_hash'] );
		// The worker saved the post, then died before it could write that down.
		Operations::back_up( $plan['id'], 'post', $post, 'post_content', $this->content( $post ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<p>Before</p><p>After</p>' ), array( 'ID' => $post ) );
		$batch = $this->work( $plan['id'] );
		$this->assertSame( 1, $batch['succeeded'] );
		$this->repair( 'undo', array( 'batch' => $plan['id'] ) );
		$this->assertSame( $this->img( 'lost.png' ), $this->content( $post ) );
	}

	public function test_an_item_that_keeps_crashing_is_skipped() {
		$this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$plan = $this->plan( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		Repair_Runner::approve( $plan['id'], $plan['plan_hash'] );
		$token                  = Batches::lock( $plan['id'] );
		$plan['state']['tries'] = Repair_Runner::TRIES;
		Batches::save( $plan, $token );
		Batches::unlock( $plan['id'], $token );
		$batch = $this->work( $plan['id'] );
		$this->assertSame( array( 'completed', 1 ), array( $batch['status'], $batch['failed'] ) );
		$this->assertSame( 'interrupted', $this->ops( $plan['id'] )[0]['message_code'] );
	}

	public function test_stop_pause_and_resume() {
		$this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$plan = $this->plan( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		Repair_Runner::approve( $plan['id'], $plan['plan_hash'] );
		$this->assertTrue( Repair_Runner::pause( $plan['id'] ) );
		$this->assertSame( 'idle', Repair_Runner::run( $plan['id'], 5 ) );
		$this->assertTrue( Repair_Runner::resume( $plan['id'] ) );
		$this->assertTrue( Repair_Runner::cancel( $plan['id'] ) );
		$this->assertCount( 1, $this->ops( $plan['id'], 'cancelled' ) );
		$this->assertFalse( Repair_Runner::cancel( $plan['id'] ) );
	}

	public function test_content_that_another_plugin_would_change_is_left_alone() {
		$post = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$input   = array( 'images' => array( $this->id( 'lost.png' ) ) );
		$before  = $this->row( $post );
		$meddler = static function ( $content ) {
			return $content . '<!-- added -->';
		};
		add_filter( 'content_save_pre', $meddler );
		$batch = $this->repair( 'remove', $input );
		remove_filter( 'content_save_pre', $meddler );
		$this->assertSame( 'would_change_more', $this->ops( $batch['id'] )[0]['message_code'] );
		$this->assertSame( $before, $this->row( $post ) );

		// A plugin that writes to the post straight after saving is noticed, and the original comes back.
		$writer = static function ( $id ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->posts SET post_content = CONCAT(post_content, '!') WHERE ID = %d", $id ) );
		};
		add_action( 'save_post', $writer );
		$batch = $this->repair( 'remove', $input );
		remove_action( 'save_post', $writer );
		$this->assertSame( 'not_saved_exactly', $this->ops( $batch['id'] )[0]['message_code'] );
		$this->assertSame( $before, $this->row( $post ) );
	}

	public function test_items_being_edited_and_lost_permission() {
		$post = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$input = array( 'images' => array( $this->id( 'lost.png' ) ) );
		update_post_meta( $post, '_edit_lock', time() . ':' . self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$batch = $this->repair( 'remove', $input );
		$this->assertSame( array( 'conflict', 'being_edited' ), array( $this->ops( $batch['id'] )[0]['status'], $this->ops( $batch['id'] )[0]['message_code'] ) );
		delete_post_meta( $post, '_edit_lock' );

		$plan = $this->plan( 'remove', $input );
		Repair_Runner::approve( $plan['id'], $plan['plan_hash'] );
		is_multisite() ? revoke_super_admin( $this->admin ) : null;
		( new \WP_User( $this->admin ) )->set_role( 'editor' );
		wp_set_current_user( 0 );
		Repair_Runner::run( $plan['id'], 5 );
		$this->assertSame( array( 'failed', 'approver_lost_access' ), array( Batches::get( $plan['id'] )['status'], Batches::get( $plan['id'] )['state']['error'] ) );
		$this->assertSame( $this->img( 'lost.png' ), $this->content( $post ) );
	}

	public function test_a_broken_replacement_is_refused() {
		$this->post( $this->img( 'lost.png' ) );
		$this->scan();
		foreach ( array( 0, 999999, $this->attachment( 'also-lost.png' ), $this->post( 'x' ) ) as $id ) {
			$this->assertTrue( is_wp_error( Repair_Runner::create( 'replace', array( 'images' => array( $this->id( 'lost.png' ) ), 'replacement' => $id ) ) ) ); // phpcs:ignore WordPress.Arrays
		}
		$this->assertTrue( is_wp_error( Repair_Runner::create( 'remove', array() ) ) );
		$this->assertTrue( is_wp_error( Repair_Runner::create( 'delete', array( 'images' => array( 1 ) ) ) ) );
	}

	public function test_old_backups_and_logs_are_removed() {
		$post = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$batch = $this->repair( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		Cleanup::run();
		$this->assertSame( 1, $this->count_rows( 'backups' ) );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Database::table( 'backups' ) . " SET expires_at = '2020-01-01 00:00:00'" );
		Cleanup::run();
		$this->assertSame( 0, $this->count_rows( 'backups' ) );
		$plan = $this->plan( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( 'backup_expired', $this->ops( $plan['id'] )[0]['message_code'] );
		$wpdb->query( 'UPDATE ' . Database::table( 'batches' ) . " SET created_at = '2020-01-01 00:00:00', updated_at = '2020-01-01 00:00:00', finished_at = '2020-01-01 00:00:00'" );
		Cleanup::run();
		$this->assertSame( array( 0, 0 ), array( $this->count_rows( 'batches' ), $this->count_rows( 'operations' ) ) );
		$this->assertSame( '<p>Before</p><p>After</p>', $this->content( $post ) );
	}

	public function test_suggestions_are_working_images_only() {
		$this->working( 'photo-1.png' );
		$this->attachment( 'photo-2.png' );
		global $wpdb;
		$wpdb->query( "UPDATE $wpdb->posts p JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' SET p.post_name = REPLACE(SUBSTRING_INDEX(m.meta_value, '/', -1), '.png', '')" );
		$this->post( $this->img( 'photo.png' ) );
		$this->scan();
		$this->assertSame( array( 'photo-1.png' ), array_column( Suggestions::find( new Recorder(), $this->image( 'photo.png' ) ), 'title' ) );
	}

	public function test_rest_routes_need_permission_and_describe_the_repair() {
		$this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$call = function ( $method, $path, $body = array() ) {
			$request = new \WP_REST_Request( $method, '/broken-image-fixer/v1' . $path );
			$request->set_body_params( $body );
			return rest_do_request( $request );
		};
		$body = array( 'action' => 'remove', 'images' => array( $this->id( 'lost.png' ) ) ); // phpcs:ignore WordPress.Arrays
		$made = $call( 'POST', '/repairs', $body );
		$this->assertSame( 200, $made->get_status() );
		$id    = $made->get_data()['id'];
		$ready = $call( 'POST', "/repairs/$id/run" )->get_data();
		$this->assertSame( array( 'ready', 1 ), array( $ready['status'], $ready['total'] ) );
		$this->assertSame( 409, $call( 'POST', "/repairs/$id/approve", array( 'plan' => 'x' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( '/repairs', "/repairs/$id/run", "/repairs/$id/approve", "/repairs/$id/cancel", '/images/1/restore' ) as $path ) {
			$this->assertSame( 403, $call( 'POST', $path, $body + array( 'plan' => $ready['plan'] ) )->get_status(), $path );
		}
		$this->assertSame( 403, $call( 'GET', "/repairs/$id" )->get_status() );
		wp_set_current_user( $this->admin );
		$this->assertSame( 200, $call( 'POST', "/repairs/$id/approve", array( 'plan' => $ready['plan'] ) )->get_status() );
		$done = $call( 'POST', "/repairs/$id/run" )->get_data();
		$this->assertSame( array( 'completed', 1, 1 ), array( $done['status'], $done['succeeded'], $done['done'] ) );
	}

	private function screen( array $query ): string {
		$_GET = $query;
		ob_start();
		( new Admin() )->render();
		$_GET = array();
		return ob_get_clean();
	}

	public function test_screens_show_each_stage_safely() {
		$post = $this->post( $this->img( 'lost.png' ), array( 'post_title' => 'News <b>&</b> "views"' ) );
		$this->scan();
		$image = $this->id( 'lost.png' );
		$list  = $this->screen( array( 'tab' => 'images' ) );
		$this->assertStringContainsString( 'class="cobif-select" value="' . $image . '"', $list );
		$this->assertStringContainsString( '<option value="remove">', $list );
		$this->assertStringNotContainsString( '<option value="placeholder">', $list, 'Not offered before a placeholder is chosen.' );
		$page = $this->screen( array( 'tab' => 'images', 'image' => $image ) ); // phpcs:ignore WordPress.Arrays
		foreach ( array( 'replace', 'remove', 'hide', 'ignore', 'recheck' ) as $action ) {
			$this->assertStringContainsString( 'data-cobif-action="' . $action . '"', $page );
		}
		$this->assertStringContainsString( 'id="cobif-restore"', $page );

		$plan  = $this->plan( 'remove', array( 'images' => array( $image ) ) );
		$query = array( 'tab' => 'history', 'repair' => $plan['id'] ); // phpcs:ignore WordPress.Arrays
		$html  = $this->screen( $query );
		$this->assertStringContainsString( 'id="cobif-approve"', $html );
		$this->assertStringContainsString( '&lt;img src=', $html );
		$this->assertStringNotContainsString( '<img src="' . $this->url( 'lost.png' ), $html, 'Broken images are never loaded.' );
		$this->approve( $plan );
		$html = $this->screen( $query );
		$this->assertStringContainsString( 'data-cobif-action="undo"', $html );
		$this->assertStringContainsString( 'cobif_download_original', $html );
		$this->assertStringContainsString( 'Remove image from content #' . $plan['id'], $this->screen( array( 'tab' => 'history' ) ) );
		$this->assertStringContainsString( 'Recent repairs', $this->screen( array( 'tab' => 'dashboard' ) ) );
		$this->assertStringContainsString( 'no longer exists', $this->screen( array( 'tab' => 'history', 'repair' => 999999 ) ) ); // phpcs:ignore WordPress.Arrays

		$out = fopen( 'php://memory', 'w+' );
		Exporter::write_repair( $out, $plan['id'] );
		rewind( $out );
		fgetcsv( $out, 0, ',', '"', '' );
		$line = fgetcsv( $out, 0, ',', '"', '' );
		$this->assertSame( array( (string) $post, 'lost.png', 'Content', 'Done' ), array( $line[1], $line[2], $line[3], $line[4] ) );
		$this->assertSame( '<img src="' . $this->url( 'lost.png' ) . '" alt="x">', $line[6] );
	}

	public function test_ignored_domains_and_kinds_of_place() {
		$this->post( $this->img( 'lost.png' ) . '<img src="http://ads.example.net/a.jpg">' );
		$this->scan();
		$count = static function ( $problem ) {
			return Report::count( Report::clean_filters( array( 'problem' => $problem ) ) );
		};
		$this->assertSame( array( 1, 1, 0 ), array( $count( '' ), $count( 'external' ), $count( 'ignored' ) ) );
		$this->assertTrue( Ignore_Form::apply( array( 'domain' => 'https://ADS.example.net/path' ) ) );
		$this->assertSame( array( 1, 0, 1 ), array( $count( '' ), $count( 'external' ), $count( 'ignored' ) ) );
		$this->scan();
		$this->assertSame( 0, $count( 'external' ) );
		$this->assertTrue( Ignore_Form::apply( array( 'remove_domain' => 'ads.example.net' ) ) );
		$this->assertSame( 1, $count( 'external' ) );
		foreach ( array( '', 'not a domain', 'a"b', wp_parse_url( home_url(), PHP_URL_HOST ) ) as $bad ) {
			$this->assertFalse( Ignore_Form::apply( array( 'domain' => $bad ) ) );
		}
		$this->assertTrue( Ignore_Form::apply( array( 'save_sources' => '1', 'sources' => array( 'content', 'nonsense' ) ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( array( 0, 1 ), array( $count( '' ), $this->count_rows( 'ignored' ) ) );
		$this->assertTrue( Ignore_Form::apply( array( 'save_sources' => '1' ) ) );
		$this->assertSame( 1, $count( '' ) );
	}

	public function test_totals_stay_exact_for_an_image_used_very_often() {
		$posts = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$posts[] = $this->post( $this->img( 'often.png' ) . $this->img( 'often.png' ) . $this->img( 'once' . $i . '.png' ) );
		}
		$this->scan();
		$totals = function () {
			$row = $this->image( 'often.png' );
			return array( (int) $row->occurrence_count, (int) $row->content_count );
		};
		$this->assertSame( array( 120, 60 ), $totals() );
		$batch = $this->repair( 'remove', array( 'places' => array_slice( array_column( Report::places( $this->id( 'often.png' ), 200 ), 'id' ), 0, 5 ) ) );
		$this->assertSame( array( 115, 58 ), $totals() );
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( array( 120, 60 ), $totals() );
		$this->repair( 'remove', array( 'images' => array( $this->id( 'often.png' ) ) ) );
		$this->assertSame( array( 0, 0 ), $totals() );
		$this->assertSame( 'fixed', $this->image( 'often.png' )->resolution );
	}

	public function test_two_workers_never_share_a_repair() {
		$post = $this->post( $this->img( 'lost.png' ) );
		$this->scan();
		$plan = $this->plan( 'remove', array( 'images' => array( $this->id( 'lost.png' ) ) ) );
		Repair_Runner::approve( $plan['id'], $plan['plan_hash'] );
		$token = Batches::lock( $plan['id'] );
		$this->assertSame( 'busy', Repair_Runner::run( $plan['id'], 5 ) );
		$this->assertSame( $this->img( 'lost.png' ), $this->content( $post ) );
		Batches::unlock( $plan['id'], $token );
		$this->assertSame( 'worked', Repair_Runner::run( $plan['id'], 5 ) );
	}
}
