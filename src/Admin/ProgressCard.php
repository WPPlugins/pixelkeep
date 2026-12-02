<?php
/**
 * Progress display shared by the bulk screens.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the progress card. The script keeps it up to date.
 */
final class ProgressCard {

	/**
	 * Prints the card.
	 *
	 * @param string $status Current run status.
	 * @return void
	 */
	public static function render( string $status ): void {
		?>
		<div class="pixelkeep-card" data-pixelkeep-progress data-state="<?php echo esc_attr( $status ); ?>" <?php echo 'idle' === $status ? 'hidden' : ''; ?>>
			<h2><?php esc_html_e( 'Progress', 'pixelkeep' ); ?></h2>
			<progress class="pixelkeep-progress" data-progress-bar max="100" value="0" aria-label="<?php esc_attr_e( 'Progress', 'pixelkeep' ); ?>"></progress>
			<p data-progress-summary aria-live="polite"></p>
			<dl class="pixelkeep-stats-row">
				<div><dt><?php esc_html_e( 'Done', 'pixelkeep' ); ?></dt><dd data-progress-done>0</dd></div>
				<div><dt><?php esc_html_e( 'Skipped', 'pixelkeep' ); ?></dt><dd data-progress-skipped>0</dd></div>
				<div><dt><?php esc_html_e( 'Failed', 'pixelkeep' ); ?></dt><dd data-progress-failed>0</dd></div>
				<div><dt><?php esc_html_e( 'Time left', 'pixelkeep' ); ?></dt><dd data-progress-eta>&mdash;</dd></div>
			</dl>
			<p class="pixelkeep-muted" data-progress-file></p>
			<p class="pixelkeep-actions">
				<button type="button" class="button" data-pixelkeep-pause hidden><?php esc_html_e( 'Pause', 'pixelkeep' ); ?></button>
				<button type="button" class="button button-primary" data-pixelkeep-resume hidden><?php esc_html_e( 'Resume', 'pixelkeep' ); ?></button>
				<button type="button" class="button" data-pixelkeep-cancel hidden><?php esc_html_e( 'Cancel', 'pixelkeep' ); ?></button>
			</p>
			<p class="pixelkeep-muted" data-progress-note hidden><?php esc_html_e( 'You can close this page. The work continues in the background and progress is kept.', 'pixelkeep' ); ?></p>
		</div>
		<?php
	}
}
