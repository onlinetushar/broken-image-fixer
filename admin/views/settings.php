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
	<h2><?php esc_html_e( 'General', 'broken-image-fixer' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="cobif-default_scan"><?php esc_html_e( 'Scan type selected first', 'broken-image-fixer' ); ?></label></th>
			<td>
				<select id="cobif-default_scan" name="<?php echo esc_attr( Settings::OPTION ); ?>[default_scan]">
					<option value="quick" <?php selected( Settings::get( 'default_scan' ), 'quick' ); ?>><?php esc_html_e( 'Quick', 'broken-image-fixer' ); ?></option>
					<option value="full" <?php selected( Settings::get( 'default_scan' ), 'full' ); ?>><?php esc_html_e( 'Full', 'broken-image-fixer' ); ?></option>
					<option value="custom" <?php selected( Settings::get( 'default_scan' ), 'custom' ); ?>><?php esc_html_e( 'Custom', 'broken-image-fixer' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="cobif-per_page"><?php esc_html_e( 'Images per page in the report', 'broken-image-fixer' ); ?></label></th>
			<td><input type="number" class="small-text" id="cobif-per_page" name="<?php echo esc_attr( Settings::OPTION ); ?>[per_page]" value="<?php echo esc_attr( Settings::get( 'per_page' ) ); ?>" min="<?php echo esc_attr( Settings::LIMITS['per_page'][0] ); ?>" max="<?php echo esc_attr( Settings::LIMITS['per_page'][1] ); ?>"></td>
		</tr>
	</table>
	<h2><?php esc_html_e( 'Scan speed', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'The defaults suit most sites. Batches shrink automatically when the server is slow.', 'broken-image-fixer' ); ?></p>
	<table class="form-table" role="presentation">
		<?php
		$cobif_numbers = array(
			'content_batch' => array( __( 'Posts per batch', 'broken-image-fixer' ), __( 'How many posts to read at first.', 'broken-image-fixer' ) ),
			'media_batch'   => array( __( 'Media items per batch', 'broken-image-fixer' ), __( 'How many Media Library images to check at first.', 'broken-image-fixer' ) ),
			'batch_seconds' => array( __( 'Seconds per request', 'broken-image-fixer' ), __( 'Lower this if scans time out. Background tasks may use up to three times this long.', 'broken-image-fixer' ) ),
		);
		foreach ( $cobif_numbers as $cobif_key => $cobif_text ) :
			$cobif_limit = Settings::LIMITS[ $cobif_key ];
			?>
			<tr>
				<th scope="row"><label for="cobif-<?php echo esc_attr( $cobif_key ); ?>"><?php echo esc_html( $cobif_text[0] ); ?></label></th>
				<td>
					<input type="number" class="small-text" id="cobif-<?php echo esc_attr( $cobif_key ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $cobif_key . ']' ); ?>" value="<?php echo esc_attr( Settings::get( $cobif_key ) ); ?>" min="<?php echo esc_attr( $cobif_limit[0] ); ?>" max="<?php echo esc_attr( $cobif_limit[1] ); ?>" aria-describedby="cobif-<?php echo esc_attr( $cobif_key ); ?>-help">
					<p class="description" id="cobif-<?php echo esc_attr( $cobif_key ); ?>-help"><?php echo esc_html( $cobif_text[1] ); ?></p>
				</td>
			</tr>
		<?php endforeach; ?>
	</table>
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
