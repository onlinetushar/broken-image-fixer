<?php
/**
 * Class loading.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Maps plugin classes to WordPress-style file names.
 *
 * Admin\Foo_Bar loads admin/class-foo-bar.php. Every other class loads from
 * includes/, with any sub-namespace as a lowercase folder.
 */
final class Autoloader {

	/**
	 * Registers the autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'load' ) );
	}

	/**
	 * Loads one class file, if the class belongs to this plugin.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function load( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$parts = explode( '\\', strtolower( str_replace( '_', '-', substr( $class_name, strlen( $prefix ) ) ) ) );
		$file  = 'class-' . array_pop( $parts ) . '.php';
		if ( ! $parts || 'admin' !== $parts[0] ) {
			array_unshift( $parts, 'includes' );
		}

		$path = COBIF_DIR . implode( '/', $parts ) . '/' . $file;
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
