<?php
/**
 * Extraction and address tests.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Extractors\Css_Extractor;
use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Utilities\Text;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Names describe each test.

/**
 * Finding references and turning them into addresses and paths.
 */
class Extraction_Test extends \WP_UnitTestCase {

	private function urls( string $html ): array {
		return array_column( Html_Extractor::extract( $html ), 'url' );
	}

	public function test_reads_every_supported_attribute() {
		$html = '<img src="a.jpg" srcset="b.jpg 1x, c.jpg 2x" data-src="d.jpg" data-srcset="e.jpg 300w" data-lazy-src="f.jpg" data-original="g.jpg">'
			. '<picture><source srcset="h.avif, i.avif 2x" type="image/avif"></picture>'
			. '<video poster="j.jpg"><source src="film.mp4"></video>'
			. '<div style="color:red;background-image:url(&quot;k.jpg&quot;)"></div>';
		$this->assertSame( array( 'a.jpg', 'd.jpg', 'f.jpg', 'g.jpg', 'b.jpg', 'c.jpg', 'e.jpg', 'h.avif', 'i.avif', 'j.jpg', 'k.jpg' ), $this->urls( $html ) );
	}

	public function test_ignores_text_comments_and_scripts() {
		$this->assertSame( array(), $this->urls( '<!-- <img src="a.jpg"> --><script>var x = \'<img src="b.jpg">\';</script><textarea><img src="c.jpg"></textarea> &lt;img src="d.jpg"&gt;' ) );
	}

	public function test_reads_blocks_and_attachment_ids() {
		$html  = '<!-- wp:gallery --><figure><!-- wp:image {"id":7} --><img class="wp-image-7 big" src="a.jpg"/><!-- /wp:image --></figure><!-- /wp:gallery -->'
			. '<!-- wp:cover {"url":"b.jpg","id":9} --><div><img class="wp-block-cover__image-background wp-image-9" src="b.jpg"></div><!-- /wp:cover -->';
		$found = Html_Extractor::extract( $html );
		$this->assertSame( array( 7, 9 ), array_column( $found, 'attachment' ) );
	}

	public function test_reads_gallery_shortcodes_without_running_them() {
		$found = Html_Extractor::extract( 'x [gallery columns="2" ids="5, 6"] [[gallery ids="8"]] [caption]<img src="a.jpg">[/caption]' );
		$this->assertSame( array( 0, 5, 6 ), array_column( $found, 'attachment' ) );
	}

	public function test_srcset_addresses_may_contain_commas() {
		$this->assertSame( array( 'https://x.test/w_1,h_2/a.jpg', 'b.jpg', 'c.jpg' ), Html_Extractor::srcset( ' https://x.test/w_1,h_2/a.jpg 1x, b.jpg, c.jpg 2x' ) );
	}

	public function test_css_strings_comments_and_escapes() {
		$css = '/* url(no.jpg) */ a{content:"url(no2.jpg)";background:url( \'a b.jpg\' ),URL(c\\29 .jpg)} b{background:url("d\\"e.jpg")}';
		$this->assertSame( array( 'a b.jpg', 'c).jpg', 'd"e.jpg' ), Css_Extractor::urls( $css ) );
		$long = 'data:image/png;base64,' . str_repeat( 'A', 3000000 );
		$this->assertSame( array( $long, 'z.jpg' ), Css_Extractor::urls( "url(\"$long\") url(z.jpg)" ) );
	}

	public function test_one_file_gets_one_address_however_it_is_written() {
		$resolver = new Url_Resolver();
		$base     = wp_get_upload_dir()['baseurl'];
		$path     = wp_parse_url( $base, PHP_URL_PATH );
		$expected = $resolver->resolve( "$base/2024/01/caf%C3%A9%20one.jpg" );
		$this->assertSame( 'local', $expected['kind'] );
		$this->assertSame( '2024/01/café one.jpg', $expected['upload'] );
		foreach ( array( "$path/2024/01/café one.jpg", "//example.org$path/2024/01/caf%c3%a9%20one.jpg?ver=2#x", "https://www.EXAMPLE.org$path/2024/./01/../01/café one.jpg" ) as $variant ) {
			$this->assertSame( $expected['hash'], $resolver->resolve( $variant )['hash'], $variant );
		}
	}

	public function test_relative_addresses_use_the_page_address() {
		$resolver = new Url_Resolver();
		$this->assertSame( 'http://example.org/news/a.jpg', $resolver->resolve( 'a.jpg', 'http://example.org/news/story' )['url'] );
		$this->assertSame( 'http://example.org/a.jpg', $resolver->resolve( '../../../a.jpg', 'http://example.org/news/story/' )['url'] );
	}

	public function test_unsafe_and_unusual_addresses() {
		$resolver = new Url_Resolver();
		foreach ( array( '', '#x', 'data:image/png;base64,AA', 'blob:http://x', 'javascript:alert(1)', str_repeat( 'a', 9000 ) ) as $ignored ) {
			$this->assertNull( $resolver->resolve( $ignored ) );
		}
		$this->assertSame( 'external', $resolver->resolve( 'https://cdn.example.com/a.jpg' )['kind'] );
		$this->assertSame( 'dynamic', $resolver->resolve( '/image.php?id=4' )['kind'] );
		$this->assertSame( '', $resolver->resolve( '/wp-content/uploads/..%2f..%2fsecret.jpg' )['path'] );
		$this->assertSame( '', $resolver->resolve( '/wp-content/uploads/a%00.jpg' )['path'] );
		$this->assertStringNotContainsString( '..', $resolver->resolve( '/wp-content/uploads/../../../../etc/a.jpg' )['path'] );
	}

	public function test_damaged_characters_are_marked_and_the_rest_is_kept() {
		$this->assertSame( 'café 😀.png', Text::repair_utf8( 'café 😀.png' ) );
		$this->assertSame( "bad\u{FFFD}name é.png", Text::repair_utf8( "bad\xFFname é.png" ) );
		$this->assertSame( "\u{FFFD}\u{FFFD}a", Text::repair_utf8( "\xC0\xAFa" ) );
		$long = str_repeat( 'é', 300000 );
		$this->assertSame( $long . "\u{FFFD}", Text::repair_utf8( $long . "\xE2" ) );
	}

	public function test_wordpress_in_a_subfolder() {
		update_option( 'siteurl', 'http://example.org/' . basename( ABSPATH ) );
		$resolver = new Url_Resolver();
		$this->assertSame( wp_normalize_path( ABSPATH ) . 'a.jpg', $resolver->resolve( '/' . basename( ABSPATH ) . '/a.jpg' )['path'] );
		$this->assertSame( wp_normalize_path( dirname( ABSPATH ) ) . '/photos/a.jpg', $resolver->resolve( '/photos/a.jpg' )['path'] );
	}
}
