<?php
/**
 * Outcome of processing one attachment.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Pipeline;

defined( 'ABSPATH' ) || exit;

/**
 * Value object returned by the optimizer and restorer.
 */
final class OptimizeResult {

	public const OPTIMIZED       = 'optimized';
	public const ALREADY_OPTIMAL = 'already_optimal';
	public const SKIPPED         = 'skipped';
	public const FAILED          = 'failed';
	public const RESTORED        = 'restored';
	public const UNCHANGED       = 'unchanged';

	/**
	 * Builds a result.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $status        One of the class constants.
	 * @param string $code          Error or skip code, empty on success.
	 * @param int    $bytes_before  Total bytes before processing.
	 * @param int    $bytes_after   Total bytes after processing.
	 */
	public function __construct(
		public readonly int $attachment_id,
		public readonly string $status,
		public readonly string $code = '',
		public readonly int $bytes_before = 0,
		public readonly int $bytes_after = 0
	) {}

	/**
	 * Whether the attachment ended in a good state.
	 *
	 * @return bool
	 */
	public function is_success(): bool {
		return ! in_array( $this->status, array( self::FAILED, self::SKIPPED ), true );
	}

	/**
	 * Shape used by the REST API and WP-CLI.
	 *
	 * @return array<string, int|string>
	 */
	public function to_array(): array {
		return array(
			'attachment_id' => $this->attachment_id,
			'status'        => $this->status,
			'code'          => $this->code,
			'bytes_before'  => $this->bytes_before,
			'bytes_after'   => $this->bytes_after,
		);
	}
}
