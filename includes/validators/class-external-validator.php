<?php
/**
 * Images on other websites.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Validators;

use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;
use WpOrg\Requests\IdnaEncoder;

defined( 'ABSPATH' ) || exit;

/**
 * Asks other websites whether an image exists, slowly and only when the administrator allows it.
 *
 * Only a repeated "not found" answer counts as broken. Anything unclear stays unverified.
 */
final class External_Validator {

	const MAX_REDIRECTS = 3;

	/**
	 * Most requests for one image, including redirects.
	 */
	const MAX_REQUESTS = 6;

	/**
	 * Timeouts in a row after which a website is left alone for the rest of the scan.
	 */
	const MAX_TIMEOUTS = 3;

	/**
	 * Most images to check in one step of a repair or recheck.
	 */
	const PER_STEP = 5;

	/**
	 * Seconds after which no new request is started, well within the time a worker may hold its lock.
	 */
	const MAX_SECONDS = 30;

	/**
	 * Name of the short-lived note about each website's pace.
	 */
	const PACE = 'cobif_external_pace';

	/**
	 * Address resolver.
	 *
	 * @var Url_Resolver
	 */
	private $resolver;

	/**
	 * Safety check.
	 *
	 * @var Address_Guard
	 */
	private $guard;

	/**
	 * Sends requests.
	 *
	 * @var callable
	 */
	private $send;

	/**
	 * What is known about each website: next, timeouts and stop.
	 *
	 * @var array<string, array{next: float, timeouts: int, stop: bool}>
	 */
	private $sites = array();

	/**
	 * Sets up the validator.
	 *
	 * @param Url_Resolver       $resolver Address resolver.
	 * @param Address_Guard|null $guard    Safety check. Replaced only by tests.
	 * @param callable|null      $send     Sends requests. Replaced only by tests.
	 */
	public function __construct( Url_Resolver $resolver, $guard = null, $send = null ) {
		$this->resolver = $resolver;
		$this->guard    = $guard ? $guard : new Address_Guard();
		$this->send     = $send ? $send : array( new Web_Client(), 'send' );
	}

	/**
	 * Whether the administrator allows these checks and the server can make them.
	 */
	public static function is_on(): bool {
		return Settings::get( 'external' ) && Web_Client::is_available();
	}

	/**
	 * Checks the next images of a scan for about two seconds.
	 *
	 * @param array $state   Scan state. The cursor becomes -1 when nothing is left.
	 * @param int   $scan_id Scan ID.
	 * @return array{checked: int, broken: int}
	 */
	public function scan_batch( array &$state, int $scan_id ): array {
		$counts = array(
			'checked' => 0,
			'broken'  => 0,
		);
		if ( ! self::is_on() ) {
			$state['cursor'] = -1;
			return $counts;
		}
		$this->sites = $state['sites'] ?? array();
		$end         = microtime( true ) + 2;
		$parallel    = (int) Settings::get( 'ext_parallel' );
		$excluded    = (array) Settings::get( 'ext_skip' );
		do {
			$now     = microtime( true );
			$waiting = array();
			$stopped = array();
			foreach ( $this->sites as $host => $site ) {
				if ( $site['stop'] ) {
					$stopped[] = (string) $host;
				} elseif ( $site['next'] > $now ) {
					$waiting[ (string) $host ] = $site['next'];
				}
			}
			$rows = array();
			$skip = array_merge( $excluded, $stopped, array_map( 'strval', array_keys( $waiting ) ) );
			do {
				$row = Results::next_external( $scan_id, $skip );
				if ( $row ) {
					$rows[] = $row;
					$skip[] = $row->host; // One request at a time for each website.
				}
				$is_full = count( $rows ) >= $parallel;
			} while ( $row && ! $is_full );
			if ( $rows ) {
				foreach ( $this->check( $rows ) as $result ) {
					++$counts['checked'];
					$counts['broken'] += Image_Status::BROKEN_EXTERNAL === $result['status'] ? 1 : 0;
				}
			} elseif ( $waiting ) {
				usleep( (int) max( 10000, min( 1000000, ( min( $waiting ) - $now ) * 1000000 ) ) );
			} else {
				$state['cursor'] = -1;
				break;
			}
		} while ( microtime( true ) < $end );

		$now = microtime( true );
		// Kept between batches: websites to leave alone or to wait for.
		$state['sites']       = array_filter(
			$this->sites,
			static function ( $site ) use ( $now ) {
				return $site['stop'] || $site['timeouts'] || $site['next'] > $now;
			}
		);
		$state['phase_done'] += $counts['checked'];
		return $counts;
	}

	/**
	 * Checks some images outside a scan. The pace is remembered between requests.
	 *
	 * @param object[] $rows Image rows.
	 * @return array<int, array{status: string, detail: string, code: int}> By image ID.
	 */
	public function recheck( array $rows ): array {
		$sites       = get_transient( self::PACE );
		$this->sites = is_array( $sites ) ? $sites : array();
		$results     = $this->check( $rows );
		set_transient( self::PACE, $this->sites, 10 * MINUTE_IN_SECONDS );
		return $results;
	}

	/**
	 * Checks some images now, waiting between requests to the same website, and saves the results.
	 * Images that would take too long are left as they were.
	 *
	 * @param object[] $rows Image rows.
	 * @return array<int, array{status: string, detail: string, code: int}> By image ID.
	 */
	public function check( array $rows ): array {
		$results = array();
		$groups  = array();
		$order   = array();
		foreach ( $rows as $row ) {
			// The first image of each website, then the second of each, so one website is never asked twice at once.
			$order[ $row->host ]                          = ( $order[ $row->host ] ?? -1 ) + 1;
			$groups[ $order[ $row->host ] ][ $row->host ] = $row;
		}
		$parts = array();
		foreach ( $groups as $group ) {
			$parts = array_merge( $parts, array_chunk( $group, max( 1, (int) Settings::get( 'ext_parallel' ) ), true ) );
		}
		$end = microtime( true ) + self::MAX_SECONDS;
		foreach ( $parts as $group ) {
			if ( microtime( true ) > $end || ! $this->wait_for( array_map( 'strval', array_keys( $group ) ) ) ) {
				break;
			}
			$urls = array();
			foreach ( $group as $row ) {
				$image                  = $this->resolver->resolve( $row->url );
				$urls[ (int) $row->id ] = $image && Url_Resolver::EXTERNAL === $image['kind'] ? $row->url : '';
			}
			foreach ( $this->ask( $urls ) as $id => $result ) {
				Results::save_external( $id, $result['status'], $result['detail'], $result['code'], $this->keep_for( $result['status'] ) );
				$results[ $id ] = $result;
				if ( 'external' === $result['detail'] ) {
					// Not asked on purpose. Without this, a scan would pick the same image again and again.
					foreach ( $group as $row ) {
						if ( (int) $row->id === $id ) {
							$this->sites[ $row->host ] = array(
								'next'     => 0,
								'timeouts' => 0,
								'stop'     => true,
							);
						}
					}
				}
			}
		}
		return $results;
	}

	/**
	 * Asks about some addresses, following redirects by hand so that each one is checked for safety.
	 *
	 * @param array<int, string> $urls Addresses by image ID.
	 * @return array<int, array{status: string, detail: string, code: int}>
	 */
	public function ask( array $urls ): array {
		$results = array();
		$jobs    = array();
		foreach ( $urls as $id => $url ) {
			$jobs[ $id ] = array(
				'url'       => $url,
				'method'    => 'HEAD',
				'redirects' => 0,
				'requests'  => 0,
			);
		}
		$end = microtime( true ) + self::MAX_SECONDS;
		while ( $jobs ) {
			$requests = array();
			foreach ( $jobs as $id => $job ) {
				$reason = $this->refuse( $job['url'] );
				$url    = self::ascii( $job['url'] );

				list( $ip, $unsafe ) = '' === $reason ? $this->guard->check( $url ) : array( '', $reason );
				if ( '' === $ip || $job['requests'] >= self::MAX_REQUESTS || microtime( true ) > $end ) {
					$unsafe         = '' === $unsafe || ( 'external' === $unsafe && $job['redirects'] ) ? 'external_unclear' : $unsafe;
					$results[ $id ] = self::result( Image_Status::UNVERIFIED, $unsafe );
					unset( $jobs[ $id ] );
					continue;
				}
				$requests[ $id ] = array(
					'method' => $job['method'],
					'url'    => $url,
					'ip'     => $ip,
				);
			}
			foreach ( $requests ? call_user_func( $this->send, $requests ) : array() as $id => $answer ) {
				$host = $this->host( $jobs[ $id ]['url'] );
				$this->note( $host, $answer );
				++$jobs[ $id ]['requests'];
				$next = self::decide( $jobs[ $id ], $answer );
				if ( isset( $next['status'] ) ) {
					$results[ $id ] = $next;
					unset( $jobs[ $id ] );
				} else {
					$jobs[ $id ] = array_merge( $jobs[ $id ], $next );
				}
			}
		}
		return $results;
	}

	/**
	 * Decides what an answer means.
	 *
	 * @param array $job    Address, method and redirects so far.
	 * @param array $answer From Web_Client.
	 * @return array Either a result, or changes to the job for the next request.
	 */
	public static function decide( array $job, array $answer ): array {
		$code    = $answer['code'];
		$is_head = 'HEAD' === $job['method'];
		if ( 'timeout' === $answer['error'] ) {
			return self::result( Image_Status::TIMEOUT );
		}
		if ( '' !== $answer['error'] ) {
			return $is_head ? array( 'method' => 'GET' ) : self::result( Image_Status::UNVERIFIED, 'external_failed' );
		}
		if ( 429 === $code ) {
			return self::result( Image_Status::RATE_LIMITED, '', $code );
		}
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) && '' !== $answer['location'] ) {
			if ( $job['redirects'] >= self::MAX_REDIRECTS ) {
				return self::result( Image_Status::UNVERIFIED, 'external_redirects', $code );
			}
			return array(
				'url'       => (string) preg_replace( '/#.*$/s', '', \WP_Http::make_absolute_url( trim( $answer['location'] ), $job['url'] ) ),
				'method'    => 'HEAD',
				'redirects' => $job['redirects'] + 1,
			);
		}
		if ( $is_head ) {
			// Some servers answer HEAD wrongly, so only a clear "yes" is accepted from it.
			return 200 === $code && 0 === stripos( $answer['type'], 'image/' ) ? self::result( Image_Status::HEALTHY, '', $code ) : array( 'method' => 'GET' );
		}
		if ( 404 === $code || 410 === $code ) {
			return self::result( Image_Status::BROKEN_EXTERNAL, '', $code );
		}
		if ( 401 === $code || 403 === $code ) {
			return self::result( Image_Status::ACCESS_DENIED, '', $code );
		}
		if ( $code >= 500 ) {
			return self::result( Image_Status::SERVER_ERROR, '', $code );
		}
		if ( 200 === $code || 206 === $code ) {
			if ( Local_Validator::looks_like_image( $answer['start'] ) ) {
				return self::result( Image_Status::HEALTHY, '', $code );
			}
			return self::result( Image_Status::UNVERIFIED, 'external_page', $code );
		}
		return self::result( Image_Status::UNVERIFIED, 'external_unclear', $code );
	}

	/**
	 * Reasons not to contact an address, apart from safety.
	 *
	 * @param string $url Address.
	 * @return string Reason code, or empty.
	 */
	private function refuse( string $url ): string {
		if ( '' === $url ) {
			return 'unknown_location';
		}
		$host = $this->host( $url );
		if ( in_array( $host, (array) Settings::get( 'ext_skip' ), true ) || ! empty( $this->sites[ $host ]['stop'] ) ) {
			return 'external';
		}
		return ( new \WP_Http() )->block_request( $url ) ? 'external_blocked' : '';
	}

	/**
	 * Remembers how a website answered.
	 *
	 * @param string $host   Host.
	 * @param array  $answer Answer.
	 */
	private function note( string $host, array $answer ): void {
		$site             = $this->sites[ $host ] ?? array(
			'next'     => 0,
			'timeouts' => 0,
			'stop'     => false,
		);
		$site['timeouts'] = 'timeout' === $answer['error'] ? $site['timeouts'] + 1 : 0;
		$site['stop']     = $site['stop'] || 429 === $answer['code'] || $site['timeouts'] >= self::MAX_TIMEOUTS;
		// Several requests for one image move the next turn further away.
		$site['next']         = max( microtime( true ), $site['next'] ) + 60 / max( 1, (int) Settings::get( 'ext_rate' ) );
		$this->sites[ $host ] = $site;
	}

	/**
	 * Waits until these websites may be asked again.
	 *
	 * @param string[] $hosts Hosts.
	 * @return bool Whether the wait was short enough.
	 */
	private function wait_for( array $hosts ): bool {
		$until = 0;
		foreach ( $hosts as $host ) {
			$until = max( $until, $this->sites[ $host ]['next'] ?? 0 );
		}
		$wait = $until - microtime( true );
		if ( $wait > 0 && $wait <= 10 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}
		return $wait <= 10;
	}

	/**
	 * How long a result stays valid, in seconds. Temporary problems are looked at again sooner.
	 *
	 * @param string $status Status.
	 */
	private function keep_for( string $status ): int {
		$is_clear = in_array( $status, array( Image_Status::HEALTHY, Image_Status::BROKEN_EXTERNAL, Image_Status::ACCESS_DENIED ), true );
		return DAY_IN_SECONDS * ( $is_clear ? (int) Settings::get( 'ext_days' ) : 1 );
	}

	/**
	 * Host of an address, as stored with images.
	 *
	 * @param string $url Address.
	 */
	private function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * Writes a non-English domain the way servers expect it.
	 *
	 * @param string $url Address.
	 */
	private static function ascii( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! preg_match( '/[^\x00-\x7F]/', $host ) ) {
			return $url;
		}
		try {
			return substr_replace( $url, IdnaEncoder::encode( $host ), (int) strpos( $url, $host ), strlen( $host ) );
		} catch ( \Exception $error ) {
			return $url; // The safety check then refuses it.
		}
	}

	/**
	 * Builds a result.
	 *
	 * @param string $status Status.
	 * @param string $detail Reason code.
	 * @param int    $code   HTTP code.
	 */
	private static function result( string $status, string $detail = '', int $code = 0 ): array {
		return array(
			'status' => $status,
			'detail' => $detail,
			'code'   => $code,
		);
	}
}
