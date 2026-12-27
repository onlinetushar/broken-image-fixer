<?php
/**
 * WP-CLI commands.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Cli;

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Cleanup;
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Plugin;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Text;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Runner;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Finds broken images and rebuilds missing thumbnails.
 *
 * Scanning never changes your content or files.
 */
final class Commands {

	/**
	 * Seconds of work before progress is shown again.
	 */
	const TURN = 5;

	/**
	 * Scans the site and waits until the scan is finished.
	 *
	 * If you stop the command, the scan is not lost. WordPress goes on with it through its scheduled tasks,
	 * or you can use --resume after about a minute.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : What to scan. "incremental" reads only what changed since the last complete scan. "broken" checks known broken images again.
	 * ---
	 * default: quick
	 * options:
	 *   - quick
	 *   - full
	 *   - incremental
	 *   - broken
	 * ---
	 *
	 * [--post-type=<types>]
	 * : Read only these content types, separated by commas, in every status. Replaces --type.
	 *
	 * [--resume]
	 * : Go on with the unfinished scan.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif scan
	 *     wp bif scan --type=full
	 *     wp bif scan --post-type=post,page
	 *     wp bif scan --resume
	 *
	 * @param string[] $args    Not used.
	 * @param array    $options Options.
	 */
	public function scan( $args, $options ): void {
		Database::maybe_upgrade();
		if ( ! empty( $options['resume'] ) ) {
			$scan = Scans::active();
			if ( ! $scan ) {
				WP_CLI::error( 'There is no unfinished scan.' );
			}
			if ( in_array( $scan['status'], array( 'paused', 'failed' ), true ) && ! Runner::resume( $scan['id'] ) ) {
				WP_CLI::error( 'The scan cannot be resumed while a repair is running.' );
			}
		} elseif ( isset( $options['post-type'] ) ) {
			$types   = array_map( 'trim', explode( ',', (string) $options['post-type'] ) );
			$unknown = array_diff( $types, array_keys( Scan_Options::post_types() ) );
			if ( $unknown ) {
				WP_CLI::error( 'Unknown content type: ' . implode( ', ', $unknown ) . '. Choose from: ' . implode( ', ', array_keys( Scan_Options::post_types() ) ) );
			}
			$scan = Runner::start(
				'custom',
				array(
					'post_types' => $types,
					'statuses'   => array_keys( Scan_Options::STATUS_GROUPS ),
					'sources'    => Fields::POST_SOURCES,
				),
				'cli'
			);
		} else {
			$scan = Runner::start( $options['type'] ?? 'quick', array(), 'cli' );
		}
		if ( is_wp_error( $scan ) ) {
			WP_CLI::error( $scan->get_error_message() );
		}
		$this->follow( $scan['id'] );
	}

	/**
	 * Checks known broken images again. Faster than a scan.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif recheck
	 */
	public function recheck(): void {
		$this->scan( array(), array( 'type' => 'broken' ) );
	}

	/**
	 * Cancels the unfinished scan. Results found so far are kept.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif cancel
	 */
	public function cancel(): void {
		$scan = Scans::active();
		if ( ! $scan ) {
			WP_CLI::error( 'There is no unfinished scan.' );
		}
		Runner::cancel( $scan['id'] );
		$this->follow( $scan['id'] );
	}

	/**
	 * Shows the current scan and the results.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : How to print it.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif status
	 *
	 * @param string[] $args    Not used.
	 * @param array    $options Options.
	 */
	public function status( $args, $options ): void {
		Database::maybe_upgrade();
		$active  = Scans::active();
		$last    = Scans::latest_finished();
		$summary = get_option( Results::SUMMARY_OPTION, array() );
		$rows    = array(
			'unfinished_scan'     => $active ? $active['type'] . ', ' . $active['status'] . ', ' . $active['items_done'] . ' of ' . max( $active['items_total'], $active['items_done'] ) . ' items read' : 'none',
			'last_scan'           => $last ? $last['type'] . ', ' . $last['status'] . ', ' . $last['finished_at'] . ' UTC' : 'none',
			'new_in_last_scan'    => $last['summary']['new_broken'] ?? 0,
			'working_again'       => $last['summary']['now_working'] ?? 0,
			'broken_images'       => $summary['broken'] ?? 0,
			'places_with_broken'  => $summary['broken_uses'] ?? 0,
			'content_with_broken' => $summary['affected'] ?? 0,
		);
		foreach ( $summary['statuses'] ?? array() as $status => $count ) {
			$rows[ 'status:' . $status ] = $count;
		}
		$items = array();
		foreach ( $rows as $name => $value ) {
			$items[] = array(
				'field' => $name,
				'value' => $value,
			);
		}
		WP_CLI\Utils\format_items( $options['format'] ?? 'table', $items, array( 'field', 'value' ) );
	}

	/**
	 * Lists images that need attention.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only images in this condition, for example missing_original, missing_thumbnail, missing_attachment, broken_local_url, broken_external_url, invalid_image, ignored or fixed.
	 *
	 * [--source=<source>]
	 * : Only images found in this place, for example content, featured, elementor, acf, widget or theme.
	 *
	 * [--post-type=<type>]
	 * : Only images used in this content type.
	 *
	 * [--domain=<domain>]
	 * : Only images from this domain.
	 *
	 * [--search=<text>]
	 * : Only images whose file name or address contains this text.
	 *
	 * [--limit=<number>]
	 * : Most images to list. 0 lists all.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--format=<format>]
	 * : How to print it.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif list
	 *     wp bif list --status=missing_original
	 *     wp bif list --post-type=post --format=count
	 *
	 * @subcommand list
	 *
	 * @param string[] $args    Not used.
	 * @param array    $options Options.
	 */
	public function list_images( $args, $options ): void {
		$filters = $this->filters( $options );
		$format  = $options['format'] ?? 'table';
		$total   = Report::count( $filters );
		if ( 'count' === $format ) {
			WP_CLI::line( (string) $total );
			return;
		}
		$limit = absint( $options['limit'] ?? 100 );
		$limit = $limit ? $limit : PHP_INT_MAX;
		$items = array();
		$after = 0;
		$left  = $limit;
		do {
			$rows  = Report::images_after( $filters, $after, min( 500, $left ) );
			$left -= count( $rows );
			foreach ( $rows as $row ) {
				$after   = (int) $row->id;
				$items[] = array(
					'id'         => $after,
					'status'     => $row->check_status,
					'uses'       => (int) $row->content_count,
					'attachment' => (int) $row->attachment_id,
					'url'        => $row->url,
				);
			}
		} while ( $rows && $left > 0 );
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $items, 'id' ) ) );
			return;
		}
		WP_CLI\Utils\format_items( $format, $items, array( 'id', 'status', 'uses', 'attachment', 'url' ) );
		if ( 'table' === $format && $total > count( $items ) ) {
			WP_CLI::log( 'Showing ' . count( $items ) . " of $total. Use --limit=0 to list all." );
		}
	}

	/**
	 * Rebuilds missing thumbnails from the pictures that still exist.
	 *
	 * Only missing files are made. Nothing is overwritten, and you can undo it under Fix History.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would be rebuilt, and change nothing.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif regenerate --user=admin --dry-run
	 *     wp bif regenerate --user=admin
	 *
	 * @param string[] $args    Not used.
	 * @param array    $options Options.
	 */
	public function regenerate( $args, $options ): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			WP_CLI::error( 'Name the administrator who approves this, for example: --user=admin' );
		}
		$id = Repair_Runner::create( 'regenerate', array( 'filters' => array( 'problem' => Image_Status::MISSING_THUMBNAIL ) ) );
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		$batch = $this->work( $id, 'planning' );
		if ( 'ready' !== $batch['status'] ) {
			WP_CLI::error( 'The plan could not be made. ' . Repair_Text::reason( $batch['state']['error'] ) );
		}
		$counts = Operations::counts( $id );
		$ready  = $counts['planned'] ?? 0;
		WP_CLI::log( "Thumbnails that can be rebuilt: $ready" );
		if ( array_sum( $counts ) > $ready ) {
			WP_CLI::log( 'Not possible: ' . ( array_sum( $counts ) - $ready ) );
		}
		if ( ! empty( $options['dry-run'] ) || ! $ready ) {
			Batches::delete_drafts( get_current_user_id(), gmdate( 'Y-m-d H:i:s' ) );
			WP_CLI::success( 'Nothing was changed.' );
			return;
		}
		WP_CLI::confirm( 'Rebuild them now?', $options );
		$started = Repair_Runner::approve( $id, $batch['plan_hash'] );
		if ( is_wp_error( $started ) ) {
			WP_CLI::error( $started->get_error_message() );
		}
		$batch = $this->work( $id, 'running' );
		WP_CLI::log( "Rebuilt: {$batch['succeeded']}. Skipped: {$batch['skipped']}. Failed: {$batch['failed']}." );
		if ( 'completed' !== $batch['status'] ) {
			WP_CLI::error( 'The repair is not finished. Status: ' . $batch['status'] );
		}
		WP_CLI::success( 'Finished. Undo it here if needed: ' . Admin::batch_url( $id ) );
	}

	/**
	 * Prints the report, to save it in a file.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : "csv" has one line for each place that shows a broken image. "json" is a summary of the last scan.
	 * ---
	 * default: csv
	 * options:
	 *   - csv
	 *   - json
	 * ---
	 *
	 * [--status=<status>]
	 * : Only images in this condition. For csv.
	 *
	 * [--source=<source>]
	 * : Only images found in this place. For csv.
	 *
	 * [--post-type=<type>]
	 * : Only images used in this content type. For csv.
	 *
	 * [--domain=<domain>]
	 * : Only images from this domain. For csv.
	 *
	 * [--search=<text>]
	 * : Only images whose file name or address contains this text. For csv.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif export --format=csv > broken-images.csv
	 *
	 * @param string[] $args    Not used.
	 * @param array    $options Options.
	 */
	public function export( $args, $options ): void {
		if ( 'json' === ( $options['format'] ?? 'csv' ) ) {
			$scan = Scans::latest_finished();
			if ( ! $scan ) {
				WP_CLI::error( 'No scan has finished yet.' );
			}
			WP_CLI::line( (string) wp_json_encode( Exporter::describe( $scan ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$filters = $this->filters( $options );
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- Prints to the terminal in small parts.
		Exporter::write_csv( fopen( 'php://output', 'w' ), $filters );
	}

	/**
	 * Removes expired backups, old repair logs, old scan records and results that no content uses.
	 *
	 * How long they are kept is set under Settings. Your content and pictures are never touched.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show what would be removed, and remove nothing.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bif cleanup --dry-run
	 *
	 * @param string[] $args    Not used.
	 * @param array    $options Options.
	 */
	public function cleanup( $args, $options ): void {
		Database::maybe_upgrade();
		$counts = Cleanup::preview();
		foreach ( Cleanup::labels() as $name => $label ) {
			WP_CLI::log( "$label: {$counts[ $name ]}" );
		}
		if ( ! empty( $options['dry-run'] ) || ! array_sum( $counts ) ) {
			WP_CLI::success( 'Nothing was removed.' );
			return;
		}
		WP_CLI::confirm( 'Remove these now? This cannot be undone.', $options );
		do {
			$before = array_sum( $counts );
			Cleanup::run();
			$counts = Cleanup::preview();
		} while ( array_sum( $counts ) && array_sum( $counts ) < $before );
		if ( array_sum( $counts ) ) {
			WP_CLI::error( 'Some records could not be removed: ' . array_sum( $counts ) );
		}
		WP_CLI::success( 'Finished.' );
	}

	/**
	 * Works on a scan until it ends, and shows progress.
	 *
	 * @param int $id Scan ID.
	 */
	private function follow( int $id ): void {
		$shown = 0;
		while ( true ) {
			$result = Runner::run( (float) self::TURN );
			$scan   = Scans::get( $id );
			if ( ! in_array( $scan['status'], array( 'running', 'cancelling' ), true ) ) {
				break;
			}
			if ( time() - $shown >= self::TURN ) {
				WP_CLI::log( "{$scan['phase']}: {$scan['items_done']} items read, {$scan['images_checked']} images checked, {$scan['broken_found']} broken" );
				$shown = time();
			}
			if ( 'busy' === $result ) {
				sleep( 2 ); // The browser or a scheduled task is working on it at the moment.
			}
			self::free_memory();
		}
		if ( 'paused' === $scan['status'] ) {
			WP_CLI::warning( 'Someone paused the scan. Go on with: wp bif scan --resume' );
			return;
		}
		if ( 'failed' === $scan['status'] ) {
			WP_CLI::error( 'The scan stopped because of an error. See the site’s error log, then use: wp bif scan --resume' );
		}
		if ( ! empty( $scan['state']['skip_count'] ) ) {
			WP_CLI::warning( "Items that could not be read: {$scan['state']['skip_count']}. IDs: " . implode( ', ', $scan['state']['skipped'] ) );
		}
		$summary = $scan['summary'];
		WP_CLI::log( "Items read: {$scan['items_done']}. Images checked: {$scan['images_checked']}. New broken images: {$summary['new_broken']}. Working again: {$summary['now_working']}." );
		WP_CLI::success( ( 'cancelled' === $scan['status'] ? 'Scan cancelled.' : 'Scan finished.' ) . " Broken images on the site: {$summary['broken']}" );
	}

	/**
	 * Works on a repair while it has a status.
	 *
	 * @param int    $id     Batch ID.
	 * @param string $status Status.
	 */
	private function work( int $id, string $status ): array {
		do {
			$result = Repair_Runner::run( $id, (float) self::TURN );
			$batch  = Batches::get( $id );
			if ( 'busy' === $result ) {
				sleep( 2 );
			}
			self::free_memory();
		} while ( $batch['status'] === $status );
		return $batch;
	}

	/**
	 * Drops what WordPress remembered during the last turn, because a long command would fill the memory.
	 */
	private static function free_memory(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		gc_mem_caches();
	}

	/**
	 * Turns options into report filters, and refuses values that do not exist.
	 *
	 * @param array $options Options.
	 */
	private function filters( array $options ): array {
		Database::maybe_upgrade();
		$filters = array();
		foreach ( array(
			'status'    => 'problem',
			'source'    => 'source',
			'post-type' => 'post_type',
			'domain'    => 'domain',
			'search'    => 's',
		) as $option => $filter ) {
			$filters[ $filter ] = (string) ( $options[ $option ] ?? '' );
		}
		$clean = Report::clean_filters( $filters );
		foreach ( array(
			'problem' => '--status',
			'source'  => '--source',
		) as $filter => $option ) {
			if ( '' !== $filters[ $filter ] && '' === $clean[ $filter ] ) {
				WP_CLI::error( "Unknown value for $option: {$filters[ $filter ]}" );
			}
		}
		return $clean;
	}
}
