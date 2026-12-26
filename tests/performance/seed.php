<?php
/**
 * Fills a throwaway site with a large news archive. Run through bin/benchmark.sh only.
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable -- Local test tool, never shipped.
if ( 'cobif_bench' !== DB_NAME ) {
	exit( "Refusing to fill any database except cobif_bench.\n" );
}
global $wpdb;
$posts       = (int) getenv( 'BENCH_POSTS' );
$attachments = (int) getenv( 'BENCH_MEDIA' );
$revisions   = (int) ( $posts * 1.5 );
$uploads     = wp_get_upload_dir();
$sizes       = array(
	'thumbnail'    => array( 150, 150 ),
	'medium'       => array( 300, 200 ),
	'medium_large' => array( 768, 512 ),
	'large'        => array( 1024, 683 ),
);
$source      = $uploads['basedir'] . '/bench-source.png';
wp_mkdir_p( $uploads['basedir'] );
file_put_contents( $source, "\x89PNG\r\n\x1a\n" . str_repeat( 'x', 200 ) );
$insert = static function ( $table, $columns, $rows ) use ( $wpdb ) {
	$wpdb->query( "INSERT INTO $table ($columns) VALUES " . implode( ',', $rows ) );
	if ( $wpdb->last_error ) {
		exit( $wpdb->last_error . "\n" );
	}
};
$date   = '2024-01-01 00:00:00';
$base   = 1000;
$wpdb->query( "DELETE FROM $wpdb->posts" );
$wpdb->query( "DELETE FROM $wpdb->postmeta" );
$copies = 0;
for ( $start = 0; $start < $attachments; $start += 1000 ) {
	$rows = array();
	$meta = array();
	for ( $i = $start; $i < min( $attachments, $start + 1000 ); $i++ ) {
		$id     = $base + $i;
		$folder = sprintf( '%d/%02d', 2010 + $i % 14, 1 + $i % 12 );
		if ( $i < 200 ) {
			wp_mkdir_p( $uploads['basedir'] . '/' . $folder );
		}
		$data = array( 'width' => 1600, 'height' => 1067, 'file' => "$folder/p$i.png", 'sizes' => array() ); // phpcs:ignore
		foreach ( $sizes as $name => $size ) {
			$data['sizes'][ $name ] = array( 'file' => "p$i-{$size[0]}x{$size[1]}.png", 'width' => $size[0], 'height' => $size[1], 'mime-type' => 'image/png' ); // phpcs:ignore
		}
		// Every 50th original and every 40th medium image is missing.
		if ( $i % 50 ) {
			copy( $source, "{$uploads['basedir']}/$folder/p$i.png" );
		}
		foreach ( $data['sizes'] as $name => $size ) {
			if ( 'medium' !== $name || $i % 40 ) {
				copy( $source, "{$uploads['basedir']}/$folder/{$size['file']}" );
			}
		}
		$rows[] = "($id,1,'$date','$date','','p$i','','inherit','p$i','','','$date','$date','','attachment','image/png')";
		$meta[] = "($id,'_wp_attached_file','$folder/p$i.png')";
		$meta[] = "($id,'_wp_attachment_metadata','" . esc_sql( serialize( $data ) ) . "')"; // phpcs:ignore
	}
	$insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_excerpt,post_status,post_name,to_ping,pinged,post_modified,post_modified_gmt,post_content_filtered,post_type,post_mime_type', $rows );
	$insert( $wpdb->postmeta, 'post_id,meta_key,meta_value', $meta );
}
$text  = '<!-- wp:paragraph --><p>' . str_repeat( 'News text with several ordinary words. ', 20 ) . '</p><!-- /wp:paragraph -->';
$id    = $base + $attachments;
$total = $posts + $revisions;
for ( $start = 0; $start < $total; $start += 500 ) {
	$rows = array();
	$meta = array();
	for ( $n = $start; $n < min( $total, $start + 500 ); $n++ ) {
		++$id;
		$is_post = 0 === $n % 5 || 2 === $n % 5;
		$html    = '';
		for ( $k = 0; $k < 4; $k++ ) {
			$i      = ( $n * 7 + $k * 131 ) % $attachments;
			$folder = sprintf( '%d/%02d', 2010 + $i % 14, 1 + $i % 12 );
			$suffix = $k % 2 ? '-300x200' : '';
			$html  .= $text . '<!-- wp:image {"id":' . ( $base + $i ) . '} --><figure class="wp-block-image"><img src="' . $uploads['baseurl'] . "/$folder/p$i$suffix.png\" class=\"wp-image-" . ( $base + $i ) . '"/></figure><!-- /wp:image -->';
		}
		$html  .= '<img src="/wp-includes/images/w-logo-blue.png">';
		$rows[] = "($id,1,'$date','$date','" . esc_sql( $html ) . "','t','','" . ( $is_post ? 'publish' : 'inherit' ) . "','n$id','','','$date','$date','','" . ( $is_post ? 'post' : 'revision' ) . "','')";
		if ( $is_post ) {
			$meta[] = "($id,'_thumbnail_id','" . ( $base + $n % $attachments ) . "')";
		}
	}
	$insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_excerpt,post_status,post_name,to_ping,pinged,post_modified,post_modified_gmt,post_content_filtered,post_type,post_mime_type', $rows );
	$insert( $wpdb->postmeta, 'post_id,meta_key,meta_value', $meta );
}
$wpdb->query( "ANALYZE TABLE $wpdb->posts, $wpdb->postmeta" );
echo wp_json_encode( $wpdb->get_results( "SELECT post_type, COUNT(*) total FROM $wpdb->posts GROUP BY post_type" ) ), "\n";
