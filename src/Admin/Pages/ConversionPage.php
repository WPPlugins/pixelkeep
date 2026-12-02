<?php
/**
 * Format Conversion screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Admin\Menu;
use PixelKeep\Admin\ProgressCard;
use PixelKeep\Core\Settings;
use PixelKeep\Delivery\PictureRewriter;
use PixelKeep\Delivery\RewriteRules;
use PixelKeep\Engine\BinaryRunner;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Queue\BulkRun;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Shows which formats work here, converts the library, and explains how copies are delivered.
 */
final class ConversionPage {

	/**
	 * Builds the page.
	 *
	 * @param Settings        $settings     Plugin settings.
	 * @param Capabilities    $capabilities Server capabilities.
	 * @param LibraryScanner  $scanner      Library queries.
	 * @param ItemsRepository $items        Records table.
	 * @param BulkRun         $bulk         Bulk run state.
	 * @param RewriteRules    $rules        Server rules.
	 * @param PictureRewriter $picture      Picture delivery.
	 * @param BinaryRunner    $binaries     Local programs.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Capabilities $capabilities,
		private readonly LibraryScanner $scanner,
		private readonly ItemsRepository $items,
		private readonly BulkRun $bulk,
		private readonly RewriteRules $rules,
		private readonly PictureRewriter $picture,
		private readonly BinaryRunner $binaries
	) {}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$progress = $this->bulk->progress();
		$pending  = $this->scanner->count_scope( LibraryScanner::SCOPE_CONVERT );
		$counts   = $this->scanner->counts();
		$enabled  = $this->settings->flag( 'convert_webp' ) || $this->settings->flag( 'convert_avif' );
		?>
		<div class="wrap pixelkeep-app" data-pixelkeep-bulk data-start-path="/convert/start" data-estimate-path="/convert/estimate" data-pending-key="convert_total">
			<h1><?php esc_html_e( 'Format Conversion', 'pixelkeep' ); ?></h1>

			<div class="pixelkeep-tiles">
				<?php
				$this->tile( __( 'Images in library', 'pixelkeep' ), number_format_i18n( (int) $counts['total'] ) );
				$this->tile( __( 'With WebP', 'pixelkeep' ), number_format_i18n( $this->items->count_images_with_format( 'webp' ) ) );
				$this->tile( __( 'With AVIF', 'pixelkeep' ), number_format_i18n( $this->items->count_images_with_format( 'avif' ) ) );
				$this->tile( __( 'Waiting', 'pixelkeep' ), $enabled ? number_format_i18n( $pending ) : __( 'Formats off', 'pixelkeep' ) );
				?>
			</div>

			<div class="pixelkeep-card">
				<h2><?php esc_html_e( 'Formats', 'pixelkeep' ); ?></h2>
				<ul class="pixelkeep-checklist">
					<?php
					$this->format_line( 'webp', 'WebP' );
					$this->format_line( 'avif', 'AVIF' );
					?>
				</ul>
				<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS ) ); ?>"><?php esc_html_e( 'Change formats in Settings', 'pixelkeep' ); ?></a></p>
				<p class="pixelkeep-actions">
					<button type="button" class="button button-primary" data-pixelkeep-start data-blocked="<?php echo $enabled ? '0' : '1'; ?>" <?php disabled( ! $enabled || 0 === $pending ); ?>><?php esc_html_e( 'Convert images', 'pixelkeep' ); ?></button>
				</p>
				<?php if ( ! $enabled ) : ?>
					<p class="pixelkeep-muted"><?php esc_html_e( 'Turn on WebP or AVIF in Settings to convert your images.', 'pixelkeep' ); ?></p>
				<?php endif; ?>
				<p class="pixelkeep-muted"><?php esc_html_e( 'A copy is only kept if it is smaller than the file it stands in for. Your originals are never changed here. Restored and skipped images are left out.', 'pixelkeep' ); ?></p>
			</div>

			<?php ProgressCard::render( (string) $progress['status'] ); ?>

			<div class="pixelkeep-card">
				<h2><?php esc_html_e( 'Delivery', 'pixelkeep' ); ?></h2>
				<?php $this->delivery_status(); ?>
			</div>

			<dialog class="pixelkeep-dialog pixelkeep-app" data-pixelkeep-confirm aria-labelledby="pixelkeep-convert-title">
				<h2 id="pixelkeep-convert-title"><?php esc_html_e( 'Start converting?', 'pixelkeep' ); ?></h2>
				<dl class="pixelkeep-definition">
					<dt><?php esc_html_e( 'Images', 'pixelkeep' ); ?></dt>
					<dd data-confirm-count>&hellip;</dd>
					<dt><?php esc_html_e( 'Estimated savings', 'pixelkeep' ); ?></dt>
					<dd data-confirm-estimate><?php esc_html_e( 'Measuring a sample…', 'pixelkeep' ); ?></dd>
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
	 * Prints a stat tile.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return void
	 */
	private function tile( string $label, string $value ): void {
		printf(
			'<div class="pixelkeep-tile"><div class="pixelkeep-tile__label">%1$s</div><div class="pixelkeep-tile__value">%2$s</div></div>',
			esc_html( $label ),
			esc_html( $value )
		);
	}

	/**
	 * Prints whether a format is on and usable.
	 *
	 * @param string $format Format.
	 * @param string $label  Format name.
	 * @return void
	 */
	private function format_line( string $format, string $label ): void {
		$can = $this->capabilities->can_encode( 'imagick', $format ) || $this->capabilities->can_encode( 'gd', $format ) || null !== $this->binaries->tool_for_format( $format );
		$on  = $this->settings->flag( 'convert_' . $format );
		if ( ! $can ) {
			/* translators: %s: Image format. */
			$text = sprintf( __( '%s: unavailable. Neither image engine passed an encoding test on this server.', 'pixelkeep' ), $label );
		} elseif ( $on ) {
			/* translators: %s: Image format. */
			$text = sprintf( __( '%s: on. New uploads get a copy automatically.', 'pixelkeep' ), $label );
		} else {
			/* translators: %s: Image format. */
			$text = sprintf( __( '%s: off. This server can create it.', 'pixelkeep' ), $label );
		}
		printf(
			'<li class="pixelkeep-checklist__item"><span class="dashicons dashicons-%1$s" aria-hidden="true"></span> %2$s</li>',
			$can && $on ? 'yes-alt' : 'minus',
			esc_html( $text )
		);
	}

	/**
	 * Explains the current delivery method and what, if anything, is left to do.
	 *
	 * @return void
	 */
	private function delivery_status(): void {
		$mode = (string) $this->settings->get( 'delivery' );

		if ( 'off' === $mode ) {
			echo '<p>' . esc_html__( 'Off. Copies are created but not served.', 'pixelkeep' ) . '</p>';
			return;
		}

		if ( 'picture' === $mode ) {
			if ( 'performance_lab' === $this->picture->conflict() ) {
				echo '<p><strong>' . esc_html__( 'Standing down.', 'pixelkeep' ) . '</strong> ' . esc_html__( 'Performance Lab\'s Modern Image Formats is active and also rewrites images. Deactivate one of them.', 'pixelkeep' ) . '</p>';
				return;
			}
			if ( $this->settings->flag( 'delivery_full_page' ) ) {
				echo '<p>' . esc_html__( 'Picture elements, on the whole page. Media Library images get WebP and AVIF sources wherever they appear, including in themes and page builders, and browsers that support neither load the original. No server changes needed. CSS background images are not changed.', 'pixelkeep' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Picture elements. Images in post content and featured images get WebP and AVIF sources, and browsers that support neither load the original. No server changes needed. Images printed some other way, such as by a theme or page builder, are not changed; turn on Whole page in Settings to include them.', 'pixelkeep' ) . '</p>';
			}
			return;
		}

		if ( $this->rules->server_reads_htaccess() ) {
			if ( $this->rules->are_written() ) {
				echo '<p>' . esc_html__( 'Server rules are in the uploads .htaccess file. They are removed when you change this setting or deactivate the plugin.', 'pixelkeep' ) . '</p>';
			} else {
				echo '<p><strong>' . esc_html__( 'The rules could not be written.', 'pixelkeep' ) . '</strong> ' . esc_html__( 'Make the .htaccess file in the uploads folder writable, then save the settings again.', 'pixelkeep' ) . '</p>';
			}
		} else {
			echo '<p>' . esc_html__( 'This server does not read .htaccess files, so PixelKeep cannot apply the rules itself. If it runs Nginx, add this to its configuration and reload it:', 'pixelkeep' ) . '</p>';
			echo '<pre class="pixelkeep-snippet" tabindex="0">' . esc_html( $this->rules->nginx_snippet() ) . '</pre>';
		}
		?>
		<p><strong><?php esc_html_e( 'If a CDN or page cache is in front of this site:', 'pixelkeep' ); ?></strong> <?php esc_html_e( 'it must vary its cache on the Accept header, or it may serve WebP or AVIF to browsers that cannot show them. Cloudflare only does this on some plans. If yours cannot, use picture elements instead.', 'pixelkeep' ); ?></p>
		<p class="pixelkeep-actions"><button type="button" class="button" data-pixelkeep-delivery-test><?php esc_html_e( 'Test server rules', 'pixelkeep' ); ?></button></p>
		<p data-delivery-test-result aria-live="polite"></p>
		<?php
	}
}
