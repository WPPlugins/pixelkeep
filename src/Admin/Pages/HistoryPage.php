<?php
/**
 * History screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Admin\HistoryTable;
use PixelKeep\Storage\ItemsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Lists every processed file.
 */
final class HistoryPage {

	/**
	 * Builds the page.
	 *
	 * @param ItemsRepository $items Records table.
	 */
	public function __construct( private readonly ItemsRepository $items ) {}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$table = new HistoryTable( $this->items );
		$table->prepare_items();
		?>
		<div class="wrap pixelkeep-app">
			<h1><?php esc_html_e( 'History', 'pixelkeep' ); ?></h1>
			<form method="get">
				<input type="hidden" name="page" value="pixelkeep-history" />
				<?php $table->search_box( __( 'Search history', 'pixelkeep' ), 'pixelkeep-history' ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}
}
