<?php
/**
 * Database schema installation and upgrades.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Core;

use PixelKeep\Admin\SetupSteps;
use PixelKeep\Storage\AttachmentState;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables and atomic option updates have no WordPress API. Table names come from $wpdb and values go through prepare().

/**
 * Keeps the plugin's tables at the current schema version.
 */
final class Upgrader {

	public const SCHEMA_VERSION = '4';
	public const VERSION_OPTION = 'pixelkeep_schema_version';

	/**
	 * Runs dbDelta when the stored schema version is out of date.
	 *
	 * Runs per site, so network-activated installs create their tables lazily.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( self::SCHEMA_VERSION !== get_option( self::VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Creates or updates the plugin's tables.
	 *
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$items   = $wpdb->prefix . 'pixelkeep_items';
		$log     = $wpdb->prefix . 'pixelkeep_log';

		dbDelta(
			"CREATE TABLE {$items} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				attachment_id bigint(20) unsigned NOT NULL,
				size_name varchar(64) NOT NULL,
				format varchar(16) NOT NULL,
				is_derivative tinyint(1) unsigned NOT NULL DEFAULT 0,
				bytes_before bigint(20) unsigned NOT NULL DEFAULT 0,
				bytes_after bigint(20) unsigned NOT NULL DEFAULT 0,
				w_before int(10) unsigned NOT NULL DEFAULT 0,
				h_before int(10) unsigned NOT NULL DEFAULT 0,
				w_after int(10) unsigned NOT NULL DEFAULT 0,
				h_after int(10) unsigned NOT NULL DEFAULT 0,
				method varchar(32) NOT NULL DEFAULT '',
				quality smallint(5) unsigned DEFAULT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				error_code varchar(64) NOT NULL DEFAULT '',
				backup_path varchar(512) NOT NULL DEFAULT '',
				checksum char(64) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY attachment_size_format (attachment_id,size_name,format),
				KEY attachment_id (attachment_id),
				KEY derivative_format (is_derivative,format),
				KEY status (status),
				KEY updated_at (updated_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				level varchar(10) NOT NULL DEFAULT 'info',
				code varchar(64) NOT NULL DEFAULT '',
				attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
				message text NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY attachment_id (attachment_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		// Sites that saved settings before network defaults existed keep them.
		if ( is_multisite() && false === get_option( Settings::OVERRIDE_OPTION ) && is_array( get_option( Settings::OPTION ) ) ) {
			update_option( Settings::OVERRIDE_OPTION, true, false );
		}

		$previous = (int) get_option( self::VERSION_OPTION, 0 );
		if ( $previous > 0 && $previous < 4 ) {
			self::upgrade_to_4();
		}

		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Lists PNG images for conversion again, because each now gets the smaller of two WebP copies.
	 *
	 * Their current copies stay in use until then. Sites already in use do not need the first-run steps.
	 *
	 * @return void
	 */
	private static function upgrade_to_4(): void {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_mime_type = 'image/png'",
				AttachmentState::META_CONVERTED
			)
		);
		foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are generated above.
					"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$placeholders})",
					array_merge( array( AttachmentState::META_CONVERTED ), $chunk )
				)
			);
			wp_cache_delete_multiple( $chunk, 'post_meta' );
		}

		if ( null !== $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}pixelkeep_items LIMIT 1" ) ) {
			SetupSteps::finish();
		}
	}
}
