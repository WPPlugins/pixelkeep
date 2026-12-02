<?php
/**
 * Tools screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Admin\Format;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\LogRepository;
use PixelKeep\Support\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Maintenance actions and diagnostics. No tool can delete a Media Library file.
 */
final class ToolsPage {

	/**
	 * Builds the page.
	 *
	 * @param Capabilities   $capabilities Server capabilities.
	 * @param LibraryScanner $scanner      Library queries.
	 * @param LogRepository  $log          Activity log.
	 */
	public function __construct(
		private readonly Capabilities $capabilities,
		private readonly LibraryScanner $scanner,
		private readonly LogRepository $log
	) {}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$capabilities = $this->capabilities->all();
		$scan         = $this->scanner->last_scan();
		$entries      = $this->log->recent( 20 );
		?>
		<div class="wrap pixelkeep-app">
			<h1><?php esc_html_e( 'PixelKeep Tools', 'pixelkeep' ); ?></h1>
			<p data-pixelkeep-tool-status aria-live="polite" class="pixelkeep-muted"></p>

			<div class="pixelkeep-tools">
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Scan library', 'pixelkeep' ); ?></h2>
					<p>
						<?php
						if ( null === $scan ) {
							esc_html_e( 'Not scanned yet.', 'pixelkeep' );
						} else {
							echo esc_html(
								sprintf(
									/* translators: 1: Number of images, 2: Number pending. */
									__( '%1$s images found, %2$s pending.', 'pixelkeep' ),
									number_format_i18n( (int) $scan['counts']['total'] ),
									number_format_i18n( (int) $scan['counts']['pending'] )
								)
							);
						}
						?>
					</p>
					<button type="button" class="button" data-pixelkeep-scan><?php esc_html_e( 'Scan library', 'pixelkeep' ); ?></button>
				</div>

				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Server capabilities', 'pixelkeep' ); ?></h2>
					<ul class="pixelkeep-plain-list">
						<li>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: Version or "not available". */
									__( 'Imagick: %s', 'pixelkeep' ),
									$capabilities['imagick']['available'] ? (string) $capabilities['imagick']['version'] : __( 'not available', 'pixelkeep' )
								)
							);
							?>
						</li>
						<li>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: Version or "not available". */
									__( 'GD: %s', 'pixelkeep' ),
									$capabilities['gd']['available'] ? (string) $capabilities['gd']['version'] : __( 'not available', 'pixelkeep' )
								)
							);
							?>
						</li>
						<li>
							<?php
							if ( $capabilities['imagick']['available'] ) {
								echo esc_html( $this->capabilities->can_convert_profiles() ? __( 'Color management: converts wide-gamut images to sRGB', 'pixelkeep' ) : __( 'Color management: not available, so wide-gamut images keep their profile', 'pixelkeep' ) );
							}
							?>
						</li>
						<li>
							<?php
							$found = array_keys( array_filter( $capabilities['binaries'] ) );
							echo esc_html(
								sprintf(
									/* translators: %s: List of programs, or "none". */
									__( 'Local binaries found: %s', 'pixelkeep' ),
									array() === $found ? __( 'none', 'pixelkeep' ) : implode( ', ', $found )
								)
							);
							?>
						</li>
					</ul>
					<p class="pixelkeep-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Date and time. */
								__( 'Last checked %s', 'pixelkeep' ),
								wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) $capabilities['checked_at'] )
							)
						);
						?>
					</p>
					<button type="button" class="button" data-pixelkeep-recheck><?php esc_html_e( 'Recheck capabilities', 'pixelkeep' ); ?></button>
				</div>
			</div>

			<div class="pixelkeep-tools">
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Rebuild records from files', 'pixelkeep' ); ?></h2>
					<p><?php esc_html_e( 'Rereads sizes from the files on disk and reconnects backups, if the records and files have drifted apart. No image is changed.', 'pixelkeep' ); ?></p>
					<button type="button" class="button" data-pixelkeep-rebuild><?php esc_html_e( 'Rebuild records', 'pixelkeep' ); ?></button>
					<p data-tool-rebuild-result aria-live="polite" class="pixelkeep-muted"></p>
				</div>
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Verify backup checksums', 'pixelkeep' ); ?></h2>
					<p><?php esc_html_e( 'Checks that each backup still matches the checksum taken when it was made. Changes nothing.', 'pixelkeep' ); ?></p>
					<button type="button" class="button" data-pixelkeep-verify><?php esc_html_e( 'Verify backups', 'pixelkeep' ); ?></button>
					<div data-tool-verify-result aria-live="polite"></div>
				</div>
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Find orphaned backups', 'pixelkeep' ); ?></h2>
					<p><?php esc_html_e( 'Lists backup files that no image refers to, such as those of replaced files. Nothing is deleted until you confirm, and no Media Library file can be.', 'pixelkeep' ); ?></p>
					<button type="button" class="button" data-pixelkeep-orphans><?php esc_html_e( 'Find orphaned backups', 'pixelkeep' ); ?></button>
					<div data-tool-orphans-result aria-live="polite"></div>
				</div>
			</div>

			<div class="pixelkeep-card">
				<h2><?php esc_html_e( 'Log', 'pixelkeep' ); ?></h2>
				<?php if ( array() === $entries ) : ?>
					<p class="pixelkeep-muted"><?php esc_html_e( 'The log is empty.', 'pixelkeep' ); ?></p>
				<?php else : ?>
					<div class="pixelkeep-table-scroll">
						<table class="widefat striped">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Date', 'pixelkeep' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Level', 'pixelkeep' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Image', 'pixelkeep' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Event', 'pixelkeep' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $entries as $entry ) : ?>
									<tr>
										<td><?php echo esc_html( Format::date( (string) $entry['created_at'] ) ); ?></td>
										<td><?php echo esc_html( (string) $entry['level'] ); ?></td>
										<td><?php echo $entry['attachment_id'] ? esc_html( '#' . $entry['attachment_id'] ) : '&mdash;'; ?></td>
										<td>
											<?php echo esc_html( 'info' === $entry['level'] ? (string) $entry['code'] : ErrorCodes::message( (string) $entry['code'] ) ); ?>
											<?php if ( '' !== (string) $entry['message'] ) : ?>
												<br><code><?php echo esc_html( (string) $entry['message'] ); ?></code>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
				<p><button type="button" class="button" data-pixelkeep-clear-logs <?php disabled( array() === $entries ); ?>><?php esc_html_e( 'Clear logs', 'pixelkeep' ); ?></button></p>
			</div>
		</div>
		<?php
	}
}
