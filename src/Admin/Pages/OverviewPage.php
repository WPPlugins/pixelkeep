<?php
/**
 * Overview screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Admin\ActivityChart;
use PixelKeep\Admin\Format;
use PixelKeep\Admin\Menu;
use PixelKeep\Admin\SetupSteps;
use PixelKeep\Core\Settings;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\Stats;
use PixelKeep\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * Shows totals from real data. Before the first scan it says so instead of showing zeros.
 */
final class OverviewPage {

	/**
	 * Builds the page.
	 *
	 * @param Stats           $stats        Totals.
	 * @param LibraryScanner  $scanner      Library queries.
	 * @param Capabilities    $capabilities Server capabilities.
	 * @param ItemsRepository $items        Records table.
	 * @param Settings        $settings     Plugin settings.
	 * @param BackupManager   $backups      Backups.
	 * @param SetupSteps      $setup        First-run steps.
	 */
	public function __construct(
		private readonly Stats $stats,
		private readonly LibraryScanner $scanner,
		private readonly Capabilities $capabilities,
		private readonly ItemsRepository $items,
		private readonly Settings $settings,
		private readonly BackupManager $backups,
		private readonly SetupSteps $setup
	) {}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$scanned = null !== $this->scanner->last_scan();
		$counts  = $this->scanner->counts();
		$totals  = $this->stats->totals();
		$saved   = max( 0, $totals['bytes_before'] - $totals['bytes_after'] );
		$formats = $scanned ? $this->items->format_totals() : array();
		$setup   = $this->setup->is_needed();
		?>
		<div class="wrap pixelkeep-app">
			<h1><?php esc_html_e( 'PixelKeep Overview', 'pixelkeep' ); ?></h1>

			<?php if ( $setup ) : ?>
				<?php $this->setup->render(); ?>
			<?php elseif ( ! $scanned ) : ?>
				<div class="pixelkeep-card pixelkeep-banner">
					<div>
						<h2><?php esc_html_e( 'Not scanned yet', 'pixelkeep' ); ?></h2>
						<p><?php esc_html_e( 'Scan the Media Library to see what can be optimized. Scanning only counts images and changes nothing.', 'pixelkeep' ); ?></p>
					</div>
					<button type="button" class="button button-primary" data-pixelkeep-scan><?php esc_html_e( 'Scan library', 'pixelkeep' ); ?></button>
				</div>
			<?php endif; ?>

			<div class="pixelkeep-tiles">
				<?php
				$this->tile( __( 'Images in library', 'pixelkeep' ), $scanned ? number_format_i18n( $counts['total'] ) : null );
				$this->tile( __( 'Optimized', 'pixelkeep' ), $scanned ? number_format_i18n( ( $counts['by_status']['optimized'] ?? 0 ) + ( $counts['by_status']['already_optimal'] ?? 0 ) ) : null );
				$this->tile( __( 'Pending', 'pixelkeep' ), $scanned ? number_format_i18n( $counts['pending'] ) : null );
				$this->tile( __( 'Space saved', 'pixelkeep' ), $scanned ? Format::bytes( $saved ) : null );
				$this->tile( __( 'Average saved', 'pixelkeep' ), $scanned ? Format::saved_percent( $totals['bytes_before'], $totals['bytes_after'] ) : null );
				foreach ( $formats as $format => $sums ) {
					$this->tile(
						sprintf(
							/* translators: %s: WebP or AVIF. */
							__( 'Smaller with %s', 'pixelkeep' ),
							self::format_name( $format )
						),
						Format::saved_percent( $sums['bytes_before'], $sums['bytes_after'] )
					);
				}
				?>
			</div>

			<?php if ( ! $setup && $scanned && $counts['pending'] > 0 ) : ?>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_BULK ) ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Number of pending images. */
								_n( 'Optimize %s pending image', 'Optimize %s pending images', $counts['pending'], 'pixelkeep' ),
								number_format_i18n( $counts['pending'] )
							)
						);
						?>
					</a>
				</p>
			<?php endif; ?>

			<?php if ( $scanned && ! empty( $counts['by_status']['restored'] ) ) : ?>
				<p>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_BULK ) ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Number of restored images. */
								_n( 'Review %s restored image', 'Review %s restored images', (int) $counts['by_status']['restored'], 'pixelkeep' ),
								number_format_i18n( (int) $counts['by_status']['restored'] )
							)
						);
						?>
					</a>
				</p>
			<?php endif; ?>

			<?php if ( array() !== $formats ) : ?>
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'WebP and AVIF copies', 'pixelkeep' ); ?></h2>
					<?php $this->format_savings( $formats ); ?>
				</div>
			<?php endif; ?>

			<div class="pixelkeep-card">
				<h2><?php esc_html_e( 'Space saved, last 30 days', 'pixelkeep' ); ?></h2>
				<?php ActivityChart::render( $this->items->daily_totals( 30 ) ); ?>
			</div>

			<div class="pixelkeep-columns">
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Recently processed', 'pixelkeep' ); ?></h2>
					<?php $this->recent_items(); ?>
				</div>
				<div class="pixelkeep-stack">
					<div class="pixelkeep-card">
						<h2><?php esc_html_e( 'Image engine', 'pixelkeep' ); ?></h2>
						<?php $this->engine_status(); ?>
					</div>
					<div class="pixelkeep-card">
						<h2><?php esc_html_e( 'Compatibility checklist', 'pixelkeep' ); ?></h2>
						<?php $this->checklist(); ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Prints a stat tile.
	 *
	 * @param string      $label Label.
	 * @param string|null $value Value, or null before the first scan.
	 * @return void
	 */
	private function tile( string $label, ?string $value ): void {
		printf(
			'<div class="pixelkeep-tile"><div class="pixelkeep-tile__label">%1$s</div><div class="pixelkeep-tile__value%3$s">%2$s</div></div>',
			esc_html( $label ),
			esc_html( $value ?? __( 'Not scanned yet', 'pixelkeep' ) ),
			null === $value ? ' pixelkeep-tile__value--empty' : ''
		);
	}

	/**
	 * Returns a format's display name.
	 *
	 * @param string $format `webp` or `avif`.
	 * @return string
	 */
	private static function format_name( string $format ): string {
		return 'webp' === $format ? 'WebP' : strtoupper( $format );
	}

	/**
	 * Prints how much smaller each format's copies are than the files they stand in for.
	 *
	 * @param array<string, array{images: int, bytes_before: int, bytes_after: int}> $formats Totals by format.
	 * @return void
	 */
	private function format_savings( array $formats ): void {
		?>
		<div class="pixelkeep-table-scroll">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Format', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Images', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Originals', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Copies', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Smaller by', 'pixelkeep' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $formats as $format => $sums ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( self::format_name( $format ) ); ?></th>
							<td><?php echo esc_html( number_format_i18n( $sums['images'] ) ); ?></td>
							<td><?php echo esc_html( Format::bytes( $sums['bytes_before'] ) ); ?></td>
							<td><?php echo esc_html( Format::bytes( $sums['bytes_after'] ) ); ?></td>
							<td><?php echo esc_html( Format::saved_percent( $sums['bytes_before'], $sums['bytes_after'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p class="pixelkeep-muted">
			<?php
			echo esc_html(
				'off' === $this->settings->get( 'delivery' )
					? __( 'Delivery is off, so visitors still download the originals. Copies are extra files, so they do not count as space saved.', 'pixelkeep' )
					: __( 'Browsers that support a format can download its copy instead of the original. Copies are extra files, so they do not count as space saved.', 'pixelkeep' )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Prints the ten most recently processed images.
	 *
	 * @return void
	 */
	private function recent_items(): void {
		$rows = $this->items->recent_attachments( 10 );
		if ( array() === $rows ) {
			echo '<p class="pixelkeep-muted">' . esc_html__( 'Nothing has been processed yet.', 'pixelkeep' ) . '</p>';
			return;
		}
		?>
		<div class="pixelkeep-table-scroll">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Image', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Before', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'After', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Saved', 'pixelkeep' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Date', 'pixelkeep' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$id     = (int) $row['attachment_id'];
						$before = (int) $row['bytes_before'];
						$after  = (int) $row['bytes_after'];
						$link   = get_edit_post_link( $id );
						?>
						<tr>
							<td>
								<?php if ( null !== $link && '' !== $link ) : ?>
									<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( get_the_title( $id ) ); ?></a>
								<?php else : ?>
									<?php echo esc_html( get_the_title( $id ) ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( Format::bytes( $before ) ); ?></td>
							<td><?php echo esc_html( Format::bytes( $after ) ); ?></td>
							<td><?php echo esc_html( Format::saved_percent( $before, $after ) ); ?></td>
							<td><?php echo esc_html( Format::date( (string) $row['updated_at'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Prints which engines work and what they can encode.
	 *
	 * @return void
	 */
	private function engine_status(): void {
		$capabilities = $this->capabilities->all();
		$engine       = (string) $this->settings->get( 'engine' );
		$active       = '';
		if ( 'gd' !== $engine && $this->capabilities->imagick_usable() ) {
			$active = 'Imagick';
		} elseif ( 'imagick' !== $engine && $this->capabilities->gd_usable() ) {
			$active = 'GD';
		}
		?>
		<p>
			<?php if ( '' !== $active ) : ?>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: Engine name. */
						__( 'Active engine: %s', 'pixelkeep' ),
						$active
					)
				);
				?>
			<?php else : ?>
				<strong><?php esc_html_e( 'No engine is available. Images will not be changed.', 'pixelkeep' ); ?></strong>
			<?php endif; ?>
		</p>
		<div class="pixelkeep-table-scroll">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Format', 'pixelkeep' ); ?></th>
						<th scope="col">Imagick</th>
						<th scope="col">GD</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( Capabilities::FORMATS as $format ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( strtoupper( $format ) ); ?></th>
							<td><?php echo esc_html( $capabilities['imagick']['encode'][ $format ] ? __( 'Yes', 'pixelkeep' ) : __( 'No', 'pixelkeep' ) ); ?></td>
							<td><?php echo esc_html( $capabilities['gd']['encode'][ $format ] ? __( 'Yes', 'pixelkeep' ) : __( 'No', 'pixelkeep' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Prints the compatibility checklist, based on checks that really ran.
	 *
	 * @return void
	 */
	private function checklist(): void {
		$uploads_ok = wp_is_writable( Paths::uploads_base() );
		$limit      = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$megapixels = $limit > 0 ? (int) floor( $limit / 7.2 / 1000000 ) : 0;
		$cron_off   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$items = array(
			array(
				$this->capabilities->has_engine(),
				$this->capabilities->has_engine() ? __( 'An image engine passed its encoding test.', 'pixelkeep' ) : __( 'No image engine passed its encoding test.', 'pixelkeep' ),
			),
			array(
				$uploads_ok,
				$uploads_ok ? __( 'The uploads folder is writable.', 'pixelkeep' ) : __( 'The uploads folder is not writable.', 'pixelkeep' ),
			),
			array(
				! $this->backups->needs_server_rules(),
				$this->backups->needs_server_rules() ? __( 'Backups can be opened from the web. See the notice above.', 'pixelkeep' ) : __( 'Backups are blocked from the web.', 'pixelkeep' ),
			),
			array(
				! $cron_off,
				$cron_off ? __( 'WP-Cron is off. Background work needs a system cron calling wp-cron.php.', 'pixelkeep' ) : __( 'WP-Cron is on, so background work can resume by itself.', 'pixelkeep' ),
			),
			array(
				function_exists( 'exif_read_data' ),
				function_exists( 'exif_read_data' ) ? __( 'The PHP exif extension is available.', 'pixelkeep' ) : __( 'The PHP exif extension is missing, so WordPress cannot rotate photos at upload.', 'pixelkeep' ),
			),
			array(
				$limit < 0 || $megapixels >= 12,
				$limit < 0 ? __( 'PHP has no memory limit.', 'pixelkeep' ) : sprintf(
					/* translators: %d: Megapixels. */
					__( 'PHP memory allows images up to about %d megapixels.', 'pixelkeep' ),
					$megapixels
				),
			),
		);

		echo '<ul class="pixelkeep-checklist">';
		foreach ( $items as $item ) {
			printf(
				'<li class="pixelkeep-checklist__item pixelkeep-checklist__item--%1$s"><span class="dashicons dashicons-%2$s" aria-hidden="true"></span><span class="screen-reader-text">%3$s</span> %4$s</li>',
				$item[0] ? 'pass' : 'warn',
				$item[0] ? 'yes-alt' : 'warning',
				esc_html( $item[0] ? __( 'Passed:', 'pixelkeep' ) : __( 'Needs attention:', 'pixelkeep' ) ),
				esc_html( $item[1] )
			);
		}
		echo '</ul>';
	}
}
