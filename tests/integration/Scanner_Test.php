<?php
/**
 * Scanner tests.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and disk directly; names describe each test.

/**
 * Whole scans against real posts, records and files.
 */
class Scanner_Test extends Scan_Test_Case {

	public function test_classifies_local_images() {
		$this->file( 'good.png' );
		$this->file( 'fake.png', '<html><body>404</body></html>' );
		$this->file( 'empty.png', '' );
		$this->file( 'photo.png' );
		$this->file( 'big.png' );
		$this->file( 'spaced café.png' );
		$photo = $this->attachment( 'photo.png', array( 'thumbnail' => 'photo-150x150.png' ) );
		$gone  = $this->attachment( 'gone.png', array( 'thumbnail' => 'gone-150x150.png' ) );
		$this->attachment( 'big-scaled.png', array(), array( 'original_image' => 'big.png' ) );
		$deleted = $photo + 100000;
		$post    = $this->post(
			'<img src="' . $this->url( 'good.png' ) . '"><img src="' . $this->url( 'fake.png' ) . '"><img src="' . $this->url( 'empty.png' ) . '">'
			. '<img class="wp-image-' . $photo . '" src="' . $this->url( 'photo-150x150.png' ) . '">'
			. '<img src="' . $this->url( 'photo-99x99.png' ) . '">'
			. '<img src="' . $this->url( 'gone.png' ) . '">'
			. '<img class="wp-image-' . $deleted . '" src="' . $this->url( 'deleted.png' ) . '">'
			. '<img src="' . $this->url( 'nowhere-300x200.png' ) . '">'
			. '<img src="' . $this->url( 'spaced%20caf%C3%A9.png' ) . '">'
			. '<img src="https://other.test/x.png"><img src="/cdn-cgi/image/w=1/y.png">'
		);
		set_post_thumbnail( $post, $gone );

		$scan     = $this->scan();
		$expected = array(
			'good.png'            => 'healthy',
			'spaced café.png'     => 'healthy',
			'fake.png'            => 'invalid_image',
			'empty.png'           => 'invalid_image',
			'photo-150x150.png'   => 'missing_thumbnail',
			'big-scaled.png'      => 'missing_thumbnail',
			'photo-99x99.png'     => 'broken_local_url',
			'gone.png'            => 'missing_original',
			'deleted.png'         => 'missing_attachment',
			'nowhere-300x200.png' => 'broken_local_url',
			'x.png'               => 'unverified',
			'y.png'               => 'unverified',
		);
		foreach ( $expected as $file => $status ) {
			$this->assertSame( $status, $this->status( $file ), $file );
		}
		$this->assertSame( 'old_size', $this->image( 'photo-99x99.png' )->detail );
		$this->assertSame( $photo, (int) $this->image( 'photo-99x99.png' )->attachment_id );
		$this->assertSame( 'not found', $this->status( 'gone-150x150.png' ) );
		$this->assertSame( 8, $scan['broken_found'] );
		$this->assertSame( 8, $scan['summary']['broken'] );
		$this->assertSame( 1, $scan['summary']['affected'] );
	}

	public function test_scan_changes_no_content_or_files() {
		global $wpdb;
		$this->attachment( 'gone.png' );
		$this->post( '<img src="' . $this->url( 'gone.png' ) . '">' );
		$state  = static function () use ( $wpdb ) {
			return md5( wp_json_encode( array( $wpdb->get_results( "SELECT * FROM $wpdb->posts" ), $wpdb->get_results( "SELECT * FROM $wpdb->postmeta" ) ) ) );
		};
		$before = $state();
		$this->scan();
		$this->assertSame( $before, $state() );
		$this->assertSame( array(), glob( $this->dir() . '/*' ) );
	}

	public function test_one_image_in_many_posts_is_stored_and_checked_once() {
		for ( $i = 0; $i < 50; $i++ ) {
			$this->post( '<img src="' . $this->url( 'gone.png' ) . '?v=' . $i . '">' );
		}
		$scan = $this->scan( 'quick' );
		$this->assertSame( 1, $this->count_rows( 'images' ) );
		$this->assertSame( 50, $this->count_rows( 'occurrences' ) );
		$this->assertSame( 1, $scan['images_checked'] );
		$this->assertSame( '50', (string) $this->image( 'gone.png' )->occurrence_count );
		$this->scan( 'quick' );
		$this->assertSame( 1, $this->count_rows( 'images' ) );
		$this->assertSame( 50, $this->count_rows( 'occurrences' ) );
	}

	public function test_quick_scan_matches_missing_files_to_attachments() {
		$this->file( 'photo.png' );
		$id = $this->attachment( 'photo.png', array( 'medium' => 'photo-300x200.png' ) );
		$this->post( '<img src="' . $this->url( 'photo-300x200.png' ) . '">' );
		$this->scan( 'quick' );
		$this->assertSame( 'missing_thumbnail', $this->status( 'photo-300x200.png' ) );
		$this->assertSame( $id, (int) $this->image( 'photo-300x200.png' )->attachment_id );
	}

	public function test_deleted_featured_image_and_gallery_item() {
		$post = $this->post( '[gallery ids="999991"]' );
		update_post_meta( $post, '_thumbnail_id', 999992 );
		$scan = $this->scan( 'quick' );
		$this->assertSame( 2, $scan['summary']['statuses']['missing_attachment'] );
	}

	public function test_post_status_and_type_choices_are_respected() {
		register_post_type( 'cobif_story', array( 'public' => true ) );
		$this->post( '<img src="' . $this->url( 'live.png' ) . '">' );
		$this->post( '<img src="' . $this->url( 'draft.png' ) . '">', array( 'post_status' => 'draft' ) );
		$this->post( '<img src="' . $this->url( 'story.png' ) . '">', array( 'post_type' => 'cobif_story' ) );
		$this->scan( 'quick' );
		$this->assertSame( array( 'broken_local_url', 'not found', 'not found' ), array( $this->status( 'live.png' ), $this->status( 'draft.png' ), $this->status( 'story.png' ) ) );
		$this->scan( 'full' );
		$this->assertSame( array( 'broken_local_url', 'broken_local_url' ), array( $this->status( 'draft.png' ), $this->status( 'story.png' ) ) );
		$this->assertWPError( Runner::start( 'custom', array( 'sources' => array( 'nonsense' ) ) ) );
		$this->assertWPError( Runner::start( 'custom', array( 'sources' => array( 'content' ), 'post_types' => array( 'revision' ), 'statuses' => array( 'published' ) ) ) ); // phpcs:ignore WordPress.Arrays
	}

	public function test_restored_file_edited_post_and_deleted_post_are_updated() {
		$id     = $this->attachment( 'back.png' );
		$edited = $this->post( '<img src="' . $this->url( 'back.png' ) . '"><img src="' . $this->url( 'old.png' ) . '">' );
		$binned = $this->post( '<img src="' . $this->url( 'binned.png' ) . '">' );
		$scan   = $this->scan();
		$this->assertSame( 3, $scan['summary']['broken'] );

		$this->file( 'back.png' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_content' => '<img src="' . $this->url( 'back.png' ) . '">' ), array( 'ID' => $edited ) );
		wp_trash_post( $binned );
		// A Media Library scan alone also corrects images used in content.
		$this->scan( 'custom', array( 'sources' => array( 'media' ) ) );
		$this->assertSame( 'healthy', $this->status( 'back.png' ) );
		$scan = $this->scan();
		$this->assertSame( 0, $scan['summary']['broken'] );
		$this->assertGreaterThan( 0, $id );
	}

	public function test_offloaded_media_is_never_called_broken() {
		$this->attachment( 'remote.png' );
		$this->post( '<img src="' . $this->url( 'remote.png' ) . '"><img src="' . $this->url( 'unknown.png' ) . '">' );
		$move = static function ( $url ) {
			return str_replace( 'example.org', 'bucket.example.net', $url );
		};
		add_filter( 'wp_get_attachment_url', $move );
		$this->scan();
		$this->assertSame( 'unverified', $this->status( 'remote.png' ) );
		add_filter( 'cobif_media_offloaded', '__return_true' );
		$this->scan();
		$this->assertSame( 'unverified', $this->status( 'unknown.png' ) );
	}

	public function test_symlink_outside_approved_folders_is_not_read() {
		$outside = tempnam( sys_get_temp_dir(), 'cobif' );
		file_put_contents( $outside, self::PNG );
		symlink( $outside, $this->dir() . '/link.png' );
		$this->post( '<img src="' . $this->url( 'link.png' ) . '">' );
		$this->scan( 'quick' );
		unlink( $outside );
		$this->assertSame( 'outside_folders', $this->image( 'link.png' )->detail );
	}

	public function test_damaged_text_does_not_stop_a_scan() {
		$this->post( "<img src=\"" . $this->url( "bad%FFname.png" ) . "\"><img src=\"" . $this->url( 'x' ) . "\xF0\x9F\x98\x80.png\"><img src=\"http:///\"><img src=\"" . $this->url( str_repeat( 'n', 400 ) . '.png' ) . '">' ); // phpcs:ignore Squiz.Strings.DoubleQuoteUsage
		$scan = $this->scan( 'quick' );
		$this->assertSame( 0, $scan['state']['skip_count'] );
		$this->assertSame( 4, $scan['images_checked'] );
	}

	public function test_only_one_scan_can_be_active() {
		$this->assertIsArray( Runner::start( 'quick' ) );
		$this->assertSame( 'cobif_scan_active', Runner::start( 'full' )->get_error_code() );
		// Even if two requests both passed the first check, the database refuses the second.
		$this->assertSame( 0, Scans::create( 'full', array(), array( 'phases' => array( 'content' ) ), 0 ) );
		$this->assertSame( 1, $this->count_rows( 'scans' ) );
	}

	public function test_a_second_worker_waits_and_an_expired_lock_is_taken_over() {
		global $wpdb;
		$this->post( '<img src="' . $this->url( 'a.png' ) . '">' );
		$id    = Runner::start( 'quick' )['id'];
		$first = Scans::lock( $id );
		$this->assertNotSame( '', $first );
		$this->assertSame( 'busy', Runner::run( 5 ) );
		$wpdb->update( Database::table( 'scans' ), array( 'lock_expires' => '2020-01-01 00:00:00' ), array( 'id' => $id ) );
		$this->assertSame( 'worked', Runner::run( 5 ) );
		$this->assertSame( '', Scans::save( Scans::get( $id ), $first ), 'The old worker must not overwrite progress.' );
		$this->assertSame( 'completed', $this->finish()['status'] );
	}

	public function test_repeating_a_batch_after_a_crash_adds_no_duplicates() {
		global $wpdb;
		update_option( Settings::OPTION, array( 'content_batch' => 5 ) + Settings::defaults() );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->post( '<img src="' . $this->url( "n$i.png" ) . '"><img src="' . $this->url( 'same.png' ) . '">' );
		}
		$id     = Runner::start( 'quick' )['id'];
		$before = $wpdb->get_row( 'SELECT cursor_state, items_done, images_found, images_checked, broken_found FROM ' . Database::table( 'scans' ), ARRAY_A );
		Runner::run( 5, 1 );
		$this->assertGreaterThan( 0, $this->count_rows( 'occurrences' ) );
		// The results were saved but the progress was not, as in a crash between the two.
		$wpdb->update( Database::table( 'scans' ), $before, array( 'id' => $id ) );
		$done = $this->finish();
		$this->assertSame( 24, $this->count_rows( 'occurrences' ) );
		$this->assertSame( 13, $this->count_rows( 'images' ) );
		$this->assertSame( array( 24, 13, 13, 12 ), array( $done['images_found'], $done['images_checked'], $done['broken_found'], $done['items_done'] ) );
	}

	public function test_one_damaged_item_is_skipped_and_reported() {
		$ids = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$ids[] = $this->post( '<img src="' . ( 6 === $i ? 'relative.png' : $this->url( "n$i.png" ) ) . '">' );
		}
		$fail = static function () {
			throw new \Exception( 'Broken by another plugin' );
		};
		add_filter( 'post_link', $fail );
		$done = $this->scan( 'quick' );
		remove_filter( 'post_link', $fail );
		$this->assertSame( array( $ids[6] ), $done['state']['skipped'] );
		$this->assertSame( 9, $this->count_rows( 'occurrences' ) );
	}

	public function test_database_failure_stops_the_scan_and_can_be_resumed() {
		global $wpdb;
		$this->post( '<img src="' . $this->url( 'a.png' ) . '">' );
		$id    = Runner::start( 'quick' )['id'];
		$break = static function ( $sql ) {
			return 0 === strpos( $sql, 'INSERT INTO `' . Database::table( 'images' ) ) ? 'INSERT INTO cobif_no_such_table VALUES (1)' : $sql;
		};
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		for ( $i = 0; $i < 10; $i++ ) {
			Runner::run( 5 );
		}
		$wpdb->suppress_errors( false );
		remove_filter( 'query', $break );
		$scan = Scans::get( $id );
		$this->assertSame( array( 'failed', 'database', 0 ), array( $scan['status'], $scan['last_error'], $scan['items_done'] ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertTrue( Runner::resume( $id ) );
		$this->assertSame( 'completed', $this->finish()['status'] );
		$this->assertSame( 'broken_local_url', $this->status( 'a.png' ) );
	}

	public function test_pause_step_resume_and_cancel() {
		update_option( Settings::OPTION, array( 'content_batch' => 5 ) + Settings::defaults() );
		$this->post( '<img src="' . $this->url( 'keep.png' ) . '">' );
		$this->scan( 'quick' );
		for ( $i = 0; $i < 30; $i++ ) {
			$this->post( '<img src="' . $this->url( "n$i.png" ) . '">' );
		}
		$id = Runner::start( 'quick' )['id'];
		$this->assertNotFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertTrue( Runner::pause( $id ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertSame( 'idle', Runner::run( 5 ) );
		$this->assertTrue( Runner::step( $id ) );
		$scan = Scans::get( $id );
		$this->assertSame( array( 'paused', 5 ), array( $scan['status'], $scan['items_done'] ) );
		$this->assertTrue( Runner::resume( $id ) );
		$this->assertTrue( Runner::cancel( $id ) );
		$this->assertFalse( Runner::pause( $id ) );
		$done = $this->finish();
		$this->assertSame( 'cancelled', $done['status'] );
		$this->assertSame( 5, $done['items_done'] );
		$this->assertSame( 'broken_local_url', $this->status( 'keep.png' ) );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
		$this->assertIsArray( Runner::start( 'quick' ) );
	}

	public function test_background_task_finishes_a_scan_without_a_browser() {
		$this->post( '<img src="' . $this->url( 'a.png' ) . '">' );
		Runner::start( 'quick' );
		do_action( Scheduler::HOOK ); // phpcs:ignore WordPress.NamingConventions
		$this->assertSame( 'completed', Scans::latest_finished()['status'] );
		$this->assertFalse( wp_next_scheduled( Scheduler::HOOK ) );
	}

	public function test_api_permissions_and_flow() {
		$this->post( '<img src="' . $this->url( 'a.png' ) . '">' );
		$call = static function ( $method, $path, $body = array() ) {
			$request = new \WP_REST_Request( $method, '/broken-image-fixer/v1' . $path );
			$request->set_body_params( $body );
			return rest_do_request( $request );
		};
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $call( 'POST', '/scans', array( 'type' => 'quick' ) )->get_status() );
		$this->assertSame( 403, $call( 'GET', '/scans/current' )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $call( 'POST', '/scans/1/cancel' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 400, $call( 'POST', '/scans', array( 'type' => 'evil' ) )->get_status() );
		$this->assertSame( 404, $call( 'POST', '/scans/99999/run' )->get_status() );
		$id = $call( 'POST', '/scans', array( 'type' => 'quick' ) )->get_data()['id'];
		$this->assertSame( 409, $call( 'POST', '/scans', array( 'type' => 'quick' ) )->get_status() );
		$this->assertSame( 409, $call( 'POST', "/scans/$id/resume" )->get_status() );
		$data = $call( 'POST', "/scans/$id/run" )->get_data();
		$this->assertSame( array( 'completed', 1 ), array( $data['status'], $data['broken'] ) );
		$this->assertStringNotContainsString( wp_normalize_path( ABSPATH ), wp_json_encode( $data ) );
	}

	public function test_schema_upgrade_from_version_one_keeps_data() {
		global $wpdb;
		$scans  = Database::table( 'scans' );
		$images = Database::table( 'images' );
		$wpdb->query( "ALTER TABLE $scans DROP KEY active, DROP COLUMN active, DROP COLUMN summary" );
		$wpdb->query( "ALTER TABLE $images DROP COLUMN detail" );
		$wpdb->query( "INSERT INTO $images (ref_hash, url) VALUES ('x', 'kept')" );
		update_option( Database::VERSION_OPTION, 1 );
		Database::maybe_upgrade();
		$this->assertSame( 'kept', $wpdb->get_var( "SELECT url FROM $images WHERE detail = ''" ) );
		$this->assertSame( array( 'active', 'summary' ), array_values( array_intersect( $wpdb->get_col( "DESC $scans" ), array( 'active', 'summary' ) ) ) );
		$this->assertSame( Database::SCHEMA_VERSION, (int) get_option( Database::VERSION_OPTION ) );
	}
}
