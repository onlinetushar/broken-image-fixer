<?php
/**
 * One turn of a large repair on the benchmark site. Run through bin/benchmark.sh repair.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable -- Local test tool, never shipped.
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repositories\Batches;

if ( 'cobif_bench' !== DB_NAME ) {
	exit( "Only for cobif_bench.\n" );
}
global $wpdb;
Database::maybe_upgrade();
wp_set_current_user( 1 );
$step   = $args[0];
$sum    = static function () use ( $wpdb ) {
	return $wpdb->get_var( "SELECT CONCAT(COUNT(*), '-', SUM(CRC32(CONCAT(ID, post_content, post_modified)))) FROM $wpdb->posts WHERE post_type = 'post'" );
};
$last   = $wpdb->get_row( 'SELECT * FROM ' . Database::table( 'batches' ) . ' ORDER BY id DESC LIMIT 1' );
$id     = $last && $step === $last->action && in_array( $last->status, array( 'planning', 'ready', 'running' ), true ) ? (int) $last->id : 0;
$start  = microtime( true );
$memory = memory_get_usage();
if ( ! $id ) {
	if ( 'remove' === $step ) {
		update_option( 'bench_sum', $sum(), false );
		$id = Repair_Runner::create( 'remove', array( 'filters' => array( 'source' => 'content' ) ) );
	} else {
		$id = Repair_Runner::create( 'undo', array( 'batch' => (int) $last->id ) );
	}
	is_wp_error( $id ) && exit( $id->get_error_message() . " finished\n" );
}
$batch = Batches::get( $id );
if ( 'ready' === $batch['status'] ) {
	Repair_Runner::approve( $id, $batch['plan_hash'] );
}
$was = $batch['status'];
Repair_Runner::run( $id, 8 );
$batch = Batches::get( $id );
printf( "%s %s: %d planned, %d done, %d skipped, %d failed, %.1fs, extra memory %.1f MB\n", $step, $was, $batch['total'], $batch['succeeded'], $batch['skipped'], $batch['failed'], microtime( true ) - $start, ( memory_get_peak_usage() - $memory ) / 1048576 );
if ( ! in_array( $batch['status'], array( 'planning', 'ready', 'running' ), true ) ) {
	echo $batch['status'], ' finished', 'undo' === $step ? ( get_option( 'bench_sum' ) === $sum() ? ', every post identical' : ', POSTS DIFFER' ) : '', "\n";
}
