<?php
/**
 * Shared scan fixtures.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Display;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and disk directly; names describe each test.

/**
 * Builds posts, attachment records and files, and runs scans over them.
 */
abstract class Scan_Test_Case extends \WP_UnitTestCase {

	const PNG = "\x89PNG\r\n\x1a\nrest";

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Database::install();
		$this->clear();
		Scheduler::stop_background();
		update_option( Settings::OPTION, Settings::defaults() );
		wp_mkdir_p( $this->dir() );
	}

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	protected $admin;

	protected function sign_in(): void {
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
		delete_option( Display::FLAG );
		delete_option( Display::MAP );
		delete_option( Results::SUMMARY_OPTION );
	}

	/**
	 * Writes a real picture.
	 *
	 * @param string $name   File name.
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 */
	protected function picture( string $name, int $width = 900, int $height = 600 ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagefilledrectangle( $image, 0, 0, (int) ( $width / 2 ), $height, imagecolorallocate( $image, 200, 30, 30 ) );
		$path = $this->dir() . '/' . $name;
		preg_match( '/jpe?g$/', $name ) ? imagejpeg( $image, $path ) : imagepng( $image, $path );
		return $path;
	}

	protected function working( string $name = 'new.png' ): int {
		$this->picture( $name );
		return $this->attachment( $name );
	}

	protected function id( string $file ): int {
		return (int) $this->image( $file )->id;
	}

	protected function plan( string $action, array $input ): array {
		$id = Repair_Runner::create( $action, $input );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$batch = $this->work( $id );
		$this->assertSame( 'ready', $batch['status'], $batch['state']['error'] );
		return $batch;
	}

	protected function approve( array $batch ): array {
		$this->assertTrue( Repair_Runner::approve( $batch['id'], $batch['plan_hash'] ) );
		return $this->work( $batch['id'] );
	}

	protected function work( int $id ): array {
		for ( $i = 0; $i < 50; $i++ ) {
			if ( 'idle' === Repair_Runner::run( $id, 5 ) ) {
				break;
			}
		}
		return Batches::get( $id );
	}

	protected function repair( string $action, array $input ): array {
		$batch = $this->approve( $this->plan( $action, $input ) );
		$this->assertSame( 'completed', $batch['status'] );
		return $batch;
	}

	protected function ops( int $batch, string $status = '' ): array {
		return Operations::page( $batch, $status, 0, 100 );
	}

	protected function set_setting( string $key, $value ): void {
		update_option( Settings::OPTION, array( $key => $value ) + get_option( Settings::OPTION ) );
	}

	protected function content( int $post ): string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM $wpdb->posts WHERE ID = %d", $post ) );
	}

	protected function row( int $post ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID = %d", $post ), ARRAY_A );
	}

	public function tear_down() {
		$this->clear();
		foreach ( (array) glob( $this->dir() . '/*' ) as $file ) {
			unlink( $file );
		}
		rmdir( $this->dir() );
		parent::tear_down();
	}

	protected function clear(): void {
		global $wpdb;
		foreach ( Database::TABLES as $table ) {
			$wpdb->query( 'DELETE FROM ' . Database::table( $table ) );
		}
	}

	/**
	 * Each run has its own folder, so suites can run at the same time.
	 */
	protected function folder(): string {
		return 'cobif-' . getmypid();
	}

	protected function dir(): string {
		return wp_get_upload_dir()['basedir'] . '/' . $this->folder();
	}

	protected function url( string $file ): string {
		return wp_get_upload_dir()['baseurl'] . '/' . $this->folder() . '/' . $file;
	}

	protected function file( string $name, string $data = self::PNG ): void {
		file_put_contents( $this->dir() . '/' . $name, $data );
	}

	protected function attachment( string $file, array $sizes = array(), array $meta = array() ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
			)
		);
		update_post_meta( $id, '_wp_attached_file', $this->folder() . '/' . $file );
		$meta         += array(
			'width'  => 900,
			'height' => 600,
		);
		$meta['sizes'] = array();
		foreach ( $sizes as $name => $size ) {
			$meta['sizes'][ $name ] = array(
				'file'   => $size,
				'width'  => 300,
				'height' => 200,
			);
		}
		update_post_meta( $id, '_wp_attachment_metadata', $meta );
		return $id;
	}

	protected function post( string $content, array $args = array() ): int {
		global $wpdb;
		$id = self::factory()->post->create( $args );
		$wpdb->update( $wpdb->posts, array( 'post_content' => $content ), array( 'ID' => $id ) );
		return $id;
	}

	protected function finish(): array {
		for ( $i = 0; $i < 200; $i++ ) {
			if ( 'idle' === Runner::run( 5 ) ) {
				break;
			}
		}
		return Scans::latest_finished();
	}

	protected function scan( string $type = 'full', array $custom = array() ): array {
		$scan = Runner::start( $type, $custom );
		$this->assertIsArray( $scan );
		$done = $this->finish();
		$this->assertSame( $scan['id'], $done['id'] );
		$this->assertSame( 'completed', $done['status'] );
		return $done;
	}

	protected function image( string $file ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'images' ) . ' WHERE filename = %s', $file ) );
	}

	protected function status( string $file ): string {
		$row = $this->image( $file );
		return $row ? $row->check_status : 'not found';
	}

	protected function count_rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table( $table ) );
	}
}
