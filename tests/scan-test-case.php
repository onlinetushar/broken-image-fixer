<?php
/**
 * Shared scan fixtures.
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
