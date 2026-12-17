<?php
/**
 * Settings screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Core\Settings;
use PixelKeep\Engine\BinaryRunner;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\BackupManager;

defined( 'ABSPATH' ) || exit;

/**
 * Presets first, with everything else in a collapsed advanced section.
 */
final class SettingsPage {

	private const GROUP = 'pixelkeep';

	/**
	 * Builds the page.
	 *
	 * @param Settings      $settings     Plugin settings.
	 * @param Capabilities  $capabilities Server capabilities.
	 * @param BackupManager $backups      Backups.
	 * @param BinaryRunner  $binaries     Local programs.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Capabilities $capabilities,
		private readonly BackupManager $backups,
		private readonly BinaryRunner $binaries
	) {}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_setting' ) );
	}

	/**
	 * Registers the option with the Settings API.
	 *
	 * @return void
	 */
	public function register_setting(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->settings, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		$values = $this->settings->all();
		?>
		<div class="wrap pixelkeep-app" data-pixelkeep-settings>
			<h1><?php esc_html_e( 'PixelKeep Settings', 'pixelkeep' ); ?></h1>
			<?php settings_errors(); ?>

			<form method="post" action="options.php" data-pixelkeep-settings-form>
				<?php settings_fields( self::GROUP ); ?>

				<?php if ( $this->settings->is_network_managed() ) : ?>
					<div class="pixelkeep-card">
						<h2><?php esc_html_e( 'This site', 'pixelkeep' ); ?></h2>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[site_override]" value="1" data-pixelkeep-site-override <?php checked( $this->settings->has_site_override() ); ?> />
							<?php esc_html_e( 'Use settings for this site instead of the network defaults', 'pixelkeep' ); ?>
						</label>
					</div>
				<?php endif; ?>

				<fieldset class="pixelkeep-fields" data-pixelkeep-fields>
					<legend class="screen-reader-text"><?php esc_html_e( 'Settings', 'pixelkeep' ); ?></legend>
					<?php $this->render_fields( $values ); ?>
				</fieldset>

				<?php submit_button(); ?>
			</form>

			<?php $this->render_backup_dialog(); ?>
		</div>
		<?php
	}

	/**
	 * Prints the settings fields, shared by the site and network forms.
	 *
	 * @param array<string, mixed> $values Values to show.
	 * @return void
	 */
	public function render_fields( array $values ): void {
		?>
				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'Compression preset', 'pixelkeep' ); ?></h2>
					<fieldset class="pixelkeep-presets">
						<legend class="screen-reader-text"><?php esc_html_e( 'Compression preset', 'pixelkeep' ); ?></legend>
						<?php
						$this->preset( 'lossless', $values, __( 'Lossless', 'pixelkeep' ), __( 'Removes metadata and recompresses PNG. JPEG pixels stay untouched.', 'pixelkeep' ) );
						$this->preset( 'balanced', $values, __( 'Balanced', 'pixelkeep' ), __( 'JPEG 82, WebP 80. No visible change for most photos.', 'pixelkeep' ) );
						$this->preset( 'maximum', $values, __( 'Maximum savings', 'pixelkeep' ), __( 'JPEG 70, WebP 66. Smallest files; fine detail may soften.', 'pixelkeep' ) );
						$this->preset( 'custom', $values, __( 'Custom', 'pixelkeep' ), __( 'Use the values under Advanced settings.', 'pixelkeep' ) );
						?>
					</fieldset>
				</div>

				<div class="pixelkeep-card">
					<h2><?php esc_html_e( 'General', 'pixelkeep' ); ?></h2>
					<table class="form-table" role="presentation">
						<?php
						$this->checkbox( 'auto_optimize', $values, __( 'Optimize new uploads', 'pixelkeep' ), __( 'Uploads are queued and processed in the background, never during the upload.', 'pixelkeep' ) );
						$this->backup_field( $values );
						?>
					</table>
				</div>

				<div class="pixelkeep-card" id="pixelkeep-formats">
					<h2><?php esc_html_e( 'Modern formats', 'pixelkeep' ); ?></h2>
					<table class="form-table" role="presentation">
						<?php
						$this->format_field( 'webp', 'WebP', $values );
						$this->format_field( 'avif', 'AVIF', $values );
						$this->delivery_field( $values );
						?>
					</table>
				</div>

				<details class="pixelkeep-card pixelkeep-advanced">
					<summary><?php esc_html_e( 'Advanced settings', 'pixelkeep' ); ?></summary>

					<h3><?php esc_html_e( 'Quality', 'pixelkeep' ); ?></h3>
					<table class="form-table" role="presentation">
						<?php
						$this->number( 'jpeg_quality', $values, __( 'JPEG quality', 'pixelkeep' ), 30, 100 );
						$this->checkbox( 'jpeg_lossless', $values, __( 'Lossless JPEG', 'pixelkeep' ), __( 'Only remove metadata, leaving the compressed pixels untouched.', 'pixelkeep' ) );
						$this->number( 'webp_quality', $values, __( 'WebP quality', 'pixelkeep' ), 30, 100 );
						$this->checkbox( 'webp_lossless', $values, __( 'Lossless WebP', 'pixelkeep' ), __( 'Applies to WebP copies and to uploaded WebP files. Leave this off for most sites: PNG images then get whichever copy is smaller, lossy or lossless. For photos, lossless is often larger than the JPEG, and then no copy is kept.', 'pixelkeep' ) );
						$this->number( 'avif_quality', $values, __( 'AVIF quality', 'pixelkeep' ), 20, 100 );
						$this->smart_quality_fields( $values );
						$this->number( 'min_savings', $values, __( 'Minimum savings (%)', 'pixelkeep' ), 0, 50, __( 'A new file is only kept if it is at least this much smaller.', 'pixelkeep' ) );
						$this->checkbox( 'exclude_gif', $values, __( 'Exclude GIF', 'pixelkeep' ), __( 'Leave all GIF images alone.', 'pixelkeep' ) );
						?>
					</table>

					<h3><?php esc_html_e( 'Metadata', 'pixelkeep' ); ?></h3>
					<table class="form-table" role="presentation">
						<?php
						$this->checkbox( 'strip_metadata', $values, __( 'Strip metadata', 'pixelkeep' ), __( 'GPS location is always removed, even with this off.', 'pixelkeep' ) );
						$this->checkbox( 'keep_copyright', $values, __( 'Keep copyright and author', 'pixelkeep' ) );
						$this->checkbox( 'keep_icc', $values, __( 'Keep color profile', 'pixelkeep' ), __( 'Wide-gamut profiles that cannot be converted to sRGB are always kept so colors stay correct.', 'pixelkeep' ) );
						?>
					</table>

					<h3><?php esc_html_e( 'Resize', 'pixelkeep' ); ?></h3>
					<table class="form-table" role="presentation">
						<?php
						$this->checkbox( 'resize_enabled', $values, __( 'Shrink large images', 'pixelkeep' ), __( 'Never upscales. Keeps the aspect ratio. Sizes larger than the new maximum are removed.', 'pixelkeep' ) );
						$this->number( 'resize_width', $values, __( 'Maximum width (px)', 'pixelkeep' ), 320, 12000 );
						$this->number( 'resize_height', $values, __( 'Maximum height (px)', 'pixelkeep' ), 320, 12000 );
						?>
					</table>

					<h3><?php esc_html_e( 'Processing', 'pixelkeep' ); ?></h3>
					<table class="form-table" role="presentation">
						<?php
						$this->engine_field( $values );
						$this->binary_fields( $values );
						$this->number( 'batch_size', $values, __( 'Batch size', 'pixelkeep' ), 1, 50, __( 'Images each background run claims at once.', 'pixelkeep' ) );
						$this->number( 'concurrency', $values, __( 'Concurrent runs', 'pixelkeep' ), 1, 5, __( 'Raise only if your server has spare CPU.', 'pixelkeep' ) );
						$this->number( 'max_file_mb', $values, __( 'Maximum file size (MB)', 'pixelkeep' ), 1, 512 );
						$this->number( 'timeout', $values, __( 'Timeout per image (seconds)', 'pixelkeep' ), 10, 600 );
						?>
					</table>

					<h3><?php esc_html_e( 'Data', 'pixelkeep' ); ?></h3>
					<table class="form-table" role="presentation">
						<?php
						$this->number( 'retention_days', $values, __( 'Delete backups after (days)', 'pixelkeep' ), 0, 3650, __( '0 keeps backups forever.', 'pixelkeep' ) );
						$this->checkbox( 'debug_log', $values, __( 'Debug log', 'pixelkeep' ), __( 'Records technical details for troubleshooting.', 'pixelkeep' ) );
						$this->checkbox( 'delete_on_uninstall', $values, __( 'Delete data on uninstall', 'pixelkeep' ), __( 'Removes tables and settings when the plugin is deleted. Images and backup files are left in place.', 'pixelkeep' ) );
						?>
					</table>
				</details>
		<?php
	}

	/**
	 * Prints the backup confirmation dialog, shared by the site and network forms.
	 *
	 * @return void
	 */
	public function render_backup_dialog(): void {
		?>
		<dialog class="pixelkeep-dialog pixelkeep-app" data-pixelkeep-backup-dialog aria-labelledby="pixelkeep-backup-title">
			<h2 id="pixelkeep-backup-title"><?php esc_html_e( 'Turn off backups?', 'pixelkeep' ); ?></h2>
			<p><?php esc_html_e( 'Images optimized from now on cannot be restored. Their originals are replaced for good. Existing backups stay in place.', 'pixelkeep' ); ?></p>
			<p class="pixelkeep-actions">
				<button type="button" class="button" data-dialog-close><?php esc_html_e( 'Keep backups on', 'pixelkeep' ); ?></button>
				<button type="button" class="button button-primary" data-backup-confirm><?php esc_html_e( 'Turn off backups', 'pixelkeep' ); ?></button>
			</p>
		</dialog>
		<?php
	}

	/**
	 * Prints the local program rows, disabled with a reason when they cannot be used here.
	 *
	 * @param array<string, mixed> $values Current settings.
	 * @return void
	 */
	private function binary_fields( array $values ): void {
		$found    = array_keys( array_filter( $this->capabilities->all()['binaries'] ) );
		$runnable = ! empty( $this->capabilities->all()['functions']['proc_open'] );
		$usable   = $runnable && array() !== $found;
		$pngquant = $usable && in_array( 'pngquant', $found, true );
		?>
		<tr>
			<th scope="row"><label for="pixelkeep-use_binaries"><?php esc_html_e( 'Use local programs', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="checkbox" id="pixelkeep-use_binaries" name="<?php echo esc_attr( Settings::OPTION ); ?>[use_binaries]" value="1" <?php checked( ! empty( $values['use_binaries'] ) && $usable ); ?> <?php disabled( ! $usable ); ?> />
				<p class="description">
					<?php
					if ( ! $runnable ) {
						esc_html_e( 'Unavailable: PHP is not allowed to start programs on this server (proc_open is disabled).', 'pixelkeep' );
					} elseif ( array() === $found ) {
						esc_html_e( 'Unavailable: none of pngquant, oxipng, jpegoptim, cwebp or avifenc was found on this server.', 'pixelkeep' );
					} else {
						echo esc_html(
							sprintf(
								/* translators: %s: List of programs. */
								__( 'Often gives smaller files. Runs on your server only. Found: %s', 'pixelkeep' ),
								implode( ', ', $found )
							)
						);
					}
					?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="pixelkeep-png_lossy"><?php esc_html_e( 'Lossy PNG', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="checkbox" id="pixelkeep-png_lossy" name="<?php echo esc_attr( Settings::OPTION ); ?>[png_lossy]" value="1" <?php checked( ! empty( $values['png_lossy'] ) && $pngquant ); ?> <?php disabled( ! $pngquant ); ?> />
				<p class="description">
					<?php
					if ( $pngquant ) {
						esc_html_e( 'Reduces PNG colors with pngquant, keeping transparency. Needs local programs turned on. Much smaller files, but no longer pixel-identical.', 'pixelkeep' );
					} else {
						esc_html_e( 'Unavailable: this needs pngquant on this server. PNG stays lossless.', 'pixelkeep' );
					}
					?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="pixelkeep-png_quality"><?php esc_html_e( 'Lossy PNG quality', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="number" class="small-text" id="pixelkeep-png_quality" name="<?php echo esc_attr( Settings::OPTION ); ?>[png_quality]" value="<?php echo esc_attr( (string) $values['png_quality'] ); ?>" min="40" max="100" <?php disabled( ! $pngquant ); ?> />
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints a preset choice.
	 *
	 * @param string               $value       Preset value.
	 * @param array<string, mixed> $values      Current settings.
	 * @param string               $label       Label.
	 * @param string               $description Description.
	 * @return void
	 */
	private function preset( string $value, array $values, string $label, string $description ): void {
		?>
		<label class="pixelkeep-preset">
			<input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[preset]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $values['preset'], $value ); ?> />
			<span>
				<strong><?php echo esc_html( $label ); ?></strong>
				<span class="pixelkeep-muted"><?php echo esc_html( $description ); ?></span>
			</span>
		</label>
		<?php
	}

	/**
	 * Prints a checkbox row.
	 *
	 * @param string               $key         Setting name.
	 * @param array<string, mixed> $values      Current settings.
	 * @param string               $label       Label.
	 * @param string               $description Optional help.
	 * @return void
	 */
	private function checkbox( string $key, array $values, string $label, string $description = '' ): void {
		$id = 'pixelkeep-' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( ! empty( $values[ $key ] ) ); ?> />
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints a number row.
	 *
	 * @param string               $key         Setting name.
	 * @param array<string, mixed> $values      Current settings.
	 * @param string               $label       Label.
	 * @param int                  $min         Minimum.
	 * @param int                  $max         Maximum.
	 * @param string               $description Optional help.
	 * @return void
	 */
	private function number( string $key, array $values, string $label, int $min, int $max, string $description = '' ): void {
		$id = 'pixelkeep-' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="number" class="small-text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $values[ $key ] ); ?>" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" />
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the backup row, with a no-JavaScript confirmation.
	 *
	 * @param array<string, mixed> $values Current settings.
	 * @return void
	 */
	private function backup_field( array $values ): void {
		?>
		<tr>
			<th scope="row"><label for="pixelkeep-backup"><?php esc_html_e( 'Back up originals', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="checkbox" id="pixelkeep-backup" name="<?php echo esc_attr( Settings::OPTION ); ?>[backup]" value="1" <?php checked( ! empty( $values['backup'] ) ); ?> data-was-on="<?php echo ! empty( $values['backup'] ) ? '1' : '0'; ?>" />
				<input type="hidden" name="<?php echo esc_attr( Settings::OPTION ); ?>[confirm_disable_backup]" value="" data-backup-confirm-field />
				<p class="description"><?php esc_html_e( 'Keeps a copy of each original so it can be restored exactly.', 'pixelkeep' ); ?></p>
				<?php if ( $this->backups->needs_server_rules() ) : ?>
					<p class="description"><?php esc_html_e( 'Backups can currently be opened from the web. See the notice at the top of this page.', 'pixelkeep' ); ?></p>
				<?php endif; ?>
				<noscript>
					<p>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[confirm_disable_backup]" value="1" />
							<?php esc_html_e( 'I understand that turning off backups means optimized images cannot be restored.', 'pixelkeep' ); ?>
						</label>
					</p>
				</noscript>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints a format's switch, disabled with a reason when this server cannot encode it.
	 *
	 * @param string               $format Format.
	 * @param string               $label  Format name.
	 * @param array<string, mixed> $values Current settings.
	 * @return void
	 */
	private function format_field( string $format, string $label, array $values ): void {
		$key       = 'convert_' . $format;
		$id        = 'pixelkeep-' . $key;
		$available = $this->capabilities->can_encode( 'imagick', $format ) || $this->capabilities->can_encode( 'gd', $format ) || null !== $this->binaries->tool_for_format( $format );
		?>
		<tr>
			<th scope="row">
				<label for="<?php echo esc_attr( $id ); ?>">
					<?php
					/* translators: %s: Image format. */
					echo esc_html( sprintf( __( 'Create %s copies', 'pixelkeep' ), $label ) );
					?>
				</label>
			</th>
			<td>
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( Settings::OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( ! empty( $values[ $key ] ) && $available ); ?> <?php disabled( ! $available ); ?> />
				<p class="description">
					<?php
					if ( $available ) {
						esc_html_e( 'Created in the background beside each file. Your originals are not changed.', 'pixelkeep' );
					} else {
						esc_html_e( 'Unavailable: neither image engine passed an encoding test for this format on this server.', 'pixelkeep' );
					}
					?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the delivery choice.
	 *
	 * @param array<string, mixed> $values Current settings.
	 * @return void
	 */
	private function delivery_field( array $values ): void {
		?>
		<tr>
			<th scope="row"><label for="pixelkeep-delivery"><?php esc_html_e( 'Delivery', 'pixelkeep' ); ?></label></th>
			<td>
				<select id="pixelkeep-delivery" name="<?php echo esc_attr( Settings::OPTION ); ?>[delivery]">
					<option value="picture" <?php selected( $values['delivery'], 'picture' ); ?>><?php esc_html_e( 'Picture elements (recommended)', 'pixelkeep' ); ?></option>
					<option value="rewrite" <?php selected( $values['delivery'], 'rewrite' ); ?>><?php esc_html_e( 'Server rules', 'pixelkeep' ); ?></option>
					<option value="off" <?php selected( $values['delivery'], 'off' ); ?>><?php esc_html_e( 'Off', 'pixelkeep' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Picture elements need no server changes and work behind any cache. Server rules work at the server instead; see Format Conversion.', 'pixelkeep' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="pixelkeep-delivery_full_page"><?php esc_html_e( 'Whole page', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="checkbox" id="pixelkeep-delivery_full_page" name="<?php echo esc_attr( Settings::OPTION ); ?>[delivery_full_page]" value="1" <?php checked( ! empty( $values['delivery_full_page'] ) ); ?> />
				<p class="description"><?php esc_html_e( 'With picture elements, also handle images that themes, page builders and templates print outside post content. Off: only post content and featured images.', 'pixelkeep' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the smart quality rows, disabled with a reason when this server cannot support them.
	 *
	 * @param array<string, mixed> $values Current settings.
	 * @return void
	 */
	private function smart_quality_fields( array $values ): void {
		$capabilities = $this->capabilities->all();
		$available    = 'gd' !== $values['engine'] && $this->capabilities->imagick_usable() && ! empty( $capabilities['imagick']['has_metric'] );
		?>
		<tr>
			<th scope="row"><label for="pixelkeep-smart_quality"><?php esc_html_e( 'Smart quality', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="checkbox" id="pixelkeep-smart_quality" name="<?php echo esc_attr( Settings::OPTION ); ?>[smart_quality]" value="1" <?php checked( ! empty( $values['smart_quality'] ) && $available ); ?> <?php disabled( ! $available ); ?> />
				<p class="description">
					<?php
					if ( $available ) {
						esc_html_e( 'Finds the lowest quality per image that still looks like the original, up to the quality set above. Uses more CPU.', 'pixelkeep' );
					} else {
						esc_html_e( 'Unavailable: this needs Imagick with an image comparison metric. Fixed quality is used instead.', 'pixelkeep' );
					}
					?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="pixelkeep-smart_target"><?php esc_html_e( 'Similarity target', 'pixelkeep' ); ?></label></th>
			<td>
				<input type="number" class="small-text" id="pixelkeep-smart_target" name="<?php echo esc_attr( Settings::OPTION ); ?>[smart_target]" value="<?php echo esc_attr( (string) $values['smart_target'] ); ?>" min="0.9" max="0.999" step="0.001" <?php disabled( ! $available ); ?> />
				<p class="description"><?php esc_html_e( '1 means identical. Higher values keep more quality.', 'pixelkeep' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the engine choice, disabling engines that failed their encode test.
	 *
	 * @param array<string, mixed> $values Current settings.
	 * @return void
	 */
	private function engine_field( array $values ): void {
		$imagick = $this->capabilities->imagick_usable();
		$gd      = $this->capabilities->gd_usable();
		?>
		<tr>
			<th scope="row"><label for="pixelkeep-engine"><?php esc_html_e( 'Image engine', 'pixelkeep' ); ?></label></th>
			<td>
				<select id="pixelkeep-engine" name="<?php echo esc_attr( Settings::OPTION ); ?>[engine]">
					<option value="auto" <?php selected( $values['engine'], 'auto' ); ?>><?php esc_html_e( 'Automatic', 'pixelkeep' ); ?></option>
					<option value="imagick" <?php selected( $values['engine'], 'imagick' ); ?> <?php disabled( ! $imagick ); ?>>
						<?php echo esc_html( $imagick ? 'Imagick' : __( 'Imagick (failed its encoding test on this server)', 'pixelkeep' ) ); ?>
					</option>
					<option value="gd" <?php selected( $values['engine'], 'gd' ); ?> <?php disabled( ! $gd ); ?>>
						<?php echo esc_html( $gd ? 'GD' : __( 'GD (failed its encoding test on this server)', 'pixelkeep' ) ); ?>
					</option>
				</select>
				<p class="description"><?php esc_html_e( 'Automatic prefers Imagick. GD cannot process animation or convert colors to sRGB.', 'pixelkeep' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
