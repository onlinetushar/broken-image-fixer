<?php
/**
 * Incremental scans, schedules, email, cleanup and Frontend Protection.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Cleanup;
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Deactivator;
use ContentOcean\BrokenImageFixer\Activator;
use ContentOcean\BrokenImageFixer\Protection;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Schedule;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;
use ContentOcean\BrokenImageFixer\Validators\Address_Guard;
use ContentOcean\BrokenImageFixer\Validators\External_Validator;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and disk directly; names describe each test.

/**
 * Work the plugin does without anyone asking.
 */
class Automation_Test extends Scan_Test_Case {

	public function set_up() {
		parent::set_up();
		delete_option( Scan_Options::BASELINE );
		delete_option( Schedule::NOTE );
		reset_phpmailer_instance();
	}

	/**
	 * Moves everything known to the past, as if the last scan was some days ago.
	 *
	 * @param int $days Days.
	 */
	private function age( int $days ): void {
		global $wpdb;
		$then = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Database::table( 'images' ) . ' SET last_checked = %s', $then ) );
		$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->posts SET post_modified_gmt = %s", $then ) );
		$base          = get_option( Scan_Options::BASELINE );
		$base['since'] = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		update_option( Scan_Options::BASELINE, $base );
	}

	public function test_first_incremental_scan_reads_everything() {
		$this->post( '<img src="' . $this->url( 'gone.png' ) . '">' );
		$this->post( '<img src="' . $this->url( 'gone-too.png' ) . '">', array( 'post_status' => 'draft' ) );
		$scan = $this->scan( 'incremental' );
		$this->assertArrayNotHasKey( 'changes', $scan['config'] );
		$this->assertSame( 2, $scan['broken_found'] );
		$this->assertSame( 2, $scan['summary']['new_broken'] );
		$this->assertNotEmpty( Scan_Options::changes( Scan_Options::build( 'full' ) ) );
	}

	public function test_a_quick_or_cancelled_scan_is_no_starting_point() {
		$this->post( '<img src="' . $this->url( 'gone.png' ) . '">' );
		$this->scan( 'quick' );
		$this->assertFalse( get_option( Scan_Options::BASELINE ) );
		$scan = Runner::start( 'full' );
		Runner::cancel( $scan['id'] );
		$this->finish();
		$this->assertFalse( get_option( Scan_Options::BASELINE ) );
	}

	public function test_only_changed_content_is_read_again() {
		$this->file( 'ok.png' );
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->post( '<img src="' . $this->url( 'ok.png' ) . '">' );
		}
		$this->scan();
		$this->age( 2 );
		$uses = $this->count_rows( 'occurrences' );

		wp_update_post(
			array(
				'ID'           => $ids[1],
				'post_content' => '<img src="' . $this->url( 'edited.png' ) . '">',
			)
		);
		// An importer gives a new article an old date.
		$this->post(
			'<img src="' . $this->url( 'imported.png' ) . '">',
			array(
				'post_date'     => '2015-01-01 00:00:00',
				'post_date_gmt' => '2015-01-01 00:00:00',
			)
		);
		wp_trash_post( $ids[2] );

		$scan = $this->scan( 'incremental' );
		$this->assertSame( 2, $scan['state']['totals']['content'] );
		$this->assertSame( 'broken_local_url', $this->status( 'edited.png' ) );
		$this->assertSame( 'broken_local_url', $this->status( 'imported.png' ) );
		$this->assertSame( 2, $scan['summary']['new_broken'] );
		$this->assertSame( $uses, $this->count_rows( 'occurrences' ) ); // One changed, one added, one removed.
		$this->assertSame( 3, (int) $this->image( 'ok.png' )->occurrence_count );
	}

	public function test_files_deleted_from_the_server_are_noticed_once_checks_are_old() {
		$this->file( 'ok.png' );
		$this->file( 'main.png' );
		$this->file( 'main-300x200.png' );
		$this->attachment( 'main.png', array( 'medium' => 'main-300x200.png' ) );
		$this->post( '<img src="' . $this->url( 'ok.png' ) . '">' );
		$this->scan();
		unlink( $this->dir() . '/ok.png' );
		unlink( $this->dir() . '/main-300x200.png' );

		$this->age( 3 ); // Younger than the 7 days in Settings.
		$scan = $this->scan( 'incremental' );
		$this->assertSame( 0, $scan['summary']['new_broken'] );
		$this->assertSame( 'healthy', $this->status( 'ok.png' ) );

		$this->age( 8 );
		$scan = $this->scan( 'incremental' );
		$this->assertSame( 0, $scan['state']['totals']['content'] );
		$this->assertSame( 'broken_local_url', $this->status( 'ok.png' ) );
		$this->assertSame( 'missing_thumbnail', $this->status( 'main-300x200.png' ) );
		$this->assertSame( 2, $scan['summary']['new_broken'] );
		$this->assertSame( 2, $scan['summary']['broken'] );
	}

	public function test_known_broken_images_are_checked_every_time() {
		$this->post( '<img src="' . $this->url( 'back.png' ) . '"><img src="' . $this->url( 'gone.png' ) . '">' );
		$this->scan();
		$this->age( 1 );
		$this->file( 'back.png' );
		$scan = $this->scan( 'incremental' );
		$this->assertSame( 'healthy', $this->status( 'back.png' ) );
		$this->assertSame( array( 1, 1, 0 ), array( $scan['summary']['now_working'], $scan['summary']['broken'], $scan['summary']['new_broken'] ) );
	}

	public function test_scan_of_known_broken_images_reads_no_content() {
		$this->file( 'ok.png' );
		$id = $this->attachment( 'item.png' );
		$this->post( '<img src="' . $this->url( 'back.png' ) . '"><img src="' . $this->url( 'gone.png' ) . '"><img src="' . $this->url( 'ok.png' ) . '">', array( 'meta_input' => array( '_thumbnail_id' => 999999 ) ) );
		$this->scan();
		$this->assertSame( 'missing_original', $this->status( 'item.png' ) );
		$this->post( '<img src="' . $this->url( 'unread.png' ) . '">' );
		$this->file( 'back.png' );
		$this->file( 'item.png' );
		$base = get_option( Scan_Options::BASELINE );

		$scan = $this->scan( 'broken' );
		$this->assertSame( array( 'recheck', 'totals' ), $scan['state']['phases'] );
		$this->assertSame( 4, $scan['items_done'] );
		$this->assertSame( 4, $scan['images_checked'] );
		$this->assertSame( array( 2, 2, 0 ), array( $scan['summary']['now_working'], $scan['summary']['broken'], $scan['summary']['new_broken'] ) );
		$this->assertSame( 'healthy', $this->status( 'item.png' ) );
		$this->assertSame( $id, (int) $this->image( 'item.png' )->attachment_id );
		$this->assertSame( 'not found', $this->status( 'unread.png' ) );
		$this->assertSame( $base, get_option( Scan_Options::BASELINE ) );
	}

	public function test_changed_settings_make_the_next_scan_read_everything() {
		$this->post( 'x' );
		$this->scan();
		$full = Scan_Options::build( 'full' );
		$this->assertNotEmpty( Scan_Options::changes( $full ) );
		$this->set_setting( 'image_fields', array( 'hero' ) );
		$this->assertSame( array(), Scan_Options::changes( $full ) );
		$this->set_setting( 'image_fields', array() );
		$this->set_setting( 'local_hosts', array( 'cdn.example.com' ) );
		$this->assertSame( array(), Scan_Options::changes( $full ) );
		$this->set_setting( 'local_hosts', array() );
		register_post_type( 'story', array( 'public' => true ) );
		$this->assertSame( array(), Scan_Options::changes( Scan_Options::build( 'full' ) ) );
		unregister_post_type( 'story' );
		// Leaving something out needs no new start.
		$this->set_setting( 'skip_types', array( 'page' ) );
		$this->assertNotEmpty( Scan_Options::changes( Scan_Options::build( 'full' ) ) );
	}

	public function test_old_answers_from_other_websites_are_asked_again_without_reading_content() {
		global $wpdb;
		if ( ! \ContentOcean\BrokenImageFixer\Validators\Web_Client::is_available() ) {
			$this->markTestSkipped( 'Needs cURL.' );
		}
		$this->set_setting( 'external', true );
		$this->set_setting( 'ext_rate', 300 );
		$code  = 200;
		$asked = 0;
		$guard = new Address_Guard(
			static function () {
				return array( '93.184.216.34' );
			}
		);

		Recorder::$external = new External_Validator(
			new Url_Resolver(),
			$guard,
			static function ( $requests ) use ( &$code, &$asked ) {
				$asked += count( $requests );
				return array_map(
					static function () use ( &$code ) {
						return array(
							'code'     => $code,
							'type'     => 200 === $code ? 'image/png' : 'text/html',
							'location' => '',
							'start'    => '',
							'error'    => '',
							'wait'     => 0,
						);
					},
					$requests
				);
			}
		);
		$this->post( '<img src="https://pics.example.org/a.png">' );
		$this->scan();
		$this->assertSame( 'healthy', $this->status( 'a.png' ) );
		$this->age( 2 );
		$before = $asked;
		$this->scan( 'incremental' );
		$this->assertSame( $before, $asked ); // The answer is still fresh.

		$code = 404;
		$wpdb->query( 'UPDATE ' . Database::table( 'images' ) . " SET check_expires = '2020-01-01 00:00:00'" );
		$scan = $this->scan( 'incremental' );
		$this->assertSame( 0, $scan['state']['totals']['content'] );
		$this->assertSame( 'broken_external_url', $this->status( 'a.png' ) );

		$code = 200;
		$scan = $this->scan( 'broken' ); // Asks at once, although the last answer is fresh.
		$this->assertSame( 'healthy', $this->status( 'a.png' ) );
		$this->assertSame( 1, $scan['summary']['now_working'] );
		Recorder::$external = null;
	}

	public function test_planned_times() {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$at   = static function ( $text ) {
			return ( new \DateTimeImmutable( $text, wp_timezone() ) )->getTimestamp();
		};
		$next = function ( $often, $now, $ran = false ) use ( $at ) {
			$this->set_setting( 'schedule', $often );
			return wp_date( 'Y-m-d H:i', Schedule::next( $at( $now ), $ran ) );
		};
		$this->set_setting( 'schedule_hour', 3 );
		$this->set_setting( 'schedule_days', 4 );
		$this->assertSame( '2027-01-15 03:00', $next( 'daily', '2027-01-15 02:59' ) );
		$this->assertSame( '2027-01-16 03:00', $next( 'daily', '2027-01-15 03:00', true ) );
		$this->assertSame( '2027-01-18 03:00', $next( 'weekly', '2027-01-17 23:00' ) );
		$this->assertSame( '2027-01-18 03:00', $next( 'weekly', '2027-01-18 01:00' ) );
		$this->assertSame( '2027-01-25 03:00', $next( 'weekly', '2027-01-18 03:05', true ) );
		$this->assertSame( '2027-02-01 03:00', $next( 'monthly', '2027-01-31 12:00' ) );
		$this->assertSame( '2027-03-01 03:00', $next( 'monthly', '2027-02-01 03:01', true ) );
		$this->assertSame( '2027-01-15 03:00', $next( 'custom', '2027-01-15 01:00' ) );
		$this->assertSame( '2027-01-19 03:00', $next( 'custom', '2027-01-15 03:02', true ) );
		update_option( 'timezone_string', 'America/New_York' );
		$this->assertSame( '2027-03-15 03:00', $next( 'daily', '2027-03-14 03:30', true ) ); // Clocks changed that night.
	}

	public function test_one_event_is_planned_and_removed_again() {
		$count = static function () {
			$total = 0;
			foreach ( _get_cron_array() as $hooks ) {
				$total += count( $hooks[ Schedule::HOOK ] ?? array() );
			}
			return $total;
		};
		$this->assertSame( 0, $count() );
		$this->set_setting( 'schedule', 'daily' );
		$this->set_setting( 'schedule_hour', 5 );
		$this->set_setting( 'per_page', 30 );
		Schedule::sync();
		$this->assertSame( 1, $count() );
		$this->assertSame( '05:00', wp_date( 'H:i', wp_next_scheduled( Schedule::HOOK ) ) );
		Deactivator::deactivate();
		$this->assertSame( 0, $count() );
		Activator::activate();
		$this->assertSame( 1, $count() );
		$this->set_setting( 'schedule', 'off' );
		$this->assertSame( 0, $count() );
	}

	public function test_scheduled_scan_sends_a_summary_and_changes_nothing() {
		global $wpdb;
		update_option( 'blogname', 'News &amp; Views' );
		$post = $this->post( '<img src="' . $this->url( 'back.png' ) . '">' );
		$this->scan();
		$this->file( 'back.png' );
		$this->post( '<img src="' . $this->url( 'gone.png' ) . '">' );
		$before = $wpdb->get_results( "SELECT * FROM $wpdb->posts ORDER BY ID" );
		$this->set_setting( 'schedule', 'daily' );
		$this->set_setting( 'email', true );
		$this->set_setting( 'email_to', 'editor@example.org' );
		do_action( Schedule::HOOK );
		$this->assertSame( 'schedule', Scans::active()['config']['origin'] );
		$this->assertGreaterThan( time(), wp_next_scheduled( Schedule::HOOK ) );
		do_action( Scheduler::HOOK );

		$scan = Scans::latest_finished();
		$this->assertSame( array( 'incremental', 'completed' ), array( $scan['type'], $scan['status'] ) );
		$mail = tests_retrieve_phpmailer_instance();
		$this->assertCount( 1, $mail->mock_sent );
		$sent = $mail->get_sent();
		$body = str_replace( "\r\n", "\n", $sent->body );
		$this->assertSame( 'editor@example.org', $sent->to[0][0] );
		$this->assertSame( '[News & Views] 1 new broken image', $sent->subject );
		$this->assertStringContainsString( "New broken images: 1\n", $body );
		$this->assertStringContainsString( "Broken before, working now: 1\n", $body );
		$this->assertStringContainsString( "Broken images on the site now: 1\n", $body );
		$this->assertStringContainsString( 'page=broken-image-fixer&tab=images', $sent->body );
		$this->assertEquals( $before, $wpdb->get_results( "SELECT * FROM $wpdb->posts ORDER BY ID" ) );
		$this->assertStringContainsString( 'back.png', $this->content( $post ) );
	}

	public function test_no_email_without_a_choice_and_a_failed_email_is_shown() {
		$this->set_setting( 'schedule', 'daily' );
		do_action( Schedule::HOOK );
		$this->finish();
		$this->assertCount( 0, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->set_setting( 'email', true );
		$this->scan( 'full' ); // Started by a person.
		$this->assertCount( 0, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( '', Schedule::problem() );

		add_filter( 'pre_wp_mail', '__return_false' );
		do_action( Schedule::HOOK );
		$this->assertSame( 'completed', $this->finish()['status'] );
		$this->assertStringContainsString( 'could not be sent', Schedule::problem() );
		remove_filter( 'pre_wp_mail', '__return_false' );
	}

	public function test_scheduled_scan_waits_for_other_work_and_tries_again() {
		$this->set_setting( 'schedule', 'monthly' );
		$scan = Runner::start( 'full' );
		Runner::pause( $scan['id'] );
		do_action( Schedule::HOOK );
		$this->assertSame( $scan['id'], Scans::active()['id'] );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, wp_next_scheduled( Schedule::HOOK ), 5 );
		$this->assertStringContainsString( 'could not start', Schedule::problem() );
		Runner::resume( $scan['id'] );
		$this->finish();
		do_action( Schedule::HOOK );
		$this->finish();
		$this->assertSame( '', Schedule::problem() );
		$this->assertSame( 'schedule', Scans::latest_finished()['config']['origin'] );
	}

	public function test_a_scheduled_scan_that_stopped_is_reported_and_continued_next_time() {
		$this->set_setting( 'schedule', 'daily' );
		$this->set_setting( 'email', true );
		$this->post( '<img src="' . $this->url( 'gone.png' ) . '">' );
		do_action( Schedule::HOOK );
		$id    = Scans::active()['id'];
		$table = Database::table( 'images' );
		$fail  = static function ( $sql ) use ( $table ) {
			return 0 === strpos( $sql, "INSERT INTO `$table`" ) ? 'INSERT INTO cobif_no_such_table VALUES (1)' : $sql;
		};
		add_filter( 'query', $fail );
		$GLOBALS['wpdb']->suppress_errors( true );
		for ( $i = 0; $i < 6; $i++ ) {
			Runner::run( 5 );
		}
		remove_filter( 'query', $fail );
		$GLOBALS['wpdb']->suppress_errors( false );
		$this->assertSame( 'failed', Scans::get( $id )['status'] );
		$this->assertStringContainsString( 'stopped', tests_retrieve_phpmailer_instance()->get_sent()->subject );
		do_action( Schedule::HOOK );
		$this->finish();
		$this->assertSame( 'completed', Scans::get( $id )['status'] );
		$this->assertCount( 2, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_cleanup_removes_only_what_expired() {
		global $wpdb;
		$this->set_setting( 'scan_history', 3 );
		$post = $this->post( '<img src="' . $this->url( 'gone.png' ) . '"><img src="' . $this->url( 'kept.png' ) . '">' );
		for ( $i = 0; $i < 5; $i++ ) {
			$last = $this->scan( 'quick' );
		}
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<img src="' . $this->url( 'kept.png' ) . '">' ), array( 'ID' => $post ) );
		$this->scan( 'quick' );
		$this->assertSame(
			array(
				'backups' => 0,
				'repairs' => 0,
				'scans'   => 3,
				'images'  => 0,
			),
			Cleanup::preview()
		);
		$wpdb->query( 'UPDATE ' . Database::table( 'images' ) . " SET last_checked = '2020-01-01 00:00:00'" );
		$this->assertSame( 1, Cleanup::preview()['images'] );
		Cleanup::run();
		$this->assertSame( 0, array_sum( Cleanup::preview() ) );
		$this->assertSame( 'not found', $this->status( 'gone.png' ) );
		$this->assertSame( 'broken_local_url', $this->status( 'kept.png' ) );
		$this->assertSame( 3, $this->count_rows( 'scans' ) );
		$this->assertNotNull( Scans::get( $last['id'] ) );
	}

	public function test_scheduled_tasks_can_be_tested() {
		Scheduler::start_test();
		$this->assertNotFalse( wp_next_scheduled( Scheduler::TEST ) );
		$this->assertArrayNotHasKey( 'done', get_option( Scheduler::TEST ) );
		do_action( Scheduler::TEST );
		$this->assertGreaterThanOrEqual( get_option( Scheduler::TEST )['asked'], get_option( Scheduler::TEST )['done'] );
	}

	public function test_protection_adds_nothing_while_it_is_off() {
		global $wpdb;
		remove_all_actions( 'wp_enqueue_scripts' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_load_alloptions();
		$queries = $wpdb->num_queries;
		Protection::register();
		\ContentOcean\BrokenImageFixer\Display::register();
		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertFalse( has_action( 'wp_enqueue_scripts' ) );
		$this->assertFalse( get_option( Protection::OPTION ) );
	}

	public function test_protection_gives_the_script_only_what_it_needs() {
		$one = $this->working( 'holder.png' );
		$two = $this->working( 'product.png' );
		$set = array(
			'placeholder_id'         => (string) $one,
			'placeholder_product_id' => (string) $two,
			'protect_skip_css'       => "a > img, .ad\r\n#logo",
			'protect_skip_url'       => '/banners/*.gif?a=1,2',
		);
		foreach ( array(
			'hide'        => array(),
			'placeholder' => array( 'all' ),
			'context'     => array( 'all', 'product' ),
		) as $mode => $images ) {
			update_option( Settings::OPTION, Settings::sanitize( array( 'protect' => $mode ) + $set ) );
			$saved = get_option( Protection::OPTION );
			$this->assertSame( $images, array_keys( $saved['images'] ) );
		}
		$this->assertSame( array( 'a > img, .ad', '#logo' ), $saved['skip'] );
		$this->assertSame( array( '/banners/*.gif?a=1,2' ), $saved['skipUrl'] );
		$this->assertArrayHasKey( Protection::OPTION, wp_load_alloptions() );

		remove_all_actions( 'wp_enqueue_scripts' );
		Protection::register();
		do_action( 'wp_enqueue_scripts' );
		$this->assertTrue( wp_script_is( 'cobif-protect', 'enqueued' ) );
		ob_start();
		wp_print_footer_scripts();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'public/protect.js', $html );
		$this->assertStringContainsString( 'defer', $html );
		$this->assertStringNotContainsString( $this->dir(), $html );
		wp_dequeue_script( 'cobif-protect' );

		update_option( Settings::OPTION, Settings::defaults() );
		$this->assertFalse( get_option( Protection::OPTION ) );
	}

	public function test_product_placeholder_is_used_for_products() {
		$this->sign_in();
		register_post_type( 'product', array( 'public' => true ) );
		$gone    = $this->attachment( 'gone.png' );
		$product = self::factory()->post->create( array( 'post_type' => 'product' ) );
		set_post_thumbnail( $product, $gone );
		$this->set_setting( 'placeholder_id', $this->working( 'holder.png' ) );
		$this->set_setting( 'placeholder_product_id', $this->working( 'basket.png' ) );
		$this->scan();
		$this->repair( 'placeholder', array( 'images' => array( $this->id( 'gone.png' ) ) ) );
		\ContentOcean\BrokenImageFixer\Display::register();
		$this->assertStringContainsString( 'basket.png', get_the_post_thumbnail( $product ) );
		unregister_post_type( 'product' );
	}

	public function test_bad_settings_are_refused() {
		$clean = Settings::sanitize(
			array(
				'schedule'      => 'hourly',
				'schedule_type' => 'quick',
				'schedule_hour' => 99,
				'schedule_days' => 1,
				'email_to'      => 'not an address',
				'protect'       => array( 'hide' ),
				'fresh_days'    => 0,
			)
		);
		$this->assertSame( array( 'off', 'incremental', 23, 2, '', 'off', 1 ), array( $clean['schedule'], $clean['schedule_type'], $clean['schedule_hour'], $clean['schedule_days'], $clean['email_to'], $clean['protect'], $clean['fresh_days'] ) );
	}

	public function test_only_administrators_can_start_the_new_tools() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( 'start_test', 'clean_up' ) as $method ) {
			try {
				( new \ContentOcean\BrokenImageFixer\Admin\Admin() )->$method();
				$this->fail( 'It was allowed.' );
			} catch ( \WPDieException $error ) {
				$this->assertStringContainsString( 'not allowed', $error->getMessage() );
			}
		}
	}
}
