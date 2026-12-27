<?php
/**
 * Dashboard tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Changes;
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Schedule;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

Schedule::sync();
$cobif_active = Scans::active();
$cobif_last   = Scans::latest_finished();

if ( $cobif_active ) :
	?>
	<div class="notice notice-info inline"><p>
		<?php esc_html_e( 'A scan has been started and is not finished.', 'broken-image-fixer' ); ?>
		<a href="<?php echo esc_url( Admin::url( 'scan' ) ); ?>"><?php esc_html_e( 'View progress', 'broken-image-fixer' ); ?></a>
	</p></div>
<?php endif; ?>

<?php if ( ! $cobif_last ) : ?>
	<?php if ( ! $cobif_active ) : ?>
		<div class="cobif-card cobif-empty">
			<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
			<h2><?php esc_html_e( 'Find broken images on your site', 'broken-image-fixer' ); ?></h2>
			<p><?php esc_html_e( 'Your site has not been scanned. Scanning only reads your content. Nothing is changed.', 'broken-image-fixer' ); ?></p>
			<p><a class="button button-primary button-hero" href="<?php echo esc_url( Admin::url( 'scan' ) ); ?>"><?php esc_html_e( 'Set up a scan', 'broken-image-fixer' ); ?></a></p>
		</div>
	<?php endif; ?>
	<?php
	return;
endif;

$cobif_sum                                = get_option( Results::SUMMARY_OPTION, $cobif_last['summary'] );
$cobif_types                              = Scan_Options::labels();
$cobif_issues                             = Image_Status::labels();
$cobif_issues[ Image_Status::UNVERIFIED ] = __( 'Could not be verified', 'broken-image-fixer' );
$cobif_issues[ Report::EXTERNAL ]         = __( 'On other websites, not checked', 'broken-image-fixer' );
$cobif_counts                             = $cobif_sum['statuses'];
$cobif_counts[ Report::EXTERNAL ]         = $cobif_sum['external'] ?? 0;
$cobif_counts[ Image_Status::UNVERIFIED ] = ( $cobif_counts[ Image_Status::UNVERIFIED ] ?? 0 ) - $cobif_counts[ Report::EXTERNAL ];
$cobif_cards                              = array(
	array( __( 'Unique images', 'broken-image-fixer' ), $cobif_sum['images'] ),
	array( __( 'Healthy images', 'broken-image-fixer' ), $cobif_sum['statuses'][ Image_Status::HEALTHY ] ?? 0 ),
	array( __( 'Broken images', 'broken-image-fixer' ), $cobif_sum['broken'] ),
	array( __( 'Places showing a broken image', 'broken-image-fixer' ), $cobif_sum['broken_uses'] ),
	array( __( 'Items affected', 'broken-image-fixer' ), $cobif_sum['affected'] ),
	array( __( 'Fixed', 'broken-image-fixer' ), $cobif_sum['fixed'] ?? 0 ),
	array( __( 'Ignored', 'broken-image-fixer' ), $cobif_sum['ignored'] ?? 0 ),
);
?>
<div class="cobif-card">
	<h2><?php esc_html_e( 'Results', 'broken-image-fixer' ); ?></h2>
	<?php if ( 'cancelled' === $cobif_last['status'] ) : ?>
		<p><?php esc_html_e( 'The last scan was cancelled, so these figures may be incomplete.', 'broken-image-fixer' ); ?></p>
	<?php endif; ?>
	<dl class="cobif-stats">
		<?php foreach ( $cobif_cards as $cobif_card ) : ?>
			<div><dt><?php echo esc_html( $cobif_card[0] ); ?></dt><dd><?php echo esc_html( number_format_i18n( $cobif_card[1] ) ); ?></dd></div>
		<?php endforeach; ?>
	</dl>
	<h3><?php esc_html_e( 'Issues by type', 'broken-image-fixer' ); ?></h3>
	<table class="widefat striped cobif-types">
		<tbody>
			<?php foreach ( $cobif_issues as $cobif_status => $cobif_label ) : ?>
				<tr><th scope="row"><a href="<?php echo esc_url( add_query_arg( 'problem', $cobif_status, Admin::url( 'images' ) ) ); ?>"><?php echo esc_html( $cobif_label ); ?></a></th><td><?php echo esc_html( number_format_i18n( $cobif_counts[ $cobif_status ] ?? 0 ) ); ?></td></tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<p class="description"><?php esc_html_e( 'Rows about answers from other websites, and images that could not be verified, are not counted as broken. Images missing on other websites are.', 'broken-image-fixer' ); ?></p>
	<div class="cobif-actions">
		<a class="button button-primary" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'View broken images', 'broken-image-fixer' ); ?></a>
		<?php if ( $cobif_sum['broken'] ) : ?>
			<a class="button" href="<?php echo esc_url( Exporter::url( Exporter::CSV_ACTION ) ); ?>"><?php esc_html_e( 'Export as CSV', 'broken-image-fixer' ); ?></a>
		<?php endif; ?>
	</div>
</div>
<?php
$cobif_repairs = Batches::history( 5 );
if ( $cobif_repairs ) :
	?>
	<div class="cobif-card">
		<h2><?php esc_html_e( 'Recent repairs', 'broken-image-fixer' ); ?></h2>
		<?php Changes::print_history( $cobif_repairs ); ?>
		<p><a class="button" href="<?php echo esc_url( Admin::url( 'history' ) ); ?>"><?php esc_html_e( 'View Fix History', 'broken-image-fixer' ); ?></a></p>
	</div>
<?php endif; ?>
<div class="cobif-card">
	<h2><?php esc_html_e( 'Last scan', 'broken-image-fixer' ); ?></h2>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: scan type, 2: date and time, 3: number of items, 4: working time in seconds. */
				__( '%1$s, finished %2$s. Items read: %3$s. Working time: %4$s seconds.', 'broken-image-fixer' ),
				$cobif_types[ $cobif_last['type'] ] ?? $cobif_last['type'],
				Admin::date( $cobif_last['finished_at'] ),
				number_format_i18n( $cobif_last['items_done'] ),
				number_format_i18n( $cobif_last['active_seconds'] )
			)
		);
		?>
	</p>
	<?php if ( isset( $cobif_last['summary']['new_broken'] ) ) : ?>
		<p>
			<?php
			/* translators: 1: number of images, 2: number of images. */
			echo esc_html( sprintf( __( 'New broken images: %1$s. Broken before and working again: %2$s.', 'broken-image-fixer' ), number_format_i18n( $cobif_last['summary']['new_broken'] ), number_format_i18n( $cobif_last['summary']['now_working'] ) ) );
			?>
		</p>
	<?php endif; ?>
	<?php require COBIF_DIR . 'admin/views/next-scan.php'; ?>
	<?php if ( ! empty( $cobif_last['state']['skip_count'] ) ) : ?>
		<p>
			<?php
			/* translators: %s: list of IDs. */
			echo esc_html( sprintf( __( 'Some items could not be read and were skipped. IDs: %s', 'broken-image-fixer' ), implode( ', ', $cobif_last['state']['skipped'] ) ) );
			?>
		</p>
	<?php endif; ?>
	<?php if ( ! $cobif_active ) : ?>
		<p><a class="button button-primary" href="<?php echo esc_url( Admin::url( 'scan' ) ); ?>"><?php esc_html_e( 'Start new scan', 'broken-image-fixer' ); ?></a></p>
	<?php endif; ?>
</div>
<div class="cobif-card">
	<h2><?php esc_html_e( 'Scan history', 'broken-image-fixer' ); ?></h2>
	<div class="cobif-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Scan history', 'broken-image-fixer' ); ?>">
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Finished', 'broken-image-fixer' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Type', 'broken-image-fixer' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 'broken-image-fixer' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Items read', 'broken-image-fixer' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Broken images in this scan', 'broken-image-fixer' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Started by', 'broken-image-fixer' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Summary', 'broken-image-fixer' ); ?></th>
			</tr></thead>
			<tbody>
				<?php
				foreach ( Scans::history( (int) Settings::get( 'scan_history' ) ) as $cobif_past ) :
					$cobif_user = $cobif_past['started_by'] ? get_userdata( $cobif_past['started_by'] ) : false;
					$cobif_name = array(
						'schedule' => __( 'Schedule', 'broken-image-fixer' ),
						'cli'      => 'WP-CLI',
					)[ $cobif_past['config']['origin'] ?? '' ] ?? ( $cobif_user ? $cobif_user->display_name : __( 'Unknown', 'broken-image-fixer' ) );
					?>
					<tr>
						<td><?php echo esc_html( Admin::date( $cobif_past['finished_at'] ) ); ?></td>
						<td><?php echo esc_html( $cobif_types[ $cobif_past['type'] ] ?? $cobif_past['type'] ); ?></td>
						<td><?php 'cancelled' === $cobif_past['status'] ? esc_html_e( 'Cancelled', 'broken-image-fixer' ) : esc_html_e( 'Completed', 'broken-image-fixer' ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $cobif_past['items_done'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $cobif_past['broken_found'] ) ); ?></td>
						<td><?php echo esc_html( $cobif_name ); ?></td>
						<td><a href="<?php echo esc_url( Exporter::url( Exporter::JSON_ACTION, array( 'scan' => $cobif_past['id'] ) ) ); ?>"><?php esc_html_e( 'Download JSON', 'broken-image-fixer' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<p class="description">
		<?php
		/* translators: %s: number of scans. */
		echo esc_html( sprintf( _n( 'Shows the last %s scan.', 'Shows the last %s scans.', (int) Settings::get( 'scan_history' ), 'broken-image-fixer' ), number_format_i18n( (int) Settings::get( 'scan_history' ) ) ) );
		?>
	</p>
</div>
