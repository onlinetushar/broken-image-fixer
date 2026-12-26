<?php
/**
 * Settings tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Validators\Web_Client;

defined( 'ABSPATH' ) || exit;

Admin::repair_tools( array(), true );
$cobif_pictures = array(
	'placeholder_id'          => array( __( 'Placeholder image', 'broken-image-fixer' ), __( 'Shown to visitors in place of images you choose under Broken Images. Your content is not edited.', 'broken-image-fixer' ) ),
	'placeholder_featured_id' => array( __( 'Placeholder for featured images', 'broken-image-fixer' ), __( 'Optional. The image above is used when this is empty.', 'broken-image-fixer' ) ),
);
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
	<h2><?php esc_html_e( 'What a Full Scan reads', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Tick anything you want to leave out. Results that were found earlier stay in the report.', 'broken-image-fixer' ); ?></p>
	<div class="cobif-columns cobif-options">
		<?php
		$cobif_lists = array(
			'skip_sources' => array( __( 'Leave out these places', 'broken-image-fixer' ), array_diff_key( Scan_Options::sources(), array( 'external' => '' ) ) ),
			'skip_types'   => array( __( 'Leave out these content types', 'broken-image-fixer' ), Scan_Options::post_types() ),
		);
		foreach ( $cobif_lists as $cobif_key => $cobif_list ) :
			?>
			<fieldset>
				<legend><?php echo esc_html( $cobif_list[0] ); ?></legend>
				<?php foreach ( $cobif_list[1] as $cobif_name => $cobif_label ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION . '[' . $cobif_key . '][]' ); ?>" value="<?php echo esc_attr( $cobif_name ); ?>" <?php checked( in_array( $cobif_name, (array) Settings::get( $cobif_key ), true ) ); ?>> <?php echo esc_html( $cobif_label ); ?></label>
				<?php endforeach; ?>
			</fieldset>
		<?php endforeach; ?>
	</div>
	<table class="form-table" role="presentation">
		<?php
		$cobif_areas = array(
			'image_fields' => array( __( 'Custom fields that hold image IDs', 'broken-image-fixer' ), __( 'One field name per line, for example hero_image. Fields made with Advanced Custom Fields are found automatically, and so are fields that hold a plain image address.', 'broken-image-fixer' ) ),
			'local_hosts'  => array( __( 'Other addresses of this site', 'broken-image-fixer' ), __( 'One domain per line, for example a CDN such as cdn.example.com or your old domain. Only list addresses that serve this site’s own files. Their images are then checked on this server.', 'broken-image-fixer' ) ),
		);
		foreach ( $cobif_areas as $cobif_key => $cobif_text ) {
			require COBIF_DIR . 'admin/views/setting-lines.php';
		}
		?>
	</table>
	<h2><?php esc_html_e( 'Images on other websites', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Your content may show images that are stored on other websites. When you turn this on, Full and Custom scans ask those websites whether each image still exists.', 'broken-image-fixer' ); ?></p>
	<p><?php esc_html_e( 'Privacy: each of those websites receives your server’s IP address and the address of the image, as with any visit. Your site’s name, logins, cookies and visitor details are not sent. Nothing is sent to the makers of this plugin.', 'broken-image-fixer' ); ?></p>
	<?php if ( ! Web_Client::is_available() ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'This server cannot make these checks. It needs the PHP cURL extension and a direct connection without a proxy.', 'broken-image-fixer' ); ?></p></div>
	<?php endif; ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Check other websites', 'broken-image-fixer' ); ?></th>
			<td><label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[external]" value="1" <?php checked( Settings::get( 'external' ) ); ?>> <?php esc_html_e( 'Ask other websites whether their images still exist', 'broken-image-fixer' ); ?></label></td>
		</tr>
		<?php
		$cobif_numbers = array(
			'ext_timeout'  => array( __( 'Seconds to wait for an answer', 'broken-image-fixer' ), __( 'A website that does not answer in time is listed separately, not as broken.', 'broken-image-fixer' ) ),
			'ext_parallel' => array( __( 'Websites to ask at the same time', 'broken-image-fixer' ), __( 'One website is never asked about two images at once.', 'broken-image-fixer' ) ),
			'ext_rate'     => array( __( 'Most requests per minute to one website', 'broken-image-fixer' ), __( 'A higher number is faster, but some websites block visitors who ask too much.', 'broken-image-fixer' ) ),
			'ext_days'     => array( __( 'Keep answers for (days)', 'broken-image-fixer' ), __( 'An image is not asked about again until then. Temporary problems are looked at again after one day.', 'broken-image-fixer' ) ),
		);
		foreach ( $cobif_numbers as $cobif_key => $cobif_text ) {
			require COBIF_DIR . 'admin/views/setting-number.php';
		}
		$cobif_key  = 'ext_skip';
		$cobif_text = array( __( 'Never contact these domains', 'broken-image-fixer' ), __( 'One domain per line. Write each one exactly, for example www.example.com and example.com.', 'broken-image-fixer' ) );
		require COBIF_DIR . 'admin/views/setting-lines.php';
		?>
	</table>
	<h2><?php esc_html_e( 'Placeholders', 'broken-image-fixer' ); ?></h2>
	<table class="form-table" role="presentation">
		<?php
		foreach ( $cobif_pictures as $cobif_key => $cobif_text ) :
			$cobif_current = (int) Settings::get( $cobif_key );
			?>
			<tr>
				<th scope="row" id="cobif-<?php echo esc_attr( $cobif_key ); ?>"><?php echo esc_html( $cobif_text[0] ); ?></th>
				<td class="cobif-picker">
					<input type="hidden" name="<?php echo esc_attr( Settings::OPTION . '[' . $cobif_key . ']' ); ?>" value="<?php echo esc_attr( (string) $cobif_current ); ?>">
					<img src="<?php echo esc_url( (string) wp_get_attachment_image_url( $cobif_current, 'thumbnail' ) ); ?>" alt="<?php esc_attr_e( 'Current choice', 'broken-image-fixer' ); ?>" width="96" height="96"<?php echo $cobif_current ? '' : ' hidden'; ?>>
					<button type="button" class="button" data-cobif-pick aria-describedby="cobif-<?php echo esc_attr( $cobif_key ); ?>"><?php esc_html_e( 'Choose image', 'broken-image-fixer' ); ?></button>
					<button type="button" class="button" data-cobif-clear aria-describedby="cobif-<?php echo esc_attr( $cobif_key ); ?>"<?php echo $cobif_current ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'broken-image-fixer' ); ?></button>
					<p class="description"><?php echo esc_html( $cobif_text[1] ); ?></p>
				</td>
			</tr>
		<?php endforeach; ?>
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
		foreach ( $cobif_numbers as $cobif_key => $cobif_text ) {
			require COBIF_DIR . 'admin/views/setting-number.php';
		}
		?>
	</table>
	<h2><?php esc_html_e( 'Data management', 'broken-image-fixer' ); ?></h2>
	<table class="form-table" role="presentation">
		<?php
		$cobif_days = array(
			'backup_days' => array( __( 'Keep backups for (days)', 'broken-image-fixer' ), __( 'Needed to undo a repair. Applies to new repairs.', 'broken-image-fixer' ) ),
			'log_days'    => array( __( 'Keep Fix History for (days)', 'broken-image-fixer' ), __( 'Never shorter than backups are kept.', 'broken-image-fixer' ) ),
		);
		foreach ( $cobif_days as $cobif_key => $cobif_text ) {
			require COBIF_DIR . 'admin/views/setting-number.php';
		}
		?>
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
