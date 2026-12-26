<?php
/**
 * Report tests.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Settings;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Names describe each test.

/**
 * Filters, search, places, exports and screens.
 */
class Report_Test extends Scan_Test_Case {

	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	private function names( array $input ): array {
		$filters = Report::clean_filters( $input );
		$names   = wp_list_pluck( Report::page( $filters, 'filename', false, 100, 0 ), 'filename' );
		$this->assertSame( count( $names ), Report::count( $filters ) );
		return $names;
	}

	private function log_in(): void {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	private function render( array $query ): string {
		$_GET = array( 'tab' => 'images' ) + $query;
		set_current_screen( 'media_page_broken-image-fixer' );
		ob_start();
		( new Admin() )->render();
		return (string) ob_get_clean();
	}

	private function csv( array $filters = array() ): array {
		$out = fopen( 'php://memory', 'w+' );
		Exporter::write_csv( $out, Report::clean_filters( $filters ) );
		rewind( $out );
		$this->assertSame( "\xEF\xBB\xBF", fread( $out, 3 ) );
		$rows = array();
		while ( true ) {
			$row = fgetcsv( $out, 0, ',', '"', '' );
			if ( ! $row ) {
				break;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	public function test_filters_and_search() {
		register_post_type( 'cobif_story', array( 'public' => true ) );
		$this->file( 'main.png' );
		$media = $this->attachment( 'main.png', array( 'medium' => 'main-300x200.png' ) );
		$lost  = $this->attachment( 'lost.png' );
		$first = $this->post( '<img src="' . $this->url( 'café 100%.png' ) . '"><img src="https://cdn.other.test/ext.png"><img src="/cdn-cgi/y.png">', array( 'post_title' => 'Budget "special" 50% off' ) );
		$this->post( '<p style="background:url(' . $this->url( 'bg.png' ) . ')"></p>', array( 'post_type' => 'cobif_story' ) );
		set_post_thumbnail( $first, $lost );
		$this->scan();

		$this->assertSame( array( 'bg.png', 'café 100%.png', 'lost.png', 'main-300x200.png' ), $this->names( array() ) );
		$this->assertSame( array( 'lost.png' ), $this->names( array( 'problem' => 'missing_original' ) ) );
		$this->assertSame( array( 'ext.png' ), $this->names( array( 'problem' => 'external' ) ) );
		$this->assertSame( array( 'y.png' ), $this->names( array( 'problem' => 'unverified' ) ) );
		$this->assertSame( array( 'ext.png' ), $this->names( array( 'problem' => 'external', 'domain' => 'https://CDN.other.test/x?y' ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( array( 'bg.png' ), $this->names( array( 'source' => 'css' ) ) );
		$this->assertSame( array( 'lost.png' ), $this->names( array( 'source' => 'featured' ) ) );
		$this->assertSame( array( 'lost.png', 'main-300x200.png' ), $this->names( array( 'source' => 'media' ) ) );
		$this->assertSame( array( 'bg.png' ), $this->names( array( 'post_type' => 'cobif_story' ) ) );
		$this->assertSame( array(), $this->names( array( 'source' => 'featured', 'post_type' => 'cobif_story' ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertCount( 4, $this->names( array( 'from' => wp_date( 'Y-m-d' ), 'to' => wp_date( 'Y-m-d' ) ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( array(), $this->names( array( 'to' => '2020-01-01' ) ) );

		$this->assertSame( array( 'café 100%.png' ), $this->names( array( 's' => 'café' ) ) );
		$this->assertSame( array( 'café 100%.png' ), $this->names( array( 's' => '100%' ) ) );
		$this->assertSame( array( 'café 100%.png' ), $this->names( array( 's' => $this->url( 'café' ) ) ) );
		$this->assertSame( array(), $this->names( array( 's' => "' OR 1=1 -- " ) ) );
		$this->assertSame( array( 'café 100%.png', 'lost.png' ), $this->names( array( 's' => '"special" 50%', 'by' => 'title' ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( array( 'main-300x200.png' ), $this->names( array( 's' => (string) $media, 'by' => 'attachment' ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( array( 'café 100%.png', 'lost.png' ), $this->names( array( 's' => (string) $first, 'by' => 'post' ) ) ); // phpcs:ignore WordPress.Arrays
	}

	public function test_bad_filter_values_are_dropped() {
		$clean = Report::clean_filters( array( 'problem' => 'x', 'source' => array( 'a' ), 'from' => '2024-02-31', 'to' => 'now', 'by' => 'evil', 's' => array() ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 'file', $clean['by'] );
		unset( $clean['by'] );
		$this->assertSame( '', implode( '', $clean ) );
		$this->assertSame( array(), Report::page( Report::clean_filters( array() ), 'id; DROP TABLE x', true, 10, 0 ) );
	}

	public function test_one_image_is_one_row_with_every_place() {
		$this->log_in();
		$image = $this->url( 'gone.png' );
		for ( $i = 0; $i < 53; $i++ ) {
			$this->post( '<img src="' . $image . '">', array( 'post_title' => "Story <b>$i</b> & more" ) );
		}
		$this->scan( 'quick' );
		$this->assertSame( array( 'gone.png' ), $this->names( array() ) );
		$html = $this->render( array() );
		$this->assertStringContainsString( '53 places', $html );
		$this->assertStringNotContainsString( 'src="' . $image, $html, 'A broken image must never be requested.' );

		$id    = (int) $this->image( 'gone.png' )->id;
		$page  = $this->render( array( 'image' => $id, 'paged' => 2 ) ); // phpcs:ignore WordPress.Arrays
		$reply = rest_do_request( new \WP_REST_Request( 'GET', "/broken-image-fixer/v1/images/$id/places" ) )->get_data();
		$this->assertSame( 3, substr_count( $page, 'class="description">#' ) );
		$this->assertSame( array( 53, 10 ), array( $reply['total'], count( $reply['places'] ) ) );
		$this->assertSame( 'Story 0 & more', $reply['places'][0]['title'] );
		$this->assertStringContainsString( 'action=edit', $reply['places'][0]['edit'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', "/broken-image-fixer/v1/images/$id/places" ) )->get_status() );
	}

	public function test_screen_escapes_what_it_shows() {
		$this->log_in();
		$this->post( '<img src="' . $this->url( 'x&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;.png' ) . '">', array( 'post_title' => '<script>alert(2)</script>' ) );
		$this->scan( 'quick' );
		$html = $this->render( array( 's' => '"><script>alert(3)</script>' ) ) . $this->render( array() );
		$this->assertStringNotContainsString( '<script>alert', $html );
	}

	public function test_empty_and_clean_states() {
		$this->log_in();
		$this->assertStringContainsString( 'No scan yet', $this->render( array() ) );
		$this->scan( 'quick' );
		$this->assertStringContainsString( 'No broken images found', $this->render( array() ) );
		$this->assertStringContainsString( 'No images match', $this->render( array( 's' => 'zzz' ) ) );
		$this->assertStringContainsString( 'no longer in the results', $this->render( array( 'image' => '99999' ) ) );
	}

	public function test_results_can_be_viewed_before_the_first_scan_ends() {
		update_option( Settings::OPTION, array( 'content_batch' => 5 ) + Settings::defaults() );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->post( '<img src="' . $this->url( "n$i.png" ) . '">' );
		}
		Runner::start( 'quick' );
		Runner::run( 5, 1 );
		$this->assertCount( 5, $this->names( array() ) );
		$this->finish();
		$this->assertCount( 12, $this->names( array() ) );
	}

	public function test_csv_lists_every_place_safely_and_follows_filters() {
		$this->post( '<img src="' . $this->url( '=cmd.png' ) . '"><img src="' . $this->url( 'café.png' ) . '">', array( 'post_title' => '=HYPERLINK("http://x","y")' ) );
		$this->post( '<img src="' . $this->url( 'café.png' ) . '">', array( 'post_title' => 'Commas, "quotes"\\\\' ) );
		$this->scan( 'quick' );
		$rows = $this->csv();
		$this->assertCount( 4, $rows );
		$this->assertSame( array( 13 ), array_values( array_unique( array_map( 'count', $rows ) ) ) );
		$this->assertSame( "'=cmd.png", $rows[1][0] );
		$this->assertSame( "'=HYPERLINK(\"http://x\",\"y\")", $rows[1][10] );
		$this->assertSame( 'Commas, "quotes"\\', $rows[3][10] );
		$this->assertCount( 3, $this->csv( array( 's' => 'café' ) ) );
		foreach ( array( '+1', '-1', '@x', "\t=1", ' =1' ) as $cell ) {
			$this->assertSame( "'" . $cell, Exporter::safe_cell( $cell ) );
		}
	}

	public function test_downloads_need_permission_and_a_valid_link() {
		foreach ( array( 'csv', 'json' ) as $method ) {
			$this->log_in();
			$_REQUEST['_wpnonce'] = 'bad';
			foreach ( array( 'nonce', 'role' ) as $case ) {
				if ( 'role' === $case ) {
					wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
				}
				try {
					Exporter::$method();
					$this->fail( "$method allowed a bad $case." );
				} catch ( \WPDieException $e ) {
					$this->addToAssertionCount( 1 );
				}
			}
		}
	}

	public function test_history_and_json_summary() {
		$this->log_in();
		$this->post( '<img src="' . $this->url( 'a.png' ) . '">' );
		$this->scan( 'quick' );
		$last = $this->scan( 'full' );
		$this->assertSame( array( 'full', 'quick' ), wp_list_pluck( Scans::history( 10 ), 'type' ) );
		$data = Exporter::describe( $last );
		$this->assertSame( array( 'full', 1, 1 ), array( $data['type'], $data['broken_found'], $data['site_totals_then']['broken'] ) );
		$this->assertStringNotContainsString( wp_normalize_path( ABSPATH ), wp_json_encode( $data ) );
		$_GET = array( 'tab' => 'dashboard' );
		ob_start();
		( new Admin() )->render();
		$this->assertSame( 2, substr_count( ob_get_clean(), 'Download JSON' ) );
	}
}
