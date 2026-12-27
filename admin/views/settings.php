<?php
/**
 * Settings tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Scan_Email;
use ContentOcean\BrokenImageFixer\Schedule;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Validators\Web_Client;

defined( 'ABSPATH' ) || exit;

Schedule::sync();
Admin::repair_tools( array(), true );
$cobif_pictures = array(
	'placeholder_id'          => array( __( 'Placeholder image', 'broken-image-fixer' ), __( 'Shown to visitors in place of images you choose under Broken Images, and by Frontend Protection. Your content is not edited.', 'broken-image-fixer' ) ),
	'placeholder_featured_id' => array( __( 'Placeholder for featured images', 'broken-image-fixer' ), __( 'Optional. The first image is used when this is empty.', 'broken-image-fixer' ) ),
	'placeholder_product_id'  => array( __( 'Placeholder for WooCommerce products', 'broken-image-fixer' ), __( 'Optional. The first image is used when this is empty.', 'broken-image-fixer' ) ),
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
					<?php foreach ( Scan_Options::labels() as $cobif_name => $cobif_label ) : ?>
						<option value="<?php echo esc_attr( $cobif_name ); ?>" <?php selected( Settings::get( 'default_scan' ), $cobif_name ); ?>><?php echo esc_html( $cobif_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="cobif-per_page"><?php esc_html_e( 'Images per page in the report', 'broken-image-fixer' ); ?></label></th>
			<td><input type="number" class="small-text" id="cobif-per_page" name="<?php echo esc_attr( Settings::OPTION ); ?>[per_page]" value="<?php echo esc_attr( Settings::get( 'per_page' ) ); ?>" min="<?php echo esc_attr( Settings::LIMITS['per_page'][0] ); ?>" max="<?php echo esc_attr( Settings::LIMITS['per_page'][1] ); ?>"></td>
		</tr>
	</table>
	<h2><?php esc_html_e( 'Scheduled scans', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Scans the site by itself at the times you choose. It only looks: nothing is repaired or changed without you.', 'broken-image-fixer' ); ?></p>
	<?php if ( 'off' !== Settings::get( 'schedule' ) && '' !== Scheduler::problem() ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'WordPress scheduled tasks may not run on time on this site. The Scan tab explains what to do, and you can test them under Tools.', 'broken-image-fixer' ); ?></p></div>
	<?php endif; ?>
	<?php require COBIF_DIR . 'admin/views/next-scan.php'; ?>
	<table class="form-table" role="presentation">
		<?php
		$cobif_hours = array();
		foreach ( range( 0, 23 ) as $cobif_hour ) {
			$cobif_hours[ $cobif_hour ] = date_i18n( get_option( 'time_format' ), $cobif_hour * HOUR_IN_SECONDS, true );
		}
		$cobif_key     = 'schedule';
		$cobif_text    = array( __( 'Scan by itself', 'broken-image-fixer' ), __( 'Busy news sites usually do well with a daily scan.', 'broken-image-fixer' ) );
		$cobif_choices = array(
			'off'     => __( 'Never', 'broken-image-fixer' ),
			'daily'   => __( 'Every day', 'broken-image-fixer' ),
			'weekly'  => __( 'Every Monday', 'broken-image-fixer' ),
			'monthly' => __( 'On the first day of every month', 'broken-image-fixer' ),
			'custom'  => __( 'Every few days', 'broken-image-fixer' ),
		);
		require COBIF_DIR . 'admin/views/setting-select.php';
		$cobif_key  = 'schedule_days';
		$cobif_text = array( __( 'Number of days', 'broken-image-fixer' ), __( 'Used only for “Every few days”.', 'broken-image-fixer' ) );
		require COBIF_DIR . 'admin/views/setting-number.php';
		$cobif_key     = 'schedule_hour';
		$cobif_text    = array( __( 'Start at', 'broken-image-fixer' ), __( 'In your site’s time zone. Choose a quiet hour. WordPress may start it a little later.', 'broken-image-fixer' ) );
		$cobif_choices = $cobif_hours;
		require COBIF_DIR . 'admin/views/setting-select.php';
		$cobif_key     = 'schedule_type';
		$cobif_text    = array( __( 'What to scan', 'broken-image-fixer' ), __( '“Changes only” is much faster and suits large sites.', 'broken-image-fixer' ) );
		$cobif_choices = array_intersect_key( Scan_Options::labels(), array_flip( Schedule::TYPES ) );
		require COBIF_DIR . 'admin/views/setting-select.php';
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Email', 'broken-image-fixer' ); ?></th>
			<td>
				<label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[email]" value="1" <?php checked( Settings::get( 'email' ) ); ?>> <?php esc_html_e( 'Send a short summary after each scheduled scan', 'broken-image-fixer' ); ?></label>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="cobif-email_to"><?php esc_html_e( 'Send it to', 'broken-image-fixer' ); ?></label></th>
			<td>
				<input type="email" class="regular-text" id="cobif-email_to" name="<?php echo esc_attr( Settings::OPTION ); ?>[email_to]" value="<?php echo esc_attr( Settings::get( 'email_to' ) ); ?>" placeholder="<?php echo esc_attr( Scan_Email::address() ); ?>" aria-describedby="cobif-email_to-help">
				<p class="description" id="cobif-email_to-help"><?php esc_html_e( 'Leave empty to use the site’s administration email address.', 'broken-image-fixer' ); ?></p>
			</td>
		</tr>
		<?php
		$cobif_key  = 'fresh_days';
		$cobif_text = array( __( 'Check files again after (days)', 'broken-image-fixer' ), __( 'For “Changes only” scans. This is how files deleted straight from the server are noticed, even when no article was edited.', 'broken-image-fixer' ) );
		require COBIF_DIR . 'admin/views/setting-number.php';
		?>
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
	<h2><?php esc_html_e( 'Frontend Protection', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Hides or replaces images that fail to load while visitors read your site. It covers the problem up, and does not repair your content. Broken images stay in the report until you fix them. While this is off, nothing is added to your site.', 'broken-image-fixer' ); ?></p>
	<table class="form-table" role="presentation">
		<?php
		$cobif_key     = 'protect';
		$cobif_text    = array( __( 'When an image fails', 'broken-image-fixer' ), __( 'Another size of the same picture is tried first. Choose the placeholder images below. Without one, the image is hidden. Background images are not covered.', 'broken-image-fixer' ) );
		$cobif_choices = array(
			'off'         => __( 'Do nothing (off)', 'broken-image-fixer' ),
			'hide'        => __( 'Hide it', 'broken-image-fixer' ),
			'placeholder' => __( 'Show the placeholder', 'broken-image-fixer' ),
			'context'     => __( 'Show the placeholder for featured images, products or other images', 'broken-image-fixer' ),
		);
		require COBIF_DIR . 'admin/views/setting-select.php';
		$cobif_areas = array(
			'protect_skip_css' => array( __( 'Leave out these parts of the page', 'broken-image-fixer' ), __( 'One CSS selector per line, for example .advert or #logo. Images inside them are left alone.', 'broken-image-fixer' ) ),
			'protect_skip_url' => array( __( 'Leave out these image addresses', 'broken-image-fixer' ), __( 'One part of an address per line, for example ads.example.com or /banners/*.gif. The star stands for any text.', 'broken-image-fixer' ) ),
		);
		foreach ( $cobif_areas as $cobif_key => $cobif_text ) {
			require COBIF_DIR . 'admin/views/setting-lines.php';
		}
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
			'backup_days'  => array( __( 'Keep backups for (days)', 'broken-image-fixer' ), __( 'Needed to undo a repair. Applies to new repairs.', 'broken-image-fixer' ) ),
			'log_days'     => array( __( 'Keep Fix History for (days)', 'broken-image-fixer' ), __( 'Never shorter than backups are kept.', 'broken-image-fixer' ) ),
			'scan_history' => array( __( 'Scans to keep in Scan history', 'broken-image-fixer' ), __( 'Older ones are removed once a day. The current results are not affected.', 'broken-image-fixer' ) ),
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
