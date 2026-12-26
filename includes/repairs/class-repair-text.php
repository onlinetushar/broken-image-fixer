<?php
/**
 * Repair wording.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Repairs;

defined( 'ABSPATH' ) || exit;

/**
 * Explains repairs in plain language.
 */
final class Repair_Text {

	/**
	 * Action names.
	 *
	 * @return array<string, string>
	 */
	public static function actions(): array {
		return array(
			'replace'     => __( 'Replace image', 'broken-image-fixer' ),
			'remove'      => __( 'Remove image from content', 'broken-image-fixer' ),
			'regenerate'  => __( 'Rebuild missing thumbnails', 'broken-image-fixer' ),
			'restore'     => __( 'Restore file', 'broken-image-fixer' ),
			'hide'        => __( 'Hide from visitors', 'broken-image-fixer' ),
			'placeholder' => __( 'Show placeholder to visitors', 'broken-image-fixer' ),
			'show'        => __( 'Show normally again', 'broken-image-fixer' ),
			'ignore'      => __( 'Ignore', 'broken-image-fixer' ),
			'unignore'    => __( 'Stop ignoring', 'broken-image-fixer' ),
			'recheck'     => __( 'Check again', 'broken-image-fixer' ),
			'undo'        => __( 'Undo', 'broken-image-fixer' ),
		);
	}

	/**
	 * Name of one action.
	 *
	 * @param string $action Action.
	 */
	public static function action( string $action ): string {
		return self::actions()[ $action ] ?? $action;
	}

	/**
	 * What an action will do, shown before approval.
	 *
	 * @param string $action Action.
	 */
	public static function explain( string $action ): string {
		$text = array(
			'replace'     => __( 'Puts the new image in place of the broken one. Captions, descriptions, links and alignment are kept.', 'broken-image-fixer' ),
			'remove'      => __( 'Takes the broken image, and any caption that belongs to it, out of your content. Media Library items and files are not deleted.', 'broken-image-fixer' ),
			'regenerate'  => __( 'Makes the missing sizes again from the larger image. Files that exist are not touched.', 'broken-image-fixer' ),
			'hide'        => __( 'Visitors no longer see the broken image in posts, pages, featured images and widgets. Your content is not edited. Theme settings, CSS and custom fields are not covered.', 'broken-image-fixer' ),
			'placeholder' => __( 'Visitors see your placeholder image instead. Your content is not edited.', 'broken-image-fixer' ),
			'show'        => __( 'Visitors see the image as it is stored again.', 'broken-image-fixer' ),
			'ignore'      => __( 'Takes the image out of the report, now and in later scans. Nothing on your site changes.', 'broken-image-fixer' ),
			'unignore'    => __( 'Puts the image back in the report.', 'broken-image-fixer' ),
			'recheck'     => __( 'Looks at the files again. Nothing on your site changes.', 'broken-image-fixer' ),
			'restore'     => __( 'Put your uploaded file back at the address the site already uses.', 'broken-image-fixer' ),
			'undo'        => __( 'Puts back what was there before the repair. Anything edited since then is left alone.', 'broken-image-fixer' ),
		);
		return $text[ $action ] ?? '';
	}

	/**
	 * Batch status names.
	 *
	 * @param string $status Status.
	 */
	public static function batch_status( string $status ): string {
		$text = array(
			'planning'  => __( 'Preparing preview', 'broken-image-fixer' ),
			'ready'     => __( 'Waiting for your approval', 'broken-image-fixer' ),
			'running'   => __( 'In progress', 'broken-image-fixer' ),
			'paused'    => __( 'Paused', 'broken-image-fixer' ),
			'completed' => __( 'Completed', 'broken-image-fixer' ),
			'cancelled' => __( 'Stopped', 'broken-image-fixer' ),
			'failed'    => __( 'Stopped by an error', 'broken-image-fixer' ),
		);
		return $text[ $status ] ?? $status;
	}

	/**
	 * Change status names.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			'planned'   => __( 'Planned', 'broken-image-fixer' ),
			'applied'   => __( 'Done', 'broken-image-fixer' ),
			'skipped'   => __( 'Skipped', 'broken-image-fixer' ),
			'conflict'  => __( 'Needs your review', 'broken-image-fixer' ),
			'failed'    => __( 'Failed', 'broken-image-fixer' ),
			'cancelled' => __( 'Not started', 'broken-image-fixer' ),
			'undone'    => __( 'Undone', 'broken-image-fixer' ),
		);
	}

	/**
	 * Explains a reason code.
	 *
	 * @param string $code Reason code.
	 */
	public static function reason( string $code ): string {
		$text = array(
			'missing_item'          => __( 'This item no longer exists.', 'broken-image-fixer' ),
			'no_permission'         => __( 'You are not allowed to edit this item.', 'broken-image-fixer' ),
			'being_edited'          => __( 'Someone is editing this item now. Try again when they have finished.', 'broken-image-fixer' ),
			'not_found'             => __( 'The image was not found here any more. The content may have changed since the scan.', 'broken-image-fixer' ),
			'media_only'            => __( 'This image is only in the Media Library, so there is no content to change.', 'broken-image-fixer' ),
			'manual_field'          => __( 'This value could not be changed with certainty, so it was left alone. Please edit it yourself.', 'broken-image-fixer' ),
			'several_copies'        => __( 'This value is stored more than once, so it was left alone. Please edit it yourself.', 'broken-image-fixer' ),
			'manual_custom_field'   => __( 'This custom field belongs to another plugin or to your theme. Please edit it yourself.', 'broken-image-fixer' ),
			'manual_elementor'      => __( 'This Elementor element cannot be changed safely by the plugin. Please edit it in Elementor.', 'broken-image-fixer' ),
			'manual_css'            => __( 'Removing an image from CSS can change your design. Please edit the CSS yourself, or choose another image.', 'broken-image-fixer' ),
			'manual_theme'          => __( 'This theme setting cannot be changed safely by the plugin. Please change it yourself.', 'broken-image-fixer' ),
			'manual_widget'         => __( 'This widget cannot be changed safely by the plugin. Please edit it yourself.', 'broken-image-fixer' ),
			'manual_file'           => __( 'Theme and plugin files are never changed. Restore the image, or ask whoever maintains the theme or plugin.', 'broken-image-fixer' ),
			'manual_block'          => __( 'This kind of block cannot be changed safely by the plugin. Please edit it yourself.', 'broken-image-fixer' ),
			'nothing_to_change'     => __( 'Nothing needs to change here.', 'broken-image-fixer' ),
			'changed_since_preview' => __( 'The content changed after the preview, so it was left alone.', 'broken-image-fixer' ),
			'changed_after_repair'  => __( 'This was edited after the repair. Undoing it could lose newer work, so it was left alone. If a later repair changed it, undo that one first.', 'broken-image-fixer' ),
			'would_change_more'     => __( 'WordPress or another plugin would also change other parts of this content, so it was left alone.', 'broken-image-fixer' ),
			'not_saved_exactly'     => __( 'The content was not saved exactly as planned, so the original was put back.', 'broken-image-fixer' ),
			'no_backup'             => __( 'A backup could not be saved, so nothing was changed.', 'broken-image-fixer' ),
			'backup_expired'        => __( 'The backup has been removed, so this can no longer be undone.', 'broken-image-fixer' ),
			'not_reversible'        => __( 'This change cannot be undone, or was undone already.', 'broken-image-fixer' ),
			'not_a_thumbnail'       => __( 'This is not a missing thumbnail that can be rebuilt.', 'broken-image-fixer' ),
			'nothing_missing'       => __( 'No thumbnail is missing any more.', 'broken-image-fixer' ),
			'no_source'             => __( 'There is no suitable larger image to rebuild from.', 'broken-image-fixer' ),
			'source_too_small'      => __( 'The remaining image is smaller than the missing size.', 'broken-image-fixer' ),
			'format_not_supported'  => __( 'This server cannot make images in this format.', 'broken-image-fixer' ),
			'resize_failed'         => __( 'The server could not resize the image.', 'broken-image-fixer' ),
			'not_writable'          => __( 'The file could not be saved. Check that the uploads folder is writable.', 'broken-image-fixer' ),
			'file_exists'           => __( 'A file with this name already exists, so it was left alone.', 'broken-image-fixer' ),
			'unsafe_path'           => __( 'The file is outside the uploads folder, so it was left alone.', 'broken-image-fixer' ),
			'some_sizes_failed'     => __( 'Some sizes could not be rebuilt.', 'broken-image-fixer' ),
			'already_done'          => __( 'Already done.', 'broken-image-fixer' ),
			'image_works'           => __( 'This image works, so it is not hidden.', 'broken-image-fixer' ),
			'domain_ignored'        => __( 'Its whole domain is ignored. Change that under Tools.', 'broken-image-fixer' ),
			'too_many_hidden'       => __( 'The limit of 5,000 hidden images has been reached, to keep your site fast.', 'broken-image-fixer' ),
			'no_placeholder'        => __( 'No placeholder image is chosen under Settings.', 'broken-image-fixer' ),
			'interrupted'           => __( 'The server stopped several times while working on this item.', 'broken-image-fixer' ),
			'unexpected'            => __( 'Something went wrong. Your site’s error log may show why.', 'broken-image-fixer' ),
			'replacement_broken'    => __( 'The new image no longer works. Please start again with another one.', 'broken-image-fixer' ),
			'approver_lost_access'  => __( 'The person who approved this repair may no longer use the plugin.', 'broken-image-fixer' ),
		);
		return $text[ $code ] ?? $code;
	}
}
