<?php
/**
 * System information.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer;

defined( 'ABSPATH' ) || exit;

/**
 * Collects support details without site addresses, paths, users or secrets.
 */
final class System_Info {

	/**
	 * Returns the report.
	 *
	 * @return array<string, array{label: string, value: string}>
	 */
	public static function collect(): array {
		global $wpdb;

		$libraries = array_filter(
			array(
				extension_loaded( 'imagick' ) ? 'Imagick' : '',
				extension_loaded( 'gd' ) ? 'GD' : '',
			)
		);
		$formats   = array();
		foreach ( array( 'jpeg', 'png', 'gif', 'webp', 'avif' ) as $format ) {
			if ( wp_image_editor_supports( array( 'mime_type' => 'image/' . $format ) ) ) {
				$formats[] = strtoupper( $format );
			}
		}
		$integrations = array_filter(
			array(
				defined( 'ELEMENTOR_VERSION' ) ? 'Elementor ' . ELEMENTOR_VERSION : '',
				defined( 'WC_VERSION' ) ? 'WooCommerce ' . WC_VERSION : '',
				defined( 'ACF_VERSION' ) ? 'Advanced Custom Fields ' . ACF_VERSION : '',
			)
		);
		$none         = __( 'None found', 'broken-image-fixer' );
		$missing      = Database::missing_tables();
		$tables       = __( 'All present', 'broken-image-fixer' );
		if ( $missing ) {
			/* translators: %s: list of table names. */
			$tables = sprintf( __( 'Missing: %s', 'broken-image-fixer' ), implode( ', ', $missing ) );
		}

		return array(
			'plugin_version' => self::row( __( 'Plugin version', 'broken-image-fixer' ), COBIF_VERSION ),
			'wp_version'     => self::row( __( 'WordPress version', 'broken-image-fixer' ), get_bloginfo( 'version' ) ),
			'multisite'      => self::row( __( 'Multisite', 'broken-image-fixer' ), is_multisite() ? __( 'Yes', 'broken-image-fixer' ) : __( 'No', 'broken-image-fixer' ) ),
			'php_version'    => self::row( __( 'PHP version', 'broken-image-fixer' ), PHP_VERSION ),
			'db_version'     => self::row( __( 'Database version', 'broken-image-fixer' ), (string) $wpdb->db_server_info() ),
			'memory_limit'   => self::row( __( 'PHP memory limit', 'broken-image-fixer' ), (string) ini_get( 'memory_limit' ) ),
			'time_limit'     => self::row(
				__( 'PHP time limit', 'broken-image-fixer' ),
				/* translators: %s: number of seconds. */
				sprintf( __( '%s seconds (0 means no limit)', 'broken-image-fixer' ), (string) (int) ini_get( 'max_execution_time' ) )
			),
			'image_library'  => self::row( __( 'Image libraries', 'broken-image-fixer' ), $libraries ? implode( ', ', $libraries ) : $none ),
			'image_formats'  => self::row( __( 'Editable image formats', 'broken-image-fixer' ), $formats ? implode( ', ', $formats ) : $none ),
			'wp_cron'        => self::row(
				__( 'WordPress scheduled tasks', 'broken-image-fixer' ),
				defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
					? __( 'Not run by site visits. A server task may run them instead.', 'broken-image-fixer' )
					: __( 'Run by site visits', 'broken-image-fixer' )
			),
			'integrations'   => self::row( __( 'Related plugins', 'broken-image-fixer' ), $integrations ? implode( ', ', $integrations ) : $none ),
			'schema_version' => self::row( __( 'Database schema version', 'broken-image-fixer' ), (string) (int) get_option( Database::VERSION_OPTION, 0 ) ),
			'tables'         => self::row( __( 'Plugin tables', 'broken-image-fixer' ), $tables ),
		);
	}

	/**
	 * Builds one report row.
	 *
	 * @param string $label Visible label.
	 * @param string $value Visible value.
	 * @return array{label: string, value: string}
	 */
	private static function row( string $label, string $value ): array {
		return array(
			'label' => $label,
			'value' => $value,
		);
	}
}
