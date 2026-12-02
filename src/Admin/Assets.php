<?php
/**
 * Admin scripts and styles.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Admin;

use PixelKeep\Api\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Loads assets only on the screens that use them. Nothing ever loads on the front end.
 */
final class Assets {

	private const HANDLE = 'pixelkeep-admin';

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues assets where needed.
	 *
	 * @param string $hook Admin page hook.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		$is_plugin_page = str_contains( $hook, 'pixelkeep' );
		$is_media_page  = in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true );
		if ( ! $is_plugin_page && ! $is_media_page ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, PIXELKEEP_URL . 'admin/css/admin.css', array(), PIXELKEEP_VERSION );
		wp_enqueue_script( self::HANDLE, PIXELKEEP_URL . 'admin/js/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), PIXELKEEP_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'pixelkeep' );
		wp_localize_script(
			self::HANDLE,
			'pixelkeepAdmin',
			array(
				'rest'         => Controller::REST_NAMESPACE,
				'pollInterval' => 3000,
			)
		);
	}
}
