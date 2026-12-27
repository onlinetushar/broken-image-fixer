<?php
/**
 * Test-only configuration. The database is wiped on every run.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride, WordPress.NamingConventions.PrefixAllGlobals
$cobif_dev = dirname( __DIR__ ) . '/.dev';
define( 'ABSPATH', $cobif_dev . '/' . ( getenv( 'COBIF_WORDPRESS' ) ? getenv( 'COBIF_WORDPRESS' ) : 'wordpress' ) . '/' );
define( 'WP_DEBUG', ! getenv( 'COBIF_WORDPRESS' ) ); // An old WordPress on a new PHP gives thousands of notices about itself.
define( 'DB_NAME', ( getenv( 'WP_MULTISITE' ) ? 'cobif_tests_ms' : 'cobif_tests' ) . getenv( 'COBIF_DB_SUFFIX' ) );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', '' );
$cobif_socket = getenv( 'COBIF_SOCKET' ) ? getenv( 'COBIF_SOCKET' ) : $cobif_dev . '/db.sock';
define( 'DB_HOST', getenv( 'COBIF_DB_HOST' ) ? getenv( 'COBIF_DB_HOST' ) : 'localhost:' . $cobif_socket );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Broken Image Fixer Tests' );
define( 'WP_PHP_BINARY', PHP_BINARY );
$table_prefix = 'custom_';
