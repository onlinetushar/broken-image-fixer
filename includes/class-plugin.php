<?php
/**
 * Plugin start-up.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the plugin to WordPress.
 */
final class Plugin {

	/**
	 * Capability needed to use the plugin.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Registers hooks. Nothing here runs a query or loads assets on the public site.
	 */
	public static function boot(): void {
		add_filter( 'wpmu_drop_tables', array( Database::class, 'add_to_dropped_tables' ), 10, 2 );
		Scheduler::register();
		Schedule::register();
		Display::register();
		Protection::register();
		add_action( 'rest_api_init', array( Rest_Controller::class, 'register' ) );

		if ( is_admin() ) {
			// Also covers updates, and multisite sites that have not used the plugin yet.
			add_action( 'admin_init', array( Database::class, 'maybe_upgrade' ), 5 );
			add_action( 'admin_init', array( Settings::class, 'register' ) );
			( new Admin\Admin() )->register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'bif', Cli\Commands::class );
		}
	}
}
