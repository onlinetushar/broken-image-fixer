<?php
/**
 * Tests for checking images on other websites.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;
use ContentOcean\BrokenImageFixer\Validators\Address_Guard;
use ContentOcean\BrokenImageFixer\Validators\External_Validator;
use ContentOcean\BrokenImageFixer\Validators\Web_Client;

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, Generic.CodeAnalysis.ForLoopWithTestFunctionCall, Squiz.Commenting.FunctionComment.Missing -- Tests use the database and a local server directly; names describe each test.

/**
 * No test here contacts the internet: answers are made up, or come from a server on this computer.
 */
class External_Test extends Scan_Test_Case {

	/**
	 * Requests that were sent, as "METHOD address ip".
	 *
	 * @var string[]
	 */
	private $sent = array();

	/**
	 * Addresses of made-up domains.
	 *
	 * @var array<string, string[]>
	 */
	private $dns = array();

	public function set_up() {
		parent::set_up();
		$this->sign_in();
		$this->set_setting( 'external', true );
		$this->set_setting( 'ext_rate', 100000 );
	}

	public function tear_down() {
		Recorder::$external = null;
		parent::tear_down();
	}

	/**
	 * Builds a checker with made-up answers.
	 *
	 * @param array $answers Address => answer, or list of answers for HEAD and GET.
	 */
	private function checker( array $answers ): External_Validator {
		$guard = new Address_Guard(
			function ( $host ) {
				return $this->dns[ $host ] ?? array( '93.184.215.14' );
			}
		);
		return new External_Validator(
			new Url_Resolver(),
			$guard,
			function ( $requests ) use ( $answers ) {
				$out = array();
				foreach ( $requests as $id => $request ) {
					$this->sent[] = $request['method'] . ' ' . $request['url'] . ' ' . $request['ip'];
					$answer       = $answers[ $request['url'] ] ?? array( 'code' => 404 );
					if ( isset( $answer['HEAD'] ) ) {
						$answer = $answer[ $request['method'] ];
					}
					$out[ $id ] = $answer + array(
						'code'     => 0,
						'type'     => '',
						'location' => '',
						'start'    => '',
						'error'    => '',
					);
				}
				return $out;
			}
		);
	}

	/**
	 * Checks one address and returns "status detail".
	 *
	 * @param array  $answers Answers.
	 * @param string $url     Address.
	 */
	private function ask( array $answers, string $url = 'https://a.example.net/x.png' ): string {
		$this->sent = array();
		$result     = $this->checker( $answers )->ask( array( 7 => $url ) )[7];
		return trim( $result['status'] . ' ' . $result['detail'] );
	}

	/**
	 * Scans with made-up answers.
	 *
	 * @param array $answers Answers.
	 */
	private function scan_with( array $answers ): void {
		$this->sent         = array();
		Recorder::$external = $this->checker( $answers );
		$this->scan();
	}

	public function test_answers_are_understood() {
		$url   = 'https://a.example.net/x.png';
		$cases = array(
			'healthy'                         => array( 'code' => 200, 'type' => 'image/png' ), // phpcs:ignore WordPress.Arrays
			'broken_external_url'           => array( 'code' => 404 ),
			'access_denied'                 => array( 'code' => 403 ),
			'rate_limited'                  => array( 'code' => 429 ),
			'server_error'                  => array( 'code' => 503 ),
			'timeout'                       => array( 'error' => 'timeout' ),
			'unverified external_failed'    => array( 'error' => 'failed' ),
			'unverified external_page'        => array( 'code' => 200, 'type' => 'text/html', 'start' => '<!doctype html>' ), // phpcs:ignore WordPress.Arrays
			'unverified external_unclear'   => array( 'code' => 418 ),
			'unverified external_redirects'   => array( 'code' => 302, 'location' => '/x.png' ), // phpcs:ignore WordPress.Arrays
		);
		foreach ( $cases as $expected => $answer ) {
			$this->assertSame( $expected, $this->ask( array( $url => $answer ) ), $expected );
			$this->assertLessThanOrEqual( External_Validator::MAX_REQUESTS, count( $this->sent ) );
		}
		$this->assertSame( 'broken_external_url', $this->ask( array( $url => array( 'code' => 410 ) ) ) );
	}

	public function test_head_alone_never_proves_that_an_image_is_broken() {
		$url = 'https://a.example.net/x.png';
		$get = array(
			'code'  => 206,
			'start' => self::PNG,
		);
		foreach ( array( 403, 404, 405, 500 ) as $code ) {
			$this->assertSame( 'healthy', $this->ask( array( $url => array( 'HEAD' => array( 'code' => $code ), 'GET' => $get ) ) ) ); // phpcs:ignore WordPress.Arrays
			$this->assertCount( 2, $this->sent );
		}
	}

	public function test_redirects_are_followed_and_each_stop_is_checked() {
		$first = 'https://a.example.net/x.png';
		$this->assertSame(
			'healthy',
			$this->ask(
				array(
					$first                         => array( 'code' => 301, 'location' => '//b.example.net/y.png#z' ), // phpcs:ignore WordPress.Arrays
					'https://b.example.net/y.png' => array( 'code' => 200, 'type' => 'image/webp' ), // phpcs:ignore WordPress.Arrays
				)
			)
		);
		$this->dns['inside.example.net'] = array( '10.0.0.8' );
		foreach ( array( 'http://169.254.169.254/latest/meta-data', 'http://inside.example.net/x.png', 'file:///etc/passwd', 'gopher://b.example.net/', 'http://b.example.net:22/', 'http://user:pw@b.example.net/x.png' ) as $target ) {
			$this->assertSame( 'unverified external_unsafe', $this->ask( array( $first => array( 'code' => 302, 'location' => $target ) ) ), $target ); // phpcs:ignore WordPress.Arrays
			$this->assertCount( 1, $this->sent );
		}
	}

	public function test_private_networks_are_never_contacted() {
		$this->dns = array(
			'inside.example.net' => array( '192.168.1.1' ),
			'mixed.example.net'  => array( '93.184.215.14', '127.0.0.1' ),
			'six.example.net'    => array( '::1' ),
			'none.example.net'   => array(),
		);
		$hosts     = array( 'inside.example.net', 'mixed.example.net', 'six.example.net', '127.0.0.1', '0.0.0.0', '10.1.2.3', '172.16.0.1', '100.64.0.1', '[::1]', '[fd00::1]', '[fe80::1]', '[::ffff:127.0.0.1]', '[2002:7f00:1::]', '[64:ff9b::7f00:1]' );
		foreach ( $hosts as $host ) {
			$this->assertSame( 'unverified external_unsafe', $this->ask( array(), "http://$host/x.png" ), $host );
			$this->assertSame( array(), $this->sent );
		}
		// Unusual spellings of 127.0.0.1.
		foreach ( array( '2130706433', '0x7f.1', '0177.0.0.1', '127.1' ) as $host ) {
			$this->assertSame( 'external_unsafe', $this->checker( array() )->ask( array( "http://$host/x.png" ) )[0]['detail'], $host );
		}
		$this->assertSame( 'unverified external_no_server', $this->ask( array(), 'http://none.example.net/x.png' ) );
		$this->assertTrue( Address_Guard::is_public( '93.184.215.14' ) );
		$this->assertTrue( Address_Guard::is_public( '2606:4700::1111' ) );
	}

	public function test_only_the_checked_server_is_asked() {
		$this->ask( array() );
		$this->assertSame( array( 'HEAD https://a.example.net/x.png 93.184.215.14', 'GET https://a.example.net/x.png 93.184.215.14' ), $this->sent );
	}

	public function test_scan_asks_other_websites_only_when_allowed() {
		$url = 'https://a.example.net/x.png';
		$this->post( '<img src="' . $url . '">' );
		$this->set_setting( 'external', false );
		$this->scan_with( array() );
		$this->assertSame( array(), $this->sent );
		$this->assertSame( 'unverified', $this->status( 'x.png' ) );

		$this->set_setting( 'external', true );
		$this->scan_with( array() );
		$this->assertSame( 'broken_external_url', $this->status( 'x.png' ) );
		$this->assertSame( '404', $this->image( 'x.png' )->http_code );
		$this->assertCount( 2, $this->sent );

		// The answer is kept, so another scan does not ask again until it is too old.
		$this->scan_with( array() );
		$this->assertSame( array(), $this->sent );
		$this->assertSame( 'broken_external_url', $this->status( 'x.png' ) );
		$this->assertSame( 1, Results::expire_external() );
		$this->scan_with( array( $url => array( 'code' => 200, 'type' => 'image/png' ) ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 'healthy', $this->status( 'x.png' ) );
	}

	public function test_an_excluded_or_blocked_website_is_not_asked_and_the_scan_ends() {
		$this->post( '<img src="https://no.example.net/a.png"><img src="https://no.example.net:8443/b.png"><img src="https://yes.example.net/c.png">' );
		$this->set_setting( 'ext_skip', array( 'no.example.net' ) );
		$this->scan_with( array() );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( array( 'unverified', 'unverified', 'broken_external_url' ), array( $this->status( 'a.png' ), $this->status( 'b.png' ), $this->status( 'c.png' ) ) );
	}

	public function test_a_website_that_asks_us_to_slow_down_is_left_alone() {
		$html    = '';
		$answers = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$html .= '<img src="https://busy.example.net/r' . $i . '.png"><img src="https://dead.example.net/t' . $i . '.png">';
			$answers[ 'https://busy.example.net/r' . $i . '.png' ] = array( 'code' => 429 );
			$answers[ 'https://dead.example.net/t' . $i . '.png' ] = array( 'error' => 'timeout' );
		}
		$this->post( $html );
		$this->scan_with( $answers );
		$count = array_count_values( array_map( static function ( $line ) { return explode( '/', $line )[2]; }, $this->sent ) ); // phpcs:ignore
		$this->assertSame( 1, $count['busy.example.net'] );
		$this->assertSame( External_Validator::MAX_TIMEOUTS, $count['dead.example.net'] );
		$this->assertSame( 0, Results::summary()['broken'] );
	}

	public function test_requests_to_one_website_are_spaced_out() {
		$this->set_setting( 'ext_rate', 300 );
		$this->set_setting( 'ext_parallel', 5 );
		$html    = '';
		$answers = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$url             = 'https://a.example.net/p' . $i . '.png';
			$html           .= '<img src="' . $url . '">';
			$answers[ $url ] = array( 'code' => 200, 'type' => 'image/png' ); // phpcs:ignore WordPress.Arrays
		}
		$this->post( $html );
		$start = microtime( true );
		$this->scan_with( $answers );
		$this->assertGreaterThan( 0.6, microtime( true ) - $start );
		$this->assertCount( 4, $this->sent );
	}

	public function test_a_temporary_problem_is_asked_again_sooner() {
		$this->post( '<img src="https://a.example.net/one.png"><img src="https://b.example.net/two.png">' );
		$this->scan_with( array( 'https://a.example.net/one.png' => array( 'code' => 503 ) ) );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, strtotime( $this->image( 'one.png' )->check_expires . ' UTC' ), 60 );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, strtotime( $this->image( 'two.png' )->check_expires . ' UTC' ), 60 );
		$this->assertSame( 1, Results::summary()['broken'] );
	}

	public function test_broken_external_image_can_be_replaced_and_undone() {
		$new  = $this->working();
		$post = $this->post( '<p>A</p><img src="https://a.example.net/x.png" alt="k">' );
		$old  = $this->row( $post );
		$this->scan_with( array() );
		$batch = $this->repair( 'replace', array( 'images' => array( $this->id( 'x.png' ) ), 'replacement' => $new ) ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 1, $batch['succeeded'] );
		$this->assertStringContainsString( $this->url( 'new.png' ), $this->content( $post ) );
		$this->repair( 'undo', array( 'batch' => $batch['id'] ) );
		$this->assertSame( $old, $this->row( $post ) );
	}

	public function test_real_requests_against_a_local_server() {
		if ( ! Web_Client::is_available() || ! function_exists( 'proc_open' ) ) {
			$this->markTestSkipped( 'Needs cURL and proc_open.' );
		}
		list( $process, $port ) = $this->start_server();
		$this->set_setting( 'ext_timeout', 1 );
		$send = static function ( $method, $path ) use ( &$port ) {
			// The name does not exist, so an answer proves that the checked server is used.
			return ( new Web_Client() )->send( array( 'k' => array( 'method' => $method, 'url' => "http://pictures.invalid:$port$path", 'ip' => '127.0.0.1' ) ) )['k']; // phpcs:ignore WordPress.Arrays
		};
		try {
			$ok      = $send( 'HEAD', '/ok.png' );
			$get     = $send( 'GET', '/ok.png' );
			$missing = $send( 'GET', '/code/404' );
			$moved   = $send( 'HEAD', '/moved.png' );
			$nohead  = $send( 'HEAD', '/nohead.png' );
			$page    = $send( 'GET', '/page.png' );
			$before  = memory_get_usage();
			$big     = $send( 'GET', '/big.png' );
			$grown   = memory_get_usage() - $before;
			$start   = microtime( true );
			$slow    = $send( 'GET', '/slow.png' );
			$took    = microtime( true ) - $start;
			// In PHP 7.4 the small web server can stay busy with the last two answers.
			$this->stop_server( $process );
			list( $process, $port ) = $this->start_server();
			$headers                = json_decode( $send( 'GET', '/headers' )['start'], true );
			$closed                 = ( new Web_Client() )->send( array( 'k' => array( 'method' => 'GET', 'url' => 'http://pictures.invalid:1/x', 'ip' => '127.0.0.1' ) ) )['k']; // phpcs:ignore WordPress.Arrays
			$both                   = ( new Web_Client() )->send( array( 3 => array( 'method' => 'HEAD', 'url' => "http://one.invalid:$port/ok.png", 'ip' => '127.0.0.1' ), 9 => array( 'method' => 'GET', 'url' => "http://two.invalid:$port/code/500", 'ip' => '127.0.0.1' ) ) ); // phpcs:ignore WordPress.Arrays
		} finally {
			$this->stop_server( $process );
		}
		$this->assertSame( array( 200, 'image/png', '' ), array( $ok['code'], $ok['type'], $ok['error'] ) );
		$this->assertStringStartsWith( "\x89PNG", $get['start'] );
		$this->assertSame( 404, $missing['code'] );
		$this->assertSame( array( 302, '/ok.png' ), array( $moved['code'], $moved['location'] ) );
		$this->assertSame( 405, $nohead['code'] );
		$this->assertStringContainsString( 'not found', $page['start'] );
		$this->assertSame( array( 200, '' ), array( $big['code'], $big['error'] ) );
		$this->assertStringStartsWith( "\x89PNG", $big['start'] );
		$this->assertLessThan( 2 * MB_IN_BYTES, $grown );
		$this->assertSame( 'timeout', $slow['error'] );
		$this->assertLessThan( 2.5, $took );
		$this->assertSame( 'failed', $closed['error'] );
		$this->assertSame( array( 3 => 200, 9 => 500 ), array_map( static function ( $answer ) { return $answer['code']; }, $both ), wp_json_encode( $both ) ); // phpcs:ignore
		$text = wp_json_encode( $headers );
		$this->assertStringContainsString( 'WordPress image check', $text );
		$this->assertStringNotContainsString( wp_parse_url( home_url(), PHP_URL_HOST ), $text );
		$this->assertArrayNotHasKey( 'Cookie', $headers );
		$this->assertArrayNotHasKey( 'Referer', $headers );
	}

	/**
	 * Starts the small website.
	 *
	 * @return array Process and port.
	 */
	private function start_server(): array {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$port   = (int) substr( strrchr( stream_socket_get_name( $socket, false ), ':' ), 1 );
		fclose( $socket );
		$null    = array( 'file', '/dev/null', 'w' );
		$process = proc_open( array( PHP_BINARY, '-S', "127.0.0.1:$port", dirname( __DIR__ ) . '/web-server.php' ), array( 1 => $null, 2 => $null ), $pipes, null, array( 'PHP_CLI_SERVER_WORKERS' => '4' ) + getenv() ); // phpcs:ignore WordPress.Arrays, Generic.PHP.ForbiddenFunctions
		for ( $i = 0; $i < 50 && ! @fsockopen( '127.0.0.1', $port ); $i++ ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			usleep( 100000 );
		}
		return array( $process, $port );
	}

	/**
	 * Stops the small website. Its workers do not stop with it.
	 *
	 * @param resource $process Process.
	 */
	private function stop_server( $process ): void {
		exec( 'pkill -P ' . (int) proc_get_status( $process )['pid'] ); // phpcs:ignore Generic.PHP.ForbiddenFunctions, WordPress.PHP.DiscouragedPHPFunctions
		proc_terminate( $process );
		proc_close( $process );
	}
}
