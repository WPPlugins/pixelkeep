<?php
/**
 * REST response that sends a file.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Marks a response to be sent as raw file contents by ItemsController.
 */
final class FileResponse extends WP_REST_Response {

	/**
	 * Absolute file path, already validated by the controller.
	 *
	 * @var string
	 */
	public string $file_path = '';

	/**
	 * Content type to send.
	 *
	 * @var string
	 */
	public string $content_type = 'application/octet-stream';
}
