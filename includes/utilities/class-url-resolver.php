<?php
/**
 * Image address handling.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Utilities;

use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an image reference into one standard address and, for local images, a file path.
 *
 * Works out paths only. It never reads files or sends requests.
 */
final class Url_Resolver {

	const LOCAL    = 'local';
	const EXTERNAL = 'external';
	const DYNAMIC  = 'dynamic'; // On this site, but not a plain image file.
	const UNKNOWN  = 'unknown'; // Cannot be matched to a safe local path.

	/**
	 * Longer references are ignored. Real image addresses are far shorter.
	 */
	const MAX_LENGTH = 8000;

	const EXTENSIONS = array( 'jpg', 'jpeg', 'jpe', 'jfif', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico', 'tif', 'tiff', 'heic', 'heif' );

	/**
	 * Address prefixes and the folders they map to, longest first.
	 *
	 * @var array<int, array{host: string, path: string, dir: string, origin: string}>
	 */
	private $maps = array();

	/**
	 * Hosts that belong to this site.
	 *
	 * @var array<string, bool>
	 */
	private $hosts = array();

	/**
	 * Uploads folder.
	 *
	 * @var string
	 */
	private $upload_dir;

	/**
	 * Uploads address, without a trailing slash.
	 *
	 * @var string
	 */
	private $upload_url;

	/**
	 * Home address, without a trailing slash.
	 *
	 * @var string
	 */
	private $home;

	/**
	 * Reads the site's addresses and folders once.
	 */
	public function __construct() {
		// Stored values are used because language plugins filter home_url().
		$this->home = untrailingslashit( (string) get_option( 'home' ) );
		$site       = untrailingslashit( (string) get_option( 'siteurl' ) );
		$uploads    = wp_get_upload_dir();

		$this->upload_dir = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$this->upload_url = untrailingslashit( set_url_scheme( $uploads['baseurl'], wp_parse_url( $this->home, PHP_URL_SCHEME ) ) );

		$root    = untrailingslashit( wp_normalize_path( ABSPATH ) );
		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$this->add_map( $this->upload_url, $this->upload_dir );
		$this->add_map( content_url(), $content );
		$this->add_map( $site . '/wp-content', $content );
		$this->add_map( $site, $root );
		$home_dir = $this->home_dir( $site, $root );
		if ( '' !== $home_dir ) {
			$this->add_map( $this->home, $home_dir );
		}

		/**
		 * Filters extra host names that serve this site's own files, such as an old domain.
		 *
		 * @param string[] $hosts Host names without a scheme.
		 */
		foreach ( (array) apply_filters( 'cobif_local_hosts', (array) Settings::get( 'local_hosts' ) ) as $host ) {
			$this->hosts[ $this->host_key( strtolower( (string) $host ) ) ] = true;
		}
		$this->hosts[ $this->host_of( $this->home ) ] = true;
		$this->hosts[ $this->host_of( $site ) ]       = true;

		usort(
			$this->maps,
			static function ( $a, $b ) {
				return strlen( $b['path'] ) <=> strlen( $a['path'] );
			}
		);
	}

	/**
	 * Resolves one reference.
	 *
	 * @param string $reference Address as written, with HTML entities already decoded.
	 * @param string $base      Page address, needed only for references without a leading slash.
	 * @return array{kind: string, hash: string, url: string, host: string, filename: string, path: string, upload: string}|null
	 *         Null when the reference is not a loadable address, such as a data URI.
	 */
	public function resolve( string $reference, string $base = '' ) {
		$reference = trim( str_replace( array( "\t", "\r", "\n" ), '', $reference ) );
		if ( '' === $reference || '#' === $reference[0] || strlen( $reference ) > self::MAX_LENGTH ) {
			return null;
		}
		if ( preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $reference, $scheme ) && ! in_array( strtolower( $scheme[1] ), array( 'http', 'https' ), true ) ) {
			return null;
		}

		$parts = wp_parse_url( $this->absolute( $reference, $base ) );
		if ( ! $parts || empty( $parts['host'] ) ) {
			return $this->result( self::UNKNOWN, Text::clean( $reference ), '', '' );
		}

		$scheme   = strtolower( $parts['scheme'] ?? 'https' );
		$host     = strtolower( $parts['host'] );
		$port     = isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ? ':' . (int) $parts['port'] : '';
		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$segments = $this->segments( $parts['path'] ?? '/' );
		$filename = (string) end( $segments );
		$encoded  = '/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		$url      = $scheme . '://' . $host . $port . $encoded . $query;
		$host_key = $this->host_key( $host . $port );

		$map = $this->find_map( $host_key, '/' . implode( '/', $segments ) );
		if ( ! $map ) {
			$kind = isset( $this->hosts[ $host_key ] ) ? self::UNKNOWN : self::EXTERNAL;
			return $this->result( $kind, Text::clean( $url ), $host . $port, $filename );
		}
		foreach ( $segments as $segment ) {
			// An encoded slash or null byte could point outside the expected folder.
			if ( preg_match( '#[/\\\\\x00]#', $segment ) ) {
				return $this->result( self::UNKNOWN, Text::clean( $url ), $host . $port, $filename );
			}
		}
		if ( ! in_array( strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) ) {
			return $this->result( self::DYNAMIC, Text::clean( $url ), $host . $port, $filename );
		}

		return $this->from_path( $map['dir'] . $map['rest'], $map['origin'] . $encoded );
	}

	/**
	 * Describes a file from its path inside the uploads folder.
	 *
	 * @param string $relative Path as stored in the attachment record.
	 */
	public function from_upload( string $relative ): array {
		return $this->from_path( $this->upload_dir . '/' . ltrim( wp_normalize_path( $relative ), '/' ), '' );
	}

	/**
	 * Describes an attachment that has no usable file address.
	 *
	 * @param int $id Attachment ID.
	 */
	public function from_attachment_id( int $id ): array {
		$result         = $this->result( self::UNKNOWN, '', '', '' );
		$result['hash'] = hash( 'sha256', 'attachment:' . $id );
		return $result;
	}

	/**
	 * Uploads folder.
	 */
	public function upload_dir(): string {
		return $this->upload_dir;
	}

	/**
	 * Folders that scans may read image files from.
	 *
	 * @return string[]
	 */
	public function folders(): array {
		return array_values( array_unique( array_column( $this->maps, 'dir' ) ) );
	}

	/**
	 * Whether an address uses one of the site's own host names.
	 *
	 * @param string $url Absolute address.
	 */
	public function is_own_host( string $url ): bool {
		return isset( $this->hosts[ $this->host_of( $url ) ] );
	}

	/**
	 * Whether uploads are served from another host or stored outside the local disk.
	 */
	public function uploads_are_remote(): bool {
		return false !== strpos( $this->upload_dir, '://' ) || ! $this->is_own_host( $this->upload_url );
	}

	/**
	 * Describes a local file. One file always gets one address, however it was written.
	 *
	 * @param string $path Full path.
	 * @param string $url  Address to use when the file is outside uploads.
	 */
	private function from_path( string $path, string $url ): array {
		$upload = '';
		if ( 0 === strpos( $path, $this->upload_dir . '/' ) ) {
			$upload = substr( $path, strlen( $this->upload_dir ) + 1 );
			$url    = $this->upload_url . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $upload ) ) );
		}
		$parts            = wp_parse_url( $url );
		$result           = $this->result( self::LOCAL, $url, ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ), wp_basename( $path ) );
		$result['path']   = $path;
		$result['upload'] = $upload;
		return $result;
	}

	/**
	 * Builds a result.
	 *
	 * @param string $kind     One of the class constants.
	 * @param string $url      Standard address.
	 * @param string $host     Host, with any unusual port.
	 * @param string $filename Decoded file name.
	 */
	private function result( string $kind, string $url, string $host, string $filename ): array {
		return array(
			'kind'     => $kind,
			'hash'     => hash( 'sha256', $url ),
			'url'      => $url,
			'host'     => Text::shorten( $host ),
			'filename' => Text::shorten( $filename ),
			'path'     => '',
			'upload'   => '',
		);
	}

	/**
	 * Completes a partial address the way a browser does.
	 *
	 * @param string $reference Reference.
	 * @param string $base      Page address.
	 */
	private function absolute( string $reference, string $base ): string {
		if ( preg_match( '#^https?:#i', $reference ) ) {
			return $reference;
		}
		$home = wp_parse_url( $this->home );
		if ( 0 === strpos( $reference, '//' ) ) {
			return $home['scheme'] . ':' . $reference;
		}
		$origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		if ( '/' === $reference[0] ) {
			return $origin . $reference;
		}
		$path = (string) wp_parse_url( '' === $base ? $this->home . '/' : $base, PHP_URL_PATH );
		return $origin . '/' . ltrim( substr( $path, 0, (int) strrpos( $path, '/' ) + 1 ), '/' ) . $reference;
	}

	/**
	 * Decodes a path and removes "." and ".." parts, never going above the root.
	 *
	 * @param string $path Encoded path.
	 * @return string[]
	 */
	private function segments( string $path ): array {
		$out = array();
		foreach ( explode( '/', $path ) as $segment ) {
			$segment = rawurldecode( $segment );
			if ( '..' === $segment ) {
				array_pop( $out );
			} elseif ( '' !== $segment && '.' !== $segment ) {
				$out[] = $segment;
			}
		}
		return $out;
	}

	/**
	 * Finds the folder for an address.
	 *
	 * @param string $host Host key.
	 * @param string $path Decoded path.
	 * @return array|null Map, with the remaining path in "rest".
	 */
	private function find_map( string $host, string $path ) {
		foreach ( $this->maps as $map ) {
			$same_host = $map['host'] === $host || ( isset( $this->hosts[ $host ] ) && isset( $this->hosts[ $map['host'] ] ) );
			if ( $same_host && 0 === strpos( $path, $map['path'] . '/' ) ) {
				$map['rest'] = substr( $path, strlen( $map['path'] ) );
				return $map;
			}
		}
		return null;
	}

	/**
	 * Links an address prefix to a folder.
	 *
	 * @param string $url Address prefix.
	 * @param string $dir Folder.
	 */
	private function add_map( string $url, string $dir ): void {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return;
		}
		$port         = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$home         = wp_parse_url( $this->home );
		$this->maps[] = array(
			'host'   => $this->host_of( $url ),
			'path'   => rtrim( rawurldecode( $parts['path'] ?? '' ), '/' ),
			'dir'    => $dir,
			'origin' => ( $home['scheme'] ?? 'https' ) . '://' . strtolower( $parts['host'] ) . $port,
		);
	}

	/**
	 * Works out the folder behind the home address when WordPress has its own subfolder.
	 *
	 * @param string $site Site address.
	 * @param string $root WordPress folder.
	 * @return string Empty when it cannot be known.
	 */
	private function home_dir( string $site, string $root ): string {
		if ( $site === $this->home ) {
			return $root;
		}
		$home_path = (string) wp_parse_url( $this->home, PHP_URL_PATH );
		$site_path = (string) wp_parse_url( $site, PHP_URL_PATH );
		$extra     = substr( $site_path, strlen( $home_path ) );
		$is_inside = '' === $home_path || 0 === strpos( $site_path, $home_path ); // PHP 7.4 cannot search for an empty text.
		if ( ! $is_inside || '' === $extra ) {
			return $site_path === $home_path ? $root : '';
		}
		return substr( $root, -strlen( $extra ) ) === $extra ? substr( $root, 0, -strlen( $extra ) ) : '';
	}

	/**
	 * Host key of a full address.
	 *
	 * @param string $url Address.
	 */
	private function host_of( string $url ): string {
		$parts = wp_parse_url( $url );
		$port  = isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ? ':' . $parts['port'] : '';
		return $this->host_key( strtolower( $parts['host'] ?? '' ) . $port );
	}

	/**
	 * Treats www and non-www as the same site.
	 *
	 * @param string $host Lowercase host.
	 */
	private function host_key( string $host ): string {
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
