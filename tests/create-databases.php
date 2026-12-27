<?php
/**
 * Waits for the database server and creates the empty test databases.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable WordPress.DB, WordPress.WP, WordPress.Security, WordPress.PHP.NoSilencedErrors, WordPress.NamingConventions.PrefixAllGlobals -- Runs without WordPress.
mysqli_report( MYSQLI_REPORT_OFF );
list( $cobif_host, $cobif_port ) = explode( ':', getenv( 'COBIF_DB_HOST' ) . ':3306' );
for ( $cobif_try = 0; $cobif_try < 60; $cobif_try++ ) {
	$cobif_db = @mysqli_connect( $cobif_host, 'root', '', '', (int) $cobif_port );
	if ( $cobif_db ) {
		foreach ( array( 'cobif_tests', 'cobif_tests_ms' ) as $cobif_name ) {
			if ( ! mysqli_query( $cobif_db, "CREATE DATABASE IF NOT EXISTS $cobif_name" ) ) {
				exit( 1 );
			}
		}
		echo 'Databases ready: ' . mysqli_get_server_info( $cobif_db ) . "\n";
		exit( 0 );
	}
	sleep( 1 );
}
echo "No database server answered.\n";
exit( 1 );
