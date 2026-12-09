<?php
/**
 * Plugin Name:       PixelKeep
 * Description:       Self-hosted image optimization with Imagick or GD. WebP and AVIF, backups and restore. No external APIs.
 * Version:           1.2.1
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            PixelKeep
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pixelkeep
 * Domain Path:       /languages
 *
 * @package PixelKeep
 */

defined( 'ABSPATH' ) || exit;

define( 'PIXELKEEP_VERSION', '1.2.1' );
define( 'PIXELKEEP_FILE', __FILE__ );
define( 'PIXELKEEP_DIR', plugin_dir_path( __FILE__ ) );
define( 'PIXELKEEP_URL', plugin_dir_url( __FILE__ ) );
define( 'PIXELKEEP_MIN_PHP', '8.2' );
define( 'PIXELKEEP_MIN_WP', '6.9' );

/**
 * Lists what stops this site from running the plugin.
 *
 * This file must keep parsing on old PHP versions so it can explain the problem
 * instead of causing a fatal error, which is why it has no type declarations.
 *
 * @return string[] `php`, `core` or `libraries`; empty when requirements are met.
 */
function pixelkeep_unmet_requirements() {
	$unmet = array();
	if ( version_compare( PHP_VERSION, PIXELKEEP_MIN_PHP, '<' ) ) {
		$unmet[] = 'php';
	}
	if ( version_compare( get_bloginfo( 'version' ), PIXELKEEP_MIN_WP, '<' ) ) {
		$unmet[] = 'core';
	}
	if ( ! is_readable( PIXELKEEP_DIR . 'vendor/autoload.php' ) ) {
		$unmet[] = 'libraries';
	}
	return $unmet;
}

/**
 * Explains unmet requirements in an admin notice.
 *
 * Text is only translated here, because WordPress does not allow it while plugins load.
 *
 * @return void
 */
function pixelkeep_requirements_notice() {
	// Only for people who can act on it, and only on the Plugins screen.
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! current_user_can( 'activate_plugins' ) || null === $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
		return;
	}
	$messages = array(
		'php'       => sprintf(
			/* translators: 1: Required PHP version, 2: Current PHP version. */
			__( 'PixelKeep requires PHP %1$s or newer. This site runs PHP %2$s.', 'pixelkeep' ),
			PIXELKEEP_MIN_PHP,
			PHP_VERSION
		),
		'core'      => sprintf(
			/* translators: 1: Required WordPress version, 2: Current WordPress version. */
			__( 'PixelKeep requires WordPress %1$s or newer. This site runs WordPress %2$s.', 'pixelkeep' ),
			PIXELKEEP_MIN_WP,
			get_bloginfo( 'version' )
		),
		'libraries' => __( 'PixelKeep is missing its bundled libraries. Reinstall the plugin from a release package.', 'pixelkeep' ),
	);
	foreach ( pixelkeep_unmet_requirements() as $requirement ) {
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $messages[ $requirement ] ) );
	}
}

if ( array() !== pixelkeep_unmet_requirements() ) {
	add_action( 'admin_notices', 'pixelkeep_requirements_notice' );
	add_action( 'network_admin_notices', 'pixelkeep_requirements_notice' );
	return;
}

require_once PIXELKEEP_DIR . 'vendor/autoload.php';
require_once PIXELKEEP_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

register_activation_hook( __FILE__, array( \PixelKeep\Core\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \PixelKeep\Core\Deactivator::class, 'deactivate' ) );

\PixelKeep\Core\Plugin::instance()->boot();
