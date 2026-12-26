<?php
/**
 * Settings tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;
?>
<form action="options.php" method="post" class="cobif-card">
	<?php settings_fields( Settings::GROUP ); ?>
	<h2><?php esc_html_e( 'Data management', 'broken-image-fixer' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'When the plugin is deleted', 'broken-image-fixer' ); ?></th>
			<td>
				<label for="cobif-remove-data">
					<input type="checkbox" id="cobif-remove-data" name="<?php echo esc_attr( Settings::OPTION ); ?>[remove_data_on_uninstall]" value="1" aria-describedby="cobif-remove-data-help" <?php checked( Settings::get( 'remove_data_on_uninstall' ) ); ?>>
					<?php esc_html_e( 'Remove all plugin data', 'broken-image-fixer' ); ?>
				</label>
				<p class="description" id="cobif-remove-data-help"><?php esc_html_e( 'Deletes scan results, repair history, backups and settings. This cannot be undone. Your posts and images are not affected. Turning the plugin off never deletes data.', 'broken-image-fixer' ); ?></p>
			</td>
		</tr>
	</table>
	<?php submit_button(); ?>
</form>
