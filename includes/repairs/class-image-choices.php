<?php
/**
 * Decisions that do not edit content or files.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Display;
use ContentOcean\BrokenImageFixer\Repositories\Ignore_Rules;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Hides, shows, ignores and stops ignoring images.
 */
final class Image_Choices {

	/**
	 * Display choice made by each action.
	 */
	const DISPLAY = array(
		'hide'        => 'hide',
		'placeholder' => 'placeholder',
		'show'        => 'normal',
	);

	/**
	 * Plans a choice for one image.
	 *
	 * @param string $action hide, placeholder, show, ignore or unignore.
	 * @param object $image  Image row.
	 * @return array Operation.
	 */
	public static function plan( string $action, $image ): array {
		$is_display = isset( self::DISPLAY[ $action ] );
		$old        = $is_display ? $image->display_mode : ( 'ignored' === $image->resolution ? 'ignored' : 'open' );
		$new        = $is_display ? self::DISPLAY[ $action ] : ( 'ignore' === $action ? 'ignored' : 'open' );
		$reason     = $old === $new ? 'already_done' : '';
		if ( '' === $reason && 'normal' !== $new && $is_display && in_array( $image->check_status, array( 'healthy' ), true ) ) {
			$reason = 'image_works';
		}
		if ( '' === $reason && 'unignore' === $action && Ignore_Rules::matching( 'domain', array( hash( 'sha256', $image->host ) ) ) ) {
			$reason = 'domain_ignored';
		}
		return array(
			'object_type'  => 'image',
			'object_id'    => (int) $image->id,
			'image_id'     => (int) $image->id,
			'field_key'    => $is_display ? 'display_mode' : 'resolution',
			'operation'    => $action,
			'old_fragment' => $old,
			'new_fragment' => $new,
			'status'       => '' === $reason ? 'planned' : 'skipped',
			'message_code' => $reason,
			'reversible'   => '' === $reason ? 1 : 0,
		);
	}

	/**
	 * Plans ignoring one place, or not.
	 *
	 * @param string $action ignore or unignore.
	 * @param object $place  Place row.
	 * @return array Operation.
	 */
	public static function plan_place( string $action, $place ): array {
		$old = (int) $place->ignored ? 'ignored' : 'open';
		$new = 'ignore' === $action ? 'ignored' : 'open';
		return array(
			'object_type'  => 'place',
			'object_id'    => (int) $place->id,
			'image_id'     => (int) $place->image_id,
			'field_key'    => 'resolution',
			'operation'    => $action,
			'old_fragment' => $old,
			'new_fragment' => $new,
			'status'       => $old === $new ? 'skipped' : 'planned',
			'message_code' => $old === $new ? 'already_done' : '',
			'reversible'   => $old === $new ? 0 : 1,
		);
	}

	/**
	 * Applies a choice.
	 *
	 * @param array $op Operation.
	 * @return array{0: string, 1: string} Status and reason.
	 */
	public static function apply( array $op ): array {
		$reason = self::set( $op, $op['new_fragment'] );
		return array( '' === $reason ? 'applied' : 'failed', $reason );
	}

	/**
	 * Reverses a choice, unless it was changed again since.
	 *
	 * @param array $target Applied operation.
	 * @return string Reason code, or empty.
	 */
	public static function undo( array $target ): string {
		$image = Report::image( $target['image_id'] );
		if ( ! $image ) {
			return 'missing_item';
		}
		if ( 'display_mode' === $target['field_key'] && $image->display_mode !== $target['new_fragment'] ) {
			return $image->display_mode === $target['old_fragment'] ? '' : 'changed_after_repair';
		}
		return self::set( $target, $target['old_fragment'] );
	}

	/**
	 * Stores a choice.
	 *
	 * @param array  $op    Operation.
	 * @param string $value New value.
	 * @return string Reason code, or empty.
	 */
	private static function set( array $op, string $value ): string {
		$image = Report::image( $op['image_id'] );
		if ( ! $image ) {
			return 'missing_item';
		}
		if ( 'display_mode' === $op['field_key'] ) {
			if ( 'normal' !== $value && 'normal' === $image->display_mode && Display::count() >= Display::LIMIT ) {
				return 'too_many_hidden';
			}
			if ( 'placeholder' === $value && ! Settings::get( 'placeholder_id' ) ) {
				return 'no_placeholder';
			}
			Results::set_choice( $op['image_id'], 'display_mode', $value );
			return '';
		}
		if ( 'place' === $op['object_type'] ) {
			$place = Report::places_by_id( array( $op['object_id'] ) )[0] ?? null;
			if ( ! $place ) {
				return 'missing_item';
			}
			$hash = Ignore_Rules::place_hash( $place->object_type, (int) $place->object_id, $place->field_key, $image->ref_hash );
			if ( 'ignored' === $value ) {
				Ignore_Rules::add( 'place', $hash, $place->object_type . ':' . $place->object_id . ' ' . $image->url );
			} else {
				Ignore_Rules::remove( 'place', $hash );
			}
			Results::set_place_ignored( $place, 'ignored' === $value );
			return '';
		}
		if ( 'ignored' === $value ) {
			Ignore_Rules::add( 'url', $image->ref_hash, $image->url );
		} else {
			Ignore_Rules::remove( 'url', $image->ref_hash );
		}
		Results::set_choice( $op['image_id'], 'resolution', $value );
		return '';
	}
}
