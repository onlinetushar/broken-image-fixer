<?php
/**
 * When the next scheduled scan starts, and any problem with the last one.
 *
 * @package ContentOcean\BrokenImageFixer
 */

use ContentOcean\BrokenImageFixer\Admin\Admin;
use ContentOcean\BrokenImageFixer\Schedule;

defined( 'ABSPATH' ) || exit;

$cobif_next = wp_next_scheduled( Schedule::HOOK );
$cobif_note = Schedule::problem();
if ( $cobif_next ) :
	?>
	<p>
		<?php
		/* translators: %s: date and time. */
		echo esc_html( sprintf( __( 'Next scheduled scan: %s', 'broken-image-fixer' ), Admin::date( gmdate( 'Y-m-d H:i:s', $cobif_next ) ) ) );
		?>
	</p>
	<?php
endif;
if ( '' !== $cobif_note ) :
	?>
	<div class="notice notice-warning inline"><p><?php echo esc_html( $cobif_note ); ?></p></div>
	<?php
endif;
