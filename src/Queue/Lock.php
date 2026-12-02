<?php
/**
 * Named locks with expiry.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Queue;

use PixelKeep\Core\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables and atomic option updates have no WordPress API. Table names come from $wpdb and values go through prepare().

/**
 * Stores locks as rows in the options table.
 *
 * Uses INSERT IGNORE rather than add_option(): core's add_option() checks first and
 * then upserts, so two workers can both believe they succeeded. Only one INSERT IGNORE
 * reports an affected row. Expired locks are reclaimed with a compare-and-swap UPDATE,
 * so a crashed worker's lock can only be taken over by one process.
 */
final class Lock {

	private const PREFIX = 'pixelkeep_lock_';

	/**
	 * Builds the service.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Lock name for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public function attachment_key( int $attachment_id ): string {
		return 'attachment_' . $attachment_id;
	}

	/**
	 * Tries to take a lock.
	 *
	 * @param string   $name Lock name.
	 * @param int|null $ttl  Seconds until the lock counts as abandoned. Defaults to the job timeout plus a margin.
	 * @return string|null Token needed to release it, or null when another process holds it.
	 */
	public function acquire( string $name, ?int $ttl = null ): ?string {
		global $wpdb;

		if ( null === $ttl ) {
			/**
			 * Filters how long an attachment lock lasts before a crashed worker's lock is reclaimed.
			 *
			 * @param int $ttl Seconds.
			 */
			$ttl = (int) apply_filters( 'pixelkeep_lock_ttl', $this->settings->int( 'timeout' ) + 60 );
		}

		$key   = self::PREFIX . $name;
		$token = wp_generate_password( 16, false, false );
		$value = ( time() + $ttl ) . ':' . $token;

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key,
				$value
			)
		);
		if ( 1 === $inserted ) {
			return $token;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		if ( null === $current || (int) strtok( (string) $current, ':' ) > time() ) {
			return null;
		}

		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				$key,
				$current
			)
		);
		return 1 === $claimed ? $token : null;
	}

	/**
	 * Releases a lock, only if the token still owns it.
	 *
	 * @param string $name  Lock name.
	 * @param string $token Token from acquire().
	 * @return void
	 */
	public function release( string $name, string $token ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				self::PREFIX . $name,
				'%:' . $wpdb->esc_like( $token )
			)
		);
	}

	/**
	 * Removes every lock. Used on uninstall.
	 *
	 * @return void
	 */
	public static function purge(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) );
	}
}
