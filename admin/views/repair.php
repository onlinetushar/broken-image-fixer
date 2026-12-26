<?php
/**
 * One repair: preview, progress, results and undo.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Admin\Changes;
use ContentOcean\BrokenImageFixer\Admin\Exporter;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Text;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Rest_Controller;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
$cobif_batch  = Batches::get( absint( $_GET['repair'] ?? 0 ) );
$cobif_page   = max( 1, absint( $_GET['paged'] ?? 1 ) );
$cobif_filter = sanitize_key( wp_unslash( $_GET['result'] ?? '' ) );
// phpcs:enable WordPress.Security.NonceVerification.Recommended
?>
<p><a href="<?php echo esc_url( Admin::url( 'history' ) ); ?>">&larr; <?php esc_html_e( 'All repairs', 'broken-image-fixer' ); ?></a></p>
<?php if ( ! $cobif_batch ) : ?>
	<div class="notice notice-error inline"><p><?php esc_html_e( 'This repair no longer exists. A preview is removed when you start another one.', 'broken-image-fixer' ); ?></p></div>
	<?php
	return;
endif;

$cobif_id       = $cobif_batch['id'];
$cobif_action   = $cobif_batch['action'];
$cobif_status   = $cobif_batch['status'];
$cobif_ready    = 'ready' === $cobif_status;
$cobif_finished = in_array( $cobif_status, array( 'completed', 'cancelled' ), true );
$cobif_working  = ! $cobif_ready && ! $cobif_finished;
$cobif_counts   = Operations::counts( $cobif_id );
$cobif_filter   = isset( $cobif_counts[ $cobif_filter ] ) ? $cobif_filter : '';
$cobif_shown    = '' === $cobif_filter ? array_sum( $cobif_counts ) : $cobif_counts[ $cobif_filter ];
$cobif_pages    = max( 1, (int) ceil( $cobif_shown / 50 ) );
$cobif_page     = min( $cobif_page, $cobif_pages );
$cobif_edits    = in_array( $cobif_action, array( 'replace', 'remove' ), true );
$cobif_is_undo  = 'undo' === $cobif_action;
$cobif_is_mine  = get_current_user_id() === $cobif_batch['created_by'];
Admin::repair_tools( array( 'batch' => Rest_Controller::describe_repair( $cobif_batch ) ) );
?>
<section class="cobif-card" aria-labelledby="cobif-title">
	<h2 id="cobif-title" tabindex="-1"><?php echo esc_html( Repair_Text::action( $cobif_action ) . ' #' . $cobif_id . ': ' . Repair_Text::batch_status( $cobif_status ) ); ?></h2>
	<?php if ( $cobif_is_undo ) : ?>
		<p><a href="<?php echo esc_url( Admin::batch_url( (int) $cobif_batch['params']['batch'] ) ); ?>">
			<?php
			/* translators: %s: repair number. */
			echo esc_html( sprintf( __( 'Reverses repair #%s', 'broken-image-fixer' ), $cobif_batch['params']['batch'] ) );
			?>
		</a></p>
	<?php endif; ?>
	<p><?php echo esc_html( Repair_Text::explain( $cobif_action ) ); ?></p>

	<?php if ( $cobif_working ) : ?>
		<div id="cobif-work">
			<progress id="cobif-bar" aria-labelledby="cobif-title"></progress>
			<p id="cobif-step"></p>
			<div class="cobif-actions">
				<button type="button" class="button" data-command="pause"><?php esc_html_e( 'Pause', 'broken-image-fixer' ); ?></button>
				<button type="button" class="button button-primary" data-command="resume"><?php esc_html_e( 'Resume', 'broken-image-fixer' ); ?></button>
				<button type="button" class="button" data-command="cancel"><?php esc_html_e( 'Stop', 'broken-image-fixer' ); ?></button>
				<a class="button" id="cobif-discard" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'Cancel', 'broken-image-fixer' ); ?></a>
			</div>
			<p id="cobif-background" class="description"><?php esc_html_e( 'Keep this page open for the fastest repair. If you close it, the repair continues more slowly when WordPress runs its scheduled tasks. Stopping keeps the changes already made, and you can undo them.', 'broken-image-fixer' ); ?></p>
			<div id="cobif-announce" class="screen-reader-text" role="status"></div>
		</div>
	<?php elseif ( $cobif_ready ) : ?>
		<?php if ( 'replace' === $cobif_action ) : ?>
			<div class="cobif-image">
				<span class="cobif-preview"><?php echo wp_get_attachment_image( (int) $cobif_batch['params']['replacement'], 'thumbnail', false, array( 'alt' => '' ) ); ?></span>
				<span><strong><?php esc_html_e( 'New image', 'broken-image-fixer' ); ?></strong><span class="cobif-address"><?php echo esc_html( wp_basename( (string) get_attached_file( (int) $cobif_batch['params']['replacement'] ) ) ); ?></span></span>
			</div>
		<?php endif; ?>
		<ul class="cobif-facts">
			<li><strong>
				<?php
				/* translators: %s: number of changes. */
				echo esc_html( sprintf( _n( '%s change will be made.', '%s changes will be made.', $cobif_batch['total'], 'broken-image-fixer' ), number_format_i18n( $cobif_batch['total'] ) ) );
				?>
			</strong></li>
			<?php if ( $cobif_batch['skipped'] ) : ?>
				<li>
					<?php
					/* translators: %s: number of items. */
					echo esc_html( sprintf( _n( '%s item will be left alone. The reason is shown below.', '%s items will be left alone. The reasons are shown below.', $cobif_batch['skipped'], 'broken-image-fixer' ), number_format_i18n( $cobif_batch['skipped'] ) ) );
					?>
				</li>
			<?php endif; ?>
			<?php if ( $cobif_edits && $cobif_batch['total'] ) : ?>
				<li>
					<?php
					/* translators: 1: size such as 2 MB, 2: number of days. */
					echo esc_html( sprintf( __( 'You can undo this. The original content (about %1$s) is kept for %2$s days.', 'broken-image-fixer' ), size_format( max( 1, $cobif_batch['state']['bytes'] ) ), number_format_i18n( Settings::get( 'backup_days' ) ) ) );
					?>
				</li>
				<li><?php esc_html_e( 'The “last modified” date of your posts stays the same.', 'broken-image-fixer' ); ?></li>
				<li><?php esc_html_e( 'Posts are saved the normal WordPress way. Other plugins that react to a saved post, such as social sharing or email alerts, may run.', 'broken-image-fixer' ); ?></li>
			<?php elseif ( ! $cobif_is_undo && $cobif_batch['total'] ) : ?>
				<li><?php esc_html_e( 'You can undo this under Fix History.', 'broken-image-fixer' ); ?></li>
			<?php endif; ?>
			<?php if ( in_array( $cobif_action, array( 'hide', 'placeholder', 'show' ), true ) ) : ?>
				<li><?php esc_html_e( 'If your site uses a page cache, clear it afterwards so that visitors see the change.', 'broken-image-fixer' ); ?></li>
			<?php endif; ?>
		</ul>
		<?php if ( $cobif_batch['total'] > 20 && ( $cobif_edits || 'regenerate' === $cobif_action ) ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'This changes many items. Make a full backup of your site first, for example with your host. The plugin keeps its own copies, but a full backup is safer.', 'broken-image-fixer' ); ?></p></div>
		<?php endif; ?>
		<div class="cobif-actions">
			<?php if ( $cobif_batch['total'] && $cobif_is_mine ) : ?>
				<button type="button" class="button button-primary button-hero" id="cobif-approve">
					<?php
					/* translators: %s: number of changes. */
					echo esc_html( sprintf( _n( 'Make %s change', 'Make %s changes', $cobif_batch['total'], 'broken-image-fixer' ), number_format_i18n( $cobif_batch['total'] ) ) );
					?>
				</button>
			<?php endif; ?>
			<a class="button button-hero" href="<?php echo esc_url( $cobif_is_undo ? Admin::batch_url( (int) $cobif_batch['params']['batch'] ) : Admin::url( 'images' ) ); ?>"><?php echo esc_html( $cobif_batch['total'] ? __( 'Cancel', 'broken-image-fixer' ) : __( 'Go back', 'broken-image-fixer' ) ); ?></a>
		</div>
		<?php if ( ! $cobif_is_mine ) : ?>
			<p><?php esc_html_e( 'Only the person who made this preview can approve it.', 'broken-image-fixer' ); ?></p>
		<?php endif; ?>
	<?php elseif ( 'recheck' === $cobif_action ) : ?>
		<dl class="cobif-stats">
			<div><dt><?php esc_html_e( 'Work now', 'broken-image-fixer' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $cobif_batch['succeeded'] ) ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Still need attention', 'broken-image-fixer' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $cobif_batch['skipped'] ) ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Could not be checked', 'broken-image-fixer' ); ?></dt><dd><?php echo esc_html( number_format_i18n( $cobif_batch['failed'] ) ); ?></dd></div>
		</dl>
		<p><a class="button button-primary" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'View broken images', 'broken-image-fixer' ); ?></a></p>
	<?php else : ?>
		<dl class="cobif-stats">
			<?php foreach ( array_intersect_key( Repair_Text::statuses(), $cobif_counts ) as $cobif_key => $cobif_label ) : ?>
				<div><dt><?php echo esc_html( $cobif_label ); ?></dt><dd><?php echo esc_html( number_format_i18n( $cobif_counts[ $cobif_key ] ) ); ?></dd></div>
			<?php endforeach; ?>
		</dl>
		<div class="cobif-actions">
			<?php if ( ! $cobif_is_undo && ! empty( $cobif_counts['applied'] ) ) : ?>
				<button type="button" class="button button-primary" data-cobif-action="undo" data-batch="<?php echo esc_attr( (string) $cobif_id ); ?>"><?php esc_html_e( 'Undo all changes', 'broken-image-fixer' ); ?></button>
			<?php endif; ?>
			<a class="button" href="<?php echo esc_url( Admin::url( 'images' ) ); ?>"><?php esc_html_e( 'View broken images', 'broken-image-fixer' ); ?></a>
			<a class="button" href="<?php echo esc_url( Exporter::url( Exporter::REPAIR_ACTION, array( 'repair' => $cobif_id ) ) ); ?>"><?php esc_html_e( 'Export results as CSV', 'broken-image-fixer' ); ?></a>
		</div>
	<?php endif; ?>
</section>
<?php
if ( ! $cobif_shown || 'planning' === $cobif_status ) {
	return;
}
$cobif_changes   = Changes::describe( Operations::page( $cobif_id, $cobif_filter, 0, 50, ( $cobif_page - 1 ) * 50 ) );
$cobif_originals = $cobif_finished ? Changes::originals( $cobif_batch, $cobif_changes ) : array();
$cobif_can_pick  = $cobif_finished && ! $cobif_is_undo && in_array( true, array_map( 'boolval', array_column( $cobif_changes, 'can_undo' ) ), true );
?>
<section class="cobif-card" aria-labelledby="cobif-changes-title">
	<h2 id="cobif-changes-title"><?php $cobif_ready ? esc_html_e( 'Preview', 'broken-image-fixer' ) : esc_html_e( 'Changes', 'broken-image-fixer' ); ?></h2>
	<?php if ( count( $cobif_counts ) > 1 ) : ?>
		<nav aria-label="<?php esc_attr_e( 'Show changes by result', 'broken-image-fixer' ); ?>"><ul class="subsubsub cobif-results">
			<?php foreach ( array( '' => __( 'All', 'broken-image-fixer' ) ) + array_intersect_key( Repair_Text::statuses(), $cobif_counts ) as $cobif_key => $cobif_label ) : ?>
				<li><a href="<?php echo esc_url( add_query_arg( array( 'result' => '' === $cobif_key ? false : $cobif_key ), Admin::batch_url( $cobif_id ) ) ); ?>"<?php echo $cobif_filter === (string) $cobif_key ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $cobif_label ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( '' === $cobif_key ? array_sum( $cobif_counts ) : $cobif_counts[ $cobif_key ] ) ); ?>)</span></a></li>
			<?php endforeach; ?>
		</ul></nav>
	<?php endif; ?>
	<table class="widefat striped cobif-changes">
		<thead><tr>
			<?php if ( $cobif_can_pick ) : ?>
				<th scope="col" class="cobif-pick"><span class="screen-reader-text"><?php esc_html_e( 'Select', 'broken-image-fixer' ); ?></span></th>
			<?php endif; ?>
			<th scope="col"><?php esc_html_e( 'Item', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Before', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'After', 'broken-image-fixer' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Result', 'broken-image-fixer' ); ?></th>
		</tr></thead>
		<tbody>
			<?php foreach ( $cobif_changes as $cobif_change ) : ?>
				<tr>
					<?php if ( $cobif_can_pick ) : ?>
						<td class="cobif-pick">
							<?php if ( $cobif_change['can_undo'] ) : ?>
								<input type="checkbox" class="cobif-op" value="<?php echo esc_attr( (string) $cobif_change['id'] ); ?>" aria-label="<?php /* translators: %s: title. */ echo esc_attr( sprintf( __( 'Select the change in %s', 'broken-image-fixer' ), $cobif_change['title'] ) ); ?>">
							<?php endif; ?>
						</td>
					<?php endif; ?>
					<td>
						<strong><?php echo esc_html( $cobif_change['title'] ); ?></strong><br>
						<?php echo esc_html( $cobif_change['place'] ); ?>
						<?php if ( $cobif_change['image'] && $cobif_change['image'] !== $cobif_change['title'] ) : ?>
							<span class="cobif-address"><?php echo esc_html( $cobif_change['image'] ); ?></span>
						<?php endif; ?>
						<span class="cobif-links">
							<?php
							$cobif_links = array(
								array( $cobif_change['edit'], __( 'Edit', 'broken-image-fixer' ) ),
								array( $cobif_change['view'], __( 'View', 'broken-image-fixer' ) ),
								array( $cobif_change['is_code'] ? $cobif_originals[ $cobif_change['object'] ] ?? '' : '', __( 'Download original content', 'broken-image-fixer' ) ),
							);
							foreach ( $cobif_links as $cobif_link ) :
								if ( $cobif_link[0] ) :
									?>
									<a href="<?php echo esc_url( $cobif_link[0] ); ?>"><?php echo esc_html( $cobif_link[1] ); ?><span class="screen-reader-text"> <?php echo esc_html( $cobif_change['title'] ); ?></span></a>
									<?php
								endif;
							endforeach;
							?>
						</span>
					</td>
					<td data-label="<?php esc_attr_e( 'Before', 'broken-image-fixer' ); ?>"><?php Changes::print_value( $cobif_change, 'before' ); ?></td>
					<td data-label="<?php esc_attr_e( 'After', 'broken-image-fixer' ); ?>"><?php Changes::print_value( $cobif_change, 'after' ); ?></td>
					<td data-label="<?php esc_attr_e( 'Result', 'broken-image-fixer' ); ?>">
						<strong><?php echo esc_html( $cobif_change['status_text'] ); ?></strong>
						<?php if ( $cobif_change['reason'] ) : ?>
							<br><span class="description"><?php echo esc_html( $cobif_change['reason'] ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( $cobif_can_pick ) : ?>
		<p><button type="button" class="button" data-cobif-action="undo" data-batch="<?php echo esc_attr( (string) $cobif_id ); ?>" data-selected="operations"><?php esc_html_e( 'Undo selected changes', 'broken-image-fixer' ); ?></button></p>
	<?php endif; ?>
	<?php Admin::print_pages( add_query_arg( array( 'result' => '' === $cobif_filter ? false : $cobif_filter ), Admin::batch_url( $cobif_id ) ), $cobif_page, $cobif_pages, __( 'Changes pages', 'broken-image-fixer' ) ); ?>
</section>
