<?php
/**
 * Activation.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares storage. Never scans, edits content or sends requests.
 */
final class Activator {

	/**
	 * Creates tables for the current site.
	 *
	 * On network activation, other sites are prepared when an administrator
	 * first opens their dashboard, so large networks do not time out here.
	 */
	public static function activate(): void {
		Database::maybe_upgrade();
		Schedule::sync(); // Planned scans stop while the plugin is off.
	}
}
