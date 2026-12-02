<?php
/**
 * Plugin deactivation.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Core;

use PixelKeep\Delivery\RewriteRules;
use PixelKeep\Queue\BulkRun;
use PixelKeep\Queue\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Stops background work. Never touches images, backups, tables or settings.
 */
final class Deactivator {

	/**
	 * Deactivation hook callback.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		$plugin = Plugin::instance();
		$plugin->get( BulkRun::class )->pause();
		$plugin->get( Jobs::class )->unschedule_all();
		$plugin->get( RewriteRules::class )->remove();
	}
}
