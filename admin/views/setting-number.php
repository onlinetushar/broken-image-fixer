<?php
/**
 * One number on the Settings tab.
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
		<input type="number" class="small-text" id="cobif-<?php echo esc_attr( $cobif_key ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $cobif_key . ']' ); ?>" value="<?php echo esc_attr( Settings::get( $cobif_key ) ); ?>" min="<?php echo esc_attr( (string) Settings::LIMITS[ $cobif_key ][0] ); ?>" max="<?php echo esc_attr( (string) Settings::LIMITS[ $cobif_key ][1] ); ?>" aria-describedby="cobif-<?php echo esc_attr( $cobif_key ); ?>-help">
		<p class="description" id="cobif-<?php echo esc_attr( $cobif_key ); ?>-help"><?php echo esc_html( $cobif_text[1] ); ?></p>
	</td>
</tr>
