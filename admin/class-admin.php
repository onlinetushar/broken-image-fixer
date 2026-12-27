<?php
/**
 * Admin screen.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Cleanup;
use ContentOcean\BrokenImageFixer\Database;
use ContentOcean\BrokenImageFixer\Plugin;
use ContentOcean\BrokenImageFixer\Repositories\Results;
use ContentOcean\BrokenImageFixer\Rest_Controller;
use ContentOcean\BrokenImageFixer\Scheduler;
use ContentOcean\BrokenImageFixer\System_Info;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Media > Broken Image Fixer and renders its tabs.
 */
final class Admin {

	const SLUG            = 'broken-image-fixer';
	const DOWNLOAD_ACTION = 'cobif_download_diagnostics';
	const CLEAR_ACTION    = 'cobif_clear_answers';
	const TEST_ACTION     = 'cobif_start_test';
	const CLEANUP_ACTION  = 'cobif_clean_up';

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( $this, 'download_diagnostics' ) );
		add_action( 'admin_post_' . self::CLEAR_ACTION, array( $this, 'clear_answers' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'start_test' ) );
		add_action( 'admin_post_' . self::CLEANUP_ACTION, array( $this, 'clean_up' ) );
		Exporter::register();
		Ignore_Form::register();
	}

	/**
	 * Tabs that work today. Others are added with their feature.
	 *
	 * @return array<string, string> Tab slug and label.
	 */
	public static function tabs(): array {
		return array(
			'dashboard' => __( 'Dashboard', 'broken-image-fixer' ),
			'scan'      => __( 'Scan', 'broken-image-fixer' ),
			'images'    => __( 'Broken Images', 'broken-image-fixer' ),
			'history'   => __( 'Fix History', 'broken-image-fixer' ),
			'settings'  => __( 'Settings', 'broken-image-fixer' ),
			'tools'     => __( 'Tools', 'broken-image-fixer' ),
		);
	}

	/**
	 * Builds a link to a tab.
	 *
	 * @param string $tab Tab slug.
	 */
	public static function url( string $tab = 'dashboard' ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * Builds a link to one repair.
	 *
	 * @param int $id Batch ID.
	 */
	public static function batch_url( int $id ): string {
		return add_query_arg( 'repair', $id, self::url( 'history' ) );
	}

	/**
	 * Formats a stored UTC date in the site's own format and time zone.
	 *
	 * @param string $date Date, or empty.
	 */
	public static function date( string $date ): string {
		return '' === $date ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $date . ' UTC' ) );
	}

	/**
	 * Adds the Media submenu.
	 */
	public function add_menu(): void {
		add_media_page(
			__( 'Broken Image Fixer', 'broken-image-fixer' ),
			__( 'Broken Image Fixer', 'broken-image-fixer' ),
			Plugin::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Loads styles on the plugin screen only.
	 *
	 * @param string $hook Current admin page.
	 */
	public function enqueue( $hook ): void {
		if ( 'media_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'cobif-admin', plugins_url( 'admin/css/admin.css', COBIF_FILE ), array(), COBIF_VERSION );
			wp_register_script( 'cobif-scan', plugins_url( 'admin/js/scan.js', COBIF_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), COBIF_VERSION, true );
			wp_register_script( 'cobif-report', plugins_url( 'admin/js/report.js', COBIF_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), COBIF_VERSION, true );
			wp_register_script( 'cobif-repair', plugins_url( 'admin/js/repair.js', COBIF_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), COBIF_VERSION, true );
			wp_set_script_translations( 'cobif-repair', 'broken-image-fixer' );
			wp_set_script_translations( 'cobif-scan', 'broken-image-fixer' );
			wp_set_script_translations( 'cobif-report', 'broken-image-fixer' );
		}
	}

	/**
	 * Loads what the repair buttons need, and prints the place for their messages.
	 *
	 * @param array $data  Extra values for the script.
	 * @param bool  $media Whether an image can be chosen on this screen.
	 */
	public static function repair_tools( array $data = array(), bool $media = false ): void {
		if ( $media ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'cobif-repair' );
		wp_add_inline_script( 'cobif-repair', 'window.cobifRepair = ' . wp_json_encode( $data + array( 'root' => Rest_Controller::SPACE ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		?>
		<noscript><div class="notice notice-error inline"><p><?php esc_html_e( 'Repairs need JavaScript. Please turn it on in your browser.', 'broken-image-fixer' ); ?></p></div></noscript>
		<div id="cobif-message" class="notice notice-error inline" role="alert" hidden><p></p></div>
		<?php
	}

	/**
	 * Prints page links.
	 *
	 * @param string $url   Address of the first page.
	 * @param int    $page  Current page.
	 * @param int    $pages Number of pages.
	 * @param string $label Name for screen readers.
	 */
	public static function print_pages( string $url, int $page, int $pages, string $label ): void {
		if ( $pages < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%', $url ),
				'format'  => '',
				'current' => $page,
				'total'   => $pages,
			)
		);
		echo '<nav class="cobif-pages" aria-label="' . esc_attr( $label ) . '">' . wp_kses_post( (string) $links ) . '</nav>';
	}

	/**
	 * Renders the current tab.
	 */
	public function render(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to use this page.', 'broken-image-fixer' ), '', array( 'response' => 403 ) );
		}

		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard';
		if ( ! isset( $tabs[ $current ] ) ) {
			$current = 'dashboard';
		}
		?>
		<div class="wrap cobif">
			<h1><?php esc_html_e( 'Broken Image Fixer', 'broken-image-fixer' ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Broken Image Fixer sections', 'broken-image-fixer' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab<?php echo $slug === $current ? ' nav-tab-active' : ''; ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			settings_errors();
			$this->storage_notice();
			require COBIF_DIR . 'admin/views/' . $current . '.php';
			?>
		</div>
		<?php
	}

	/**
	 * Explains a failed table installation. Shown on the plugin screen only.
	 */
	private function storage_notice(): void {
		if ( ! get_option( Database::ERROR_OPTION ) ) {
			return;
		}
		?>
		<div class="notice notice-error inline"><p>
			<?php esc_html_e( 'The plugin could not create its database tables. Ask your host to allow the WordPress database user to create tables, then reload this page to try again.', 'broken-image-fixer' ); ?>
		</p></div>
		<?php
	}

	/**
	 * Forgets when other websites were asked, and returns to Tools.
	 */
	public function clear_answers(): void {
		self::check( self::CLEAR_ACTION );
		Results::expire_external();
		wp_safe_redirect( add_query_arg( 'ignore', 'cleared', self::url( 'tools' ) ) . '#cobif-answers' );
		exit;
	}

	/**
	 * Starts the test of scheduled tasks, and returns to Tools.
	 */
	public function start_test(): void {
		self::check( self::TEST_ACTION );
		Scheduler::start_test();
		wp_safe_redirect( self::url( 'tools' ) . '#cobif-tasks' );
		exit;
	}

	/**
	 * Removes expired data now, and returns to Tools.
	 */
	public function clean_up(): void {
		self::check( self::CLEANUP_ACTION );
		Cleanup::run();
		wp_safe_redirect( add_query_arg( 'ignore', 'cleaned', self::url( 'tools' ) ) . '#cobif-cleanup' );
		exit;
	}

	/**
	 * Stops anyone without permission or a valid form.
	 *
	 * @param string $action Action name.
	 */
	private static function check( string $action ): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'broken-image-fixer' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Sends system information as a JSON file.
	 */
	public function download_diagnostics(): void {
		self::check( self::DOWNLOAD_ACTION );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="broken-image-fixer-diagnostics.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( wp_list_pluck( System_Info::collect(), 'value' ), JSON_PRETTY_PRINT );
		exit;
	}
}
