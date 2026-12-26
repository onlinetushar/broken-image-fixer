<?php
/**
 * Requests to other websites.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Validators;

use ContentOcean\BrokenImageFixer\Settings;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;
use WpOrg\Requests\Transport\Curl;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a few small requests at the same time, through the request library that WordPress includes.
 *
 * WordPress's own functions send one request at a time and look the server up again after the
 * safety check. Here each request goes only to the server that was checked. Redirects are not
 * followed, no cookies or logins are sent, and certificates are always checked.
 */
final class Web_Client {

	/**
	 * Most bytes to receive from one request.
	 */
	const MAX_BYTES = 65536;

	/**
	 * Whether this server can send such requests.
	 */
	public static function is_available(): bool {
		// A proxy would look the server up itself, after our check.
		return function_exists( 'curl_multi_init' ) && ! ( defined( 'WP_PROXY_HOST' ) && WP_PROXY_HOST ) && class_exists( Curl::class );
	}

	/**
	 * Sends requests.
	 *
	 * @param array<int|string, array{method: string, url: string, ip: string}> $requests Checked requests.
	 * @return array<int|string, array{code: int, type: string, location: string, start: string, error: string}>
	 */
	public function send( array $requests ): array {
		$out     = array();
		$list    = array();
		$timeout = (int) Settings::get( 'ext_timeout' );
		foreach ( $requests as $id => $request ) {
			$out[ $id ] = array(
				'code'     => 0,
				'type'     => '',
				'location' => '',
				'start'    => '',
				'error'    => '',
			);
			$parts      = wp_parse_url( $request['url'] );
			$port       = $parts['port'] ?? ( 'http' === strtolower( $parts['scheme'] ) ? 80 : 443 );
			$address    = false === strpos( $request['ip'], ':' ) ? $request['ip'] : '[' . $request['ip'] . ']';
			$hooks      = new Hooks();
			$hooks->register(
				'curl.before_multi_add',
				static function ( &$handle ) use ( &$out, $id, $parts, $port, $address ) {
					// phpcs:disable WordPress.WP.AlternativeFunctions -- Options that the WordPress functions do not offer.
					curl_setopt( $handle, CURLOPT_RESOLVE, array( trim( $parts['host'], '[]' ) . ':' . $port . ':' . $address ) );
					curl_setopt( $handle, CURLOPT_PROXY, '' );
					curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false );
					curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
					curl_setopt(
						$handle,
						CURLOPT_PROGRESSFUNCTION,
						static function ( $handle, $expected, $received ) use ( &$out, $id ) {
							unset( $expected );
							if ( $received <= self::MAX_BYTES ) {
								return 0;
							}
							$out[ $id ]['code'] = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
							$out[ $id ]['type'] = (string) curl_getinfo( $handle, CURLINFO_CONTENT_TYPE );
							return 1; // Enough is known, so stop.
						}
					);
					// phpcs:enable WordPress.WP.AlternativeFunctions
				}
			);
			$hooks->register(
				'request.progress',
				static function ( $data ) use ( &$out, $id ) {
					if ( strlen( $out[ $id ]['start'] ) < 1024 ) {
						$out[ $id ]['start'] = substr( $out[ $id ]['start'] . $data, 0, 1024 );
					}
				}
			);
			$list[ $id ] = array(
				'url'     => $request['url'],
				'type'    => $request['method'],
				'headers' => array( 'Accept' => 'image/*,*/*;q=0.5' ) + ( 'GET' === $request['method'] ? array( 'Range' => 'bytes=0-1023' ) : array() ),
				'options' => array(
					'hooks'            => $hooks,
					'timeout'          => $timeout,
					'connect_timeout'  => $timeout,
					'follow_redirects' => false,
					'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
					'useragent'        => 'Mozilla/5.0 (compatible; WordPress image check)',
					'max_bytes'        => self::MAX_BYTES,
				),
			);
		}
		$answers = Requests::request_multiple( $list, array( 'transport' => Curl::class ) );
		foreach ( $answers as $id => $answer ) {
			if ( $answer instanceof Response ) {
				$out[ $id ]['code']     = (int) $answer->status_code;
				$out[ $id ]['type']     = (string) ( $answer->headers['content-type'] ?? '' );
				$out[ $id ]['location'] = (string) ( $answer->headers['location'] ?? '' );
			} elseif ( ! $out[ $id ]['code'] ) {
				$out[ $id ]['error'] = 28 === (int) $answer->getCode() || false !== stripos( $answer->getMessage(), 'timed out' ) ? 'timeout' : 'failed';
			}
		}
		return $out;
	}
}
