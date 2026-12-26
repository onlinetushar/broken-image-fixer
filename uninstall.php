<?php
/**
 * Uninstall. Data is kept unless the administrator chose to remove it.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

defined( 'COBIF_DIR' ) || define( 'COBIF_DIR', plugin_dir_path( __FILE__ ) );
require_once COBIF_DIR . 'includes/class-autoloader.php';
Autoloader::register();

$cobif_remove = static function () {
	// Each multisite site decides for itself.
	if ( Settings::get( 'remove_data_on_uninstall' ) ) {
		Database::remove_all();
	}
};

if ( is_multisite() ) {
	Database::for_each_site( $cobif_remove );
} else {
	$cobif_remove();
}
