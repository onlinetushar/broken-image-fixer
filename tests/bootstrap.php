<?php
/**
 * PHPUnit start-up.
 *
 * @package ContentOcean\BrokenImageFixer
 */

$cobif_root = dirname( __DIR__ );
require_once $cobif_root . '/vendor/autoload.php';
$cobif_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
require_once $cobif_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/broken-image-fixer.php';
	}
);

require $cobif_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/scan-test-case.php';
