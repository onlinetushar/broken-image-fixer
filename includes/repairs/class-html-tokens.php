<?php
/**
 * Tag positions.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

defined( 'ABSPATH' ) || exit;

/**
 * Lists tags and block comments with their exact positions, so a repair can change only the bytes it must.
 */
final class Html_Tokens extends \WP_HTML_Tag_Processor {

	/**
	 * Lists every tag.
	 *
	 * @param string $html Content.
	 * @return array<int, array{name: string, closer: bool, start: int, end: int, n: int}> "n" counts opening tags, as the scanner does.
	 */
	public static function tags( string $html ): array {
		$reader = new self( $html );
		$found  = array();
		$n      = -1;
		while ( $reader->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$closer = $reader->is_tag_closer();
			$n     += $closer ? 0 : 1;
			if ( ! $reader->set_bookmark( 'tag' ) ) {
				break;
			}
			$span  = $reader->bookmarks['tag'];
			$start = $span->start;
			// WordPress 6.3 stores the last position. Later versions store a length.
			$end = isset( $span->length ) ? $start + $span->length : $span->end;
			if ( '>' !== substr( $html, $end - 1, 1 ) && '>' === substr( $html, $end, 1 ) ) {
				++$end;
			}
			$found[] = array(
				'name'   => $reader->get_tag(),
				'closer' => $closer,
				'start'  => $start,
				'end'    => $end,
				'n'      => $n,
			);
		}
		return $found;
	}

	/**
	 * Lists blocks with their positions, parents first.
	 *
	 * @param string $html Content.
	 * @return array<int, array{name: string, json: string, start: int, open_end: int, close_start: int, end: int, parent: int}>
	 */
	public static function blocks( string $html ): array {
		if ( false === strpos( $html, '<!-- wp:' ) ) {
			return array();
		}
		// The same pattern WordPress uses for block comments.
		preg_match_all( '/<!--\s+(?<closer>\/)?wp:(?<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?<attrs>\{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?<void>\/)?-->/s', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$blocks = array();
		$open   = array();
		foreach ( $matches as $match ) {
			$name  = false === strpos( $match['name'][0], '/' ) ? 'core/' . $match['name'][0] : $match['name'][0];
			$start = $match[0][1];
			$end   = $start + strlen( $match[0][0] );
			if ( '' !== $match['closer'][0] ) {
				$index = end( $open );
				if ( false !== $index && $blocks[ $index ]['name'] === $name ) {
					array_pop( $open );
					$blocks[ $index ]['close_start'] = $start;
					$blocks[ $index ]['end']         = $end;
				}
				continue;
			}
			$blocks[] = array(
				'name'        => $name,
				'json'        => trim( $match['attrs'][0] ?? '' ),
				'start'       => $start,
				'open_end'    => $end,
				'close_start' => $end,
				'end'         => $end,
				'parent'      => $open ? end( $open ) : -1,
			);
			if ( empty( $match['void'][0] ) ) {
				$open[] = count( $blocks ) - 1;
			}
		}
		return $blocks;
	}
}
