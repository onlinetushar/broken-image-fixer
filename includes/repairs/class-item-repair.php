<?php
/**
 * Repairs in posts, widgets and theme settings.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

use ContentOcean\BrokenImageFixer\Integrations\Field;
use ContentOcean\BrokenImageFixer\Integrations\Fields;
use ContentOcean\BrokenImageFixer\Integrations\Theme_Field;
use ContentOcean\BrokenImageFixer\Repositories\Ignore_Rules;
use ContentOcean\BrokenImageFixer\Repositories\Operations;
use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Recorder;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces or removes images in every field of one item.
 */
final class Item_Repair {

	/**
	 * Longest readable text kept for a preview, so that it always fits its column.
	 */
	const MAX_SHOWN = 3000;

	/**
	 * Plans the changes to one item, from its live values.
	 *
	 * @param Recorder         $recorder    Shared tools.
	 * @param string           $object_type post or site.
	 * @param int              $id          Object ID.
	 * @param string           $action      replace or remove.
	 * @param Replacement|null $replace     New image.
	 * @param array            $images      Image ID by hash.
	 * @param array|null       $places      Occurrence hashes to limit the repair to, as keys.
	 * @return array[] Operations.
	 */
	public static function plan( Recorder $recorder, string $object_type, int $id, string $action, $replace, array $images, $places = null ): array {
		$base = array(
			'object_type' => $object_type,
			'object_id'   => $id,
			'operation'   => $action,
			'image_id'    => (int) reset( $images ),
		);
		$skip = static function ( $reason ) use ( $base ) {
			return array(
				$base + array(
					'status'       => 'skipped',
					'message_code' => $reason,
					'reversible'   => 0,
					'key'          => 'skip',
				),
			);
		};

		$fields = array();
		if ( 'post' === $object_type ) {
			$stop = Post_Writer::blocked( $id );
			if ( '' !== $stop && 'being_edited' !== $stop ) {
				return $skip( $stop );
			}
			$fields = Fields::of_posts( array( $id ), Fields::POST_SOURCES )[ $id ]['fields'] ?? array();
		} else {
			foreach ( Fields::of_site( $id ) as $field ) {
				if ( '' !== $field->blocked() ) {
					return $skip( $field->blocked() );
				}
				$fields[] = array( $field, null );
			}
		}

		$found = array();
		foreach ( $fields as $n => list( $field, $raw ) ) {
			$fields[ $n ][1] = (string) ( null === $raw ? $field->read() : $raw );
			foreach ( $recorder->read_field( $field, $fields[ $n ][1], '' ) as $item ) {
				$found[] = $item + array( 'field' => $n );
			}
		}
		$records = Attachments::load( array_column( $found, 'attachment' ) );
		$hits    = array();
		foreach ( $found as $item ) {
			$image = $recorder->reference_image( $item, $records[ $item['attachment'] ] ?? null, 'post' === $object_type ? $id : 0 );
			if ( $image && isset( $images[ $image['hash'] ] ) && self::is_wanted( $item, $image['hash'], $places ) ) {
				$hits[ $item['field'] ][] = $item + array( 'image' => $images[ $image['hash'] ] );
			}
		}

		$ops = array();
		foreach ( $hits as $n => $list ) {
			list( $field, $raw ) = $fields[ $n ];
			$edits               = '' !== $field->manual ? Field::by_hand( $list, $field->manual ) : $field->plan( $raw, $list, $replace );
			foreach ( $edits as $i => $edit ) {
				$location = array(
					'start'  => $edit['start'],
					'images' => $edit['images'],
				);
				if ( isset( $edit['show'] ) ) {
					$location['show'] = array_map( array( self::class, 'shorten' ), $edit['show'] );
				}
				if ( 'site' === $object_type && Theme_Field::ID === $id ) {
					$location['theme'] = get_stylesheet();
				}
				$ops[] = array(
					'image_id'     => $edit['images'][0],
					'field_key'    => $field->key,
					'status'       => '' === $edit['message'] ? 'planned' : 'skipped',
					'message_code' => $edit['message'],
					'reversible'   => '' === $edit['message'] ? 1 : 0,
					'old_fragment' => $edit['old'],
					'new_fragment' => $edit['new'],
					'content_hash' => hash( 'sha256', $raw ),
					'location'     => $location,
					'key'          => $edit['start'] . '-' . $i,
					'bytes'        => strlen( $raw ),
				) + $base;
			}
		}
		return $ops ? $ops : $skip( 'not_found' );
	}

	/**
	 * Applies planned changes to one item.
	 *
	 * @param array[] $ops Operations for the same item.
	 * @return array<int, array{0: string, 1: string}> Status and reason by operation ID.
	 */
	public static function apply( array $ops ): array {
		$fields = array();
		foreach ( $ops as $op ) {
			$fields[ $op['field_key'] ][] = $op;
		}
		$results = array();
		foreach ( $fields as $list ) {
			$reason = self::apply_field( $list );
			$status = '' === $reason ? 'applied' : ( in_array( $reason, array( 'changed_since_preview', 'being_edited' ), true ) ? 'conflict' : 'failed' );
			foreach ( $list as $op ) {
				$results[ $op['id'] ] = array( $status, $reason );
			}
		}
		return $results;
	}

	/**
	 * Finds the field that an operation belongs to.
	 *
	 * @param array $op Operation.
	 * @return Field|null Null when it is a setting of a theme that is not active now.
	 */
	public static function field( array $op ) {
		if ( isset( $op['location']['theme'] ) && get_stylesheet() !== $op['location']['theme'] ) {
			return null;
		}
		return Fields::find( $op['object_type'], $op['object_id'], $op['field_key'] );
	}

	/**
	 * Changes one field once, for all its operations.
	 *
	 * @param array[] $ops Operations.
	 * @return string Reason code, or empty.
	 */
	private static function apply_field( array $ops ): string {
		$batch  = $ops[0]['batch_id'];
		$object = array( $ops[0]['object_type'], $ops[0]['object_id'], $ops[0]['field_key'] );
		$field  = self::field( $ops[0] );
		if ( ! $field ) {
			return 'changed_since_preview';
		}
		$reason = $field->blocked();
		if ( '' !== $reason ) {
			return $reason;
		}
		$live = $field->read();
		if ( null === $live ) {
			return 'missing_item';
		}
		if ( hash( 'sha256', $live ) !== $ops[0]['content_hash'] ) {
			// An earlier try may have saved the change and stopped before recording it.
			$backup = Operations::backup( $batch, ...$object );
			if ( $backup && Content_Editor::apply( $backup->previous_value, self::edits( $ops ) ) === $live ) {
				Operations::set_applied( $batch, $object[0], $object[1], $object[2], $live );
				return '';
			}
			return 'changed_since_preview';
		}
		$new = Content_Editor::apply( $live, self::edits( $ops ) );
		if ( null === $new ) {
			return 'changed_since_preview';
		}
		if ( ! Operations::back_up( $batch, $object[0], $object[1], $object[2], $live ) ) {
			return 'no_backup';
		}
		$reason = $field->write( $live, $new );
		if ( '' === $reason ) {
			Operations::set_applied( $batch, $object[0], $object[1], $object[2], $new );
		}
		return $reason;
	}

	/**
	 * Turns stored operations into edits.
	 *
	 * @param array[] $ops Operations.
	 */
	private static function edits( array $ops ): array {
		return array_map(
			static function ( $op ) {
				return array(
					'start' => (int) ( $op['location']['start'] ?? 0 ),
					'old'   => $op['old_fragment'],
					'new'   => $op['new_fragment'],
				);
			},
			$ops
		);
	}

	/**
	 * Whether a use belongs to this repair.
	 *
	 * @param array      $item   Reference from Recorder::read_field().
	 * @param string     $hash   Image hash.
	 * @param array|null $places Chosen places, or null for all that are not ignored.
	 */
	private static function is_wanted( array $item, string $hash, $places ): bool {
		$use = $item['use'];
		if ( null !== $places ) {
			return isset( $places[ Recorder::place_key( $item['source'], $use, $hash ) ] );
		}
		return ! Ignore_Rules::matching( 'place', array( Ignore_Rules::place_hash( $use['object_type'], $use['object_id'], $use['field'], $hash ) ) );
	}

	/**
	 * Shortens readable text.
	 *
	 * @param string $text Text.
	 */
	private static function shorten( string $text ): string {
		return mb_strlen( $text ) > self::MAX_SHOWN ? mb_substr( $text, 0, self::MAX_SHOWN ) . '…' : $text;
	}
}
