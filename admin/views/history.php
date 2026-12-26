<?php
/**
 * Fix History tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Changes;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
if ( ! empty( $_GET['repair'] ) ) {
	require COBIF_DIR . 'admin/views/repair.php';
	return;
}
$cobif_total = Batches::count();
$cobif_pages = max( 1, (int) ceil( $cobif_total / 25 ) );
$cobif_page  = min( $cobif_pages, max( 1, absint( $_GET['paged'] ?? 1 ) ) );
// phpcs:enable WordPress.Security.NonceVerification.Recommended
if ( ! $cobif_total ) :
	?>
	<div class="cobif-card cobif-empty">
		<span class="dashicons dashicons-backup" aria-hidden="true"></span>
		<h2><?php esc_html_e( 'No repairs yet', 'broken-image-fixer' ); ?></h2>
		<p><?php esc_html_e( 'Every repair you approve is listed here, with what changed and a way to undo it.', 'broken-image-fixer' ); ?></p>
		<p><a class="button button-primary button-hero" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'View broken images', 'broken-image-fixer' ); ?></a></p>
	</div>
	<?php
	return;
endif;
?>
<div class="cobif-card">
	<h2><?php esc_html_e( 'Repairs', 'broken-image-fixer' ); ?></h2>
	<p>
		<?php
		/* translators: 1: number of days, 2: number of days. */
		echo esc_html( sprintf( __( 'Open a repair to see each change or undo it. Backups are kept for %1$s days and this list for %2$s days. You can change both under Settings.', 'broken-image-fixer' ), number_format_i18n( Settings::get( 'backup_days' ) ), number_format_i18n( Settings::get( 'log_days' ) ) ) );
		?>
	</p>
	<?php
	Changes::print_history( Batches::history( 25, ( $cobif_page - 1 ) * 25 ) );
	Admin::print_pages( Admin::url( 'history' ), $cobif_page, $cobif_pages, __( 'Repairs pages', 'broken-image-fixer' ) );
	?>
</div>
