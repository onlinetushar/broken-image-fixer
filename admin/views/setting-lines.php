<?php
/**
 * One list on the Settings tab.
 *
 * @package ContentOcean\BrokenImageFixer
 *
 * @var string   $cobif_key  Setting name.
 * @var string[] $cobif_text Label and explanation.
 */

use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;
?>
<tr>
	<th scope="row"><label for="cobif-<?php echo esc_attr( $cobif_key ); ?>"><?php echo esc_html( $cobif_text[0] ); ?></label></th>
	<td>
		<textarea class="regular-text" rows="3" id="cobif-<?php echo esc_attr( $cobif_key ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $cobif_key . ']' ); ?>" aria-describedby="cobif-<?php echo esc_attr( $cobif_key ); ?>-help"><?php echo esc_textarea( implode( "\n", (array) Settings::get( $cobif_key ) ) ); ?></textarea>
		<p class="description" id="cobif-<?php echo esc_attr( $cobif_key ); ?>-help"><?php echo esc_html( $cobif_text[1] ); ?></p>
	</td>
</tr>
