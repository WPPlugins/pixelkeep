<?php
/**
 * Contract shared by the Imagick and GD editors.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Engine;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Operations the pipeline needs on top of WP_Image_Editor.
 */
interface OptimizingEditor {

	/**
	 * Engine identifier, recorded as the method used.
	 *
	 * @return string
	 */
	public function engine_name(): string;

	/**
	 * Applies EXIF orientation and converts pixels to sRGB where the engine can.
	 *
	 * @return bool Whether the pixels are now sRGB. False means the source profile must be kept.
	 */
	public function normalize(): bool;

	/**
	 * Writes a metadata-free copy without changing the loaded image.
	 *
	 * @param string                                          $dest    Output path with the matching extension.
	 * @param EncodeOptions                                   $options Encoding parameters.
	 * @param array{width: int, height: int, crop: bool}|null $box     Target size, or null for current size.
	 * @return array{width: int, height: int}|WP_Error
	 */
	public function render( string $dest, EncodeOptions $options, ?array $box = null ): array|WP_Error;

	/**
	 * Writes all frames of an animated image.
	 *
	 * @param string        $dest    Output path with the matching extension.
	 * @param EncodeOptions $options Encoding parameters.
	 * @return array{width: int, height: int}|WP_Error
	 */
	public function render_animated( string $dest, EncodeOptions $options ): array|WP_Error;
}
