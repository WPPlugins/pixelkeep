<?php
/**
 * Format conversion and delivery routes.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use PixelKeep\Delivery\RewriteRules;
use PixelKeep\Pipeline\Converter;
use PixelKeep\Queue\Jobs;
use PixelKeep\Storage\LibraryScanner;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Starts conversion runs, estimates their savings, and tests server rules.
 */
final class ConversionController extends Controller {

	private const SAMPLE_SIZE = 5;

	/**
	 * Builds the controller.
	 *
	 * @param Jobs           $jobs      Background jobs.
	 * @param LibraryScanner $scanner   Library queries.
	 * @param Converter      $converter Derivative pipeline.
	 * @param RewriteRules   $rules     Server rules.
	 */
	public function __construct(
		private readonly Jobs $jobs,
		private readonly LibraryScanner $scanner,
		private readonly Converter $converter,
		private readonly RewriteRules $rules
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_routes(): void {
		$routes = array(
			'/convert/start'    => 'start',
			'/convert/estimate' => 'estimate',
			'/delivery/test'    => 'test_delivery',
		);
		foreach ( $routes as $route => $method ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $method ),
					'permission_callback' => array( $this, 'can_manage' ),
				)
			);
		}
	}

	/**
	 * Starts a conversion run.
	 *
	 * @return WP_REST_Response
	 */
	public function start(): WP_REST_Response {
		if ( ! $this->converter->is_enabled() ) {
			return new WP_REST_Response( array( 'status' => 'idle' ) );
		}
		return new WP_REST_Response( $this->jobs->start_bulk( LibraryScanner::SCOPE_CONVERT ) );
	}

	/**
	 * Estimates the savings from a small sample, without writing any file.
	 *
	 * @return WP_REST_Response
	 */
	public function estimate(): WP_REST_Response {
		$pending = $this->scanner->count_scope( LibraryScanner::SCOPE_CONVERT );
		$pool    = $this->scanner->ids_in_scope( LibraryScanner::SCOPE_CONVERT, 0, 500 );
		shuffle( $pool );
		$summary = $this->converter->estimate( array_slice( $pool, 0, self::SAMPLE_SIZE ) );

		$estimated = 0;
		if ( $summary['sampled'] > 0 ) {
			$estimated = (int) round( ( $summary['bytes_before'] - $summary['bytes_after'] ) / $summary['sampled'] * $pending );
		}

		return new WP_REST_Response(
			array(
				'pending'         => $pending,
				'sampled'         => $summary['sampled'],
				'estimated_bytes' => $estimated,
				'estimated_label' => size_format( $estimated, 1 ),
			)
		);
	}

	/**
	 * Requests a converted image as a modern browser would and reports what came back.
	 *
	 * @return WP_REST_Response
	 */
	public function test_delivery(): WP_REST_Response {
		$result = $this->rules->test();
		if ( ! $result['tested'] ) {
			$message = __( 'Could not test: convert at least one image to WebP first, and make sure this site can reach itself.', 'pixelkeep' );
		} elseif ( str_contains( $result['type'], 'webp' ) && $result['vary'] ) {
			$message = __( 'Working: the server sent WebP to a browser that accepts it, with the Vary: Accept header.', 'pixelkeep' );
		} elseif ( str_contains( $result['type'], 'webp' ) ) {
			$message = __( 'Partly working: the server sent WebP, but without the Vary: Accept header, so caches may serve it to browsers that cannot show it.', 'pixelkeep' );
		} else {
			$message = sprintf(
				/* translators: %s: Content type. */
				__( 'Not active: the server sent %s. The rules are not in effect yet.', 'pixelkeep' ),
				'' === $result['type'] ? __( 'no content type', 'pixelkeep' ) : $result['type']
			);
		}
		return new WP_REST_Response(
			array(
				'message' => $message,
				'result'  => $result,
			)
		);
	}
}
