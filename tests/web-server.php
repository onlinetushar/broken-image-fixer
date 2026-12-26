<?php
/**
 * Small website for testing requests: php -S 127.0.0.1:PORT tests/web-server.php
 *
 * @package ContentOcean\BrokenImageFixer
 */

// phpcs:disable -- Runs without WordPress, only during tests.
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
if ( preg_match( '#^/code/(\d+)$#', $path, $match ) ) {
	http_response_code( (int) $match[1] );
	header( 'Content-Type: image/png' );
	echo 'x';
} elseif ( '/slow.png' === $path ) {
	sleep( 3 );
} elseif ( '/page.png' === $path ) {
	header( 'Content-Type: text/html' );
	echo '<!doctype html><p>Image not found</p>';
} elseif ( '/big.png' === $path ) {
	header( 'Content-Type: application/octet-stream' );
	echo $png;
	for ( $i = 0; $i < 2000 && ! connection_aborted(); $i++ ) {
		echo str_repeat( 'x', 65536 );
		flush();
	}
	file_put_contents( sys_get_temp_dir() . '/cobif-server-sent', $i );
} elseif ( '/nohead.png' === $path && 'HEAD' === $_SERVER['REQUEST_METHOD'] ) {
	http_response_code( 405 );
} elseif ( '/moved.png' === $path ) {
	header( 'Location: /ok.png', true, 302 );
} elseif ( '/headers' === $path ) {
	header( 'Content-Type: text/plain' );
	echo json_encode( getallheaders() );
} else {
	header( 'Content-Type: image/png' );
	echo $png;
}
