<?php
/**
 * REST response that streams CSV.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Marks a response to be sent as CSV by HistoryController.
 */
final class CsvResponse extends WP_REST_Response {

	/**
	 * Lines to send.
	 *
	 * @var iterable<string>
	 */
	public iterable $lines = array();
}
