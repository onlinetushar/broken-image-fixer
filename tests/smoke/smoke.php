<?php
/**
 * Installs the built ZIP in a throwaway WordPress and exercises its lifecycle.
 * Run through bin/smoke.sh.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable WordPress.PHP.DevelopmentFunctions, WordPress.WP.AlternativeFunctions, WordPress.DB, WordPress.NamingConventions.PrefixAllGlobals
$cobif_errors = array();
set_error_handler(
	static function ( $type, $message, $file, $line ) use ( &$cobif_errors ) {
		if ( false !== strpos( $file, 'broken-image-fixer' ) ) {
			$cobif_errors[] = "$message in " . basename( $file ) . ":$line";
		}
		return false;
	}
);
$cobif_out = array();
define( 'WP_ADMIN', true );
try {
	require '/wordpress/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	global $wpdb, $wp_version;
	wp_set_current_user( get_users( array( 'role' => 'administrator' ) )[0]->ID );
	$cobif_db     = '\ContentOcean\BrokenImageFixer\Database';
	$cobif_admin  = '\ContentOcean\BrokenImageFixer\Admin\Admin';
	$cobif_plugin = 'broken-image-fixer/broken-image-fixer.php';
	$upgrader     = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
	$cobif_posts  = md5( wp_json_encode( $wpdb->get_results( "SELECT * FROM $wpdb->posts" ) ) );

	$cobif_out['versions']  = "WordPress $wp_version, PHP " . PHP_VERSION;
	$cobif_out['installed'] = true === $upgrader->install( '/share/plugin.zip' );
	wp_cache_flush();
	$cobif_out['activated']         = null === activate_plugin( $cobif_plugin );
	$cobif_out['tables_created']    = array() === $cobif_db::missing_tables();
	$cobif_out['content_unchanged'] = md5( wp_json_encode( $wpdb->get_results( "SELECT * FROM $wpdb->posts" ) ) ) === $cobif_posts;
	foreach ( array( 'dashboard', 'settings', 'tools' ) as $cobif_tab ) {
		$_GET['tab'] = $cobif_tab;
		ob_start();
		( new $cobif_admin() )->render();
		$cobif_out[ "tab_$cobif_tab" ] = strlen( ob_get_clean() ) > 500;
	}
	deactivate_plugins( $cobif_plugin );
	$cobif_out['data_kept_when_off'] = array() === $cobif_db::missing_tables();
	update_option( 'cobif_settings', array( 'remove_data_on_uninstall' => true ) );
	$cobif_out['deleted']      = true === delete_plugins( array( $cobif_plugin ) );
	$cobif_out['data_removed'] = $cobif_db::TABLES === $cobif_db::missing_tables() && false === get_option( 'cobif_settings' );
} catch ( Throwable $cobif_e ) {
	$cobif_errors[] = get_class( $cobif_e ) . ': ' . $cobif_e->getMessage();
}
$cobif_out['plugin_errors'] = $cobif_errors;
file_put_contents( '/share/result.json', json_encode( $cobif_out, JSON_PRETTY_PRINT ) );
