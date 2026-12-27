<?php
/**
 * Theme and plugin files.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Scanner;

use ContentOcean\BrokenImageFixer\Extractors\Css_Extractor;
use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Utilities\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Reads stylesheets of the active theme and plugins, and a block theme's templates. Never changes a file.
 *
 * Only images that need attention are recorded, because these files name many working ones.
 */
final class File_Source {

	const MAX_FILES = 5000;
	const MAX_BYTES = 3 * MB_IN_BYTES;

	/**
	 * Folders that hold tools and sources, not files that visitors load.
	 */
	const SKIPPED = array( 'node_modules', 'vendor', 'tests', 'test', 'src' );

	/**
	 * Files found, kept for the rest of the request.
	 *
	 * @var string[]|null
	 */
	private static $files = null;

	/**
	 * Lists the files to read. The position of a file is its ID during a scan.
	 *
	 * @return string[] Full paths.
	 */
	public static function files(): array {
		if ( null !== self::$files ) {
			return self::$files;
		}
		$found = array();
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $theme ) {
			$theme = wp_normalize_path( $theme );
			$found = array_merge( $found, self::walk( $theme, array( 'css' ) ) );
			foreach ( array(
				'templates' => 'html',
				'parts'     => 'html',
				'patterns'  => 'php',
			) as $folder => $type ) {
				$found = array_merge( $found, self::walk( $theme . '/' . $folder, array( $type ) ) );
			}
		}
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$own = dirname( plugin_basename( COBIF_FILE ) );
		foreach ( array_unique( array_map( 'dirname', $plugins ) ) as $folder ) {
			if ( '.' !== $folder && $own !== $folder ) {
				$found = array_merge( $found, self::walk( wp_normalize_path( WP_PLUGIN_DIR . '/' . $folder ), array( 'css' ) ) );
			}
		}
		$found = array_values( array_unique( $found ) );
		sort( $found );
		self::$files = array_slice( $found, 0, self::MAX_FILES );
		return self::$files;
	}

	/**
	 * Finds the next files.
	 *
	 * @param int $after Last position handled.
	 * @param int $limit Most to return.
	 * @return int[] Positions, starting at 1.
	 */
	public static function next_ids( int $after, int $limit ): array {
		if ( ! $after ) {
			self::$files = null;
		}
		$total = count( self::files() );
		return $after < $total ? range( $after + 1, min( $total, $after + $limit ) ) : array();
	}

	/**
	 * Reads and records a group of files.
	 *
	 * @param Recorder $recorder Recorder.
	 * @param int      $scan_id  Scan ID.
	 * @param int[]    $ids      Positions.
	 * @return array{found: int, checked: int, broken: int, keys: string[]}
	 */
	public static function scan( Recorder $recorder, int $scan_id, array $ids ): array {
		$references = array();
		foreach ( $ids as $id ) {
			$path = self::files()[ $id - 1 ] ?? '';
			if ( '' === $path || ! is_readable( $path ) || filesize( $path ) > self::MAX_BYTES ) {
				continue;
			}
			$name = self::name( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
			$text = (string) file_get_contents( $path );
			$hash = hash( 'sha256', $text );
			foreach ( self::images( $path, $text ) as $item ) {
				$image = $recorder->resolver->resolve( $item['url'], $item['base'] );
				if ( ! $image || Image_Status::HEALTHY === $recorder->validator->check( $image )['status'] ) {
					continue;
				}
				$references[] = array(
					'image'      => $image,
					'attachment' => null,
					'deleted'    => false,
					'use'        => array(
						'source'       => 'file',
						'object_type'  => 'file',
						'object_id'    => (int) sprintf( '%u', crc32( $name ) ),
						'post_type'    => '',
						'field'        => Text::shorten( $name ),
						'location'     => array( 'line' => $item['line'] ),
						'raw'          => $item['url'],
						'content_hash' => $hash,
						'repair'       => 'manual',
					),
				);
			}
		}
		return $recorder->record( $scan_id, $references );
	}

	/**
	 * Forgets places that were not found again, once every file has been read.
	 *
	 * @param int $scan_id Scan ID.
	 */
	public static function finish( int $scan_id ): void {
		Results::remove_source( 'file', $scan_id );
	}

	/**
	 * Lists the images in one file.
	 *
	 * @param string $path Full path.
	 * @param string $text Contents.
	 * @return array<int, array{url: string, base: string, line: int}>
	 */
	private static function images( string $path, string $text ): array {
		$found = array();
		if ( '.css' === substr( $path, -4 ) ) {
			$base = content_url( substr( $path, strlen( wp_normalize_path( WP_CONTENT_DIR ) ) + 1 ) );
			foreach ( Css_Extractor::images( $text ) as $token ) {
				$found[] = array(
					'url'  => $token['url'],
					'base' => $base,
					'line' => substr_count( $text, "\n", 0, $token['start'] ) + 1,
				);
			}
			return $found;
		}
		if ( '.php' === substr( $path, -4 ) ) {
			// Patterns name their images through these two functions. Any other PHP is left alone.
			$text = (string) preg_replace_callback(
				'~<\?php\s+echo\s+(?:esc_url\(\s*)?(get_template_directory_uri|get_stylesheet_directory_uri|get_theme_file_uri|get_parent_theme_file_uri)\(\s*(?:([\'"])([^\'"]*)\2)?\s*\)\s*\)?\s*;?\s*\?>~',
				static function ( $part ) {
					$is_parent = in_array( $part[1], array( 'get_template_directory_uri', 'get_parent_theme_file_uri' ), true );
					if ( 'get_theme_file_uri' === $part[1] ) {
						$is_parent = ! file_exists( get_stylesheet_directory() . '/' . ltrim( $part[3] ?? '', '/' ) );
					}
					$folder = $is_parent ? get_template_directory_uri() : get_stylesheet_directory_uri();
					return isset( $part[3] ) ? $folder . '/' . ltrim( $part[3], '/' ) : $folder;
				},
				$text
			);
		}
		foreach ( Html_Extractor::extract( $text ) as $item ) {
			if ( '' !== $item['url'] && false === strpos( $item['url'], '<?' ) && false === strpos( $item['url'], '?>' ) ) {
				$name    = wp_basename( $item['url'] );
				$at      = '' === $name ? false : strpos( $text, $name );
				$found[] = array(
					'url'  => $item['url'],
					'base' => home_url( '/' ),
					'line' => false === $at ? 1 : substr_count( $text, "\n", 0, $at ) + 1,
				);
			}
		}
		return $found;
	}

	/**
	 * Short name of a file, starting at "themes" or "plugins".
	 *
	 * @param string $path Full path.
	 */
	private static function name( string $path ): string {
		$content = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		return 0 === strpos( $path, $content ) ? substr( $path, strlen( $content ) ) : wp_basename( dirname( $path ) ) . '/' . wp_basename( $path );
	}

	/**
	 * Finds files of some types in a folder.
	 *
	 * @param string   $folder Full path.
	 * @param string[] $types  File name endings.
	 * @return string[]
	 */
	private static function walk( string $folder, array $types ): array {
		if ( ! is_dir( $folder ) ) {
			return array();
		}
		$content = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		$found   = array();
		$filter  = new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ),
			static function ( $item ) {
				return ! $item->isDir() || ( ! in_array( $item->getFilename(), self::SKIPPED, true ) && '.' !== $item->getFilename()[0] );
			}
		);
		foreach ( new \RecursiveIteratorIterator( $filter, \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD ) as $item ) {
			$path = wp_normalize_path( $item->getPathname() );
			if ( $item->isFile() && in_array( strtolower( $item->getExtension() ), $types, true ) && 0 === strpos( $path, $content ) ) {
				$found[] = $path;
				if ( count( $found ) >= self::MAX_FILES ) {
					break;
				}
			}
		}
		return $found;
	}
}
