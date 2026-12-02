<?php
/**
 * History export route.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use PixelKeep\Storage\HistoryExporter;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the history as CSV.
 */
final class HistoryController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @param HistoryExporter $exporter CSV builder.
	 */
	public function __construct( private readonly HistoryExporter $exporter ) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/history/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'status' => array( 'sanitize_callback' => 'sanitize_key' ),
					'format' => array( 'sanitize_callback' => 'sanitize_key' ),
					's'      => array( 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
		add_filter( 'rest_pre_serve_request', array( $this, 'serve' ), 10, 2 );
	}

	/**
	 * Prepares the export.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return CsvResponse
	 */
	public function export( WP_REST_Request $request ): CsvResponse {
		$response        = new CsvResponse();
		$response->lines = $this->exporter->lines(
			array(
				'status' => (string) $request->get_param( 'status' ),
				'format' => (string) $request->get_param( 'format' ),
				'search' => (string) $request->get_param( 's' ),
			)
		);
		return $response;
	}

	/**
	 * Sends a CsvResponse as a file instead of JSON.
	 *
	 * @param bool  $served Whether the request was already served.
	 * @param mixed $result Response.
	 * @return bool
	 */
	public function serve( $served, $result ) {
		if ( ! $result instanceof CsvResponse ) {
			return $served;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="pixelkeep-history.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store' );
		foreach ( $result->lines as $line ) {
			echo $line; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV download with nosniff, not HTML; cells are quoted by HistoryExporter.
		}
		return true;
	}
}
