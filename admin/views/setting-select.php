<?php
/**
 * One choice on the Settings tab.
 *
 * @package ContentOcean\BrokenImageFixer
 *
 * @var string   $cobif_key     Setting name.
 * @var string[] $cobif_text    Label and explanation.
 * @var string[] $cobif_choices Values and labels.
 */

use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;
?>
<tr>
	<th scope="row"><label for="cobif-<?php echo esc_attr( $cobif_key ); ?>"><?php echo esc_html( $cobif_text[0] ); ?></label></th>
	<td>
		<select id="cobif-<?php echo esc_attr( $cobif_key ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $cobif_key . ']' ); ?>" aria-describedby="cobif-<?php echo esc_attr( $cobif_key ); ?>-help">
			<?php foreach ( $cobif_choices as $cobif_name => $cobif_label ) : ?>
				<option value="<?php echo esc_attr( (string) $cobif_name ); ?>" <?php selected( (string) Settings::get( $cobif_key ), (string) $cobif_name ); ?>><?php echo esc_html( $cobif_label ); ?></option>
			<?php endforeach; ?>
		</select>
		<p class="description" id="cobif-<?php echo esc_attr( $cobif_key ); ?>-help"><?php echo esc_html( $cobif_text[1] ); ?></p>
	</td>
</tr>
