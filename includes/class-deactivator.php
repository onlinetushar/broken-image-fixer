<?php
/**
 * Deactivation.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Stops background work. Saved data is kept.
 */
final class Deactivator {

	/**
	 * Cron hooks owned by the plugin.
	 */
	const CRON_HOOKS = array( 'cobif_run_batch', 'cobif_scheduled_scan', 'cobif_cleanup', 'cobif_test_tasks' );

	/**
	 * Clears this site's scheduled events, or every site's on network deactivation.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated for the network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			Database::for_each_site( array( self::class, 'clear_events' ) );
			return;
		}
		self::clear_events();
	}

	/**
	 * Clears scheduled events for the current site.
	 */
	public static function clear_events(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
}
