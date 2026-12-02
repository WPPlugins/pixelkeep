<?php
/**
 * Plugin activation.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Core;

use PixelKeep\Delivery\RewriteRules;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares tables and folders. Activation always succeeds, even without an image engine.
 */
final class Activator {

	/**
	 * Activation hook callback.
	 *
	 * @return void
	 */
	public static function activate(): void {
		// When network-activated, other sites install lazily through Upgrader::maybe_upgrade().
		Upgrader::install();

		if ( false === get_option( Settings::OPTION ) && ! is_multisite() ) {
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}

		$plugin = Plugin::instance();
		$plugin->get( Capabilities::class )->refresh();
		Paths::ensure_temp_dir();
		$plugin->get( BackupManager::class )->ensure_dir();
		$plugin->get( RewriteRules::class )->sync();
	}
}
