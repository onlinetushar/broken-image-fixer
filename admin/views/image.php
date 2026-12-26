<?php
/**
 * One image and every place it is used.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Images_Table;
use ContentOcean\BrokenImageFixer\Admin\Places;
use ContentOcean\BrokenImageFixer\Repairs\Image_Files;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Text;
use ContentOcean\BrokenImageFixer\Repairs\Suggestions;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;
use ContentOcean\BrokenImageFixer\Settings;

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

$cobif_id    = (int) $cobif_image->id;
$cobif_total = Report::count_places( $cobif_id );
$cobif_pages = max( 1, (int) ceil( $cobif_total / 50 ) );
$cobif_page  = min( $cobif_page, $cobif_pages );

$cobif_tools   = new Recorder();
$cobif_used    = (bool) Report::can_edit( $cobif_id );
$cobif_hidable = Report::can_hide( $cobif_id );
$cobif_healthy = Image_Status::HEALTHY === $cobif_image->check_status;
$cobif_restore = Image_Files::restore_target( $cobif_tools, $cobif_image );
$cobif_ideas   = $cobif_used ? Suggestions::find( $cobif_tools, $cobif_image ) : array();
$cobif_actions = array_filter(
	array(
		'replace'     => $cobif_used && ! $cobif_healthy,
		'remove'      => $cobif_used && ! $cobif_healthy,
		'regenerate'  => Image_Status::MISSING_THUMBNAIL === $cobif_image->check_status,
		'hide'        => $cobif_hidable && ! $cobif_healthy && 'hide' !== $cobif_image->display_mode,
		'placeholder' => $cobif_hidable && ! $cobif_healthy && 'placeholder' !== $cobif_image->display_mode && Settings::get( 'placeholder_id' ),
		'show'        => 'normal' !== $cobif_image->display_mode,
		'ignore'      => ! $cobif_healthy && 'ignored' !== $cobif_image->resolution,
		'unignore'    => 'ignored' === $cobif_image->resolution,
		'recheck'     => true,
	)
);
Admin::repair_tools( array( 'image' => $cobif_id ), $cobif_used );
?>
<div class="cobif-card">
	<h2><?php echo esc_html( Images_Table::name( $cobif_image ) ); ?></h2>
	<p class="cobif-address"><?php echo esc_html( $cobif_image->url ); ?></p>
	<p><?php echo wp_kses_post( Images_Table::problem_html( $cobif_image ) ); ?></p>
	<p><?php echo esc_html( Image_Status::advice( $cobif_image->check_status, $cobif_image->detail ) ); ?></p>
	<?php if ( 'normal' !== $cobif_image->display_mode ) : ?>
		<p><strong><?php 'hide' === $cobif_image->display_mode ? esc_html_e( 'Hidden from visitors.', 'broken-image-fixer' ) : esc_html_e( 'Visitors see your placeholder image instead.', 'broken-image-fixer' ); ?></strong></p>
	<?php endif; ?>
	<?php if ( 'ignored' === $cobif_image->resolution ) : ?>
		<p><strong><?php esc_html_e( 'Ignored. It is left out of the report.', 'broken-image-fixer' ); ?></strong></p>
	<?php endif; ?>
</div>

<div class="cobif-card">
	<h2><?php esc_html_e( 'Fix this image', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'You will see a preview first. Nothing changes until you approve it.', 'broken-image-fixer' ); ?></p>
	<?php if ( $cobif_ideas ) : ?>
		<h3><?php esc_html_e( 'Possible matches in your Media Library', 'broken-image-fixer' ); ?></h3>
		<ul class="cobif-ideas">
			<?php foreach ( $cobif_ideas as $cobif_idea ) : ?>
				<li>
					<img src="<?php echo esc_url( $cobif_idea['thumb'] ); ?>" alt="" width="96" height="96" loading="lazy">
					<strong class="cobif-address"><?php echo esc_html( $cobif_idea['title'] ); ?></strong>
					<span><?php echo esc_html( $cobif_idea['reason'] ); ?></span>
					<button type="button" class="button" data-cobif-action="replace" data-replacement="<?php echo esc_attr( (string) $cobif_idea['id'] ); ?>" data-selected="places"><?php esc_html_e( 'Use this image', 'broken-image-fixer' ); ?><span class="screen-reader-text"> <?php echo esc_html( $cobif_idea['title'] ); ?></span></button>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<dl class="cobif-choices">
		<?php foreach ( array_keys( $cobif_actions ) as $cobif_action ) : ?>
			<div>
				<dt><button type="button" class="button" data-cobif-action="<?php echo esc_attr( $cobif_action ); ?>"<?php echo in_array( $cobif_action, array( 'replace', 'remove', 'ignore' ), true ) ? ' data-selected="places"' : ''; ?>><?php echo esc_html( 'replace' === $cobif_action ? __( 'Choose another image', 'broken-image-fixer' ) : Repair_Text::action( $cobif_action ) ); ?></button></dt>
				<dd><?php echo esc_html( Repair_Text::explain( $cobif_action ) ); ?></dd>
			</div>
		<?php endforeach; ?>
	</dl>
	<?php if ( $cobif_restore ) : ?>
		<h3><?php esc_html_e( 'Restore the file', 'broken-image-fixer' ); ?></h3>
		<p><?php esc_html_e( 'If you still have the original, for example in an old backup, upload it here. It goes back to the same address, so every place that uses it works again.', 'broken-image-fixer' ); ?></p>
		<form id="cobif-restore">
			<p>
				<label for="cobif-file">
					<?php
					/* translators: %s: file name. */
					echo esc_html( sprintf( __( 'File for %s', 'broken-image-fixer' ), wp_basename( $cobif_restore['file'] ) ) );
					?>
				</label>
				<input type="file" id="cobif-file" name="file" required accept="<?php echo esc_attr( (string) wp_check_filetype( $cobif_restore['file'] )['type'] ); ?>">
			</p>
			<?php if ( $cobif_restore['width'] ) : ?>
				<p class="description">
					<?php
					/* translators: 1: width, 2: height. */
					echo esc_html( sprintf( __( 'The original measured %1$s × %2$s pixels.', 'broken-image-fixer' ), $cobif_restore['width'], $cobif_restore['height'] ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $cobif_restore['exists'] ) : ?>
				<p><label><input type="checkbox" name="overwrite" value="1" required> <?php echo esc_html( $cobif_restore['kept'] ? __( 'Replace the damaged file that is there now. This can be undone.', 'broken-image-fixer' ) : __( 'Replace the damaged file that is there now. It is too large to keep a copy, so this cannot be undone.', 'broken-image-fixer' ) ); ?></label></p>
			<?php endif; ?>
			<p><button class="button"><?php esc_html_e( 'Restore file', 'broken-image-fixer' ); ?></button></p>
		</form>
	<?php endif; ?>
</div>

<div class="cobif-card">
	<h2>
		<?php
		/* translators: %s: number of places. */
		echo esc_html( sprintf( _n( 'Found in %s place', 'Found in %s places', $cobif_total, 'broken-image-fixer' ), number_format_i18n( $cobif_total ) ) );
		?>
	</h2>
	<?php if ( $cobif_used && ! $cobif_healthy ) : ?>
		<p><?php esc_html_e( 'To replace, remove or ignore the image in some places only, select them here and then use the buttons above. With nothing selected, all places are included.', 'broken-image-fixer' ); ?></p>
	<?php endif; ?>
	<?php if ( ! $cobif_used && ! $cobif_healthy && (int) $cobif_image->content_count ) : ?>
		<p><?php esc_html_e( 'The plugin cannot safely change the image in these places. Please use the links to edit them yourself.', 'broken-image-fixer' ); ?></p>
	<?php endif; ?>
	<table class="widefat striped cobif-places">
		<thead><tr>
			<th scope="col" class="cobif-pick"><span class="screen-reader-text"><?php esc_html_e( 'Select', 'broken-image-fixer' ); ?></span></th>
			<th scope="col"><?php esc_html_e( 'Title', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Type', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Found in', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Links', 'broken-image-fixer' ); ?></th>
		</tr></thead>
		<tbody>
			<?php foreach ( Places::page( $cobif_id, 50, ( $cobif_page - 1 ) * 50 ) as $cobif_place ) : ?>
				<tr>
					<td class="cobif-pick">
						<?php if ( $cobif_place['is_use'] && ! $cobif_healthy ) : ?>
							<input type="checkbox" class="cobif-place" value="<?php echo esc_attr( (string) $cobif_place['place'] ); ?>" aria-label="<?php /* translators: 1: title, 2: kind of place. */ echo esc_attr( sprintf( __( 'Select %1$s, %2$s', 'broken-image-fixer' ), $cobif_place['title'], $cobif_place['source'] ) ); ?>">
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $cobif_place['title'] ); ?><?php echo $cobif_place['id'] ? ' <span class="description">#' . esc_html( (string) $cobif_place['id'] ) . '</span>' : ''; ?></td>
					<td><?php echo esc_html( implode( ', ', array_filter( array( $cobif_place['type'], $cobif_place['status'] ) ) ) ); ?></td>
					<td><?php echo esc_html( $cobif_place['source'] . ( $cobif_place['detail'] ? ' (' . $cobif_place['detail'] . ')' : '' ) ); ?>
						<?php if ( $cobif_place['manual'] ) : ?>
							<br><span class="description"><?php esc_html_e( 'Edit by hand', 'broken-image-fixer' ); ?></span>
						<?php endif; ?>
						<?php if ( $cobif_place['ignored'] ) : ?>
							<br><strong><?php esc_html_e( 'Ignored here', 'broken-image-fixer' ); ?></strong>
							<button type="button" class="button-link" data-cobif-action="unignore" data-place="<?php echo esc_attr( (string) $cobif_place['place'] ); ?>"><?php esc_html_e( 'Stop ignoring', 'broken-image-fixer' ); ?><span class="screen-reader-text"> <?php echo esc_html( $cobif_place['title'] ); ?></span></button>
						<?php endif; ?>
					</td>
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
	<?php Admin::print_pages( Images_Table::details_url( $cobif_id ), $cobif_page, $cobif_pages, __( 'Places pages', 'broken-image-fixer' ) ); ?>
</div>
