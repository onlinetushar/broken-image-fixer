<?php
/**
 * Broken images table.
 *
 * @package ContentOcean\BrokenImageFixer
 */

namespace ContentOcean\BrokenImageFixer\Admin;

use ContentOcean\BrokenImageFixer\Repairs\Repair_Text;
use ContentOcean\BrokenImageFixer\Repositories\Report;
use ContentOcean\BrokenImageFixer\Scanner\Attachments;
use ContentOcean\BrokenImageFixer\Scanner\Image_Status;
use ContentOcean\BrokenImageFixer\Settings;
use ContentOcean\BrokenImageFixer\Utilities\Url_Resolver;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists each unique image once.
 */
final class Images_Table extends \WP_List_Table {

	/**
	 * Current filters.
	 *
	 * @var array<string, string>
	 */
	private $filters;

	/**
	 * Uses of the listed images.
	 *
	 * @var array
	 */
	private $uses = array();

	/**
	 * Addresses of small existing versions of the listed images.
	 *
	 * @var array<int, string>
	 */
	private $previews = array();

	/**
	 * One example of a place for each image, by place ID.
	 *
	 * @var array<int, object>
	 */
	private $examples = array();

	/**
	 * Sets up the table.
	 *
	 * @param array $filters Clean filters.
	 */
	public function __construct( array $filters ) {
		$this->filters = $filters;
		parent::__construct(
			array(
				'singular' => 'cobif-image',
				'plural'   => 'cobif-images',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Column names.
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox">',
			'filename'   => __( 'Image', 'broken-image-fixer' ),
			'problem'    => __( 'Problem', 'broken-image-fixer' ),
			'source'     => __( 'Found in', 'broken-image-fixer' ),
			'uses'       => __( 'Used in', 'broken-image-fixer' ),
			'checked'    => __( 'Last checked', 'broken-image-fixer' ),
			'suggestion' => __( 'Suggested fix', 'broken-image-fixer' ),
		);
	}

	/**
	 * Sortable columns.
	 */
	protected function get_sortable_columns() {
		return array(
			'filename' => array( 'filename', false ),
			'problem'  => array( 'problem', false ),
			'uses'     => array( 'uses', true ),
			'checked'  => array( 'checked', true ),
		);
	}

	/**
	 * Actions for selected images.
	 */
	protected function get_bulk_actions() {
		$wanted = array(
			'ignored' => array( 'unignore', 'recheck' ),
			'fixed'   => array( 'recheck' ),
			'hidden'  => array( 'show', 'recheck' ),
		)[ $this->filters['problem'] ] ?? array( 'replace', 'remove', 'regenerate', 'hide', 'placeholder', 'ignore', 'recheck' );
		if ( ! Settings::get( 'placeholder_id' ) ) {
			$wanted = array_diff( $wanted, array( 'placeholder' ) );
		}
		$found = array();
		foreach ( $wanted as $action ) {
			$found[ $action ] = Repair_Text::action( $action );
		}
		return $found;
	}

	/**
	 * Box to select an image.
	 *
	 * @param object $item Image row.
	 */
	protected function column_cb( $item ) {
		/* translators: %s: file name. */
		return sprintf( '<input type="checkbox" class="cobif-select" value="%d" aria-label="%s">', (int) $item->id, esc_attr( sprintf( __( 'Select %s', 'broken-image-fixer' ), self::name( $item ) ) ) );
	}

	/**
	 * Loads the current page.
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'filename' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only sorting.
		$sort = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'uses';
		$down = isset( $_GET['order'] ) ? 'asc' !== strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) : true;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$per_page = (int) Settings::get( 'per_page' );
		$total    = Report::count( $this->filters );
		$page     = min( $this->get_pagenum(), max( 1, (int) ceil( $total / $per_page ) ) );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
		$this->items = Report::page( $this->filters, $sort, $down, $per_page, ( $page - 1 ) * $per_page );
		$this->uses  = Report::uses( array_map( 'intval', wp_list_pluck( $this->items, 'id' ) ) );

		$examples = array();
		foreach ( $this->uses as $sources ) {
			unset( $sources['media'] );
			if ( $sources ) {
				$examples[] = (int) reset( $sources )->example;
			}
		}
		$this->examples = array_column( Report::places_by_id( $examples ), null, 'id' );
		_prime_post_caches( array_merge( array_map( 'intval', array_column( $this->examples, 'object_id' ) ), array_map( 'intval', wp_list_pluck( $this->items, 'attachment_id' ) ) ), false, false );
		$this->find_previews();
	}

	/**
	 * Message for an empty table.
	 */
	public function no_items() {
		esc_html_e( 'No images match these filters.', 'broken-image-fixer' );
	}

	/**
	 * Image name, address and links.
	 *
	 * @param object $item Image row.
	 */
	protected function column_filename( $item ) {
		$id      = (int) $item->id;
		$name    = self::name( $item );
		$actions = array(
			'fix'    => sprintf( '<a href="%s">%s<span class="screen-reader-text"> %s</span></a>', esc_url( self::details_url( $id ) ), esc_html__( 'Fix', 'broken-image-fixer' ), esc_html( $name ) ),
			'places' => sprintf( '<a href="%s" data-cobif-places="%d" aria-expanded="false">%s<span class="screen-reader-text"> %s</span></a>', esc_url( self::details_url( $id ) ), $id, esc_html__( 'Show places', 'broken-image-fixer' ), esc_html( $name ) ),
		);
		$edit    = $item->attachment_id ? get_edit_post_link( (int) $item->attachment_id ) : '';
		if ( $edit ) {
			$actions['library'] = sprintf( '<a href="%s">%s<span class="screen-reader-text"> %s</span></a>', esc_url( $edit ), esc_html__( 'Edit in Media Library', 'broken-image-fixer' ), esc_html( $name ) );
		}

		$preview = isset( $this->previews[ $id ] )
			? sprintf( '<img src="%s" alt="" width="48" height="48" loading="lazy">', esc_url( $this->previews[ $id ] ) )
			: '<span class="dashicons dashicons-format-image" aria-hidden="true"></span>';
		return sprintf(
			'<div class="cobif-image"><span class="cobif-preview">%s</span><span><strong>%s</strong><span class="cobif-address">%s</span></span></div>%s',
			$preview,
			esc_html( $name ),
			esc_html( $item->url ),
			$this->row_actions( $actions, true )
		);
	}

	/**
	 * Problem, always in words.
	 *
	 * @param object $item Image row.
	 */
	protected function column_problem( $item ) {
		return self::problem_html( $item );
	}

	/**
	 * Sources that use the image.
	 *
	 * @param object $item Image row.
	 */
	protected function column_source( $item ) {
		$labels = array_intersect_key( Report::sources(), $this->uses[ (int) $item->id ] ?? array() );
		return esc_html( implode( ', ', $labels ) );
	}

	/**
	 * How many places use the image, with one example.
	 *
	 * @param object $item Image row.
	 */
	protected function column_uses( $item ) {
		$sources = $this->uses[ (int) $item->id ] ?? array();
		unset( $sources['media'] );
		if ( ! $sources ) {
			return esc_html__( 'Media Library only', 'broken-image-fixer' );
		}
		$total = array_sum( wp_list_pluck( $sources, 'total' ) );
		$place = $this->examples[ reset( $sources )->example ] ?? null;
		$item  = $place ? Items::describe( $place->object_type, (int) $place->object_id, $place->field_key ) : null;
		/* translators: %s: number of places. */
		$html  = '<strong>' . esc_html( sprintf( _n( '%s place', '%s places', $total, 'broken-image-fixer' ), number_format_i18n( $total ) ) ) . '</strong><br>';
		$label = esc_html( $item ? $item['title'] : __( 'Item no longer exists', 'broken-image-fixer' ) );
		$html .= $item && $item['edit'] ? sprintf( '<a href="%s">%s</a>', esc_url( $item['edit'] ), $label ) : $label;
		if ( $total > 1 ) {
			$html .= ' ' . esc_html__( 'and others', 'broken-image-fixer' );
		}
		return $html;
	}

	/**
	 * Date of the last check.
	 *
	 * @param object $item Image row.
	 */
	protected function column_checked( $item ) {
		return esc_html( Admin::date( (string) $item->last_checked ) );
	}

	/**
	 * Advice.
	 *
	 * @param object $item Image row.
	 */
	protected function column_suggestion( $item ) {
		return esc_html( Image_Status::advice( $item->check_status, $item->detail ) );
	}

	/**
	 * Name to show for an image.
	 *
	 * @param object $item Image row.
	 */
	public static function name( $item ): string {
		if ( '' !== $item->filename ) {
			return $item->filename;
		}
		return '' !== $item->url ? $item->url : __( 'Deleted Media Library item', 'broken-image-fixer' );
	}

	/**
	 * Address of the page that lists every place.
	 *
	 * @param int $id Image ID.
	 */
	public static function details_url( int $id ): string {
		return add_query_arg( 'image', $id, Admin::url( 'images' ) );
	}

	/**
	 * Problem label with an icon and a reason.
	 *
	 * @param object $item Image row.
	 */
	public static function problem_html( $item ): string {
		$broken = in_array( $item->check_status, Image_Status::BROKEN, true );
		$works  = Image_Status::HEALTHY === $item->check_status;
		$reason = Image_Status::reason( $item->detail );
		return sprintf(
			'<span class="cobif-problem %s"><span class="dashicons dashicons-%s" aria-hidden="true"></span> %s</span>%s',
			$broken ? 'is-broken' : ( $works ? 'is-healthy' : 'is-unsure' ),
			$broken ? 'warning' : ( $works ? 'yes-alt' : 'editor-help' ),
			esc_html( Image_Status::label( $item->check_status ) ),
			$reason ? '<br><span class="description">' . esc_html( $reason ) . '</span>' : ''
		);
	}

	/**
	 * Finds a small local file to show for images whose other sizes still exist.
	 *
	 * Broken and external addresses are never loaded.
	 */
	private function find_previews(): void {
		$wanted = array();
		foreach ( $this->items as $item ) {
			if ( Image_Status::MISSING_THUMBNAIL === $item->check_status ) {
				$wanted[ (int) $item->id ] = (int) $item->attachment_id;
			}
		}
		$records  = Attachments::load( $wanted );
		$resolver = new Url_Resolver();
		foreach ( $wanted as $image_id => $attachment_id ) {
			$record = $records[ $attachment_id ] ?? null;
			if ( ! $record || '' === $record['file'] || $resolver->uploads_are_remote() ) {
				continue;
			}
			$folder = '.' === dirname( $record['file'] ) ? '' : dirname( $record['file'] ) . '/';
			foreach ( array( 'thumbnail', 'medium', 'medium_large' ) as $size ) {
				$image = isset( $record['sizes'][ $size ] ) ? $resolver->from_upload( $folder . $record['sizes'][ $size ] ) : null;
				if ( $image && file_exists( $image['path'] ) ) {
					$this->previews[ $image_id ] = $image['url'];
					break;
				}
			}
		}
	}
}
