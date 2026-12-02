<?php
/**
 * Size calculations for the optional master resize.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Pipeline;

use PixelKeep\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps images within the configured box. Never upscales and always keeps the aspect ratio.
 */
final class Resizer {

	/**
	 * Builds the resizer.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Returns the target size for an image, or null when it should stay as it is.
	 *
	 * @param int $width  Current width.
	 * @param int $height Current height.
	 * @return array{width: int, height: int, crop: bool}|null
	 */
	public function target( int $width, int $height ): ?array {
		if ( ! $this->settings->flag( 'resize_enabled' ) ) {
			return null;
		}

		$max_width  = $this->settings->int( 'resize_width' );
		$max_height = $this->settings->int( 'resize_height' );
		if ( $width <= $max_width && $height <= $max_height ) {
			return null;
		}

		list( $new_width, $new_height ) = wp_constrain_dimensions( $width, $height, $max_width, $max_height );

		return array(
			'width'  => (int) $new_width,
			'height' => (int) $new_height,
			'crop'   => false,
		);
	}
}
