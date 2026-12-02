<?php
/**
 * Bulk Optimization screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Admin\Format;
use PixelKeep\Admin\ProgressCard;
use PixelKeep\Core\Settings;
use PixelKeep\Queue\BulkRun;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Scan, confirm, then follow progress. The work itself runs in the background.
 */
final class BulkPage {

	/**
	 * Builds the page.
	 *
	 * @param LibraryScanner  $scanner  Library queries.
	 * @param Settings        $settings Plugin settings.
	 * @param BulkRun         $bulk     Bulk run state.
	 * @param ItemsRepository $items    Records table.
	 */
	public function __construct(
		private readonly LibraryScanner $scanner,
		private readonly Settings $settings,
		private readonly BulkRun $bulk,
		private readonly ItemsRepository $items
	) {}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$scan     = $this->scanner->last_scan();
		$counts   = $this->scanner->counts();
		$progress = $this->bulk->progress();
		$failed   = $this->scanner->count_scope( LibraryScanner::SCOPE_FAILED );
		$restored = $this->scanner->count_scope( LibraryScanner::SCOPE_RESTORED );
		?>
		<div class="wrap pixelkeep-app" data-pixelkeep-bulk data-start-path="/bulk/start" data-estimate-path="/bulk/estimate" data-pending-key="pending_total">
			<h1><?php esc_html_e( 'Bulk Optimization', 'pixelkeep' ); ?></h1>

			<div class="pixelkeep-card">
				<h2><?php esc_html_e( 'Library', 'pixelkeep' ); ?></h2>
				<?php if ( null === $scan ) : ?>
					<p><?php esc_html_e( 'Not scanned yet. Scanning only counts images and changes nothing.', 'pixelkeep' ); ?></p>
				<?php else : ?>
					<p class="pixelkeep-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Date and time. */
								__( 'Last scanned %s', 'pixelkeep' ),
								wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) $scan['time'] )
							)
						);
						?>
					</p>
					<?php $this->counts_tables( $counts ); ?>
				<?php endif; ?>
				<p class="pixelkeep-actions">
					<button type="button" class="button<?php echo null === $scan ? ' button-primary' : ''; ?>" data-pixelkeep-scan><?php esc_html_e( 'Scan library', 'pixelkeep' ); ?></button>
					<?php if ( null !== $scan ) : ?>
						<button type="button" class="button button-primary" data-pixelkeep-start <?php disabled( 0 === $counts['pending'] ); ?>><?php esc_html_e( 'Optimize pending images', 'pixelkeep' ); ?></button>
					<?php endif; ?>
				</p>
			</div>

			<?php ProgressCard::render( (string) $progress['status'] ); ?>

			<div class="pixelkeep-card" data-pixelkeep-failed <?php echo 0 === $failed ? 'hidden' : ''; ?>>
				<h2><?php esc_html_e( 'Failed images', 'pixelkeep' ); ?></h2>
				<p data-failed-summary>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: Number of images. */
							_n( '%s image failed.', '%s images failed.', $failed, 'pixelkeep' ),
							number_format_i18n( $failed )
						)
					);
					?>
				</p>
				<button type="button" class="button" data-pixelkeep-retry><?php esc_html_e( 'Retry failed', 'pixelkeep' ); ?></button>
			</div>

			<div class="pixelkeep-card" data-pixelkeep-restored <?php echo 0 === $restored ? 'hidden' : ''; ?>>
				<h2><?php esc_html_e( 'Restored images', 'pixelkeep' ); ?></h2>
				<p data-restored-summary>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: Number of images. */
							_n( '%s image was restored and stays as it is until you optimize it again.', '%s images were restored and stay as they are until you optimize them again.', $restored, 'pixelkeep' ),
							number_format_i18n( $restored )
						)
					);
					?>
				</p>
				<button type="button" class="button" data-pixelkeep-optimize-restored><?php esc_html_e( 'Optimize restored images', 'pixelkeep' ); ?></button>
			</div>

			<?php if ( array() !== $this->items->attachments_with_backup( 0, 1 ) ) : ?>
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Restore', 'pixelkeep' ); ?></h2>
					<p><?php esc_html_e( 'Put every original back and regenerate its sizes with WordPress defaults. Restored images are not optimized again unless you ask.', 'pixelkeep' ); ?></p>
					<button type="button" class="button" data-pixelkeep-restore-all><?php esc_html_e( 'Restore all originals', 'pixelkeep' ); ?></button>
				</div>
			<?php endif; ?>

			<dialog class="pixelkeep-dialog pixelkeep-app" data-pixelkeep-confirm aria-labelledby="pixelkeep-confirm-title">
				<h2 id="pixelkeep-confirm-title"><?php esc_html_e( 'Start optimizing?', 'pixelkeep' ); ?></h2>
				<dl class="pixelkeep-definition">
					<dt><?php esc_html_e( 'Images', 'pixelkeep' ); ?></dt>
					<dd data-confirm-count>&hellip;</dd>
					<dt><?php esc_html_e( 'Estimated savings', 'pixelkeep' ); ?></dt>
					<dd data-confirm-estimate><?php esc_html_e( 'Measuring a sample…', 'pixelkeep' ); ?></dd>
					<dt><?php esc_html_e( 'Backups', 'pixelkeep' ); ?></dt>
					<dd>
						<?php if ( $this->settings->flag( 'backup' ) ) : ?>
							<?php esc_html_e( 'On. Originals are kept and can be restored.', 'pixelkeep' ); ?>
						<?php else : ?>
							<strong><?php esc_html_e( 'Off. Originals cannot be restored after this.', 'pixelkeep' ); ?></strong>
						<?php endif; ?>
					</dd>
				</dl>
				<p class="pixelkeep-actions">
					<button type="button" class="button button-primary" data-confirm-go disabled><?php esc_html_e( 'Start', 'pixelkeep' ); ?></button>
					<button type="button" class="button" data-dialog-close><?php esc_html_e( 'Not now', 'pixelkeep' ); ?></button>
				</p>
			</dialog>
		</div>
		<?php
	}

	/**
	 * Prints the format and status counts.
	 *
	 * @param array<string, mixed> $counts Library counts.
	 * @return void
	 */
	private function counts_tables( array $counts ): void {
		$statuses = array(
			'unprocessed'     => __( 'Not optimized', 'pixelkeep' ),
			'pending'         => Format::status_label( 'pending' ),
			'optimized'       => Format::status_label( 'optimized' ),
			'already_optimal' => Format::status_label( 'already_optimal' ),
			'skipped'         => Format::status_label( 'skipped' ),
			'failed'          => Format::status_label( 'failed' ),
			'restored'        => Format::status_label( 'restored' ),
		);
		?>
		<div class="pixelkeep-count-tables">
			<table class="widefat striped">
				<thead><tr><th scope="col"><?php esc_html_e( 'Format', 'pixelkeep' ); ?></th><th scope="col"><?php esc_html_e( 'Images', 'pixelkeep' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $counts['by_format'] as $format => $count ) : ?>
						<tr><th scope="row"><?php echo esc_html( strtoupper( (string) $format ) ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $count ) ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<table class="widefat striped">
				<thead><tr><th scope="col"><?php esc_html_e( 'Status', 'pixelkeep' ); ?></th><th scope="col"><?php esc_html_e( 'Images', 'pixelkeep' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $statuses as $status => $label ) : ?>
						<?php if ( ! empty( $counts['by_status'][ $status ] ) ) : ?>
							<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $counts['by_status'][ $status ] ) ); ?></td></tr>
						<?php endif; ?>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
