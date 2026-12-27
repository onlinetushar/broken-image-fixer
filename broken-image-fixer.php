<?php
/**
 * Plugin Name:       Broken Image Fixer by Online Tushar
 * Description:       Find broken and missing images across your site, see where they are used, and repair them safely.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Online Tushar
 * Author URI:        https://onlinetushar.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       broken-image-fixer
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

define( 'COBIF_VERSION', '1.0.0' );
define( 'COBIF_FILE', __FILE__ );
define( 'COBIF_DIR', plugin_dir_path( __FILE__ ) );

require_once COBIF_DIR . 'includes/class-autoloader.php';
Autoloader::register();

register_activation_hook( __FILE__, array( Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Deactivator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
