<?php
/**
 * Network settings screen.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin\Pages;

use PixelKeep\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sets the defaults for every site on a network. Sites can override them.
 */
final class NetworkSettingsPage {

	private const ACTION = 'pixelkeep_network_settings';

	/**
	 * Builds the page.
	 *
	 * @param Settings     $settings Plugin settings.
	 * @param SettingsPage $fields   Shared settings fields.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly SettingsPage $fields
	) {}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'network_admin_edit_' . self::ACTION, array( $this, 'save' ) );
	}

	/**
	 * Whether network defaults apply here, which needs network activation.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return $this->settings->is_network_managed();
	}

	/**
	 * Saves the form.
	 *
	 * @return void
	 */
	public function save(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'pixelkeep' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings::save_network() validates every value.
		$input = isset( $_POST[ Settings::OPTION ] ) ? wp_unslash( $_POST[ Settings::OPTION ] ) : array();
		$this->settings->save_network( $input );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'pixelkeep-network',
					'updated' => 'true',
				),
				network_admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render(): void {
		?>
		<div class="wrap pixelkeep-app" data-pixelkeep-settings>
			<h1><?php esc_html_e( 'PixelKeep Network Defaults', 'pixelkeep' ); ?></h1>
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only. ?>
			<?php if ( isset( $_GET['updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Network defaults saved.', 'pixelkeep' ); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Every site uses these settings unless its own Settings page says otherwise.', 'pixelkeep' ); ?></p>
			<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . self::ACTION ) ); ?>" data-pixelkeep-settings-form>
				<?php wp_nonce_field( self::ACTION ); ?>
				<?php $this->fields->render_fields( $this->settings->network_values() ); ?>
				<?php submit_button(); ?>
			</form>
			<?php $this->fields->render_backup_dialog(); ?>
		</div>
		<?php
	}
}
