<?php
/**
 * Dashboard tab.
 *
 * @package ContentOcean\BrokenImageFixer
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cobif-card cobif-empty">
	<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
	<h2><?php esc_html_e( 'No scan results yet', 'broken-image-fixer' ); ?></h2>
	<p><?php esc_html_e( 'Your site has not been scanned. Nothing on your site has been changed.', 'broken-image-fixer' ); ?></p>
</div>
