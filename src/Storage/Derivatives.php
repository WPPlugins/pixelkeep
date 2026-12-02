<?php
/**
 * WebP and AVIF copies of an attachment's files.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Storage;

use PixelKeep\Support\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks derivatives, named `file.ext.webp` and `file.ext.avif`, in the `_pixelkeep` meta.
 */
final class Derivatives {

	public const FORMATS = array( 'avif', 'webp' );

	/**
	 * Builds the store.
	 *
	 * @param AttachmentState $state Attachment meta.
	 * @param ItemsRepository $items Records table.
	 */
	public function __construct(
		private readonly AttachmentState $state,
		private readonly ItemsRepository $items
	) {}

	/**
	 * Returns the path of a file's derivative.
	 *
	 * @param string $path   Source file.
	 * @param string $format `webp` or `avif`.
	 * @return string
	 */
	public static function path_for( string $path, string $format ): string {
		return $path . '.' . $format;
	}

	/**
	 * Returns an attachment's records.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array<string, array<string, mixed>>> Format, then size name, then record.
	 */
	public function records( int $id ): array {
		$records = $this->state->get( $id )['derivatives'] ?? array();
		return is_array( $records ) ? $records : array();
	}

	/**
	 * Returns the formats an attachment has.
	 *
	 * @param int $id Attachment ID.
	 * @return string[]
	 */
	public function formats( int $id ): array {
		return array_keys( array_filter( $this->records( $id ) ) );
	}

	/**
	 * Maps source file names to the formats available for them, for delivery.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, array<int, string>> File name to formats.
	 */
	public function file_map( int $id ): array {
		$map = array();
		foreach ( $this->records( $id ) as $format => $sizes ) {
			foreach ( $sizes as $record ) {
				$map[ (string) $record['source'] ][] = (string) $format;
			}
		}
		return $map;
	}

	/**
	 * Stores the new records and the keys used by the Media Library filters.
	 *
	 * @param int                                                $id      Attachment ID.
	 * @param array<string, array<string, array<string, mixed>>> $records Records.
	 * @param array<int, array<string, mixed>>                   $rows    Rows for the records table.
	 * @return void
	 */
	public function save( int $id, array $records, array $rows ): void {
		$state                = $this->state->get( $id );
		$state['derivatives'] = $records;
		unset( $state['status'] );
		update_post_meta( $id, AttachmentState::META_STATE, $state );
		$this->items->replace_derivatives( $id, $rows );
		$this->sync_flags( $id, $records );
	}

	/**
	 * Deletes all of an attachment's derivatives and their records.
	 *
	 * Only files this plugin recorded are deleted, and only if they have the expected extension.
	 *
	 * @param int $id Attachment ID.
	 * @return void
	 */
	public function delete_all( int $id ): void {
		foreach ( $this->records( $id ) as $sizes ) {
			foreach ( $sizes as $record ) {
				$this->delete_file( (string) $record['path'] );
			}
		}

		$state = $this->state->get( $id );
		if ( isset( $state['derivatives'] ) || isset( $state['conversion'] ) ) {
			unset( $state['derivatives'], $state['conversion'], $state['status'] );
			update_post_meta( $id, AttachmentState::META_STATE, $state );
		}
		$this->items->delete_derivatives( $id );
		$this->sync_flags( $id, array() );
		delete_post_meta( $id, AttachmentState::META_CONVERTED );
		delete_post_meta( $id, AttachmentState::META_CONVERT_STATUS );
	}

	/**
	 * Deletes one derivative file, given its path relative to uploads.
	 *
	 * @param string $relative Relative path.
	 * @return void
	 */
	public function delete_file( string $relative ): void {
		$path = Paths::uploads_base() . '/' . ltrim( $relative, '/' );
		if ( preg_match( '/\.(webp|avif)$/', $path ) && is_file( $path ) && Paths::is_inside( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Keeps the per-format meta keys in step with the records.
	 *
	 * @param int                                                $id      Attachment ID.
	 * @param array<string, array<string, array<string, mixed>>> $records Records.
	 * @return void
	 */
	private function sync_flags( int $id, array $records ): void {
		$flags = array(
			'webp' => AttachmentState::META_HAS_WEBP,
			'avif' => AttachmentState::META_HAS_AVIF,
		);
		foreach ( $flags as $format => $key ) {
			if ( empty( $records[ $format ] ) ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, '1' );
			}
		}
	}
}
