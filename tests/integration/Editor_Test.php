<?php
/**
 * Content editing tests.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Tests;

use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;
use ContentOcean\BrokenImageFixer\Repairs\Content_Editor;
use ContentOcean\BrokenImageFixer\Repairs\Html_Tokens;
use ContentOcean\BrokenImageFixer\Repairs\Replacement;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Names describe each test.

/**
 * Exact before and after text for each kind of content.
 */
class Editor_Test extends \WP_UnitTestCase {

	const OLD = 'http://example.org/wp-content/uploads/old';
	const NEW = 'http://example.org/wp-content/uploads/new';

	public function set_up() {
		parent::set_up();
		self::factory()->post->create( array( 'import_id' => 99, 'post_type' => 'attachment', 'post_status' => 'inherit' ) ); // phpcs:ignore WordPress.Arrays
	}

	private function replacement(): Replacement {
		$new        = new Replacement();
		$new->id    = 99;
		$new->sizes = array(
			'full'      => array( 'url' => self::NEW . '.jpg', 'width' => 1000, 'height' => 500 ), // phpcs:ignore WordPress.Arrays
			'medium'    => array( 'url' => self::NEW . '-300x150.jpg', 'width' => 300, 'height' => 150 ), // phpcs:ignore WordPress.Arrays
			'thumbnail' => array( 'url' => self::NEW . '-150x150.jpg', 'width' => 150, 'height' => 150 ), // phpcs:ignore WordPress.Arrays
		);
		return $new;
	}

	/**
	 * Edits every reference to the old image, checks that nothing else moved, and that undoing gives back the original.
	 *
	 * @param string $html    Content.
	 * @param bool   $replace Whether to replace instead of remove.
	 * @param string $needle  Part of the old address.
	 * @param string $message Expected reason.
	 */
	private function edit( string $html, bool $replace, string $needle = '/old', string $message = '' ): string {
		$hits = array();
		foreach ( Html_Extractor::extract( $html ) as $reference ) {
			if ( false !== strpos( $reference['url'], $needle ) || ( '' === $reference['url'] && in_array( $reference['attachment'], array( 12, 13 ), true ) ) ) {
				$hits[] = $reference + array( 'image' => 1 );
			}
		}
		$this->assertNotEmpty( $hits );
		$edits = ( new Content_Editor( $html, $replace ? $this->replacement() : null ) )->plan( $hits );
		$this->assertSame( $message, implode( ',', array_filter( array_unique( array_column( $edits, 'message' ) ) ) ) );
		$out  = Content_Editor::apply( $html, $edits );
		$back = array();
		$move = 0;
		foreach ( $edits as $edit ) {
			$back[] = array( 'start' => $edit['start'] + $move, 'old' => $edit['new'], 'new' => $edit['old'] ); // phpcs:ignore WordPress.Arrays
			$move  += strlen( $edit['new'] ) - strlen( $edit['old'] );
		}
		$this->assertSame( $html, Content_Editor::apply( $out, $back ) );
		return $out;
	}

	public function test_positions_match_the_scanner() {
		$html = "<p title='a>b'>é</p><!-- <img src=x> --><script>'<img>'</script><img src=1><br/><IMG SRC=\"2\" />";
		$tags = array_values( array_filter( Html_Tokens::tags( $html ), static function ( $tag ) { return 'IMG' === $tag['name']; } ) ); // phpcs:ignore
		$this->assertSame( '<img src=1>', substr( $html, $tags[0]['start'], $tags[0]['end'] - $tags[0]['start'] ) );
		$this->assertSame( '<IMG SRC="2" />', substr( $html, $tags[1]['start'], $tags[1]['end'] - $tags[1]['start'] ) );
		$this->assertSame( array_column( $tags, 'n' ), array_column( array_column( Html_Extractor::extract( $html ), 'location' ), 'n' ) );
	}

	public function test_replace_keeps_everything_but_the_image() {
		$old = self::OLD;
		$new = self::NEW;
		$out = $this->edit( "<P>Text &amp; caf\u{e9}<a  href='$old.jpg' class=\"z\"><img  title=\"T\" class=\"alignleft size-medium wp-image-12 x\" src=\"$old-300x200.jpg\" alt=\"A &quot;b&quot;\" width=\"300\" height=\"200\" srcset=\"$old-300x200.jpg 300w, $old.jpg 900w\" sizes=\"100vw\"></a> end<img src=\"/other.jpg\">", true );
		$this->assertStringContainsString( "<P>Text &amp; caf\u{e9}<a  href=\"$new.jpg\" class=\"z\"><img  title=\"T\" class=\"alignleft size-medium wp-image-99 x\" src=\"$new-300x150.jpg\" alt=\"A &quot;b&quot;\" width=\"300\" height=\"150\"", $out );
		$this->assertStringEndsWith( '</a> end<img src="/other.jpg">', $out );
		$this->assertStringNotContainsString( 'srcset', $out );
		$this->assertStringNotContainsString( 'sizes', $out );
	}

	public function test_replace_leaves_unrelated_links_and_lazy_placeholders() {
		$out = $this->edit( '<a href="https://shop.test/"><img src="/loading.gif" data-src="' . self::OLD . '.jpg" data-srcset="' . self::OLD . '.jpg 1x"></a>', true );
		$this->assertStringContainsString( '<a href="https://shop.test/"><img src="/loading.gif" data-src="' . self::NEW . '.jpg"', $out );
		$this->assertStringNotContainsString( 'data-srcset', $out );
	}

	public function test_only_a_broken_size_is_dropped_from_a_responsive_list() {
		$html = '<img src="/uploads/main.jpg" srcset="' . self::OLD . '-300x200.jpg 300w, /uploads/main.jpg 900w" sizes="100vw">';
		foreach ( array( true, false ) as $replace ) {
			$this->assertSame( '<img src="/uploads/main.jpg" srcset="/uploads/main.jpg 900w" sizes="100vw">', $this->edit( $html, $replace ) );
		}
	}

	public function test_picture_sources_do_not_keep_the_old_image() {
		$old = self::OLD;
		$out = $this->edit( "<picture><source srcset=\"$old.webp\" type=\"image/webp\"><img src=\"$old.jpg\"></picture>", true );
		$this->assertSame( '<picture><img src="' . self::NEW . '.jpg"></picture>', $out );
		$this->assertSame( 'a  b', $this->edit( "a <picture>\n<source srcset=\"$old.webp\"><img src=\"$old.jpg\"></picture> b", false ) );
	}

	public function test_image_block_and_its_settings_change_together() {
		$old  = self::OLD;
		$new  = self::NEW;
		$html = "<!-- wp:paragraph -->\n<p>12</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:image {\"id\":12,\"width\":300,\"height\":200,\"sizeSlug\":\"medium\",\"style\":{},\"x\":\"a\\u002d\\u002d\"} -->\n<figure class=\"wp-block-image size-medium\"><img src=\"$old-300x200.jpg\" alt=\"\" class=\"wp-image-12\" width=\"300\" height=\"200\"/><figcaption>Cap</figcaption></figure>\n<!-- /wp:image -->";
		$out  = $this->edit( $html, true );
		$this->assertStringContainsString( '<!-- wp:image {"id":99,"width":300,"height":150,"sizeSlug":"medium","style":{},"x":"a\u002d\u002d"} -->', $out );
		$this->assertStringContainsString( "<img src=\"$new-300x150.jpg\" alt=\"\" class=\"wp-image-99\" width=\"300\" height=\"150\"/><figcaption>Cap</figcaption>", $out );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>12</p>\n<!-- /wp:paragraph -->\n\n", $this->edit( $html, false ) );

		$out = $this->edit( "<!-- wp:image {\"id\":12,\"width\":\"300px\",\"height\":\"200px\"} -->\n<figure class=\"wp-block-image is-resized\"><img src=\"$old.jpg\" alt=\"\" class=\"wp-image-12\" style=\"width:300px;height:200px\"/></figure>\n<!-- /wp:image -->", true );
		$this->assertStringContainsString( '"height":"150px"', $out );
		$this->assertStringContainsString( 'style="width:300px;height:150px"', $out );
	}

	public function test_cover_media_text_and_gallery_blocks() {
		$old   = self::OLD;
		$new   = self::NEW;
		$cover = "<!-- wp:cover {\"url\":\"$old.jpg\",\"id\":12,\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><img class=\"wp-block-cover__image-background wp-image-12\" alt=\"\" src=\"$old.jpg\" data-object-fit=\"cover\"/><span aria-hidden=\"true\" class=\"wp-block-cover__background has-background-dim\"></span><div class=\"wp-block-cover__inner-container\"><!-- wp:paragraph -->\n<p>Hi</p>\n<!-- /wp:paragraph --></div></div>\n<!-- /wp:cover -->";
		$out   = $this->edit( $cover, true );
		$this->assertStringContainsString( "{\"url\":\"$new.jpg\",\"id\":99,\"dimRatio\":50}", $out );
		$this->assertStringContainsString( "wp-image-99\" alt=\"\" src=\"$new.jpg\"", $out );
		$out = $this->edit( $cover, false );
		$this->assertStringContainsString( '<!-- wp:cover {"dimRatio":50} -->' . "\n" . '<div class="wp-block-cover"><span', $out );
		$this->assertStringContainsString( '<p>Hi</p>', $out );

		$media = "<!-- wp:media-text {\"mediaId\":12,\"mediaLink\":\"http://example.org/?attachment_id=12\",\"mediaType\":\"image\"} -->\n<div class=\"wp-block-media-text\"><figure class=\"wp-block-media-text__media\"><img src=\"$old.jpg\" alt=\"\" class=\"wp-image-12 size-full\"/></figure><div class=\"wp-block-media-text__content\">x</div></div>\n<!-- /wp:media-text -->";
		$this->assertStringContainsString( '"mediaId":99', $this->edit( $media, true ) );
		$this->assertStringContainsString( '<!-- wp:media-text {"mediaType":"image"} -->' . "\n" . '<div class="wp-block-media-text"><figure class="wp-block-media-text__media"></figure>', $this->edit( $media, false ) );

		$image = static function ( $id, $url ) {
			return "<!-- wp:image {\"id\":$id} -->\n<figure class=\"wp-block-image\"><img src=\"$url\" alt=\"\" class=\"wp-image-$id\"/></figure>\n<!-- /wp:image -->";
		};
		$open  = "<!-- wp:gallery {\"linkTo\":\"none\"} -->\n<figure class=\"wp-block-gallery\">";
		$close = "</figure>\n<!-- /wp:gallery -->";
		$this->assertSame( $open . $image( 5, '/keep.jpg' ) . "\n\n" . $close, $this->edit( $open . $image( 5, '/keep.jpg' ) . "\n\n" . $image( 12, "$old.jpg" ) . $close, false ) );
		$this->assertSame( 'a  b', $this->edit( 'a ' . $open . $image( 12, "$old.jpg" ) . $image( 12, "$old-1.jpg" ) . $close . ' b', false ) );

		$item = static function ( $id, $url ) {
			return "<li class=\"blocks-gallery-item\"><figure><img src=\"$url\" alt=\"\" data-id=\"$id\" data-full-url=\"$url\" class=\"wp-image-$id\"/></figure></li>";
		};
		$list = "<!-- wp:gallery {\"ids\":[5,12,13]} -->\n<figure class=\"wp-block-gallery\"><ul>" . $item( 5, '/keep.jpg' ) . $item( 12, "$old.jpg" ) . $item( 13, "$old-2.jpg" ) . "</ul></figure>\n<!-- /wp:gallery -->";
		$this->assertSame( "<!-- wp:gallery {\"ids\":[5]} -->\n<figure class=\"wp-block-gallery\"><ul>" . $item( 5, '/keep.jpg' ) . "</ul></figure>\n<!-- /wp:gallery -->", $this->edit( $list, false ) );
		$out = $this->edit( $list, true );
		$this->assertStringContainsString( '{"ids":[5,99,99]}', $out );
		$this->assertStringContainsString( "data-id=\"99\" data-full-url=\"$new.jpg\"", $out );
	}

	public function test_remove_takes_only_wrappers_made_for_the_image() {
		$old = '<img src="' . self::OLD . '.jpg">';
		foreach (
			array(
				"<p>One</p><p><a href=\"x\">$old</a></p><p>Two</p>" => '<p>One</p><p>Two</p>',
				"<p>Words $old here</p>"             => '<p>Words  here</p>',
				"<p><a href=\"x\">Read $old</a></p>" => '<p><a href="x">Read </a></p>',
				"<figure>$old<figcaption>C</figcaption></figure>z" => 'z',
				"<div class=\"box\">$old</div>"      => '<div class="box"></div>',
				"a[caption id=\"attachment_12\" align=\"alignleft\" width=\"300\"]$old My caption[/caption]b" => 'ab',
				"<!-- wp:paragraph -->\n<p>$old</p>\n<!-- /wp:paragraph -->" => "<!-- wp:paragraph -->\n<p></p>\n<!-- /wp:paragraph -->",
				'<video poster="' . self::OLD . '.jpg" src="v.mp4"></video>' => '<video  src="v.mp4"></video>',
			) as $before => $after
		) {
			$this->assertSame( $after, $this->edit( $before, false ) );
		}
	}

	public function test_captions_follow_the_new_image() {
		$out = $this->edit( '[caption id="attachment_12" align="alignleft" width="300"]<img class="wp-image-12" src="' . self::OLD . '-300x200.jpg" width="300" height="200"> Words[/caption]', true );
		$this->assertStringStartsWith( '[caption id="attachment_99" align="alignleft" width="300"]<img class="wp-image-99"', $out );
	}

	public function test_backgrounds() {
		$html = '<div style="color:red;background:#fff url(&quot;' . self::OLD . '.jpg&quot;) no-repeat, url(/b.png)">x</div>';
		$this->assertStringContainsString( 'url(/b.png)', $this->edit( $html, true ) );
		$tags = new \WP_HTML_Tag_Processor( $this->edit( $html, true ) );
		$tags->next_tag();
		$this->assertSame( 'color:red;background:#fff url("' . self::NEW . '.jpg") no-repeat, url(/b.png)', $tags->get_attribute( 'style' ) );
		$tags = new \WP_HTML_Tag_Processor( $this->edit( $html, false ) );
		$tags->next_tag();
		$this->assertSame( 'color:red;background:#fff none no-repeat, url(/b.png)', $tags->get_attribute( 'style' ) );
	}

	public function test_gallery_shortcodes() {
		$this->assertSame( 'a [gallery columns="2" ids="5,99" link="file"] b [[gallery ids="12"]]', $this->edit( 'a [gallery columns="2" ids="5, 12,13" link="file"] b [[gallery ids="12"]]', true ) );
		$this->assertSame( '[gallery ids="5"]', $this->edit( '[gallery ids="12,5,13"]', false ) );
		// An empty list would show every image attached to the post.
		$this->assertSame( 'a  b', $this->edit( 'a [gallery ids="12"] b', false ) );
		$this->assertSame( '', $this->edit( "<!-- wp:shortcode -->\n[gallery ids=\"12\"]\n<!-- /wp:shortcode -->", false ) );
	}

	public function test_unknown_blocks_are_left_for_manual_repair() {
		$old  = self::OLD;
		$html = "<!-- wp:acme/card {\"media\":{\"url\":\"$old.jpg\"}} -->\n<div><img src=\"$old.jpg\"/></div>\n<!-- /wp:acme/card -->";
		$this->assertSame( $html, $this->edit( $html, true, '/old', 'manual_block' ) );
		$this->assertSame( $html, $this->edit( $html, false, '/old', 'manual_block' ) );
		$plain = "<!-- wp:acme/card {\"color\":\"red\"} -->\n<div><img src=\"$old.jpg\"/></div>\n<!-- /wp:acme/card -->";
		$this->assertStringContainsString( self::NEW . '.jpg', $this->edit( $plain, true ) );
		$this->assertSame( $plain, $this->edit( $plain, false, '/old', 'manual_block' ) );
	}

	public function test_settings_change_only_when_certain() {
		$this->assertSame( '{"a":{"id":1},"id":2}', Content_Editor::change_json( '{"a":{"id":1},"id":1}', 'id', 2 ) );
		$this->assertSame( '{"a":"\"id\":1"}', Content_Editor::change_json( '{"a":"\"id\":1","id":1}', 'id', null ) );
		$this->assertSame( '', Content_Editor::change_json( '{"id":1}', 'id', null ) );
		$this->assertNull( Content_Editor::change_json( '{"id":{"deep":1}}', 'id', 2 ) );
	}
}
