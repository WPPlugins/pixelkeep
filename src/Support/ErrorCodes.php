<?php
/**
 * Friendly messages for error and skip codes.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Maps internal codes to the only error text users see.
 */
final class ErrorCodes {

	/**
	 * Returns the friendly message for a code.
	 *
	 * @param string $code Error or skip code.
	 * @return string
	 */
	public static function message( string $code ): string {
		$messages = array(
			'no_engine'          => __( 'No image engine is available on this server.', 'pixelkeep' ),
			'not_image'          => __( 'This attachment is not an image.', 'pixelkeep' ),
			'unsupported_format' => __( 'This image format is not supported.', 'pixelkeep' ),
			'missing_file'       => __( 'The image file is missing from the server.', 'pixelkeep' ),
			'offloaded'          => __( 'This image is stored off-site, so it was left alone.', 'pixelkeep' ),
			'outside_uploads'    => __( 'The file is outside the uploads folder, so it was left alone.', 'pixelkeep' ),
			'corrupt_file'       => __( 'The image file could not be read. It may be damaged.', 'pixelkeep' ),
			'file_too_large'     => __( 'The file is larger than the maximum file size setting.', 'pixelkeep' ),
			'memory_limit'       => __( 'Processing this image would need more memory than PHP has available.', 'pixelkeep' ),
			'animated_gd'        => __( 'Animated images need Imagick. This server only has GD, so the file was left alone.', 'pixelkeep' ),
			'animated_png'       => __( 'Animated PNG files are left alone to keep their animation.', 'pixelkeep' ),
			'png_16bit_gd'       => __( 'GD would reduce this 16-bit PNG to 8-bit, so the file was left alone.', 'pixelkeep' ),
			'gif_excluded'       => __( 'GIF images are excluded in the settings.', 'pixelkeep' ),
			'filtered'           => __( 'A site filter excluded this image.', 'pixelkeep' ),
			'engine_error'       => __( 'The image engine could not open or write this file.', 'pixelkeep' ),
			'temp_dir'           => __( 'The temporary folder could not be created. Check the uploads folder permissions.', 'pixelkeep' ),
			'backup_failed'      => __( 'The backup could not be written, so the image was not changed.', 'pixelkeep' ),
			'disk_full'          => __( 'There is not enough free disk space to back up this image.', 'pixelkeep' ),
			'write_failed'       => __( 'The optimized file could not be written.', 'pixelkeep' ),
			'timeout'            => __( 'The image took longer than the timeout setting, so it was left unchanged.', 'pixelkeep' ),
			'no_backup'          => __( 'There is no backup of this image to restore.', 'pixelkeep' ),
			'backup_corrupt'     => __( 'The backup failed its checksum, so it was not restored.', 'pixelkeep' ),
			'restore_failed'     => __( 'The original image could not be restored.', 'pixelkeep' ),
			'locked'             => __( 'This image is already being processed.', 'pixelkeep' ),
			'worker_lost'        => __( 'The background worker stopped repeatedly on this image.', 'pixelkeep' ),
			'fatal_error'        => __( 'PHP stopped while processing this image.', 'pixelkeep' ),
			'conversion_off'     => __( 'No format is turned on, or this server cannot encode the ones that are.', 'pixelkeep' ),
			'internal_error'     => __( 'Something went wrong while processing this image.', 'pixelkeep' ),
		);
		return $messages[ $code ] ?? $messages['internal_error'];
	}
}
