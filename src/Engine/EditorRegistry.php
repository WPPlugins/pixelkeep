<?php
/**
 * Registers the custom editors and output filters.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Engine;

use PixelKeep\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the editors to WordPress and can step aside when core output is required.
 */
final class EditorRegistry {

	/**
	 * Nesting depth of with_core_editors() calls.
	 *
	 * @var int
	 */
	private int $suspended = 0;

	/**
	 * Builds the registry.
	 *
	 * @param Settings     $settings     Plugin settings.
	 * @param Capabilities $capabilities Server capabilities.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Capabilities $capabilities
	) {}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_image_editors', array( $this, 'filter_editors' ) );
		add_filter( 'wp_editor_set_quality', array( $this, 'filter_quality' ), 10, 2 );
		add_filter( 'image_save_progressive', array( $this, 'filter_progressive' ), 10, 2 );
	}

	/**
	 * Puts the plugin's editors first, following the engine setting.
	 *
	 * @param string[] $editors Editor class names.
	 * @return string[]
	 */
	public function filter_editors( array $editors ): array {
		if ( $this->suspended > 0 ) {
			return $editors;
		}

		$engine = (string) $this->settings->get( 'engine' );
		$ours   = array();
		if ( 'gd' !== $engine && $this->capabilities->imagick_usable() ) {
			$ours[] = ImagickEditor::class;
		}
		if ( 'imagick' !== $engine && $this->capabilities->gd_usable() ) {
			$ours[] = GdEditor::class;
		}
		return array_merge( $ours, $editors );
	}

	/**
	 * Applies the configured quality per format.
	 *
	 * @param int    $quality Default quality.
	 * @param string $mime    Output MIME type.
	 * @return int
	 */
	public function filter_quality( $quality, $mime ) {
		if ( $this->suspended > 0 ) {
			return $quality;
		}
		switch ( $mime ) {
			case 'image/jpeg':
				return $this->settings->int( 'jpeg_quality' );
			case 'image/webp':
				return $this->settings->int( 'webp_quality' );
		}
		return $quality;
	}

	/**
	 * Enables progressive JPEG output.
	 *
	 * @param bool   $interlace Whether to interlace.
	 * @param string $mime      Output MIME type.
	 * @return bool
	 */
	public function filter_progressive( $interlace, $mime ) {
		if ( $this->suspended > 0 ) {
			return $interlace;
		}
		return 'image/jpeg' === $mime ? true : $interlace;
	}

	/**
	 * Runs a callback with stock WordPress image output.
	 *
	 * @template T
	 * @param callable(): T $callback Work to do.
	 * @return T
	 */
	public function with_core_editors( callable $callback ) {
		++$this->suspended;
		try {
			return $callback();
		} finally {
			--$this->suspended;
		}
	}
}
