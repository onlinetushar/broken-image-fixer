<?php
/**
 * Settings.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

use ContentOcean\BrokenImageFixer\Scanner\Scan_Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and validates plugin settings.
 *
 * A setting is added here only once the feature that uses it works.
 */
final class Settings {

	const OPTION = 'cobif_settings';
	const GROUP  = 'cobif_settings_group';

	/**
	 * Allowed range of each number setting.
	 */
	const LIMITS = array(
		'content_batch' => array( 5, 200 ),
		'media_batch'   => array( 5, 500 ),
		'batch_seconds' => array( 2, 20 ),
		'per_page'      => array( 10, 100 ),
		'backup_days'   => array( 7, 365 ),
		'log_days'      => array( 30, 730 ),
	);

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'default_scan'             => 'quick',
			'per_page'                 => 20,
			'content_batch'            => 25,
			'media_batch'              => 50,
			'batch_seconds'            => 8,
			'placeholder_id'           => 0,
			'placeholder_featured_id'  => 0,
			'backup_days'              => 90,
			'log_days'                 => 180,
			'remove_data_on_uninstall' => false,
		);
	}

	/**
	 * Returns one setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed Null when the setting is unknown.
	 */
	public static function get( string $key ) {
		$saved    = get_option( self::OPTION, array() );
		$settings = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		return $settings[ $key ] ?? null;
	}

	/**
	 * Registers the option with WordPress.
	 */
	public static function register(): void {
		// Created up front so that it is not loaded on every page request.
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults(), '', false );
		}

		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Keeps known settings only and forces each to its expected type.
	 *
	 * @param mixed $input Submitted value.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();
		foreach ( self::LIMITS as $key => $limit ) {
			if ( isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ) {
				$clean[ $key ] = min( $limit[1], max( $limit[0], (int) $input[ $key ] ) );
			}
		}
		if ( in_array( $input['default_scan'] ?? '', Scan_Options::TYPES, true ) ) {
			$clean['default_scan'] = $input['default_scan'];
		}
		foreach ( array( 'placeholder_id', 'placeholder_featured_id' ) as $key ) {
			$id            = absint( $input[ $key ] ?? 0 );
			$clean[ $key ] = $id && wp_attachment_is_image( $id ) ? $id : 0;
		}
		$clean['log_days']                 = max( $clean['log_days'], $clean['backup_days'] ); // Undo needs the log.
		$clean['remove_data_on_uninstall'] = ! empty( $input['remove_data_on_uninstall'] );
		return $clean;
	}
}
