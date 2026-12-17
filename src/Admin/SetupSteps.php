<?php
/**
 * First-run steps on the Overview page.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

use PixelKeep\Core\Settings;
use PixelKeep\Pipeline\Converter;
use PixelKeep\Storage\LibraryScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what is left to do after installing. Shown only on the plugin's own page.
 *
 * Once every step is done, or someone hides the list, it never comes back. Otherwise
 * each new upload would bring it back for a moment.
 */
final class SetupSteps {

	public const OPTION = 'pixelkeep_setup_done';

	/**
	 * Builds the list.
	 *
	 * @param Settings       $settings  Plugin settings.
	 * @param LibraryScanner $scanner   Library queries.
	 * @param Converter      $converter Tells whether this server can write WebP.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly LibraryScanner $scanner,
		private readonly Converter $converter
	) {}

	/**
	 * Hides the list for good.
	 *
	 * @return void
	 */
	public static function finish(): void {
		update_option( self::OPTION, '1', false );
	}

	/**
	 * Whether the list should be shown. Remembers when the last step is done.
	 *
	 * @return bool
	 */
	public function is_needed(): bool {
		if ( '1' === (string) get_option( self::OPTION, '' ) ) {
			return false;
		}
		foreach ( $this->steps() as $step ) {
			if ( ! $step['done'] ) {
				return true;
			}
		}
		self::finish();
		return false;
	}

	/**
	 * Returns the steps in order. WebP comes first, so optimizing creates the copies as well.
	 *
	 * @return array<string, array{title: string, text: string, done: bool, label: string, url: string}>
	 */
	public function steps(): array {
		$steps   = array();
		$scanned = null !== $this->scanner->last_scan();
		$pending = $this->scanner->counts()['pending'];
		$waiting = 0 === $pending && $this->converter->is_enabled() ? $this->scanner->count_scope( LibraryScanner::SCOPE_CONVERT ) : 0;

		if ( $this->converter->can_encode( 'webp' ) ) {
			$steps['webp'] = array(
				'title' => __( 'Turn on WebP copies', 'pixelkeep' ),
				'text'  => __( 'Most photos get smaller as WebP. Browsers that cannot show it still get your original.', 'pixelkeep' ),
				'done'  => $this->settings->flag( 'convert_webp' ),
				'label' => __( 'Open Settings', 'pixelkeep' ),
				'url'   => admin_url( 'admin.php?page=' . Menu::SLUG_SETTINGS . '#pixelkeep-formats' ),
			);
		}

		$steps['scan'] = array(
			'title' => __( 'Scan the Media Library', 'pixelkeep' ),
			'text'  => __( 'Counts the images that can be optimized. Scanning changes nothing.', 'pixelkeep' ),
			'done'  => $scanned,
			'label' => __( 'Scan library', 'pixelkeep' ),
			'url'   => '',
		);

		$steps['optimize'] = array(
			'title' => __( 'Optimize your existing images', 'pixelkeep' ),
			'text'  => $waiting > 0
				? __( 'Your images are optimized. Their WebP or AVIF copies still need to be created.', 'pixelkeep' )
				: __( 'Runs in the background, so you can close the page.', 'pixelkeep' ),
			'done'  => $scanned && 0 === $pending && 0 === $waiting,
			'label' => $waiting > 0 ? __( 'Open Format Conversion', 'pixelkeep' ) : __( 'Open Bulk Optimization', 'pixelkeep' ),
			'url'   => admin_url( 'admin.php?page=' . ( $waiting > 0 ? Menu::SLUG_CONVERT : Menu::SLUG_BULK ) ),
		);

		return $steps;
	}

	/**
	 * Prints the list.
	 *
	 * @return void
	 */
	public function render(): void {
		$next = true;
		?>
		<div class="pixelkeep-card pixelkeep-setup">
			<div class="pixelkeep-setup__head">
				<h2><?php esc_html_e( 'Get started', 'pixelkeep' ); ?></h2>
				<button type="button" class="button-link" data-pixelkeep-hide-setup><?php esc_html_e( 'Hide these steps', 'pixelkeep' ); ?></button>
			</div>
			<ol class="pixelkeep-setup__list">
				<?php foreach ( $this->steps() as $name => $step ) : ?>
					<li class="pixelkeep-setup__step<?php echo $step['done'] ? ' pixelkeep-setup__step--done' : ''; ?>" data-setup-step="<?php echo esc_attr( $name ); ?>">
						<span class="dashicons dashicons-<?php echo $step['done'] ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
						<div class="pixelkeep-setup__text">
							<strong><?php echo esc_html( $step['title'] ); ?></strong>
							<?php if ( $step['done'] ) : ?>
								<span class="screen-reader-text"><?php esc_html_e( 'Done', 'pixelkeep' ); ?></span>
							<?php else : ?>
								<p><?php echo esc_html( $step['text'] ); ?></p>
							<?php endif; ?>
						</div>
						<?php
						if ( ! $step['done'] ) {
							$button = $next ? 'button button-primary' : 'button';
							$next   = false;
							if ( '' === $step['url'] ) {
								printf( '<button type="button" class="%1$s" data-pixelkeep-scan>%2$s</button>', esc_attr( $button ), esc_html( $step['label'] ) );
							} else {
								printf( '<a class="%1$s" href="%2$s">%3$s</a>', esc_attr( $button ), esc_url( $step['url'] ), esc_html( $step['label'] ) );
							}
						}
						?>
					</li>
				<?php endforeach; ?>
			</ol>
		</div>
		<?php
	}
}
