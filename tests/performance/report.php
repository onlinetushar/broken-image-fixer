<?php
/**
 * Times report queries and the CSV export on the benchmark site. Run through bin/benchmark.sh report.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable -- Local test tool, never shipped.
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Repositories\Report;

if ( 'cobif_bench' !== DB_NAME ) {
	exit( "Only for cobif_bench.\n" );
}
$cases = array(
	'default'        => array(),
	'thumbnails'     => array( 'problem' => 'missing_thumbnail' ),
	'featured'       => array( 'source' => 'featured' ),
	'css (none)'     => array( 'source' => 'css' ),
	'post type'      => array( 'post_type' => 'post' ),
	'type+source'    => array( 'post_type' => 'post', 'source' => 'content' ),
	'domain'         => array( 'domain' => 'bench.test' ),
	'name'           => array( 's' => 'p123' ),
	'title, many'    => array( 's' => 't', 'by' => 'title' ),
	'title, none'    => array( 's' => 'zzz', 'by' => 'title' ),
	'post id'        => array( 's' => '61001', 'by' => 'post' ),
	'attachment id'  => array( 's' => '1200', 'by' => 'attachment' ),
);
foreach ( $cases as $name => $input ) {
	$filters = Report::clean_filters( $input );
	$time    = microtime( true );
	$total   = Report::count( $filters );
	$count   = microtime( true ) - $time;
	$time    = microtime( true );
	$rows    = Report::page( $filters, 'uses', true, 20, max( 0, min( $total - 20, 50000 ) ) );
	$page    = microtime( true ) - $time;
	$time    = microtime( true );
	Report::uses( array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
	printf( "%-14s total %7d  count %.3fs  page %.3fs  uses %.3fs\n", $name, $total, $count, $page, microtime( true ) - $time );
}
$logo = $GLOBALS['wpdb']->get_var( 'SELECT id FROM ' . $GLOBALS['wpdb']->prefix . "cobif_images WHERE filename = 'w-logo-blue.png'" );
$time = microtime( true );
Report::count_places( (int) $logo );
Report::places( (int) $logo, 50, 99950 );
printf( "last page of 100,000 places: %.3fs\n", microtime( true ) - $time );
wp_cache_flush();
$file = tempnam( sys_get_temp_dir(), 'cobif' );
$out  = fopen( $file, 'w' );
$time = microtime( true );
Exporter::write_csv( $out, Report::clean_filters( array() ) );
printf( "csv: %.1fs, %.1f MB, peak memory %.1f MB\n", microtime( true ) - $time, filesize( $file ) / 1048576, memory_get_peak_usage() / 1048576 );
system( 'wc -l < ' . escapeshellarg( $file ) );
unlink( $file );
