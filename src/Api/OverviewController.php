<?php
/**
 * Overview data route.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\Stats;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the numbers shown on the Overview page.
 */
final class OverviewController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Stats           $stats        Totals.
	 * @param LibraryScanner  $scanner      Library queries.
	 * @param Capabilities    $capabilities Server capabilities.
	 * @param ItemsRepository $items        Records table.
	 */
	public function __construct(
		private readonly Stats $stats,
		private readonly LibraryScanner $scanner,
		private readonly Capabilities $capabilities,
		private readonly ItemsRepository $items
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/overview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_overview' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Returns totals, counts and engine status.
	 *
	 * @return WP_REST_Response
	 */
	public function get_overview(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'scanned' => null !== $this->scanner->last_scan(),
				'counts'  => $this->scanner->counts(),
				'totals'  => $this->stats->totals(),
				'formats' => (object) $this->items->format_totals(),
				'engines' => array(
					'imagick' => $this->capabilities->imagick_usable(),
					'gd'      => $this->capabilities->gd_usable(),
				),
				'recent'  => $this->items->recent_attachments( 10 ),
			)
		);
	}
}
