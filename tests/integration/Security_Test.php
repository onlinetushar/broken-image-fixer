<?php
/**
 * Tests for access, unsafe input and failures while writing files.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Repairs\Image_Files;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Rest_Controller;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, WordPress.PHP, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and disk directly; names describe each test.

/**
 * Tries what an attacker or a full disk would do.
 */
final class Security_Test extends Scan_Test_Case {

	public function set_up() {
		parent::set_up();
		$this->sign_in();
	}

	public function test_every_route_refuses_everyone_but_administrators() {
		$readers = array();
		$tried   = 0;
		foreach ( rest_get_server()->get_routes( Rest_Controller::SPACE ) as $route => $handlers ) {
			if ( '/' . Rest_Controller::SPACE === $route ) {
				continue; // The list of routes that WordPress adds.
			}
			$path = preg_replace( array( '/\(\?P<id>[^)]+\)/', '/\(\?P<command>(\w+)[^)]*\)/' ), array( '1', '$1' ), $route );
			foreach ( $handlers as $handler ) {
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					foreach ( array( '', 'subscriber', 'contributor', 'author', 'editor' ) as $role ) {
						wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
						$request = new \WP_REST_Request( $method, $path );
						$request->set_body_params( array( 'type' => 'full', 'action' => 'remove', 'plan' => 'x' ) ); // phpcs:ignore WordPress.Arrays
						$this->assertSame( $role ? 403 : 401, rest_do_request( $request )->get_status(), "$method $path as $role" );
						++$tried;
					}
					if ( 'GET' === $method ) {
						$readers[] = $path;
					}
				}
			}
		}
		$this->assertGreaterThanOrEqual( 45, $tried );
		sort( $readers );
		$space = '/' . Rest_Controller::SPACE;
		$this->assertSame( array( "$space/images/1/places", "$space/repairs/1", "$space/scans/current" ), $readers, 'Only these may be opened with a plain link, and they change nothing.' );
		$this->assertSame( 0, $this->count_rows( 'scans' ) + $this->count_rows( 'batches' ) );
	}

	public function test_every_form_and_download_needs_permission_and_its_own_nonce() {
		( new Admin() )->register();
		$hooks = array_values( preg_grep( '/^(?:admin_post|wp_ajax)_.*cobif/', array_keys( $GLOBALS['wp_filter'] ) ) );
		$this->assertCount( 9, $hooks );
		$this->assertSame( array(), preg_grep( '/nopriv/', $hooks ), 'Visitors have no way in.' );
		$opens  = static function ( $hook ) {
			ob_start();
			try {
				do_action( $hook );
				return true;
			} catch ( \WPDieException $error ) {
				return false;
			} finally {
				ob_end_clean();
			}
		};
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( $hooks as $hook ) {
			$action = substr( $hook, strlen( 'admin_post_' ) );
			wp_set_current_user( $editor );
			$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
			$this->assertFalse( $opens( $hook ), "$hook as editor" );
			wp_set_current_user( $this->admin );
			unset( $_REQUEST['_wpnonce'] );
			$this->assertFalse( $opens( $hook ), "$hook without a nonce" );
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'another_action' );
			$this->assertFalse( $opens( $hook ), "$hook with the nonce of another form" );
		}
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_hostile_filters_never_reach_the_database_as_code() {
		global $wpdb;
		$this->post( '<img src="' . $this->url( 'lost.png' ) . '">' );
		$this->scan();
		$wpdb->last_error = '';
		foreach ( array( "' OR 1=1 -- ", '") OR SLEEP(5)#', '%s %d %1$s %i', '\\', "\0'", '{abc}%', str_repeat( '%', 500 ), '𝕏’é' ) as $value ) {
			foreach ( array( 'problem', 'source', 'post_type', 'domain', 'from', 'to', 's' ) as $name ) {
				foreach ( 's' === $name ? array_keys( Report::search_fields() ) : array( 'file' ) as $by ) {
					$filters = Report::clean_filters( array( $name => $value, 'by' => $by ) ); // phpcs:ignore WordPress.Arrays
					Report::page( $filters, "id; DROP TABLE x -- $value", true, 5, 0 );
					$count = Report::count( $filters );
					$this->assertSame( '', $wpdb->last_error, "$name $by $value" );
					$this->assertLessThanOrEqual( 1, $count );
					if ( in_array( $name, array( 'domain', 's' ), true ) && preg_match( '/OR/', $value ) ) {
						$this->assertSame( 0, $count, "$name $value" );
					}
				}
			}
		}
		$this->assertSame( 1, $this->count_rows( 'images' ) );
	}

	public function test_malformed_uploads_are_refused_politely() {
		$this->post( '<img src="' . $this->url( 'lost.png' ) . '">' );
		$this->scan();
		$send = function ( $files ) {
			$request = new \WP_REST_Request( 'POST', '/' . Rest_Controller::SPACE . '/images/' . $this->id( 'lost.png' ) . '/restore' );
			$request->set_file_params( $files );
			return rest_do_request( $request )->get_status();
		};
		$this->file( 'shell.php', '<?php echo 1;' );
		$bad = $this->dir() . '/shell.php';
		$this->assertSame( 400, $send( array() ) );
		$this->assertSame( 400, $send( array( 'file' => array( 'name' => array( 'a.png' ), 'tmp_name' => array( $bad ), 'size' => array( 9 ), 'error' => array( 0 ) ) ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 400, $send( array( 'file' => array( 'name' => 'a.png', 'tmp_name' => $bad, 'size' => 9, 'error' => 0 ) ) ), 'A path that was not uploaded.' ); // phpcs:ignore WordPress.Arrays
		$this->assertFileExists( $bad );
		$this->assertFileDoesNotExist( $this->dir() . '/lost.png' );
	}

	public function test_photo_details_survive_a_restore_and_its_undo_exactly() {
		$meta = array( 'image_meta' => array( 'caption' => 'C:\\photos\\new "x"', 'credit' => 'Café' ) ); // phpcs:ignore WordPress.Arrays
		$id   = $this->attachment( 'photo.png', array(), $meta );
		update_post_meta( $id, '_wp_attachment_metadata', wp_slash( array( 'width' => 900, 'height' => 600, 'sizes' => array() ) + $meta ) ); // phpcs:ignore WordPress.Arrays
		$before = wp_get_attachment_metadata( $id );
		$this->assertSame( $meta['image_meta'], $before['image_meta'] );
		$this->scan();
		$batch = Image_Files::restore( new Recorder(), $this->image( 'photo.png' ), $this->picture( 'source.png', 60, 40 ), false );
		$this->assertIsInt( $batch );
		$this->assertSame( array( 60, $meta['image_meta'] ), array( wp_get_attachment_metadata( $id )['width'], wp_get_attachment_metadata( $id )['image_meta'] ) );
		$this->repair( 'undo', array( 'batch' => $batch ) );
		$this->assertSame( $before, wp_get_attachment_metadata( $id ) );
	}

	public function test_a_folder_that_cannot_be_written_never_loses_a_file() {
		$source = $this->picture( 'source.png' );
		$this->file( 'bad.png', 'not an image' );
		$this->attachment( 'bad.png' );
		$this->scan();
		$image = $this->image( 'bad.png' );
		chmod( $this->dir(), 0555 );
		if ( is_writable( $this->dir() ) ) {
			chmod( $this->dir(), 0755 );
			$this->markTestSkipped( 'This user can write everywhere.' );
		}
		$failed = Image_Files::restore( new Recorder(), $image, $source, true );
		chmod( $this->dir(), 0755 );
		$this->assertTrue( is_wp_error( $failed ) );
		$this->assertSame( 'not an image', file_get_contents( $this->dir() . '/bad.png' ) );

		$batch = Image_Files::restore( new Recorder(), $image, $source, true );
		$this->assertIsInt( $batch );
		chmod( $this->dir(), 0555 );
		$undo = $this->approve( $this->plan( 'undo', array( 'batch' => $batch ) ) );
		chmod( $this->dir(), 0755 );
		$this->assertSame( array( 0, 1 ), array( $undo['succeeded'], $undo['failed'] ) );
		$this->assertSame( 'not_writable', $this->ops( $undo['id'] )[0]['message_code'] );
		$this->assertFileEquals( $source, $this->dir() . '/bad.png' );
		$this->assertSame( array(), glob( $this->dir() . '/*.tmp' ) );

		$this->repair( 'undo', array( 'batch' => $batch ) );
		$this->assertSame( 'not an image', file_get_contents( $this->dir() . '/bad.png' ) );
	}

	public function test_only_paths_inside_uploads_are_safe_however_the_folder_is_written() {
		$check = new \ReflectionMethod( Image_Files::class, 'is_inside_uploads' );
		if ( PHP_VERSION_ID < 80100 ) {
			$check->setAccessible( true );
		}
		$this->file( 'a.png' );
		$uploads = wp_get_upload_dir()['basedir'];
		$odd     = $uploads . '/../' . basename( $uploads );
		$filter  = static function ( $dirs ) use ( $odd ) {
			return array( 'basedir' => $odd ) + $dirs;
		};
		$inside  = static function ( $path ) use ( $check ) {
			return $check->invoke( null, new Recorder(), $path );
		};
		foreach ( array( $uploads, $odd ) as $base ) {
			$folder = $base . '/' . $this->folder();
			$this->assertTrue( $inside( "$folder/a.png" ) );
			$this->assertTrue( $inside( "$folder/new.png" ) );
			$this->assertFalse( $inside( "$folder/../{$this->folder()}/a.png" ) );
			$this->assertFalse( $inside( "$base/../../wp-config.php" ) );
			$this->assertFalse( $inside( "$folder/a.png\0.php" ) );
			$this->assertFalse( $inside( $base . '-other/a.png' ) );
			$this->assertFalse( $inside( '/etc/passwd' ) );
			add_filter( 'upload_dir', $filter );
		}
		remove_filter( 'upload_dir', $filter );
	}

	public function test_stored_objects_are_never_created() {
		$this->assertNull( Fields::find( 'post', 1, 'x' )::unpack( serialize( new \ArrayObject( array( 1 ) ) ) ) );
		$this->assertNull( Fields::find( 'post', 1, 'x' )::unpack( 'a:1:{i:0;O:8:"Unknown1":0:{}}' ) );
	}
}
