<?php
/**
 * Broken Images tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Admin\Images_Table;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters. Report::clean_filters() checks each value.
if ( ! empty( $_GET['image'] ) ) {
	require COBIF_DIR . 'admin/views/image.php';
	return;
}
$cobif_filters = Report::clean_filters( wp_unslash( $_GET ) );
// phpcs:enable WordPress.Security.NonceVerification.Recommended
$cobif_active = Scans::active();
if ( ! $cobif_active && ! Scans::latest_finished() ) :
	?>
	<div class="cobif-card cobif-empty">
		<span class="dashicons dashicons-search" aria-hidden="true"></span>
		<h2><?php esc_html_e( 'No scan yet', 'broken-image-fixer' ); ?></h2>
		<p><?php esc_html_e( 'Broken images are listed here after a scan.', 'broken-image-fixer' ); ?></p>
		<p><a class="button button-primary button-hero" href="<?php echo esc_url( Admin::url( 'scan' ) ); ?>"><?php esc_html_e( 'Set up a scan', 'broken-image-fixer' ); ?></a></p>
	</div>
	<?php
	return;
endif;

wp_enqueue_script( 'cobif-report' );
Admin::repair_tools( array( 'filters' => $cobif_filters ), true );
$cobif_table = new Images_Table( $cobif_filters );
$cobif_table->prepare_items();
$cobif_total                                = (int) $cobif_table->get_pagination_arg( 'total_items' );
$cobif_filtered                             = array_filter( array_diff_key( $cobif_filters, array( 'by' => '' ) ), 'strlen' );
$cobif_problems                             = array( '' => __( 'All broken images', 'broken-image-fixer' ) ) + Image_Status::labels();
$cobif_problems[ Image_Status::UNVERIFIED ] = __( 'Could not be verified', 'broken-image-fixer' );
$cobif_problems[ Report::EXTERNAL ]         = __( 'On other websites, not checked', 'broken-image-fixer' );
$cobif_problems['ignored']                  = __( 'Ignored', 'broken-image-fixer' );
$cobif_problems['hidden']                   = __( 'Hidden or replaced by the placeholder', 'broken-image-fixer' );
$cobif_problems['fixed']                    = __( 'Fixed', 'broken-image-fixer' );
$cobif_selects                              = array(
	'problem'   => array( __( 'Problem', 'broken-image-fixer' ), $cobif_problems ),
	'source'    => array( __( 'Found in', 'broken-image-fixer' ), array( '' => __( 'Anywhere', 'broken-image-fixer' ) ) + Report::sources() + ( post_type_exists( 'product' ) ? array( Report::WOOCOMMERCE => __( 'All WooCommerce products', 'broken-image-fixer' ) ) : array() ) ),
	'post_type' => array( __( 'Content type', 'broken-image-fixer' ), array( '' => __( 'All types', 'broken-image-fixer' ) ) + Scan_Options::post_types() ),
);
?>
<?php if ( $cobif_active ) : ?>
	<div class="notice notice-info inline"><p><?php esc_html_e( 'A scan is not finished, so this list may still change.', 'broken-image-fixer' ); ?> <a href="<?php echo esc_url( Admin::url( 'scan' ) ); ?>"><?php esc_html_e( 'View progress', 'broken-image-fixer' ); ?></a></p></div>
<?php endif; ?>
<form method="get" action="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" class="cobif-card cobif-filters">
	<input type="hidden" name="page" value="<?php echo esc_attr( Admin::SLUG ); ?>">
	<input type="hidden" name="tab" value="images">
	<?php foreach ( $cobif_selects as $cobif_name => $cobif_select ) : ?>
		<label><?php echo esc_html( $cobif_select[0] ); ?>
			<select name="<?php echo esc_attr( $cobif_name ); ?>">
				<?php foreach ( $cobif_select[1] as $cobif_value => $cobif_label ) : ?>
					<option value="<?php echo esc_attr( $cobif_value ); ?>" <?php selected( $cobif_filters[ $cobif_name ], (string) $cobif_value ); ?>><?php echo esc_html( $cobif_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
	<?php endforeach; ?>
	<label><?php esc_html_e( 'Domain', 'broken-image-fixer' ); ?> <input type="text" name="domain" value="<?php echo esc_attr( $cobif_filters['domain'] ); ?>" placeholder="example.com"></label>
	<label><?php esc_html_e( 'First found from', 'broken-image-fixer' ); ?> <input type="date" name="from" value="<?php echo esc_attr( $cobif_filters['from'] ); ?>"></label>
	<label><?php esc_html_e( 'First found to', 'broken-image-fixer' ); ?> <input type="date" name="to" value="<?php echo esc_attr( $cobif_filters['to'] ); ?>"></label>
	<label><?php esc_html_e( 'Search in', 'broken-image-fixer' ); ?>
		<select name="by">
			<?php foreach ( Report::search_fields() as $cobif_value => $cobif_label ) : ?>
				<option value="<?php echo esc_attr( $cobif_value ); ?>" <?php selected( $cobif_filters['by'], $cobif_value ); ?>><?php echo esc_html( $cobif_label ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<label><?php esc_html_e( 'Search for', 'broken-image-fixer' ); ?> <input type="search" name="s" value="<?php echo esc_attr( $cobif_filters['s'] ); ?>"></label>
	<div class="cobif-actions">
		<button class="button button-primary"><?php esc_html_e( 'Apply', 'broken-image-fixer' ); ?></button>
		<?php if ( $cobif_filtered ) : ?>
			<a class="button" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'Clear filters', 'broken-image-fixer' ); ?></a>
		<?php endif; ?>
		<?php if ( $cobif_total ) : ?>
			<a class="button" href="<?php echo esc_url( Exporter::url( Exporter::CSV_ACTION, $cobif_filters ) ); ?>"><?php esc_html_e( 'Export this list as CSV', 'broken-image-fixer' ); ?></a>
		<?php endif; ?>
	</div>
</form>
<?php if ( ! $cobif_total && ! $cobif_filtered ) : ?>
	<div class="cobif-card cobif-empty">
		<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
		<h2><?php esc_html_e( 'No broken images found', 'broken-image-fixer' ); ?></h2>
		<p><?php esc_html_e( 'This covers what has been scanned so far. A full scan checks the most.', 'broken-image-fixer' ); ?></p>
	</div>
<?php else : ?>
	<form method="get" action="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>" class="cobif-report" id="cobif-list" data-total="<?php echo esc_attr( (string) $cobif_total ); ?>">
		<?php
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only sorting.
		$cobif_keep = array_filter( $cobif_filters, 'strlen' ) + array(
			'page'    => Admin::SLUG,
			'tab'     => 'images',
			'orderby' => sanitize_key( wp_unslash( $_GET['orderby'] ?? '' ) ),
			'order'   => sanitize_key( wp_unslash( $_GET['order'] ?? '' ) ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		foreach ( $cobif_keep as $cobif_name => $cobif_value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $cobif_name ), esc_attr( $cobif_value ) );
		}
		?>
		<div id="cobif-all" class="notice notice-info inline" role="status" hidden><p><span></span> <button type="button" class="button-link"></button></p></div>
		<?php $cobif_table->display(); ?>
	</form>
<?php endif; ?>
