<?php
/**
 * Tools tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Ignore_Form;
use ContentOcean\BrokenImageFixer\Repositories\Ignore_Rules;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\System_Info;

defined( 'ABSPATH' ) || exit;

$cobif_broken  = Scans::latest_finished() ? Report::count( Report::clean_filters( array() ) ) : 0;
$cobif_totals  = Ignore_Rules::totals();
$cobif_domains = array_filter(
	Ignore_Rules::wide(),
	static function ( $rule ) {
		return 'domain' === $rule->rule_type;
	}
);
$cobif_ignored = Ignore_Rules::sources();
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses a message.
$cobif_saved = sanitize_key( wp_unslash( $_GET['ignore'] ?? '' ) );
Admin::repair_tools( array( 'filters' => Report::clean_filters( array() ) ) );
?>
<div class="cobif-card">
	<h2><?php esc_html_e( 'Check broken images again', 'broken-image-fixer' ); ?></h2>
	<?php if ( $cobif_broken ) : ?>
		<p>
			<?php
			/* translators: %s: number of images. */
			echo esc_html( sprintf( _n( 'Looks again for the file of %s broken image. Use this after you put files back on the server. It is faster than a scan and changes nothing on your site.', 'Looks again for the files of %s broken images. Use this after you put files back on the server. It is faster than a scan and changes nothing on your site.', $cobif_broken, 'broken-image-fixer' ), number_format_i18n( $cobif_broken ) ) );
			?>
		</p>
		<p><button type="button" class="button" data-cobif-action="recheck" data-all><?php esc_html_e( 'Check all broken images again', 'broken-image-fixer' ); ?></button></p>
	<?php else : ?>
		<p><?php esc_html_e( 'There are no broken images in the results.', 'broken-image-fixer' ); ?></p>
	<?php endif; ?>
</div>
<?php if ( Settings::get( 'external' ) ) : ?>
	<div class="cobif-card" id="cobif-answers">
		<h2><?php esc_html_e( 'Answers from other websites', 'broken-image-fixer' ); ?></h2>
		<?php if ( 'cleared' === $cobif_saved ) : ?>
			<div class="notice notice-success inline" role="status"><p><?php esc_html_e( 'Done. The next Full or Custom scan asks again.', 'broken-image-fixer' ); ?></p></div>
		<?php endif; ?>
		<p><?php esc_html_e( 'Answers are kept so that websites are not asked too often. Clear them if you want the next Full or Custom scan to ask about every image again. The report stays as it is until then.', 'broken-image-fixer' ); ?></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( Admin::CLEAR_ACTION ); ?>">
			<?php wp_nonce_field( Admin::CLEAR_ACTION, '_wpnonce', false ); ?>
			<button class="button"><?php esc_html_e( 'Clear kept answers', 'broken-image-fixer' ); ?></button>
		</form>
	</div>
<?php endif; ?>
<div class="cobif-card" id="cobif-ignored">
	<h2><?php esc_html_e( 'Ignored images', 'broken-image-fixer' ); ?></h2>
	<?php if ( 'saved' === $cobif_saved ) : ?>
		<div class="notice notice-success inline" role="status"><p><?php esc_html_e( 'Saved.', 'broken-image-fixer' ); ?></p></div>
	<?php elseif ( 'invalid' === $cobif_saved ) : ?>
		<div class="notice notice-error inline" role="alert"><p><?php esc_html_e( 'Enter a domain such as old.example.com. Your site’s own domain cannot be ignored.', 'broken-image-fixer' ); ?></p></div>
	<?php endif; ?>
	<p>
		<?php
		/* translators: 1: number of images, 2: number of places. */
		echo esc_html( sprintf( __( 'Ignored one by one: %1$s images, and %2$s single places.', 'broken-image-fixer' ), number_format_i18n( $cobif_totals['url'] ?? 0 ), number_format_i18n( $cobif_totals['place'] ?? 0 ) ) );
		?>
		<a href="<?php echo esc_url( add_query_arg( 'problem', 'ignored', Admin::url( 'images' ) ) ); ?>"><?php esc_html_e( 'View ignored images', 'broken-image-fixer' ); ?></a>
	</p>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="<?php echo esc_attr( Ignore_Form::ACTION ); ?>">
		<?php wp_nonce_field( Ignore_Form::ACTION, '_wpnonce', false ); ?>
		<h3><?php esc_html_e( 'Ignored domains', 'broken-image-fixer' ); ?></h3>
		<?php if ( $cobif_domains ) : ?>
			<ul>
				<?php foreach ( $cobif_domains as $cobif_rule ) : ?>
					<li><?php echo esc_html( $cobif_rule->rule_value ); ?> <button class="button-link" name="remove_domain" value="<?php echo esc_attr( $cobif_rule->rule_value ); ?>"><?php esc_html_e( 'Stop ignoring', 'broken-image-fixer' ); ?><span class="screen-reader-text"> <?php echo esc_html( $cobif_rule->rule_value ); ?></span></button></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</form>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="<?php echo esc_attr( Ignore_Form::ACTION ); ?>">
		<?php wp_nonce_field( Ignore_Form::ACTION, '_wpnonce', false ); ?>
		<label for="cobif-domain"><?php esc_html_e( 'Ignore every image from this domain', 'broken-image-fixer' ); ?></label><br>
		<input type="text" id="cobif-domain" name="domain" class="regular-text" placeholder="old.example.com" required>
		<button class="button"><?php esc_html_e( 'Ignore domain', 'broken-image-fixer' ); ?></button>
	</form>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="cobif-options">
		<input type="hidden" name="action" value="<?php echo esc_attr( Ignore_Form::ACTION ); ?>">
		<?php wp_nonce_field( Ignore_Form::ACTION, '_wpnonce', false ); ?>
		<fieldset>
			<legend><h3><?php esc_html_e( 'Leave out images that are found only here', 'broken-image-fixer' ); ?></h3></legend>
			<?php foreach ( Report::sources() as $cobif_value => $cobif_label ) : ?>
				<label><input type="checkbox" name="sources[]" value="<?php echo esc_attr( $cobif_value ); ?>" <?php checked( in_array( $cobif_value, $cobif_ignored, true ) ); ?>> <?php echo esc_html( $cobif_label ); ?></label>
			<?php endforeach; ?>
		</fieldset>
		<button class="button" name="save_sources" value="1"><?php esc_html_e( 'Save', 'broken-image-fixer' ); ?></button>
	</form>
</div>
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
