<?php
/**
 * Scan tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Rest_Controller;
use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;
use ContentOcean\BrokenImageFixer\Schedule;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Validators\External_Validator;

defined( 'ABSPATH' ) || exit;

Scheduler::repair();
Schedule::sync();
$cobif_scan    = Scans::active();
$cobif_problem = Scheduler::problem();
$cobif_default = Settings::get( 'default_scan' );
$cobif_days    = (int) Settings::get( 'fresh_days' );
/* translators: %s: number of days. */
$cobif_since = sprintf( _n( 'what was added or edited since the last complete scan, known broken images, and files not checked for %s day', 'what was added or edited since the last complete scan, known broken images, and files not checked for %s days', $cobif_days, 'broken-image-fixer' ), number_format_i18n( $cobif_days ) );
$cobif_kinds = array(
	'quick'       => array( __( 'Quick', 'broken-image-fixer' ), __( 'published posts, pages and their featured images', 'broken-image-fixer' ) ),
	'full'        => array( __( 'Full', 'broken-image-fixer' ), __( 'all content, the whole Media Library, theme, widgets and supported plugins. You can leave parts out under Settings', 'broken-image-fixer' ) ),
	'incremental' => array(
		__( 'Changes only', 'broken-image-fixer' ),
		Scan_Options::changes( (array) Scan_Options::build( 'full' ) ) ? $cobif_since : __( 'much faster than a Full Scan. The first one reads everything, so that later ones know what changed', 'broken-image-fixer' ),
	),
	'broken'      => array( __( 'Known broken images', 'broken-image-fixer' ), __( 'only looks again at images that were broken before', 'broken-image-fixer' ) ),
	'custom'      => array( __( 'Custom', 'broken-image-fixer' ), __( 'choose what to scan', 'broken-image-fixer' ) ),
);

wp_enqueue_script( 'cobif-scan' );
wp_add_inline_script(
	'cobif-scan',
	'window.cobifScan = ' . wp_json_encode(
		array(
			'root'      => Rest_Controller::SPACE,
			'scan'      => $cobif_scan ? Rest_Controller::describe( $cobif_scan ) : null,
			'dashboard' => Admin::url(),
		),
		JSON_HEX_TAG | JSON_HEX_AMP
	) . ';',
	'before'
);
?>
<noscript><div class="notice notice-error inline"><p><?php esc_html_e( 'Starting a scan needs JavaScript. Please turn it on in your browser.', 'broken-image-fixer' ); ?></p></div></noscript>

<div id="cobif-message" class="notice notice-error inline" role="alert" hidden><p></p></div>

<form id="cobif-start" class="cobif-card cobif-options"<?php echo $cobif_scan ? ' hidden' : ''; ?>>
	<h2><?php esc_html_e( 'Start a scan', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Scanning only reads your content and files. Nothing on your site is changed.', 'broken-image-fixer' ); ?></p>
	<fieldset>
		<legend><?php esc_html_e( 'Scan type', 'broken-image-fixer' ); ?></legend>
		<?php foreach ( $cobif_kinds as $cobif_name => $cobif_text ) : ?>
			<label><input type="radio" name="type" value="<?php echo esc_attr( $cobif_name ); ?>" <?php checked( $cobif_default, $cobif_name ); ?>> <strong><?php echo esc_html( $cobif_text[0] ); ?></strong>: <?php echo esc_html( $cobif_text[1] ); ?></label>
		<?php endforeach; ?>
	</fieldset>
	<div id="cobif-custom" class="cobif-columns"<?php echo 'custom' === $cobif_default ? '' : ' hidden'; ?>>
		<fieldset>
			<legend><?php esc_html_e( 'Where to look', 'broken-image-fixer' ); ?></legend>
			<?php foreach ( Scan_Options::sources() as $cobif_name => $cobif_label ) : ?>
				<label><input type="checkbox" name="sources" value="<?php echo esc_attr( $cobif_name ); ?>" <?php checked( ! in_array( $cobif_name, (array) Settings::get( 'skip_sources' ), true ) ); ?>> <?php echo esc_html( $cobif_label ); ?></label>
			<?php endforeach; ?>
		</fieldset>
		<fieldset>
			<legend><?php esc_html_e( 'Content status', 'broken-image-fixer' ); ?></legend>
			<label><input type="checkbox" name="statuses" value="published" checked> <?php esc_html_e( 'Published', 'broken-image-fixer' ); ?></label>
			<label><input type="checkbox" name="statuses" value="drafts"> <?php esc_html_e( 'Drafts and pending', 'broken-image-fixer' ); ?></label>
			<label><input type="checkbox" name="statuses" value="private"> <?php esc_html_e( 'Private', 'broken-image-fixer' ); ?></label>
			<label><input type="checkbox" name="statuses" value="scheduled"> <?php esc_html_e( 'Scheduled', 'broken-image-fixer' ); ?></label>
		</fieldset>
		<fieldset>
			<legend><?php esc_html_e( 'Content types', 'broken-image-fixer' ); ?></legend>
			<?php foreach ( Scan_Options::post_types() as $cobif_type => $cobif_label ) : ?>
				<label><input type="checkbox" name="post_types" value="<?php echo esc_attr( $cobif_type ); ?>" <?php checked( ! in_array( $cobif_type, (array) Settings::get( 'skip_types' ), true ) ); ?>> <?php echo esc_html( $cobif_label ); ?></label>
			<?php endforeach; ?>
		</fieldset>
	</div>
	<p class="description">
		<?php
		if ( External_Validator::is_on() ) {
			esc_html_e( 'Full and Custom scans also ask other websites whether their images still exist. This is slow on purpose, so that no website is overloaded.', 'broken-image-fixer' );
		} else {
			esc_html_e( 'Images on other websites are listed, but those websites are not contacted. You can allow that under Settings.', 'broken-image-fixer' );
		}
		?>
	</p>
	<p><button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Start scan', 'broken-image-fixer' ); ?></button></p>
</form>

<section id="cobif-progress" class="cobif-card" aria-labelledby="cobif-title"<?php echo $cobif_scan ? '' : ' hidden'; ?>>
	<h2 id="cobif-title" tabindex="-1"></h2>
	<p id="cobif-step"></p>
	<progress id="cobif-bar" aria-labelledby="cobif-step"></progress>
	<p id="cobif-time"></p>
	<dl class="cobif-stats">
		<div><dt><?php esc_html_e( 'Items read', 'broken-image-fixer' ); ?></dt><dd data-value="items"></dd></div>
		<div><dt><?php esc_html_e( 'Image uses found', 'broken-image-fixer' ); ?></dt><dd data-value="found"></dd></div>
		<div><dt><?php esc_html_e( 'Unique images checked', 'broken-image-fixer' ); ?></dt><dd data-value="checked"></dd></div>
		<div><dt><?php esc_html_e( 'Broken images', 'broken-image-fixer' ); ?></dt><dd data-value="broken"></dd></div>
	</dl>
	<p id="cobif-skipped" hidden></p>
	<div class="cobif-actions">
		<button type="button" class="button" data-command="pause"><?php esc_html_e( 'Pause', 'broken-image-fixer' ); ?></button>
		<button type="button" class="button button-primary" data-command="resume"><?php esc_html_e( 'Resume', 'broken-image-fixer' ); ?></button>
		<button type="button" class="button" data-command="step"><?php esc_html_e( 'Run next batch', 'broken-image-fixer' ); ?></button>
		<button type="button" class="button" data-command="cancel"><?php esc_html_e( 'Cancel scan', 'broken-image-fixer' ); ?></button>
		<a class="button" id="cobif-current" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'View current results', 'broken-image-fixer' ); ?></a>
		<a class="button button-primary" id="cobif-results" href="<?php echo esc_url( Admin::url() ); ?>"><?php esc_html_e( 'View summary', 'broken-image-fixer' ); ?></a>
		<button type="button" class="button" id="cobif-again"><?php esc_html_e( 'Start another scan', 'broken-image-fixer' ); ?></button>
	</div>
	<p id="cobif-background" class="description"><?php esc_html_e( 'Keep this page open for the fastest scan. If you close it, the scan continues more slowly when WordPress runs its scheduled tasks.', 'broken-image-fixer' ); ?></p>
	<div id="cobif-announce" class="screen-reader-text" role="status"></div>
</section>

<?php if ( $cobif_problem ) : ?>
	<div class="notice notice-warning inline">
		<p>
			<?php
			if ( 'late' === $cobif_problem ) {
				esc_html_e( 'WordPress scheduled tasks are running late on this site, so a scan may stop when you close this page. Keep the page open, or ask your host to run this command every minute:', 'broken-image-fixer' );
			} else {
				esc_html_e( 'Site visits do not run WordPress scheduled tasks here. Unless your server already runs them, a scan stops when you close this page. Keep the page open, or ask your host to run this command every minute:', 'broken-image-fixer' );
			}
			?>
		</p>
		<p><code>curl -s <?php echo esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?> &gt; /dev/null</code></p>
	</div>
<?php endif; ?>
