<?php
/**
 * Targeted content edits.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Extractors\Css_Extractor;
use ContentOcean\BrokenImageFixer\Extractors\Html_Extractor;

defined( 'ABSPATH' ) || exit;

/**
 * Works out the smallest safe change for each broken image in a piece of content.
 *
 * Never rewrites the whole content. Anything it does not understand is reported for manual repair.
 */
final class Content_Editor {

	/**
	 * Blocks an image may be removed from without breaking the editor.
	 */
	const REMOVABLE = array( '', 'core/image', 'core/gallery', 'core/cover', 'core/media-text', 'core/video', 'core/html', 'core/freeform', 'core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/table', 'core/quote', 'core/shortcode', 'core/details', 'core/verse' );

	/**
	 * Blocks whose own settings are updated together with the image.
	 */
	const KNOWN = array( 'core/image', 'core/gallery', 'core/cover', 'core/media-text' );

	/**
	 * Content being changed.
	 *
	 * @var string
	 */
	private $html;

	/**
	 * Replacement, or null when images are being removed.
	 *
	 * @var Replacement|null
	 */
	private $new;

	/**
	 * Tags with positions.
	 *
	 * @var array[]
	 */
	private $tags;

	/**
	 * Blocks with positions.
	 *
	 * @var array[]
	 */
	private $blocks;

	/**
	 * Position in $tags of each opening tag.
	 *
	 * @var array<int, int>
	 */
	private $openers = array();

	/**
	 * Changes found so far. Each is a list of small text swaps that belong together.
	 *
	 * @var array[]
	 */
	private $edits = array();

	/**
	 * Setting changes by block, applied once all images are known.
	 *
	 * @var array<int, array[]>
	 */
	private $settings = array();

	/**
	 * Prepares an editor.
	 *
	 * @param string           $html    Content.
	 * @param Replacement|null $replace New image, or null to remove images.
	 */
	public function __construct( string $html, $replace ) {
		$this->html   = $html;
		$this->new    = $replace;
		$this->tags   = Html_Tokens::tags( $html );
		$this->blocks = Html_Tokens::blocks( $html );
		foreach ( $this->tags as $index => $tag ) {
			if ( ! $tag['closer'] ) {
				$this->openers[ $tag['n'] ] = $index;
			}
		}
	}

	/**
	 * Plans changes.
	 *
	 * @param array[] $hits References to change, from Html_Extractor, each with an "image" ID added.
	 * @return array<int, array{start: int, old: string, new: string, images: int[], message: string}>
	 *         A message means nothing can be changed safely.
	 */
	public function plan( array $hits ): array {
		$by_tag     = array();
		$shortcodes = array();
		foreach ( $hits as $hit ) {
			if ( isset( $hit['location']['shortcode'] ) ) {
				$shortcodes[ $hit['location']['n'] ][] = $hit;
			} else {
				$by_tag[ $hit['location']['n'] ][] = $hit;
			}
		}
		foreach ( $by_tag as $n => $list ) {
			$images = array_values( array_unique( array_column( $list, 'image' ) ) );
			if ( ! isset( $this->openers[ $n ] ) ) {
				continue;
			}
			$swaps = $this->tag_swaps( $this->openers[ $n ], $list );
			if ( is_string( $swaps ) ) {
				$tag           = $this->tags[ $this->openers[ $n ] ];
				$this->edits[] = array(
					'swaps'   => array( array( $tag['start'], $tag['end'], $this->text( $tag['start'], $tag['end'] ) ) ),
					'images'  => $images,
					'block'   => -1,
					'message' => $swaps,
				);
			} else {
				$this->edits[] = $swaps + array(
					'images'  => $images,
					'message' => '',
				);
			}
		}
		foreach ( $shortcodes as $n => $list ) {
			$this->plan_shortcode( $n, $list );
		}
		$this->remove_empty_galleries();
		$this->apply_settings();
		return $this->merge();
	}

	/**
	 * Applies planned changes to content.
	 *
	 * @param string  $html  Content.
	 * @param array[] $edits Changes with start, old and new.
	 * @return string|null Null when the content no longer matches.
	 */
	public static function apply( string $html, array $edits ) {
		usort(
			$edits,
			static function ( $a, $b ) {
				return $b['start'] <=> $a['start'];
			}
		);
		foreach ( $edits as $edit ) {
			if ( substr( $html, $edit['start'], strlen( $edit['old'] ) ) !== $edit['old'] ) {
				return null;
			}
			$html = substr_replace( $html, $edit['new'], $edit['start'], strlen( $edit['old'] ) );
		}
		return $html;
	}

	/**
	 * Works out the changes for one tag.
	 *
	 * @param int     $index Position in $tags.
	 * @param array[] $hits  References in this tag.
	 * @return array|string Swaps and block, or a reason code when it must be done by hand.
	 */
	private function tag_swaps( int $index, array $hits ) {
		$tag   = $this->tags[ $index ];
		$block = $this->block_at( $tag['start'] );
		$name  = $block < 0 ? '' : $this->blocks[ $block ]['name'];
		$main  = array();
		$sets  = array();
		$style = array();
		foreach ( $hits as $hit ) {
			$attribute = $hit['location']['attr'];
			if ( 'style' === $attribute ) {
				$style[ $hit['location']['i'] ] = $hit['url'];
			} elseif ( in_array( $attribute, Html_Extractor::SRCSET_ATTRIBUTES, true ) ) {
				$sets[ $attribute ][ $hit['location']['i'] ] = true;
			} else {
				$main[ $attribute ] = $hit['url'];
			}
		}
		$reader = new \WP_HTML_Tag_Processor( $this->text( $tag['start'], $tag['end'] ) );
		$reader->next_tag();
		$known  = in_array( $name, self::KNOWN, true );
		$old_id = $this->old_id( $reader );
		$urls   = $main ? $main : $style;
		if ( ( $main || $style ) && 'VIDEO' !== $tag['name'] && ! $known && $this->block_mentions( $block, $urls, $old_id ) ) {
			return 'manual_block';
		}

		if ( $style ) {
			$is_cover = 'core/cover' === $name && preg_match( '/(?:^|\s)wp-block-cover__image-background(?:\s|$)/', (string) $reader->get_attribute( 'class' ) );
			if ( ! $this->new && $known && ! $is_cover ) {
				return 'manual_block';
			}
			if ( ! $this->new && $is_cover ) {
				$this->set_block( $block, $urls, $old_id );
				return array(
					'swaps' => array( $this->remove_range( $index, $this->closer( $index ) ) ),
					'block' => $block,
				);
			}
			$url     = $this->new ? $this->new->pick( '', 0 )['url'] : null;
			$changes = array_fill_keys( array_keys( $style ), $url );
			$reader->set_attribute( 'style', Css_Extractor::replace( (string) $reader->get_attribute( 'style' ), $changes ) );
			if ( $this->new && $known ) {
				$this->set_class( $reader );
				$this->set_block( $block, $urls, $old_id );
			}
		}

		if ( ! $main ) {
			$this->drop_candidates( $reader, $sets );
			if ( 'SOURCE' === $tag['name'] && $sets && ! $reader->get_attribute( 'srcset' ) && ! $reader->get_attribute( 'data-srcset' ) ) {
				return array(
					'swaps' => array( array( $tag['start'], $tag['end'], '' ) ),
					'block' => -1,
				);
			}
			return $this->tag_edit( $tag, $reader, $style && $known ? $block : -1 );
		}
		if ( 'VIDEO' === $tag['name'] ) {
			if ( $this->new ) {
				$reader->set_attribute( 'poster', $this->new->pick( '', 0 )['url'] );
			} else {
				$reader->remove_attribute( 'poster' );
			}
			return $this->tag_edit( $tag, $reader, -1 );
		}
		return $this->new ? $this->replace_image( $index, $reader, $main, $old_id, $block ) : $this->remove_image( $index, $main, $old_id, $block );
	}

	/**
	 * Replaces an image tag, and what WordPress stores beside it.
	 *
	 * @param int                    $index  Position in $tags.
	 * @param \WP_HTML_Tag_Processor $reader Reader at the tag.
	 * @param array<string, string>  $main   Broken addresses by attribute.
	 * @param int                    $old_id Attachment ID used before, or 0.
	 * @param int                    $block  Block position, or -1.
	 */
	private function replace_image( int $index, \WP_HTML_Tag_Processor $reader, array $main, int $old_id, int $block ): array {
		$tag   = $this->tags[ $index ];
		$stems = array_unique( array_map( array( self::class, 'stem' ), $main ) );
		$old   = reset( $main );
		$width = (int) $reader->get_attribute( 'width' );
		$name  = '';
		if ( preg_match( '/(?:^|[\s"])size-([\w-]+)/', $this->text( $block < 0 ? $tag['start'] : $this->blocks[ $block ]['start'], $tag['end'] ), $match ) ) {
			$name = $match[1];
		}
		if ( ! $width && preg_match( '/-(\d+)x\d+\.\w+(?:[?#]|$)/', $old, $match ) ) {
			$width = (int) $match[1];
		}
		$file = $this->new->pick( $name, $width );

		foreach ( Html_Extractor::ADDRESS_ATTRIBUTES as $attribute ) {
			$value = $reader->get_attribute( $attribute );
			// A lazy-loading script may keep a small working image in "src". That one stays.
			if ( isset( $main[ $attribute ] ) || ( is_string( $value ) && in_array( self::stem( $value ), $stems, true ) ) ) {
				$reader->set_attribute( $attribute, $file['url'] );
			}
		}
		// WordPress adds a fresh srcset for Media Library images when the page is shown.
		foreach ( array_merge( Html_Extractor::SRCSET_ATTRIBUTES, array( 'sizes', 'data-sizes' ) ) as $attribute ) {
			if ( null !== $reader->get_attribute( $attribute ) ) {
				$reader->remove_attribute( $attribute );
			}
		}
		$this->set_class( $reader );
		foreach (
			array(
				'data-id'       => (string) $this->new->id,
				'data-full-url' => $this->new->sizes['full']['url'],
				'data-link'     => (string) get_attachment_link( $this->new->id ),
			) as $attribute => $value
		) {
			if ( null !== $reader->get_attribute( $attribute ) ) {
				$reader->set_attribute( $attribute, $value );
			}
		}
		$height = $this->set_height( $reader, $file );

		$swaps = array( array( $tag['start'], $tag['end'], $reader->get_updated_html() ) );
		$link  = $this->tags[ $index - 1 ] ?? null;
		if ( $link && 'A' === $link['name'] && ! $link['closer'] && '' === trim( $this->text( $link['end'], $tag['start'] ) ) ) {
			$anchor = new \WP_HTML_Tag_Processor( $this->text( $link['start'], $link['end'] ) );
			$anchor->next_tag();
			$target = $anchor->get_attribute( 'href' );
			if ( is_string( $target ) && in_array( self::stem( $target ), $stems, true ) ) {
				$anchor->set_attribute( 'href', $this->new->sizes['full']['url'] );
				$swaps[] = array( $link['start'], $link['end'], $anchor->get_updated_html() );
			}
		}
		$picture = $this->parent( $index, 'PICTURE' );
		if ( null !== $picture ) {
			// Other formats of the old picture would be shown in place of the new one.
			foreach ( $this->tags as $other ) {
				if ( 'SOURCE' === $other['name'] && $other['start'] > $this->tags[ $picture[0] ]['start'] && $other['start'] < $this->tags[ $picture[1] ]['start'] ) {
					$swaps[] = array( $other['start'], $other['end'], '' );
				}
			}
		}
		$caption = $this->caption_at( $tag['start'] );
		if ( $caption && $old_id ) {
			$changed = preg_replace( '/^(\[(?:wp_)?caption\b[^\]]*\battachment_)' . $old_id . '\b/', '${1}' . $this->new->id, $caption['open'] );
			if ( is_string( $changed ) && $changed !== $caption['open'] ) {
				$swaps[] = array( $caption['start'], $caption['start'] + strlen( $caption['open'] ), $changed );
			}
		}
		$has_settings = $block >= 0 && in_array( $this->blocks[ $block ]['name'], self::KNOWN, true );
		if ( $has_settings ) {
			$this->set_block( $block, $main, $old_id, $height );
		}
		return array(
			'swaps' => $swaps,
			'block' => $has_settings ? $block : -1,
		);
	}

	/**
	 * Removes an image and the wrappers that only existed for it.
	 *
	 * @param int                   $index  Position in $tags.
	 * @param array<string, string> $main   Broken addresses by attribute.
	 * @param int                   $old_id Attachment ID used before, or 0.
	 * @param int                   $block  Block position, or -1.
	 * @return array|string
	 */
	private function remove_image( int $index, array $main, int $old_id, int $block ) {
		$name = $block < 0 ? '' : $this->blocks[ $block ]['name'];
		if ( ! in_array( $name, self::REMOVABLE, true ) ) {
			return 'manual_block';
		}
		if ( 'core/image' === $name ) {
			return array(
				'swaps' => array( array( $this->blocks[ $block ]['start'], $this->blocks[ $block ]['end'], '' ) ),
				'block' => -1,
				'whole' => $block,
			);
		}
		if ( 'core/gallery' === $name ) {
			$item = $this->parent( $index, 'LI' );
			$item = $item ? $item : $this->parent( $index, 'FIGURE' );
			if ( ! $item || ! $old_id || $this->tags[ $item[0] ]['start'] < $this->blocks[ $block ]['open_end'] ) {
				return 'manual_block';
			}
			$this->set_block( $block, $main, $old_id );
			return array(
				'swaps' => array( $this->remove_range( $item[0], $item[1] ) ),
				'block' => $block,
			);
		}

		$first = $index;
		$last  = $index;
		$grow  = array( 'A', 'PICTURE', 'NOSCRIPT' );
		if ( in_array( $name, array( '', 'core/html', 'core/freeform' ), true ) ) {
			array_push( $grow, 'FIGURE', 'P' );
		}
		while ( true ) {
			$before = $first - 1;
			$after  = $last + 1;
			// Skip a caption that belongs to the figure, and other versions of the same picture.
			while ( isset( $this->tags[ $before ] ) && 'SOURCE' === $this->tags[ $before ]['name'] && $this->is_blank( $before, $first ) ) {
				$first = $before--;
			}
			if ( isset( $this->tags[ $after ] ) && 'FIGCAPTION' === $this->tags[ $after ]['name'] && ! $this->tags[ $after ]['closer'] && in_array( 'FIGURE', $grow, true ) && $this->is_blank( $last, $after ) && 'FIGURE' === ( $this->tags[ $before ]['name'] ?? '' ) ) {
				$end = $this->closer( $after );
				if ( $end > $after ) {
					$last  = $end;
					$after = $end + 1;
				}
			}
			$open  = $this->tags[ $before ] ?? null;
			$close = $this->tags[ $after ] ?? null;
			if ( ! $open || ! $close || $open['closer'] || ! $close['closer'] || $open['name'] !== $close['name'] || ! in_array( $open['name'], $grow, true ) || ! $this->is_blank( $before, $first ) || ! $this->is_blank( $last, $after ) ) {
				break;
			}
			$first = $before;
			$last  = $after;
		}
		$range   = $this->remove_range( $first, $last );
		$caption = $this->caption_at( $this->tags[ $index ]['start'] );
		if ( $caption && 1 === preg_match_all( '/<img\b/i', $this->text( $caption['start'], $caption['end'] ) ) ) {
			$range = array( $caption['start'], $caption['end'], '' );
		}
		$has_settings = in_array( $name, array( 'core/cover', 'core/media-text' ), true );
		if ( $has_settings ) {
			$this->set_block( $block, $main, $old_id );
		}
		return array(
			'swaps' => array( $range ),
			'block' => $has_settings ? $block : -1,
		);
	}

	/**
	 * Changes IDs in a gallery shortcode.
	 *
	 * @param int     $n    Which gallery shortcode.
	 * @param array[] $hits References in it.
	 */
	private function plan_shortcode( int $n, array $hits ): void {
		preg_match_all( '/' . get_shortcode_regex( array( 'gallery' ) ) . '/s', $this->html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( ! isset( $matches[ $n ] ) || ! preg_match( '/\b(?:ids|include)\s*=\s*(["\']?)([\d,\s]+)\1/', $matches[ $n ][3][0], $list, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		$old = array_column( $hits, 'attachment' );
		$ids = array();
		foreach ( wp_parse_id_list( $list[2][0] ) as $id ) {
			if ( ! in_array( $id, $old, true ) ) {
				$ids[] = $id;
			} elseif ( $this->new ) {
				$ids[] = $this->new->id;
			}
		}
		$start = $matches[ $n ][0][1];
		$end   = $start + strlen( $matches[ $n ][0][0] );
		$text  = '';
		if ( $ids ) {
			$text = substr_replace( $matches[ $n ][0][0], implode( ',', array_unique( $ids ) ), $matches[ $n ][3][1] + $list[2][1] - $start, strlen( $list[2][0] ) );
		}
		// Without any IDs WordPress would show every image attached to the post, so an empty gallery is removed.
		$block = $this->block_at( $start );
		if ( '' === $text && $block >= 0 && 'core/shortcode' === $this->blocks[ $block ]['name'] && trim( $this->text( $this->blocks[ $block ]['open_end'], $this->blocks[ $block ]['close_start'] ) ) === $matches[ $n ][0][0] ) {
			$start = $this->blocks[ $block ]['start'];
			$end   = $this->blocks[ $block ]['end'];
		}
		$this->edits[] = array(
			'swaps'   => array( array( $start, $end, $text ) ),
			'images'  => array_values( array_unique( array_column( $hits, 'image' ) ) ),
			'block'   => -1,
			'message' => '',
		);
	}

	/**
	 * Removes a gallery when all its images are being removed.
	 */
	private function remove_empty_galleries(): void {
		$removed = array_column( $this->edits, 'whole' );
		foreach ( $this->blocks as $index => $block ) {
			if ( $this->new || 'core/gallery' !== $block['name'] ) {
				continue;
			}
			$inside = array();
			foreach ( $this->blocks as $child => $other ) {
				if ( $other['parent'] === $index ) {
					$inside[] = $child;
				}
			}
			$images = array();
			if ( $inside && ! array_diff( $inside, $removed ) ) {
				foreach ( $this->edits as $edit ) {
					if ( in_array( $edit['whole'] ?? -1, $inside, true ) ) {
						$images = array_merge( $images, $edit['images'] );
					}
				}
			} elseif ( ! $inside && isset( $this->settings[ $index ] ) ) {
				// Older galleries keep all images in one block.
				$left = preg_match_all( '/<img\b/i', $this->text( $block['open_end'], $block['close_start'] ) );
				$mine = array();
				foreach ( $this->edits as $edit ) {
					if ( $edit['block'] === $index && '' === $edit['message'] ) {
						$mine[] = $edit;
						$images = array_merge( $images, $edit['images'] );
					}
				}
				if ( count( $mine ) < $left ) {
					continue;
				}
				unset( $this->settings[ $index ] );
			}
			if ( $images ) {
				$this->edits[] = array(
					'swaps'   => array( array( $block['start'], $block['end'], '' ) ),
					'images'  => array_values( array_unique( $images ) ),
					'block'   => -1,
					'message' => '',
				);
			}
		}
	}

	/**
	 * Remembers the settings to change in a block.
	 *
	 * @param int                   $block  Block position.
	 * @param array<string, string> $urls   Old addresses.
	 * @param int                   $old_id Attachment ID used before, or 0.
	 * @param array                 $height Old and new height, when the shape changed.
	 */
	private function set_block( int $block, array $urls, int $old_id, array $height = array() ): void {
		$this->settings[ $block ][] = array(
			'urls'   => $urls,
			'old_id' => $old_id,
			'height' => $height,
		);
	}

	/**
	 * Writes changed block settings back into the block comment.
	 */
	private function apply_settings(): void {
		foreach ( $this->settings as $index => $changes ) {
			$block = $this->blocks[ $index ];
			$json  = $block['json'];
			foreach ( $changes as $change ) {
				foreach ( $this->setting_changes( $block['name'], $json, $change ) as $key => $value ) {
					$json = null === $json ? null : self::change_json( $json, $key, $value );
				}
			}
			foreach ( $this->edits as &$edit ) {
				if ( $edit['block'] !== $index || '' !== $edit['message'] ) {
					continue;
				}
				if ( null === $json ) {
					$edit['message'] = 'manual_block';
				} elseif ( $json !== $block['json'] ) {
					$comment         = $this->text( $block['start'], $block['open_end'] );
					$edit['swaps'][] = array( $block['start'], $block['open_end'], '' === $json ? str_replace( $block['json'] . ' ', '', $comment ) : str_replace( $block['json'], $json, $comment ) );
				}
			}
			unset( $edit );
		}
	}

	/**
	 * Lists new values for a block's settings.
	 *
	 * @param string $name   Block name.
	 * @param string $json   Current settings.
	 * @param array  $change From set_block().
	 * @return array<string, mixed> Null removes a setting.
	 */
	private function setting_changes( string $name, $json, array $change ): array {
		$now = (array) json_decode( (string) $json, true );
		$out = array();
		$id  = $this->new ? $this->new->id : null;
		if ( 'core/image' === $name ) {
			$out['id'] = $id;
			if ( $change['height'] && isset( $now['height'] ) ) {
				if ( (string) $now['height'] === (string) $change['height'][0] ) {
					$out['height'] = $change['height'][1];
				} elseif ( $now['height'] === $change['height'][0] . 'px' ) {
					$out['height'] = $change['height'][1] . 'px';
				}
			}
		} elseif ( 'core/cover' === $name ) {
			$out['id']  = $id;
			$out['url'] = $this->new ? $this->new->pick( (string) ( $now['sizeSlug'] ?? '' ), 0 )['url'] : null;
		} elseif ( 'core/media-text' === $name ) {
			$out['mediaId']   = $id;
			$out['mediaLink'] = $this->new ? (string) get_attachment_link( $this->new->id ) : null;
		} elseif ( isset( $now['ids'] ) && is_array( $now['ids'] ) ) {
			$ids = array();
			foreach ( $now['ids'] as $item ) {
				if ( (int) $item !== $change['old_id'] ) {
					$ids[] = $item;
				} elseif ( $this->new ) {
					$ids[] = $this->new->id;
				}
			}
			$out['ids'] = $ids;
		}
		return array_intersect_key( $out, $now );
	}

	/**
	 * Changes one setting in a block comment, leaving every other character alone.
	 *
	 * @param string $json  Settings text.
	 * @param string $key   Setting name.
	 * @param mixed  $value New value, or null to remove it.
	 * @return string|null Null when it cannot be done with certainty.
	 */
	public static function change_json( string $json, string $key, $value ) {
		$now = json_decode( $json, true );
		if ( ! is_array( $now ) || ! array_key_exists( $key, $now ) ) {
			return null;
		}
		$want = $now;
		if ( null === $value ) {
			unset( $want[ $key ] );
		} else {
			$want[ $key ] = $value;
		}
		if ( ! $want ) {
			return '';
		}
		$pair = '"' . preg_quote( $key, '/' ) . '"\s*:\s*(?:"(?:[^"\\\\]|\\\\.)*"|\[[^\[\]]*\]|-?[\d.]+|true|false|null)';
		$new  = null === $value ? '' : '"' . $key . '":' . substr( serialize_block_attributes( array( $value ) ), 1, -1 );
		preg_match_all( null === $value ? '/,\s*' . $pair . '|' . $pair . '\s*,?/' : '/' . $pair . '/', $json, $matches, PREG_OFFSET_CAPTURE );
		foreach ( $matches[0] as $match ) {
			$try = substr_replace( $json, $new, $match[1], strlen( $match[0] ) );
			// Reading it back proves that this setting changed and no other.
			if ( json_decode( $try, true ) === $want ) {
				return $try;
			}
		}
		return null;
	}

	/**
	 * Joins changes that touch the same text.
	 */
	private function merge(): array {
		$out = array();
		foreach ( $this->edits as $edit ) {
			$edit['start'] = min( array_column( $edit['swaps'], 0 ) );
			$edit['end']   = max( array_column( $edit['swaps'], 1 ) );
			$out[]         = $edit;
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $a['start'] <=> $b['start'];
			}
		);
		$merged = array();
		foreach ( $out as $edit ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $edit['start'] < $merged[ $last ]['end'] ) {
				$merged[ $last ]['swaps']   = array_merge( $merged[ $last ]['swaps'], $edit['swaps'] );
				$merged[ $last ]['images']  = array_values( array_unique( array_merge( $merged[ $last ]['images'], $edit['images'] ) ) );
				$merged[ $last ]['end']     = max( $merged[ $last ]['end'], $edit['end'] );
				$merged[ $last ]['message'] = '' !== $merged[ $last ]['message'] ? $merged[ $last ]['message'] : $edit['message'];
			} else {
				$merged[] = $edit;
			}
		}
		return array_map( array( $this, 'write' ), $merged );
	}

	/**
	 * Builds the old and new text of one change.
	 *
	 * @param array $edit Change with swaps.
	 */
	private function write( array $edit ): array {
		$old   = $this->text( $edit['start'], $edit['end'] );
		$new   = $old;
		$swaps = $edit['swaps'];
		usort(
			$swaps,
			static function ( $a, $b ) {
				return $a[0] === $b[0] ? $b[1] <=> $a[1] : $a[0] <=> $b[0];
			}
		);
		$keep = array();
		$end  = -1;
		foreach ( $swaps as $swap ) {
			// A larger removal already covers anything inside it.
			if ( $swap[0] >= $end ) {
				$keep[] = $swap;
				$end    = $swap[1];
			}
		}
		foreach ( array_reverse( $keep ) as $swap ) {
			$new = substr_replace( $new, $swap[2], $swap[0] - $edit['start'], $swap[1] - $swap[0] );
		}
		return array(
			'start'   => $edit['start'],
			'old'     => $old,
			'new'     => '' === $edit['message'] ? $new : $old,
			'images'  => $edit['images'],
			'message' => '' === $edit['message'] && $new === $old ? 'nothing_to_change' : $edit['message'],
		);
	}

	/**
	 * Removes broken entries from responsive image lists.
	 *
	 * @param \WP_HTML_Tag_Processor          $reader Reader at the tag.
	 * @param array<string, array<int, bool>> $sets   Broken entries by attribute.
	 */
	private function drop_candidates( \WP_HTML_Tag_Processor $reader, array $sets ): void {
		foreach ( $sets as $attribute => $broken ) {
			$left = array();
			foreach ( Html_Extractor::srcset_entries( (string) $reader->get_attribute( $attribute ) ) as $i => $entry ) {
				if ( ! isset( $broken[ $i ] ) ) {
					$left[] = trim( $entry[0] . ' ' . $entry[1] );
				}
			}
			if ( $left ) {
				$reader->set_attribute( $attribute, implode( ', ', $left ) );
			} else {
				$reader->remove_attribute( $attribute );
				if ( 'srcset' === $attribute && null !== $reader->get_attribute( 'sizes' ) ) {
					$reader->remove_attribute( 'sizes' );
				}
			}
		}
	}

	/**
	 * Points the wp-image class at the new image. No class is added where there was none.
	 *
	 * @param \WP_HTML_Tag_Processor $reader Reader at the tag.
	 */
	private function set_class( \WP_HTML_Tag_Processor $reader ): void {
		$class = $reader->get_attribute( 'class' );
		if ( is_string( $class ) && preg_match( '/(^|\s)wp-image-\d+(?=\s|$)/', $class ) ) {
			$reader->set_attribute( 'class', preg_replace( '/(^|\s)wp-image-\d+(?=\s|$)/', '${1}wp-image-' . $this->new->id, $class ) );
		}
	}

	/**
	 * Keeps the shown width and corrects the height for the new image's shape.
	 *
	 * @param \WP_HTML_Tag_Processor $reader Reader at the tag.
	 * @param array                  $file   Chosen file.
	 * @return array Old and new height, or empty when nothing changed.
	 */
	private function set_height( \WP_HTML_Tag_Processor $reader, array $file ): array {
		if ( ! $file['width'] || ! $file['height'] ) {
			return array();
		}
		$width  = $reader->get_attribute( 'width' );
		$height = $reader->get_attribute( 'height' );
		if ( is_string( $width ) && is_string( $height ) && ctype_digit( $width ) && ctype_digit( $height ) && (int) $width > 0 ) {
			$new = (int) max( 1, round( (int) $width * $file['height'] / $file['width'] ) );
			if ( $new !== (int) $height ) {
				$reader->set_attribute( 'height', (string) $new );
				return array( (int) $height, $new );
			}
			return array();
		}
		$style = $reader->get_attribute( 'style' );
		if ( is_string( $style ) && ! preg_match( '/aspect-ratio|object-fit/', $style ) && preg_match( '/(?:^|;)\s*width:(\d+)px/', $style, $w ) && preg_match( '/(?:^|;)\s*height:(\d+)px/', $style, $h ) ) {
			$new = (int) max( 1, round( (int) $w[1] * $file['height'] / $file['width'] ) );
			if ( $new !== (int) $h[1] ) {
				$reader->set_attribute( 'style', preg_replace( '/((?:^|;)\s*height:)\d+px/', '${1}' . $new . 'px', $style ) );
				return array( (int) $h[1], $new );
			}
		}
		return array();
	}

	/**
	 * Attachment ID that WordPress recorded in a tag.
	 *
	 * @param \WP_HTML_Tag_Processor $reader Reader at the tag.
	 */
	private function old_id( \WP_HTML_Tag_Processor $reader ): int {
		if ( preg_match( '/(?:^|\s)wp-image-(\d+)(?:\s|$)/', (string) $reader->get_attribute( 'class' ), $match ) ) {
			return (int) $match[1];
		}
		return (int) $reader->get_attribute( 'data-id' );
	}

	/**
	 * Whether a block that is not fully understood stores this image in its settings.
	 *
	 * @param int      $block Block position, or -1.
	 * @param string[] $urls  Old addresses.
	 * @param int      $id    Attachment ID, or 0.
	 */
	private function block_mentions( int $block, array $urls, int $id ): bool {
		if ( $block < 0 || '' === $this->blocks[ $block ]['json'] ) {
			return false;
		}
		$found = false;
		$names = array_map( 'wp_basename', array_map( array( self::class, 'stem' ), $urls ) );
		$data  = (array) json_decode( $this->blocks[ $block ]['json'], true );
		array_walk_recursive(
			$data,
			static function ( $value ) use ( &$found, $names, $id ) {
				if ( $id && is_scalar( $value ) && (string) $value === (string) $id ) {
					$found = true;
				}
				foreach ( is_string( $value ) ? $names : array() as $name ) {
					$found = $found || ( '' !== $name && false !== strpos( rawurldecode( $value ), rawurldecode( $name ) ) );
				}
			}
		);
		return $found;
	}

	/**
	 * Address without its size, extension and domain, so versions of one picture compare equal.
	 *
	 * @param string $url Address.
	 */
	private static function stem( string $url ): string {
		if ( 0 === strncasecmp( trim( $url ), 'data:', 5 ) ) {
			return 'data:';
		}
		$path = (string) wp_parse_url( trim( $url ), PHP_URL_PATH );
		return (string) preg_replace( '/(?:-scaled|-\d+x\d+)?\.\w+$/', '', $path );
	}

	/**
	 * Innermost block at a position.
	 *
	 * @param int $at Position.
	 */
	private function block_at( int $at ): int {
		$found = -1;
		foreach ( $this->blocks as $index => $block ) {
			if ( $block['start'] > $at ) {
				break;
			}
			if ( $at < $block['end'] ) {
				$found = $index;
			}
		}
		return $found;
	}

	/**
	 * Finds the caption shortcode around a position.
	 *
	 * @param int $at Position.
	 * @return array{start: int, end: int, open: string}|null
	 */
	private function caption_at( int $at ) {
		if ( false === strpos( $this->html, 'caption' ) ) {
			return null;
		}
		preg_match_all( '/' . get_shortcode_regex( array( 'caption', 'wp_caption' ) ) . '/s', $this->html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			$start = $match[0][1];
			$end   = $start + strlen( $match[0][0] );
			if ( $at > $start && $at < $end && ! empty( $match[5][0] ) && '[' !== $match[1][0] ) {
				return array(
					'start' => $start,
					'end'   => $end,
					'open'  => $this->text( $start, $match[5][1] ),
				);
			}
		}
		return null;
	}

	/**
	 * Finds the nearest enclosing tag of one kind.
	 *
	 * @param int    $index Position in $tags.
	 * @param string $name  Tag name.
	 * @return array{0: int, 1: int}|null Positions of its opening and closing tags.
	 */
	private function parent( int $index, string $name ) {
		$depth = 0;
		for ( $i = $index - 1; $i >= 0; $i-- ) {
			if ( $this->tags[ $i ]['name'] !== $name ) {
				continue;
			}
			if ( $this->tags[ $i ]['closer'] ) {
				++$depth;
			} elseif ( $depth ) {
				--$depth;
			} else {
				$end = $this->closer( $i );
				return $end > $index ? array( $i, $end ) : null;
			}
		}
		return null;
	}

	/**
	 * Finds the closing tag for an opening one.
	 *
	 * @param int $index Position in $tags.
	 * @return int The same position when there is none.
	 */
	private function closer( int $index ): int {
		$name  = $this->tags[ $index ]['name'];
		$depth = 0;
		$total = count( $this->tags );
		for ( $i = $index + 1; $i < $total; $i++ ) {
			if ( $this->tags[ $i ]['name'] !== $name ) {
				continue;
			}
			if ( ! $this->tags[ $i ]['closer'] ) {
				++$depth;
			} elseif ( $depth ) {
				--$depth;
			} else {
				return $i;
			}
		}
		return $index;
	}

	/**
	 * Whether only spaces lie between two tags.
	 *
	 * @param int $left  Position in $tags.
	 * @param int $right Position in $tags.
	 */
	private function is_blank( int $left, int $right ): bool {
		return isset( $this->tags[ $left ], $this->tags[ $right ] ) && '' === trim( $this->text( $this->tags[ $left ]['end'], $this->tags[ $right ]['start'] ) );
	}

	/**
	 * Swap that removes everything between two tags, including them.
	 *
	 * @param int $first Position in $tags.
	 * @param int $last  Position in $tags.
	 */
	private function remove_range( int $first, int $last ): array {
		return array( $this->tags[ $first ]['start'], $this->tags[ $last ]['end'], '' );
	}

	/**
	 * Swap for one rewritten tag.
	 *
	 * @param array                  $tag    Tag.
	 * @param \WP_HTML_Tag_Processor $reader Reader with changes.
	 * @param int                    $block  Block whose settings change too, or -1.
	 */
	private function tag_edit( array $tag, \WP_HTML_Tag_Processor $reader, int $block ): array {
		return array(
			'swaps' => array( array( $tag['start'], $tag['end'], $reader->get_updated_html() ) ),
			'block' => $block,
		);
	}

	/**
	 * Part of the content.
	 *
	 * @param int $start First position.
	 * @param int $end   Position after the last.
	 */
	private function text( int $start, int $end ): string {
		return substr( $this->html, $start, $end - $start );
	}
}
