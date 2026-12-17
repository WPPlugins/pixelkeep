<?php
/**
 * History list table.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

use PixelKeep\Storage\ItemsRepository;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( WP_List_Table::class, false ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Paginated view of the records table.
 */
final class HistoryTable extends WP_List_Table {

	private const PER_PAGE = 25;

	/**
	 * Builds the table.
	 *
	 * @param ItemsRepository $records Records table.
	 */
	public function __construct( private readonly ItemsRepository $records ) {
		parent::__construct(
			array(
				'singular' => 'pixelkeep-record',
				'plural'   => 'pixelkeep-records',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Defines the columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'image'   => __( 'Image', 'pixelkeep' ),
			'size'    => __( 'Size', 'pixelkeep' ),
			'format'  => __( 'Format', 'pixelkeep' ),
			'before'  => __( 'Before', 'pixelkeep' ),
			'after'   => __( 'After', 'pixelkeep' ),
			'saved'   => __( 'Saved', 'pixelkeep' ),
			'method'  => __( 'Method', 'pixelkeep' ),
			'quality' => __( 'Quality', 'pixelkeep' ),
			'status'  => __( 'Status', 'pixelkeep' ),
			'date'    => __( 'Date', 'pixelkeep' ),
		);
	}

	/**
	 * Loads one page of rows.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );

		$page   = max( 1, $this->get_pagenum() );
		$result = $this->records->paginate( $page, self::PER_PAGE, self::request_filters() );

		$this->items = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Message for an empty table.
	 *
	 * @return void
	 */
	public function no_items(): void {
		if ( array() !== array_filter( self::request_filters() ) ) {
			esc_html_e( 'No records match this search or filter.', 'pixelkeep' );
			return;
		}
		esc_html_e( 'Nothing has been processed yet.', 'pixelkeep' );
	}

	/**
	 * Prints a cell.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string Safe HTML.
	 */
	protected function column_default( $item, $column_name ): string {
		$before = (int) $item['bytes_before'];
		$after  = (int) $item['bytes_after'];

		switch ( $column_name ) {
			case 'size':
				return sprintf( '%1$s<br><span class="pixelkeep-muted">%2$d×%3$d</span>', esc_html( (string) $item['size_name'] ), (int) $item['w_after'], (int) $item['h_after'] );
			case 'format':
				return esc_html( strtoupper( (string) $item['format'] ) );
			case 'before':
				return esc_html( Format::bytes( $before ) );
			case 'after':
				return esc_html( Format::bytes( $after ) );
			case 'saved':
				return esc_html( Format::saved_percent( $before, $after ) );
			case 'method':
				return esc_html( (string) $item['method'] );
			case 'quality':
				$quality = Format::quality( $item );
				return '' === $quality ? '&mdash;' : esc_html( $quality );
			case 'status':
				return Format::status_pill( (string) $item['status'], (string) $item['error_code'] );
			case 'date':
				return esc_html( Format::date( (string) $item['updated_at'] ) );
		}
		return '';
	}

	/**
	 * Prints the image cell.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string Safe HTML.
	 */
	protected function column_image( $item ): string {
		$id    = (int) $item['attachment_id'];
		$title = get_the_title( $id );
		$link  = get_edit_post_link( $id );
		if ( '' === $title ) {
			/* translators: %d: Attachment ID. */
			$title = sprintf( __( 'Attachment #%d', 'pixelkeep' ), $id );
		}
		return null === $link || '' === $link ? esc_html( $title ) : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $title ) );
	}

	/**
	 * Prints the status filter above the table.
	 *
	 * @param string $which `top` or `bottom`.
	 * @return void
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$filters  = self::request_filters();
		$statuses = array(
			''                => __( 'All statuses', 'pixelkeep' ),
			'optimized'       => Format::status_label( 'optimized' ),
			'already_optimal' => Format::status_label( 'already_optimal' ),
			'skipped'         => Format::status_label( 'skipped' ),
			'failed'          => Format::status_label( 'failed' ),
			'restored'        => Format::status_label( 'restored' ),
		);
		$formats  = array(
			''     => __( 'All formats', 'pixelkeep' ),
			'jpeg' => 'JPEG',
			'png'  => 'PNG',
			'gif'  => 'GIF',
			'webp' => 'WebP',
			'avif' => 'AVIF',
		);
		?>
		<div class="alignleft actions">
			<label class="screen-reader-text" for="pixelkeep-status-filter"><?php esc_html_e( 'Filter by status', 'pixelkeep' ); ?></label>
			<select name="status" id="pixelkeep-status-filter">
				<?php foreach ( $statuses as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['status'], $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="pixelkeep-format-filter"><?php esc_html_e( 'Filter by format', 'pixelkeep' ); ?></label>
			<select name="format" id="pixelkeep-format-filter">
				<?php foreach ( $formats as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['format'], $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'pixelkeep' ), '', 'filter_action', false ); ?>
			<button type="button" class="button" data-pixelkeep-export><?php esc_html_e( 'Export CSV', 'pixelkeep' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Returns the filters in the current request.
	 *
	 * @return array{status: string, format: string, search: string}
	 */
	public static function request_filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return array(
			'status' => in_array( $status, array( 'optimized', 'already_optimal', 'skipped', 'failed', 'restored' ), true ) ? $status : '',
			'format' => in_array( $format, array( 'jpeg', 'png', 'gif', 'webp', 'avif' ), true ) ? $format : '',
			'search' => $search,
		);
	}
}
