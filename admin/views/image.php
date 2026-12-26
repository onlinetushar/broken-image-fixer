<?php
/**
 * One image and every place it is used.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Images_Table;
use ContentOcean\BrokenImageFixer\Admin\Places;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
$cobif_image = Report::image( absint( $_GET['image'] ?? 0 ) );
$cobif_page  = max( 1, absint( $_GET['paged'] ?? 1 ) );
// phpcs:enable WordPress.Security.NonceVerification.Recommended
?>
<p><a href="<?php echo esc_url( Admin::url( 'images' ) ); ?>">&larr; <?php esc_html_e( 'All broken images', 'broken-image-fixer' ); ?></a></p>
<?php if ( ! $cobif_image ) : ?>
	<div class="notice notice-error inline"><p><?php esc_html_e( 'This image is no longer in the results.', 'broken-image-fixer' ); ?></p></div>
	<?php
	return;
endif;

$cobif_total = Report::count_places( (int) $cobif_image->id );
$cobif_pages = max( 1, (int) ceil( $cobif_total / 50 ) );
$cobif_page  = min( $cobif_page, $cobif_pages );
?>
<div class="cobif-card">
	<h2><?php echo esc_html( Images_Table::name( $cobif_image ) ); ?></h2>
	<p class="cobif-address"><?php echo esc_html( $cobif_image->url ); ?></p>
	<p><?php echo wp_kses_post( Images_Table::problem_html( $cobif_image ) ); ?></p>
	<p><?php echo esc_html( Image_Status::advice( $cobif_image->check_status, $cobif_image->detail ) ); ?></p>
	<h3>
		<?php
		/* translators: %s: number of places. */
		echo esc_html( sprintf( _n( 'Found in %s place', 'Found in %s places', $cobif_total, 'broken-image-fixer' ), number_format_i18n( $cobif_total ) ) );
		?>
	</h3>
	<table class="widefat striped cobif-places">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Title', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Type', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Found in', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Links', 'broken-image-fixer' ); ?></th>
		</tr></thead>
		<tbody>
			<?php foreach ( Places::page( (int) $cobif_image->id, 50, ( $cobif_page - 1 ) * 50 ) as $cobif_place ) : ?>
				<tr>
					<td><?php echo esc_html( $cobif_place['title'] ); ?> <span class="description">#<?php echo esc_html( (string) $cobif_place['id'] ); ?></span></td>
					<td><?php echo esc_html( implode( ', ', array_filter( array( $cobif_place['type'], $cobif_place['status'] ) ) ) ); ?></td>
					<td><?php echo esc_html( $cobif_place['source'] . ( $cobif_place['size'] ? ' (' . $cobif_place['size'] . ')' : '' ) ); ?></td>
					<td>
						<?php if ( $cobif_place['edit'] ) : ?>
							<a href="<?php echo esc_url( $cobif_place['edit'] ); ?>"><?php esc_html_e( 'Edit', 'broken-image-fixer' ); ?><span class="screen-reader-text"> <?php echo esc_html( $cobif_place['title'] ); ?></span></a>
						<?php endif; ?>
						<?php if ( $cobif_place['view'] ) : ?>
							<a href="<?php echo esc_url( $cobif_place['view'] ); ?>"><?php esc_html_e( 'View', 'broken-image-fixer' ); ?><span class="screen-reader-text"> <?php echo esc_html( $cobif_place['title'] ); ?></span></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( $cobif_pages > 1 ) : ?>
		<nav class="cobif-pages" aria-label="<?php esc_attr_e( 'Places pages', 'broken-image-fixer' ); ?>">
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', Images_Table::details_url( (int) $cobif_image->id ) ),
						'format'  => '',
						'current' => $cobif_page,
						'total'   => $cobif_pages,
					)
				)
			);
			?>
		</nav>
	<?php endif; ?>
</div>
