<?php
/**
 * Admin notices.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\BackupManager;

defined( 'ABSPATH' ) || exit;

/**
 * Tells administrators about problems they need to act on.
 */
final class Notices {

	/**
	 * Builds the service.
	 *
	 * @param Capabilities  $capabilities Server capabilities.
	 * @param BackupManager $backups      Backups.
	 */
	public function __construct(
		private readonly Capabilities $capabilities,
		private readonly BackupManager $backups
	) {}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Prints the notices.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen    = get_current_screen();
		$screen_id = null === $screen ? '' : (string) $screen->id;

		// Only where it matters, so the dashboard and unrelated screens stay free of it.
		if ( ! $this->capabilities->has_engine() && ( str_contains( $screen_id, 'pixelkeep' ) || in_array( $screen_id, array( 'plugins', 'upload' ), true ) ) ) {
			printf(
				'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html__( 'PixelKeep cannot optimize images on this server.', 'pixelkeep' ),
				esc_html__( 'Neither Imagick nor GD is working in PHP, so no image will be changed. Ask your host to enable one of them, then recheck under PixelKeep → Tools.', 'pixelkeep' )
			);
		}

		if ( str_contains( $screen_id, 'pixelkeep' ) && $this->backups->needs_server_rules() ) {
			printf(
				'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p>',
				esc_html__( 'Backups can be opened from the web.', 'pixelkeep' ),
				esc_html__( 'They sit in a folder with a random name, but a server rule should block them. This notice goes away once they are blocked; PixelKeep → Tools → Recheck capabilities tests again.', 'pixelkeep' )
			);
			if ( $this->backups->is_nginx() ) {
				printf(
					'<p>%1$s</p><p><code>location ~* /wp-content/uploads/pixelkeep-(backups|tmp)/ { deny all; }</code></p>',
					esc_html__( 'Add this rule to your Nginx site configuration:', 'pixelkeep' )
				);
			} else {
				printf( '<p>%s</p>', esc_html__( 'Allow .htaccess files in the uploads folder, or block the pixelkeep-backups folder in your server configuration.', 'pixelkeep' ) );
			}
			echo '</div>';
		}
	}
}
