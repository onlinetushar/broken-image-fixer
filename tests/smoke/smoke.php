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
		if ( ( error_reporting() & $type ) && false !== strpos( $file, 'broken-image-fixer' ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Only reads it, to leave out messages silenced on purpose.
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
	$cobif_out['activated'] = null === activate_plugin( $cobif_plugin );
	\ContentOcean\BrokenImageFixer\Plugin::boot(); // WordPress does this on the next request.
	$cobif_out['tables_created']    = array() === $cobif_db::missing_tables();
	$cobif_out['content_unchanged'] = md5( wp_json_encode( $wpdb->get_results( "SELECT * FROM $wpdb->posts" ) ) ) === $cobif_posts;
	foreach ( array( 'dashboard', 'scan', 'images', 'history', 'settings', 'tools' ) as $cobif_tab ) {
		$_GET['tab'] = $cobif_tab;
		ob_start();
		( new $cobif_admin() )->render();
		$cobif_out[ "tab_$cobif_tab" ] = strlen( ob_get_clean() ) > 500;
	}
	wp_insert_post(
		array(
			'post_title'   => 'Smoke',
			'post_status'  => 'publish',
			'post_content' => '<img src="/wp-content/uploads/2024/01/gone.jpg"><img src="/wp-includes/images/w-logo-blue.png">',
		)
	);
	$cobif_runner = '\ContentOcean\BrokenImageFixer\Scanner\Runner';
	$cobif_scans  = '\ContentOcean\BrokenImageFixer\Repositories\Scans';
	foreach ( array( 'first_scan', 'second_scan' ) as $cobif_name ) {
		$cobif_runner::start( 'full' );
		for ( $cobif_i = 0; $cobif_i < 20; $cobif_i++ ) {
			$cobif_runner::run( 5 );
		}
		$cobif_done               = $cobif_scans::latest_finished();
		$cobif_out[ $cobif_name ] = 'completed' === $cobif_done['status'] && 1 === $cobif_done['summary']['broken'] && 1 <= $cobif_done['summary']['statuses']['healthy'];
	}
	$cobif_report = '\ContentOcean\BrokenImageFixer\Repositories\Report';
	$_GET         = array(
		'tab' => 'images',
		's'   => 'gone',
	);
	ob_start();
	( new $cobif_admin() )->render();
	$cobif_out['report_lists_image']  = false !== strpos( ob_get_clean(), 'gone.jpg' );
	$cobif_out['report_title_search'] = 1 === $cobif_report::count( $cobif_report::clean_filters( array( 's' => 'Smoke', 'by' => 'title' ) ) ); // phpcs:ignore WordPress.Arrays
	$cobif_stream                     = fopen( 'php://memory', 'w+' );
	\ContentOcean\BrokenImageFixer\Admin\Exporter::write_csv( $cobif_stream, $cobif_report::clean_filters( array() ) );
	rewind( $cobif_stream );
	$cobif_out['csv_lines'] = 2 === substr_count( stream_get_contents( $cobif_stream ), "\n" );

	// Repairs and undo, with real files.
	$cobif_repair = '\ContentOcean\BrokenImageFixer\Repairs\Repair_Runner';
	$cobif_batch  = '\ContentOcean\BrokenImageFixer\Repositories\Batches';
	$cobif_do     = static function ( $action, $input ) use ( $cobif_repair, $cobif_batch ) {
		$id = $cobif_repair::create( $action, $input );
		if ( is_wp_error( $id ) ) {
			throw new Exception( esc_html( $action . ': ' . $id->get_error_message() ) );
		}
		$cobif_repair::run( $id, 5 );
		$cobif_repair::approve( $id, $cobif_batch::get( $id )['plan_hash'] );
		$cobif_repair::run( $id, 5 );
		return $cobif_batch::get( $id );
	};
	$cobif_dir    = wp_upload_dir();
	$cobif_file   = $cobif_dir['path'] . '/new.png';
	imagepng( imagecreatetruecolor( 900, 600 ), $cobif_file );
	$cobif_new = wp_insert_attachment( array( 'post_title' => 'new', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $cobif_file ); // phpcs:ignore WordPress.Arrays
	wp_update_attachment_metadata( $cobif_new, wp_generate_attachment_metadata( $cobif_new, $cobif_file ) );
	$cobif_block = "<!-- wp:image {\"id\":5} -->\n<figure class=\"wp-block-image\"><img src=\"/wp-content/uploads/2024/01/gone.jpg\" alt=\"\" class=\"wp-image-5\"/></figure>\n<!-- /wp:image -->";
	$cobif_post  = wp_insert_post( wp_slash( array( 'post_title' => 'Block', 'post_status' => 'publish', 'post_content' => $cobif_block ) ) ); // phpcs:ignore WordPress.Arrays
	$cobif_rows  = static function () use ( $wpdb ) {
		return $wpdb->get_results( "SELECT * FROM $wpdb->posts WHERE post_type = 'post' ORDER BY ID" );
	};
	$cobif_scan  = static function () use ( $cobif_runner ) {
		$cobif_runner::start( 'full' );
		for ( $i = 0; $i < 20; $i++ ) {
			$cobif_runner::run( 5 );
		}
	};
	$cobif_scan();
	$cobif_before = $cobif_rows();
	foreach ( array( 'replace' => array( 'replacement' => $cobif_new ), 'remove' => array() ) as $cobif_name => $cobif_input ) { // phpcs:ignore WordPress.Arrays
		$cobif_done                          = $cobif_do( $cobif_name, $cobif_input + array( 'filters' => array( 's' => 'gone' ) ) );
		$cobif_text                          = get_post( $cobif_post )->post_content;
		$cobif_out[ $cobif_name ]            = 2 === $cobif_done['succeeded'] && ( 'remove' === $cobif_name ? '' === $cobif_text : false !== strpos( $cobif_text, '{"id":' . $cobif_new . '}' ) && false !== strpos( $cobif_text, 'new.png' ) );
		$cobif_done                          = $cobif_do( 'undo', array( 'batch' => $cobif_done['id'] ) );
		$cobif_out[ "{$cobif_name}_undone" ] = 2 === $cobif_done['succeeded'] && $cobif_rows() == $cobif_before; // phpcs:ignore Universal.Operators.StrictComparisons -- Compares row objects.
	}
	$cobif_thumb = image_get_intermediate_size( $cobif_new, 'medium' );
	$cobif_thumb = $cobif_dir['basedir'] . '/' . $cobif_thumb['path'];
	unlink( $cobif_thumb );
	// Theme settings and Additional CSS, with undo.
	$cobif_gone = home_url( '/wp-content/uploads/2024/01/gone-theme.png' );
	set_theme_mod( 'background_image', $cobif_gone );
	wp_update_custom_css_post( ".a{background:url($cobif_gone)}" );
	$cobif_scan();
	$cobif_done               = $cobif_do( 'replace', array( 'replacement' => $cobif_new, 'filters' => array( 's' => 'gone-theme' ) ) ); // phpcs:ignore WordPress.Arrays
	$cobif_out['theme_fixed'] = 2 === $cobif_done['succeeded'] && wp_get_attachment_url( $cobif_new ) === get_theme_mod( 'background_image' ) && false === strpos( wp_get_custom_css(), 'gone-theme' );
	$cobif_do( 'undo', array( 'batch' => $cobif_done['id'] ) );
	$cobif_out['theme_undone'] = get_theme_mod( 'background_image' ) === $cobif_gone && false !== strpos( wp_get_custom_css(), 'gone-theme' );
	$cobif_do( 'regenerate', array( 'filters' => array( 'problem' => 'missing_thumbnail' ) ) );
	$cobif_out['thumbnail_rebuilt'] = 300 === getimagesize( $cobif_thumb )[0];
	$cobif_do( 'hide', array( 'filters' => array( 's' => 'gone' ) ) );
	$cobif_shown         = \ContentOcean\BrokenImageFixer\Display::filter( $cobif_block );
	$cobif_out['hidden'] = false === strpos( $cobif_shown, 'gone.jpg' ) && false !== strpos( $cobif_shown, 'display:none' );
	// Changes only, known broken images, the schedule and Frontend Protection.
	$cobif_run = static function ( $type ) use ( $cobif_runner, $cobif_scans ) {
		$cobif_runner::start( $type );
		for ( $i = 0; $i < 20; $i++ ) {
			$cobif_runner::run( 5 );
		}
		return $cobif_scans::latest_finished();
	};
	wp_insert_post( array( 'post_title' => 'Later', 'post_status' => 'publish', 'post_content' => '<img src="/wp-content/uploads/2024/01/later.jpg">' ) ); // phpcs:ignore WordPress.Arrays
	$cobif_done               = $cobif_run( 'incremental' );
	$cobif_out['incremental'] = 'completed' === $cobif_done['status'] && isset( $cobif_done['config']['changes'] ) && 1 === $cobif_done['summary']['new_broken'];
	wp_mkdir_p( $cobif_dir['basedir'] . '/2024/01' );
	imagepng( imagecreatetruecolor( 9, 6 ), $cobif_dir['basedir'] . '/2024/01/later.jpg' );
	$cobif_done                = $cobif_run( 'broken' );
	$cobif_out['known_broken'] = 'completed' === $cobif_done['status'] && 1 === $cobif_done['summary']['now_working'];
	update_option( 'cobif_settings', array( 'schedule' => 'daily', 'protect' => 'hide' ) ); // phpcs:ignore WordPress.Arrays
	$cobif_out['scan_planned']  = wp_next_scheduled( 'cobif_scheduled_scan' ) > time();
	$cobif_out['protection_on'] = is_array( get_option( 'cobif_protection' ) );
	$cobif_out['cleanup']       = 4 === count( \ContentOcean\BrokenImageFixer\Cleanup::preview() );
	deactivate_plugins( $cobif_plugin );
	$cobif_out['schedule_stopped']   = false === wp_next_scheduled( 'cobif_scheduled_scan' );
	$cobif_out['data_kept_when_off'] = array() === $cobif_db::missing_tables();
	update_option( 'cobif_settings', array( 'remove_data_on_uninstall' => true ) );
	$cobif_out['deleted']      = true === delete_plugins( array( $cobif_plugin ) );
	$cobif_out['data_removed'] = $cobif_db::TABLES === $cobif_db::missing_tables() && false === get_option( 'cobif_settings' ) && false === get_option( 'cobif_display_map' ) && false === get_option( 'cobif_summary' ) && false === get_option( 'cobif_protection' ) && false === get_option( 'cobif_baseline' );
} catch ( Throwable $cobif_e ) {
	$cobif_errors[] = get_class( $cobif_e ) . ': ' . $cobif_e->getMessage();
}
$cobif_out['plugin_errors'] = $cobif_errors;
file_put_contents( '/share/result.json', json_encode( $cobif_out, JSON_PRETTY_PRINT ) );
