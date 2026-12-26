<?php
/**
 * Safety check for addresses on other websites.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Validators;

defined( 'ABSPATH' ) || exit;

/**
 * Allows only public web servers, so an image address can never be used to reach a private network.
 */
final class Address_Guard {

	/**
	 * IPv4 ranges that are not public, beyond those PHP knows on every version.
	 */
	const CLOSED = array( '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3' );

	/**
	 * Looks up a name. Replaced only by tests.
	 *
	 * @var callable
	 */
	private $lookup;

	/**
	 * Results of this request.
	 *
	 * @var array<string, string[]>
	 */
	private $known = array();

	/**
	 * Sets up the guard.
	 *
	 * @param callable|null $lookup Takes a host name and returns its IP addresses.
	 */
	public function __construct( $lookup = null ) {
		$this->lookup = $lookup ? $lookup : array( self::class, 'lookup' );
	}

	/**
	 * Checks an address and chooses the server to contact.
	 *
	 * @param string $url Address.
	 * @return array{0: string, 1: string} The server's IP address, or empty and a reason code.
	 */
	public function check( string $url ): array {
		$parts = wp_parse_url( $url );
		$ports = array(
			'http'  => 80,
			'https' => 443,
		);
		$port  = $ports[ strtolower( $parts['scheme'] ?? '' ) ] ?? 0;
		if ( ! $port || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ( $parts['port'] ?? $port ) !== $port || preg_match( '/[\x00-\x20\\\\]/', $url ) ) {
			return array( '', 'external_unsafe' );
		}
		$host = strtolower( $parts['host'] );
		if ( '[' === $host[0] ) {
			$addresses = array( trim( $host, '[]' ) );
		} elseif ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$addresses = array( $host );
		} elseif ( preg_match( '/(?:^|\.)(?:0x[0-9a-f]*|\d+)\.?$/', $host ) || ! preg_match( '/^[a-z0-9_](?:[a-z0-9._-]*[a-z0-9])?$/', $host ) ) {
			// Also refuses short and hexadecimal spellings of a number address, which programs read differently.
			return array( '', 'external_unsafe' );
		} else {
			$this->known[ $host ] = $this->known[ $host ] ?? (array) call_user_func( $this->lookup, $host );
			$addresses            = $this->known[ $host ];
		}
		if ( ! $addresses ) {
			return array( '', 'external_no_server' );
		}
		foreach ( $addresses as $address ) {
			if ( ! self::is_public( $address ) ) {
				return array( '', 'external_unsafe' );
			}
		}
		return array( reset( $addresses ), '' );
	}

	/**
	 * Whether an IP address belongs to the public internet.
	 *
	 * @param string $address IP address.
	 */
	public static function is_public( string $address ): bool {
		if ( filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$number = ip2long( $address );
			foreach ( self::CLOSED as $range ) {
				list( $start, $bits ) = explode( '/', $range );
				$mask                 = -1 << ( 32 - (int) $bits );
				if ( ( $number & $mask ) === ( ip2long( $start ) & $mask ) ) {
					return false;
				}
			}
			return true;
		}
		if ( ! filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return false;
		}
		$bytes = bin2hex( (string) inet_pton( $address ) );
		// Only 2000::/3 is in public use. Inside it, some ranges wrap an IPv4 address or are for examples.
		return in_array( $bytes[0], array( '2', '3' ), true ) && ! preg_match( '/^(?:2001(?:0000|0db8|00[12])|2002|3fff)/', $bytes );
	}

	/**
	 * Looks up a host name.
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	private static function lookup( string $host ): array {
		$found = gethostbynamel( $host );
		if ( $found ) {
			return $found;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors -- A failed lookup gives a warning, but is a normal result here.
		$records = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_AAAA ) : array();
		return is_array( $records ) ? array_column( $records, 'ipv6' ) : array();
	}
}
