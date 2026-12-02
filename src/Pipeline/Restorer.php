<?php
/**
 * Restores attachments from backup.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Pipeline;

use PixelKeep\Engine\EditorRegistry;
use PixelKeep\Storage\AttachmentState;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\Derivatives;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LogRepository;
use PixelKeep\Storage\Stats;
use PixelKeep\Support\Paths;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Copies the master back and regenerates sub-sizes with stock WordPress output.
 */
final class Restorer {

	/**
	 * Whether a restore is running, so the regeneration does not queue a new optimization.
	 *
	 * @var bool
	 */
	private bool $restoring = false;

	/**
	 * Builds the restorer.
	 *
	 * @param AttachmentState $state   Attachment meta.
	 * @param BackupManager   $backups Backups.
	 * @param ItemsRepository $items   Records table.
	 * @param Stats           $stats   Totals.
	 * @param LogRepository   $log     Activity log.
	 * @param EditorRegistry  $editors Editor registration.
	 * @param Derivatives     $derivatives WebP and AVIF copies.
	 */
	public function __construct(
		private readonly AttachmentState $state,
		private readonly BackupManager $backups,
		private readonly ItemsRepository $items,
		private readonly Stats $stats,
		private readonly LogRepository $log,
		private readonly EditorRegistry $editors,
		private readonly Derivatives $derivatives
	) {}

	/**
	 * Whether a restore is in progress in this request.
	 *
	 * @return bool
	 */
	public function is_restoring(): bool {
		return $this->restoring;
	}

	/**
	 * Returns attachments that can be restored.
	 *
	 * @param int $after_id Exclusive lower bound.
	 * @param int $limit    Maximum IDs.
	 * @return int[]
	 */
	public function restorable_ids( int $after_id, int $limit ): array {
		return $this->items->attachments_with_backup( $after_id, $limit );
	}

	/**
	 * Whether an attachment has a backup on disk to restore from.
	 *
	 * @param int $id Attachment ID.
	 * @return bool
	 */
	public function can_restore( int $id ): bool {
		$record = $this->state->get( $id )['backup'] ?? null;
		return is_array( $record ) && null !== $this->backups->absolute_path( $record );
	}

	/**
	 * Restores one attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return OptimizeResult
	 */
	public function restore( int $id ): OptimizeResult {
		$state  = $this->state->get( $id );
		$record = $state['backup'] ?? null;
		if ( ! is_array( $record ) ) {
			return $this->fail( $id, 'no_backup' );
		}
		if ( ! $this->backups->verify( $record ) ) {
			return $this->fail( $id, 'backup_corrupt' );
		}

		$backup = $this->backups->absolute_path( $record );
		$master = Paths::uploads_base() . '/' . ltrim( (string) $record['master'], '/' );
		if ( null === $backup || ! Paths::is_inside( $master ) ) {
			return $this->fail( $id, 'restore_failed' );
		}

		$old_meta  = $this->attachment_meta( $id );
		$old_files = $this->derived_files( $id, $old_meta );

		$before = $this->items->attachment_totals( $id );

		$partial = $master . '.pixelkeep-restore';
		if ( ! copy( $backup, $partial ) ) {
			return $this->fail( $id, 'restore_failed' );
		}
		if ( hash_file( 'sha256', $partial ) !== ( $record['sha256'] ?? '' ) || ! Paths::replace_file( $partial, $master ) ) {
			wp_delete_file( $partial );
			return $this->fail( $id, 'restore_failed' );
		}
		clearstatcache();

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		update_attached_file( $id, $master );

		$this->restoring = true;
		try {
			$new_meta = $this->editors->with_core_editors( static fn() => wp_create_image_subsizes( $master, $id ) );
		} catch ( Throwable $e ) {
			$this->restoring = false;
			return $this->fail( $id, 'restore_failed', $e->getMessage() );
		}
		$this->restoring = false;

		if ( array() === $new_meta ) {
			return $this->fail( $id, 'restore_failed', 'Sub-sizes could not be regenerated.' );
		}

		// Other plugins may keep their own keys in the metadata.
		$core_keys = array_flip( array( 'width', 'height', 'file', 'filesize', 'sizes', 'image_meta', 'original_image' ) );
		$new_meta += array_diff_key( $old_meta, $core_keys );
		wp_update_attachment_metadata( $id, $new_meta );

		$current_files = $this->derived_files( $id, $new_meta );
		foreach ( array_diff( $old_files, $current_files, array( $master ) ) as $stale ) {
			if ( is_file( $stale ) && Paths::is_inside( $stale ) ) {
				wp_delete_file( $stale );
			}
		}

		$this->stats->apply( $this->items->replace( $id, $this->build_rows( $id, $master, $new_meta, (string) $record['path'], (string) $record['sha256'] ) ) );

		$master_bytes = (int) filesize( $master );

		$this->derivatives->delete_all( $id );
		$state = $this->state->get( $id );

		$state['status']       = OptimizeResult::RESTORED;
		$state['error_code']   = '';
		$state['master']       = Paths::relative( $master );
		$state['master_bytes'] = $master_bytes;
		$state['updated_at']   = current_time( 'mysql', true );
		unset( $state['baseline'], $state['settings_hash'], $state['fingerprint'], $state['methods'], $state['master_optimized'], $state['committing'] );
		$this->state->save( $id, $state );

		$this->log->write( 'info', 'restored', $id );

		$result = new OptimizeResult( $id, OptimizeResult::RESTORED, '', $before['after'], $master_bytes );

		/**
		 * Fires after an attachment was restored.
		 *
		 * @param int            $id     Attachment ID.
		 * @param OptimizeResult $result Outcome.
		 */
		do_action( 'pixelkeep_after_restore', $id, $result );

		return $result;
	}

	/**
	 * Returns an attachment's metadata, which may be missing keys or absent altogether.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function attachment_meta( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Lists the files generated for an attachment, including the main file.
	 *
	 * @param int                  $id   Attachment ID.
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return string[]
	 */
	private function derived_files( int $id, array $meta ): array {
		$file = (string) get_attached_file( $id );
		if ( '' === $file ) {
			return array();
		}
		$dir   = dirname( $file );
		$files = array( $file );
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = $dir . '/' . wp_basename( (string) $size['file'] );
			}
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * Builds the record rows for a restored attachment.
	 *
	 * @param int                  $id          Attachment ID.
	 * @param string               $master      Master path.
	 * @param array<string, mixed> $meta        Attachment metadata.
	 * @param string               $backup_path Backup path to keep on the master's row.
	 * @param string               $checksum    Master checksum.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_rows( int $id, string $master, array $meta, string $backup_path, string $checksum ): array {
		$file   = (string) get_attached_file( $id );
		$dir    = dirname( $file );
		$format = str_replace( 'image/', '', (string) get_post_mime_type( $id ) );

		$entries = array();
		if ( $file !== $master ) {
			$entries['original'] = $master;
		}
		$entries['full'] = $file;
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $name => $size ) {
			if ( ! empty( $size['file'] ) ) {
				$entries[ (string) $name ] = $dir . '/' . wp_basename( (string) $size['file'] );
			}
		}

		$rows = array();
		foreach ( $entries as $name => $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			$bytes     = (int) filesize( $path );
			$dims      = wp_getimagesize( $path );
			$width     = false === $dims ? 0 : (int) $dims[0];
			$height    = false === $dims ? 0 : (int) $dims[1];
			$is_master = $path === $master;

			$rows[] = array(
				'size_name'    => (string) $name,
				'format'       => $format,
				'bytes_before' => $bytes,
				'bytes_after'  => $bytes,
				'w_before'     => $width,
				'h_before'     => $height,
				'w_after'      => $width,
				'h_after'      => $height,
				'method'       => 'restore',
				'quality'      => null,
				'status'       => OptimizeResult::RESTORED,
				'error_code'   => '',
				'backup_path'  => $is_master ? $backup_path : '',
				'checksum'     => $is_master ? $checksum : (string) hash_file( 'sha256', $path ),
			);
		}
		return $rows;
	}

	/**
	 * Logs a failed restore without changing the attachment's status.
	 *
	 * @param int    $id     Attachment ID.
	 * @param string $code   Error code.
	 * @param string $detail Technical detail.
	 * @return OptimizeResult
	 */
	private function fail( int $id, string $code, string $detail = '' ): OptimizeResult {
		$this->log->write( 'error', $code, $id, $detail );
		return new OptimizeResult( $id, OptimizeResult::FAILED, $code );
	}
}
