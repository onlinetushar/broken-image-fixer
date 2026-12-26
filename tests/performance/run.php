<?php
/**
 * Runs one turn of the active scan, or starts one, and prints measurements as JSON.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.NamingConventions.PrefixAllGlobals
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;

global $wpdb;
$before = memory_get_usage();
if ( ! Scans::active() ) {
	$time = microtime( true );
	Runner::start( getenv( 'BENCH_TYPE' ) ? getenv( 'BENCH_TYPE' ) : 'full' );
	fwrite( STDERR, 'start request: ' . round( microtime( true ) - $time, 2 ) . "s\n" );
}
$queries = $wpdb->num_queries;
$time    = microtime( true );
$phase   = Scans::active()['phase'];
$result  = Runner::run( 8 );
$scan    = Scans::active();
$scan    = $scan ? $scan : Scans::latest_finished();
echo wp_json_encode(
	array(
		'result'  => $result,
		'phase'   => $phase,
		'status'  => $scan['status'],
		'items'   => $scan['items_done'],
		'wall'    => round( microtime( true ) - $time, 2 ),
		'extraMB' => round( ( memory_get_peak_usage() - $before ) / 1048576, 1 ),
		'queries' => $wpdb->num_queries - $queries,
		'size'    => $scan['state']['size'],
	)
), "\n";
