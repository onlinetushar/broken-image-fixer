<?php
/**
 * Tools tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\System_Info;

defined( 'ABSPATH' ) || exit;
?>
<div class="cobif-card">
	<h2 id="cobif-system-info"><?php esc_html_e( 'System information', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Useful when asking for help. It does not include your site address, server paths, users or passwords.', 'broken-image-fixer' ); ?></p>
	<table class="widefat striped cobif-info" aria-labelledby="cobif-system-info">
		<tbody>
			<?php foreach ( System_Info::collect() as $cobif_row ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $cobif_row['label'] ); ?></th>
					<td><?php echo esc_html( $cobif_row['value'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="<?php echo esc_attr( Admin::DOWNLOAD_ACTION ); ?>">
		<?php
		wp_nonce_field( Admin::DOWNLOAD_ACTION );
		submit_button( __( 'Download system information', 'broken-image-fixer' ), 'secondary', 'submit', true );
		?>
	</form>
</div>
