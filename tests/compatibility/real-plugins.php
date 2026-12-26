<?php
/**
 * Tries the plugin with the real Elementor, WooCommerce and Advanced Custom Fields.
 *
 * Run on a throwaway site only: wp eval-file tests/compatibility/real-plugins.php
 * Each plugin creates its own data, the plugin repairs it, and each plugin is asked what it now shows.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable -- Local test tool, never shipped.
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Repairs\Repair_Runner;
use ContentOcean\BrokenImageFixer\Repositories\Batches;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Repositories\Scans;
use ContentOcean\BrokenImageFixer\Scanner\Runner;

if ( '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( "Only for a local test site.\n" );
}
global $wpdb;
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/image.php';
$made    = array();
$results = array();
$check   = static function ( $name, $ok, $note = '' ) use ( &$results ) {
	$results[] = (bool) $ok;
	echo $ok ? 'ok   ' : 'FAIL ', $name, $ok || '' === $note ? '' : ': ' . ( is_string( $note ) ? $note : wp_json_encode( $note ) ), "\n";
};
$differ  = static function ( $a, $b ) {
	$out = array();
	foreach ( array( 0, 1 ) as $part ) {
		$x   = array_map( 'wp_json_encode', $a[ $part ] );
		$y   = array_map( 'wp_json_encode', $b[ $part ] );
		$out = array_merge( $out, array_diff( $x, $y ), array( '=>' ), array_diff( $y, $x ) );
	}
	return $out;
};
$media   = static function ( $name ) use ( &$made ) {
	$file  = wp_upload_dir()['path'] . "/$name-" . uniqid() . '.png';
	$image = imagecreatetruecolor( 1200, 800 );
	imagepng( $image, $file );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ), $file );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	$made[] = $id;
	return $id;
};
$raw     = static function () use ( $wpdb, &$items ) {
	$in = implode( ',', array_map( 'intval', $items ) );
	return array(
		$wpdb->get_results( "SELECT * FROM $wpdb->posts WHERE ID IN ($in) ORDER BY ID", ARRAY_A ),
		// Counters and generated files that the plugins refresh by themselves are left out.
		$wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM $wpdb->postmeta WHERE post_id IN ($in) AND meta_key NOT LIKE '%migrations_state%' AND meta_key NOT IN ('_elementor_css', '_elementor_page_assets', '_elementor_element_cache', '_edit_lock') ORDER BY post_id, meta_key, meta_id", ARRAY_A ),
	);
};
$scan    = static function () {
	Runner::start( 'full', array() );
	while ( 'idle' !== Runner::run( 5 ) );
	return Scans::latest_finished();
};
$repair  = static function ( $action, $input ) {
	$id = Repair_Runner::create( $action, $input );
	is_wp_error( $id ) && exit( $id->get_error_message() . "\n" );
	for ( $i = 0; $i < 200; $i++ ) {
		$batch = Batches::get( $id );
		if ( 'ready' === $batch['status'] ) {
			Repair_Runner::approve( $id, $batch['plan_hash'] );
		} elseif ( ! in_array( $batch['status'], array( 'planning', 'running' ), true ) ) {
			break;
		}
		Repair_Runner::run( $id, 5 );
	}
	return $batch;
};

$gone     = $media( 'gone' );
$gone_url = wp_get_attachment_url( $gone );
$keep     = $media( 'keep' );
$new      = $media( 'new' );
$new_url  = wp_get_attachment_url( $new );
$items    = array();

// WooCommerce: a variable product made through its own classes.
$product = new WC_Product_Variable();
$product->set_name( 'Compatibility product' );
$product->set_status( 'publish' );
$product->set_image_id( $gone );
$product->set_gallery_image_ids( array( $keep, $gone ) );
$product->set_short_description( '<p>Short</p><img src="' . $gone_url . '" alt="">' );
$product->set_description( '<p>Long</p><img src="' . $gone_url . '" alt="">' );
$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Size' );
$attribute->set_options( array( 'S' ) );
$attribute->set_visible( true );
$attribute->set_variation( true );
$product->set_attributes( array( $attribute ) );
$items[]   = $product->save();
$variation = new WC_Product_Variation();
$variation->set_parent_id( $product->get_id() );
$variation->set_attributes( array( 'size' => 'S' ) );
$variation->set_regular_price( '5' );
$variation->set_image_id( $gone );
$items[] = $variation->save();

// Elementor: a page saved through its own document class.
$document = Elementor\Plugin::$instance->documents->create( 'wp-page', array( 'post_title' => 'Compatibility page', 'post_status' => 'publish' ) );
$media_of = array( 'url' => $gone_url, 'id' => $gone );
$atomic   = array( '$$type' => 'image', 'value' => array( 'src' => array( '$$type' => 'image-src', 'value' => array( 'id' => array( '$$type' => 'image-attachment-id', 'value' => $gone ), 'url' => null ) ), 'size' => array( '$$type' => 'string', 'value' => 'full' ) ) );
$saved    = $document->save(
	array(
		'settings' => array( 'background_background' => 'classic', 'background_image' => $media_of ),
		'elements' => array(
			array(
				'id' => 'c000001', 'elType' => 'container', 'isInner' => false,
				'settings' => array( 'background_background' => 'classic', 'background_image' => $media_of ),
				'elements' => array(
					array( 'id' => 'c000002', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array( 'image' => $media_of, 'caption_source' => 'custom', 'caption' => 'Café "one" / two' ), 'elements' => array() ),
					array( 'id' => 'c000003', 'elType' => 'widget', 'widgetType' => 'image-gallery', 'settings' => array( 'wp_gallery' => array( $media_of, array( 'id' => $keep, 'url' => wp_get_attachment_url( $keep ) ) ) ), 'elements' => array() ),
					array( 'id' => 'c000004', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '<p>Text</p><p><img src="' . $gone_url . '" alt=""></p>' ), 'elements' => array() ),
					array( 'id' => 'c000005', 'elType' => 'widget', 'widgetType' => 'image-carousel', 'settings' => array( 'carousel' => array( $media_of ) ), 'elements' => array() ),
					array( 'id' => 'c000006', 'elType' => 'widget', 'widgetType' => 'e-image', 'settings' => array( 'image' => $atomic ), 'elements' => array() ),
				),
			),
		),
	)
);
$page    = $document->get_main_id();
$items[] = $page;
$check( 'Elementor saved the test page', true === $saved && 5 === substr_count( get_post_meta( $page, '_elementor_data', true ), 'widgetType' ), $saved );
$has_atomic = false !== strpos( get_post_meta( $page, '_elementor_data', true ), 'image-src' );
$check( 'Elementor kept the new-style image', $has_atomic );
$render = static function () use ( $page ) {
	clean_post_cache( $page );
	Elementor\Plugin::$instance->documents->get( $page, false );
	$html = Elementor\Plugin::$instance->frontend->get_builder_content( $page, false );
	$css  = Elementor\Core\Files\CSS\Post::create( $page );
	$css->update();
	return $html . $css->get_content();
};

// Advanced Custom Fields: fields registered and filled through its own functions.
acf_add_local_field_group(
	array(
		'key' => 'group_cobif', 'title' => 'T', 'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		'fields' => array(
			array( 'key' => 'field_cobif_image', 'name' => 'c_image', 'label' => 'I', 'type' => 'image', 'return_format' => 'id' ),
			array( 'key' => 'field_cobif_text', 'name' => 'c_text', 'label' => 'W', 'type' => 'wysiwyg' ),
			array( 'key' => 'field_cobif_url', 'name' => 'c_url', 'label' => 'U', 'type' => 'url' ),
			array( 'key' => 'field_cobif_group', 'name' => 'c_group', 'label' => 'G', 'type' => 'group', 'sub_fields' => array( array( 'key' => 'field_cobif_inner', 'name' => 'inner', 'label' => 'N', 'type' => 'image', 'return_format' => 'id' ) ) ),
		),
	)
);
$post    = wp_insert_post( array( 'post_title' => 'Compatibility fields', 'post_status' => 'publish', 'post_content' => 'x' ) );
$items[] = $post;
update_field( 'field_cobif_image', $gone, $post );
update_field( 'field_cobif_text', '<p>A</p><img src="' . $gone_url . '" alt="">', $post );
update_field( 'field_cobif_url', $gone_url, $post );
update_field( 'field_cobif_group', array( 'inner' => $gone ), $post );
$fields = static function () use ( $post ) {
	acf_get_store( 'values' )->reset();
	wp_cache_flush();
	return array( (int) get_field( 'c_image', $post ), (int) ( get_field( 'c_group', $post )['inner'] ?? 0 ), get_field( 'c_text', $post ), get_field( 'c_url', $post ) );
};

// WordPress clears featured images when it deletes an attachment, so this copies what a lost database row leaves behind.
array_map( 'unlink', glob( preg_replace( '/\.png$/', '*', get_attached_file( $gone ) ) ) );
$wpdb->delete( $wpdb->posts, array( 'ID' => $gone ) );
$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $gone ) );
wp_cache_flush();
Elementor\Plugin::$instance->files_manager->clear_cache();
$before = $raw();
$in     = implode( ',', $items );
$scan();
$table  = Database::table( 'occurrences' );
$images = $wpdb->get_col( "SELECT DISTINCT o.image_id FROM $table o JOIN " . Database::table( 'images' ) . " i ON i.id = o.image_id WHERE o.object_id IN ($in) AND i.check_status IN ('missing_attachment', 'broken_local_url')" );
$found  = $wpdb->get_results( "SELECT source_type, COUNT(*) AS n FROM $table WHERE object_id IN ($in) AND image_id IN (" . implode( ',', $images ) . ') GROUP BY source_type', OBJECT_K );
$wanted = array( 'content' => 2, 'featured' => 2, 'product_gallery' => 1, 'acf' => 3, 'elementor' => $has_atomic ? 7 : 6 );
foreach ( $wanted as $source => $least ) {
	$check( "found: $source", ( $found[ $source ]->n ?? 0 ) >= $least, $found );
}

$body = static function () use ( $page ) {
	ContentOcean\BrokenImageFixer\Display::register();
	$GLOBALS['post'] = get_post( $page );
	setup_postdata( $GLOBALS['post'] );
	return apply_filters( 'the_content', get_the_content() );
};
$shown = substr_count( $body(), wp_basename( $gone_url ) );
$repair( 'hide', array( 'images' => $images ) );
$html = $body();
$check( 'hide works on an Elementor page', $shown > 2 && ! preg_match( '/<img[^>]+' . preg_quote( pathinfo( $gone_url, PATHINFO_FILENAME ), '/' ) . '/', $html ), array( $shown, $html ) );
$repair( 'show', array( 'images' => $images ) );

$batch = $repair( 'replace', array( 'images' => $images, 'replacement' => $new ) );
$notes = array_count_values( array_column( array_merge( Operations::page( $batch['id'], 'failed', 100, 0 ), Operations::page( $batch['id'], 'conflict', 100, 0 ) ), 'message_code' ) );
$check( 'replace finished without failures', $batch['succeeded'] > 10 && ! $notes, array( $batch['succeeded'], $notes ) );
$product = wc_get_product( $items[0] );
$check( 'WooCommerce shows the new main image', $new === (int) $product->get_image_id() );
$check( 'WooCommerce shows the new gallery', array( $keep, $new ) === array_map( 'intval', $product->get_gallery_image_ids() ), $product->get_gallery_image_ids() );
$check( 'WooCommerce shows the new variation image', $new === (int) wc_get_product( $items[1] )->get_image_id() );
$check( 'WooCommerce descriptions', false === strpos( $product->get_description() . $product->get_short_description(), $gone_url ) && 2 === substr_count( $product->get_description() . $product->get_short_description(), wp_basename( $new_url ) ) );
$html = $render();
$check( 'Elementor shows no old image', false === strpos( $html, wp_basename( $gone_url ) ), $html );
$check( 'Elementor shows the new image everywhere', substr_count( $html, pathinfo( $new_url, PATHINFO_FILENAME ) ) >= 7, substr_count( $html, pathinfo( $new_url, PATHINFO_FILENAME ) ) );
$check( 'Elementor kept the caption', false !== strpos( $html, 'Café' ) );
$now = $fields();
$check( 'ACF returns the new images', array( $new, $new ) === array_slice( $now, 0, 2 ), $now );
$check( 'ACF editor text', false !== strpos( $now[2], wp_basename( $new_url ) ), $now[2] );
$dates = $wpdb->get_col( "SELECT post_modified FROM $wpdb->posts WHERE ID IN ($in) ORDER BY ID" );
$check( 'modified dates stayed the same', array_column( $before[0], 'post_modified' ) === $dates );
$undo = $repair( 'undo', array( 'batch' => $batch['id'] ) );
$check( 'undo put everything back', $undo['succeeded'] === $batch['succeeded'], $undo );
$check( 'every stored value is identical again', $before === $raw(), $differ( $before, $raw() ) );

$scan();
$batch = $repair( 'remove', array( 'images' => $images ) );
$check( 'remove finished', $batch['succeeded'] > 8 && ! $batch['failed'], $batch );
wp_cache_flush();
$product = wc_get_product( $items[0] );
$check( 'WooCommerce after removal', ! $product->get_image_id() && array( $keep ) === array_map( 'intval', $product->get_gallery_image_ids() ) );
$html = $render();
$check( 'Elementor still shows the page', false !== strpos( $html, '<p>Text</p>' ) );
echo '     left for manual work: ', wp_json_encode( array_count_values( array_column( Operations::page( $batch['id'], 'skipped', 100, 0 ), 'message_code' ) ) ), "\n";
$now = $fields();
$check( 'ACF after removal', array( 0, 0 ) === array_slice( $now, 0, 2 ), $now );
$repair( 'undo', array( 'batch' => $batch['id'] ) );
$check( 'every stored value is identical after the second undo', $before === $raw(), $differ( $before, $raw() ) );

foreach ( array_merge( $items, $made ) as $id ) {
	wp_delete_post( $id, true );
}
printf( "%d of %d passed. WordPress %s, Elementor %s, WooCommerce %s, ACF %s, PHP %s\n", count( array_filter( $results ) ), count( $results ), get_bloginfo( 'version' ), ELEMENTOR_VERSION, WC_VERSION, ACF_VERSION, PHP_VERSION );
