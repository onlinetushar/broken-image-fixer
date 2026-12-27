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
		'ext_timeout'   => array( 1, 15 ),
		'ext_parallel'  => array( 1, 5 ),
		'ext_rate'      => array( 1, 300 ),
		'ext_days'      => array( 1, 90 ),
		'fresh_days'    => array( 1, 90 ),
		'schedule_days' => array( 2, 90 ),
		'schedule_hour' => array( 0, 23 ),
		'scan_history'  => array( 3, 100 ),
	);

	/**
	 * Most entries in each list.
	 */
	const MAX_LIST = 100;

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
			'placeholder_product_id'   => 0,
			'protect'                  => 'off',
			'protect_skip_css'         => array(),
			'protect_skip_url'         => array(),
			'schedule'                 => 'off',
			'schedule_days'            => 3,
			'schedule_hour'            => 3,
			'schedule_type'            => 'incremental',
			'email'                    => false,
			'email_to'                 => '',
			'fresh_days'               => 7,
			'scan_history'             => 10,
			'backup_days'              => 90,
			'log_days'                 => 180,
			'skip_types'               => array(),
			'skip_sources'             => array(),
			'image_fields'             => array(),
			'local_hosts'              => array(),
			'external'                 => false,
			'ext_timeout'              => 5,
			'ext_parallel'             => 2,
			'ext_rate'                 => 60,
			'ext_days'                 => 7,
			'ext_skip'                 => array(),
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
		$choices = array(
			'default_scan'  => Scan_Options::TYPES,
			'protect'       => Protection::MODES,
			'schedule'      => Schedule::FREQUENCIES,
			'schedule_type' => Schedule::TYPES,
		);
		foreach ( $choices as $key => $allowed ) {
			if ( in_array( $input[ $key ] ?? '', $allowed, true ) ) {
				$clean[ $key ] = $input[ $key ];
			}
		}
		foreach ( array( 'placeholder_id', 'placeholder_featured_id', 'placeholder_product_id' ) as $key ) {
			$id            = absint( $input[ $key ] ?? 0 );
			$clean[ $key ] = $id && wp_attachment_is_image( $id ) ? $id : 0;
		}
		$clean['skip_types']   = array_values( array_intersect( array_keys( Scan_Options::post_types() ), array_filter( (array) ( $input['skip_types'] ?? array() ), 'is_string' ) ) );
		$clean['skip_sources'] = array_values( array_intersect( Scan_Options::SOURCES, array_filter( (array) ( $input['skip_sources'] ?? array() ), 'is_string' ) ) );
		$clean['image_fields'] = self::lines(
			$input['image_fields'] ?? '',
			static function ( $name ) {
				return strlen( $name ) <= 191 ? $name : '';
			}
		);
		$clean['local_hosts']  = self::lines( $input['local_hosts'] ?? '', array( self::class, 'host' ) );
		$clean['ext_skip']     = self::lines( $input['ext_skip'] ?? '', array( self::class, 'host' ) );
		$clean['external']     = ! empty( $input['external'] );
		$short                 = static function ( $text ) {
			return strlen( $text ) <= 200 ? $text : '';
		};
		// Commas are allowed here, because selectors and addresses can contain them.
		$clean['protect_skip_css'] = self::lines( $input['protect_skip_css'] ?? '', $short, '/[\r\n]+/' );
		$clean['protect_skip_url'] = self::lines( $input['protect_skip_url'] ?? '', $short, '/[\r\n]+/' );
		$clean['email']            = ! empty( $input['email'] );
		$clean['email_to']         = is_string( $input['email_to'] ?? null ) ? sanitize_email( $input['email_to'] ) : '';

		$clean['log_days']                 = max( $clean['log_days'], $clean['backup_days'] ); // Undo needs the log.
		$clean['remove_data_on_uninstall'] = ! empty( $input['remove_data_on_uninstall'] );
		return $clean;
	}

	/**
	 * Reads a list with one entry per line.
	 *
	 * @param mixed    $value Text, or a list that was saved before.
	 * @param callable $check Returns the cleaned entry, or empty.
	 * @param string   $split Pattern between entries.
	 * @return string[]
	 */
	private static function lines( $value, callable $check, string $split = '/[\r\n,]+/' ): array {
		$lines = is_array( $value ) ? $value : preg_split( $split, is_string( $value ) ? $value : '' );
		$found = array();
		foreach ( $lines as $line ) {
			$line = is_string( $line ) ? call_user_func( $check, sanitize_text_field( $line ) ) : '';
			if ( '' !== $line ) {
				$found[] = $line;
			}
		}
		return array_slice( array_values( array_unique( $found ) ), 0, self::MAX_LIST );
	}

	/**
	 * Reads a domain, also from a full address.
	 *
	 * @param string $value Domain or address.
	 * @return string Empty when it is not one.
	 */
	public static function host( string $value ): string {
		$host = strtolower( (string) preg_replace( '#^(?:https?:)?//|[/?\#].*$#i', '', trim( $value ) ) );
		return preg_match( '/^(?=.{1,191}$)(?:[^\s.:@"\'<>]+\.)*[^\s.:@"\'<>]+(?::\d{1,5})?$/u', $host ) ? $host : '';
	}
}
