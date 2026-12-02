<?php
/**
 * Encoding parameters for one output file.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable description of how to write an image.
 */
final class EncodeOptions {

	/**
	 * Builds the options.
	 *
	 * @param string $mime     Output MIME type.
	 * @param int    $quality  Lossy quality, 1–100. Ignored when lossless.
	 * @param bool   $lossless Whether to encode without loss.
	 */
	public function __construct(
		public readonly string $mime,
		public readonly int $quality,
		public readonly bool $lossless = false
	) {}
}
