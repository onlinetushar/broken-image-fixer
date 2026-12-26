<?php
/**
 * Phase 1 tests.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Activator;
use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Deactivator;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\System_Info;

// phpcs:disable WordPress.DB, Squiz.Commenting.FunctionComment.Missing -- Tests inspect the database directly; names describe each test.

/**
 * Storage, settings, permissions and admin screen.
 */
class Foundation_Test extends \WP_UnitTestCase {

	/**
	 * Real tables are needed, not the temporary ones WordPress tests normally create.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		// Table changes commit the test transaction, so clear what an earlier test left.
		delete_option( Settings::OPTION );
		Database::install();
	}

	public function tear_down() {
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	private function render( string $tab ): string {
		$_GET['tab'] = $tab;
		ob_start();
		( new Admin() )->render();
		return (string) ob_get_clean();
	}

	private function log_in_admin(): void {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
	}

	public function test_install_creates_every_table_with_the_site_prefix() {
		global $wpdb;
		$this->assertSame( array(), Database::missing_tables() );
		$this->assertSame( $wpdb->prefix . 'cobif_scans', Database::table( 'scans' ) );
		$this->assertStringStartsNotWith( 'wp_', Database::table( 'scans' ) );
		$this->assertSame( Database::SCHEMA_VERSION, (int) get_option( Database::VERSION_OPTION ) );
	}

	public function test_repeated_install_makes_no_schema_change() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$schema = new \ReflectionMethod( Database::class, 'schema' );
		if ( PHP_VERSION_ID < 80100 ) {
			$schema->setAccessible( true );
		}
		$this->assertSame( array(), dbDelta( $schema->invoke( null ) ) );
	}

	public function test_missing_schema_version_repairs_a_lost_table() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Database::table( 'ignored' ) );
		delete_option( Database::VERSION_OPTION );
		Database::maybe_upgrade();
		$this->assertSame( array(), Database::missing_tables() );
	}

	public function test_failed_install_is_reported_and_retried() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Database::table( 'ignored' ) );
		delete_option( Database::VERSION_OPTION );
		$break = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'CREATE TABLE' ) ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $break );
		$result = Database::install();
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
		$this->assertSame( array( 'ignored' ), get_option( Database::ERROR_OPTION ) );
		$this->assertFalse( get_option( Database::VERSION_OPTION ) );

		$this->log_in_admin();
		$this->assertStringContainsString( 'could not create its database tables', $this->render( 'dashboard' ) );

		Database::maybe_upgrade();
		$this->assertSame( array(), Database::missing_tables() );
		$this->assertFalse( get_option( Database::ERROR_OPTION ) );
	}

	public function test_unique_keys_reject_duplicates() {
		global $wpdb;
		$row = array(
			'ref_hash' => str_repeat( 'a', 64 ),
			'url'      => 'https://example.org/a.jpg',
		);
		$this->assertSame( 1, $wpdb->insert( Database::table( 'images' ), $row ) );
		$wpdb->suppress_errors( true );
		$this->assertFalse( $wpdb->insert( Database::table( 'images' ), $row ) );
		$wpdb->suppress_errors( false );
	}

	public function test_activation_changes_no_content_and_starts_nothing() {
		global $wpdb;
		self::factory()->post->create( array( 'post_content' => '<img src="/missing.jpg">' ) );
		$posts    = $wpdb->get_results( "SELECT * FROM {$wpdb->posts} ORDER BY ID" );
		$meta     = $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id" );
		$cron     = _get_cron_array();
		$requests = 0;
		$count    = static function ( $value ) use ( &$requests ) {
			++$requests;
			return $value;
		};
		add_filter( 'pre_http_request', $count );
		Activator::activate();

		$this->assertEquals( $posts, $wpdb->get_results( "SELECT * FROM {$wpdb->posts} ORDER BY ID" ) );
		$this->assertEquals( $meta, $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} ORDER BY meta_id" ) );
		$this->assertSame( $cron, _get_cron_array() );
		$this->assertSame( 0, $requests );
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table( 'scans' ) ) );
	}

	public function test_deactivation_clears_events_and_keeps_data() {
		wp_schedule_single_event( time() + 60, 'cobif_run_batch', array( 5 ) );
		Deactivator::deactivate();
		$this->assertFalse( wp_next_scheduled( 'cobif_run_batch', array( 5 ) ) );
		$this->assertSame( array(), Database::missing_tables() );
	}

	public function test_uninstall_keeps_data_by_default_and_removes_it_when_chosen() {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'broken-image-fixer/broken-image-fixer.php' );
		update_option( Settings::OPTION, Settings::defaults() );
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		$this->assertSame( array(), Database::missing_tables() );

		update_option( Settings::OPTION, array( 'remove_data_on_uninstall' => true ) );
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		$this->assertSame( Database::TABLES, Database::missing_tables() );
		$this->assertFalse( get_option( Settings::OPTION ) );
		$this->assertFalse( get_option( Database::VERSION_OPTION ) );
	}

	public function test_settings_drop_unknown_values() {
		$input = array(
			'remove_data_on_uninstall' => '1',
			'evil'                     => 'x',
		);
		$this->assertSame( array( 'remove_data_on_uninstall' => true ) + Settings::defaults(), array( 'remove_data_on_uninstall' => true ) + Settings::sanitize( $input ) );
		$this->assertArrayNotHasKey( 'evil', Settings::sanitize( $input ) );
		$this->assertSame( 200, Settings::sanitize( array( 'content_batch' => '99999' ) )['content_batch'] );
		$this->assertSame( 2, Settings::sanitize( array( 'batch_seconds' => '-4' ) )['batch_seconds'] );
		$this->assertSame( Settings::defaults(), Settings::sanitize( 'not an array' ) );
	}

	public function test_options_are_not_autoloaded() {
		delete_option( Settings::OPTION );
		Settings::register();
		wp_cache_delete( 'alloptions', 'options' );
		$loaded = wp_load_alloptions();
		$this->assertArrayNotHasKey( Settings::OPTION, $loaded );
		$this->assertArrayNotHasKey( Database::VERSION_OPTION, $loaded );
	}

	public function test_editor_cannot_open_the_screen_or_download() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( 'render', 'download_diagnostics' ) as $method ) {
			try {
				( new Admin() )->$method();
				$this->fail( $method . ' did not stop an editor.' );
			} catch ( \WPDieException $e ) {
				$this->assertStringContainsString( 'not allowed', $e->getMessage() );
			}
		}
	}

	public function test_download_needs_a_valid_nonce() {
		$this->log_in_admin();
		$_REQUEST['_wpnonce'] = 'invalid';
		$this->expectException( \WPDieException::class );
		( new Admin() )->download_diagnostics();
	}

	public function test_every_tab_renders_and_bad_tab_falls_back() {
		$this->log_in_admin();
		$this->assertStringContainsString( 'Find broken images on your site', $this->render( 'dashboard' ) );
		$this->assertStringContainsString( 'Remove all plugin data', $this->render( 'settings' ) );
		$this->assertStringContainsString( 'System information', $this->render( 'tools' ) );
		$this->assertStringContainsString( 'Find broken images on your site', $this->render( '../../uninstall' ) );
	}

	public function test_styles_load_only_on_the_plugin_screen() {
		$admin = new Admin();
		$admin->enqueue( 'edit.php' );
		$this->assertFalse( wp_style_is( 'cobif-admin' ) );
		$admin->enqueue( 'media_page_broken-image-fixer' );
		$this->assertTrue( wp_style_is( 'cobif-admin' ) );
	}

	public function test_system_info_has_no_site_details() {
		$report = (string) wp_json_encode( System_Info::collect(), JSON_UNESCAPED_SLASHES );
		foreach ( array( ABSPATH, home_url(), 'example.org', DB_NAME, DB_HOST ) as $private ) {
			$this->assertStringNotContainsString( $private, $report );
		}
	}

	/**
	 * Each site keeps its own data.
	 *
	 * @group ms-required
	 */
	public function test_multisite_tables_are_separate_and_removed_with_the_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		// An interrupted earlier run can leave tables under the same site ID.
		Database::remove_all();
		$this->assertSame( Database::TABLES, Database::missing_tables() );
		Database::maybe_upgrade();
		$this->assertSame( array(), Database::missing_tables() );
		update_option( Settings::OPTION, array( 'remove_data_on_uninstall' => true ) );
		restore_current_blog();
		$this->assertFalse( Settings::get( 'remove_data_on_uninstall' ) );

		$seen = array();
		Database::for_each_site(
			static function () use ( &$seen ) {
				$seen[] = get_current_blog_id();
			}
		);
		$this->assertContains( $site, $seen );

		wp_delete_site( $site );
		switch_to_blog( $site );
		$missing = Database::missing_tables();
		restore_current_blog();
		$this->assertSame( Database::TABLES, $missing );
		$this->assertSame( array(), Database::missing_tables() );
	}
}
