<?php
/**
 * Per-attachment post meta.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's post meta.
 */
final class AttachmentState {

	public const META_STATE    = '_pixelkeep';
	public const META_STATUS   = '_pixelkeep_status';
	public const META_RUN      = '_pixelkeep_run';
	public const META_ATTEMPTS = '_pixelkeep_attempts';

	public const META_CONVERT_STATUS = '_pixelkeep_convert_status';
	public const META_CONVERTED      = '_pixelkeep_converted';
	public const META_HAS_WEBP       = '_pixelkeep_webp';
	public const META_HAS_AVIF       = '_pixelkeep_avif';

	/**
	 * Returns the stored state.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	public function get( int $id ): array {
		$state = get_post_meta( $id, self::META_STATE, true );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Stores the state and keeps the filterable status key in sync.
	 *
	 * @param int                  $id    Attachment ID.
	 * @param array<string, mixed> $state State to store.
	 * @return void
	 */
	public function save( int $id, array $state ): void {
		update_post_meta( $id, self::META_STATE, $state );
		if ( isset( $state['status'] ) && is_string( $state['status'] ) ) {
			$this->set_status( $id, $state['status'] );
		}
	}

	/**
	 * Returns the status, or an empty string for an image never processed.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	public function status( int $id ): string {
		return (string) get_post_meta( $id, self::META_STATUS, true );
	}

	/**
	 * Sets the status.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $status New status.
	 * @return void
	 */
	public function set_status( int $id, string $status ): void {
		update_post_meta( $id, self::META_STATUS, $status );
	}

	/**
	 * Drops cached meta, so a long-running worker sees what other processes wrote.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public function refresh( int $id ): void {
		wp_cache_delete( $id, 'post_meta' );
	}
}
