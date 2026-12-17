<?php
/**
 * Tools routes.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use PixelKeep\Admin\SetupSteps;
use PixelKeep\Engine\Capabilities;
use PixelKeep\Storage\BackupAudit;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\LibraryScanner;
use PixelKeep\Storage\LogRepository;
use PixelKeep\Storage\RecordRebuilder;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Maintenance actions. None of them can touch a Media Library file.
 */
final class ToolsController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Capabilities    $capabilities Server capabilities.
	 * @param LogRepository   $log          Activity log.
	 * @param LibraryScanner  $scanner      Library queries.
	 * @param BackupManager   $backups      Backups.
	 * @param BackupAudit     $audit        Backup checks.
	 * @param RecordRebuilder $rebuilder   Record rebuilding.
	 */
	public function __construct(
		private readonly Capabilities $capabilities,
		private readonly LogRepository $log,
		private readonly LibraryScanner $scanner,
		private readonly BackupManager $backups,
		private readonly BackupAudit $audit,
		private readonly RecordRebuilder $rebuilder
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_routes(): void {
		$routes = array(
			'/tools/recheck'        => 'recheck',
			'/tools/clear-logs'     => 'clear_logs',
			'/tools/hide-setup'     => 'hide_setup',
			'/tools/scan'           => 'scan',
			'/tools/rebuild'        => 'rebuild',
			'/tools/verify'         => 'verify',
			'/tools/orphans/delete' => 'delete_orphans',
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
		register_rest_route(
			self::REST_NAMESPACE,
			'/tools/orphans',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_orphans' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Lists backup files nothing refers to. Changes nothing.
	 *
	 * @return WP_REST_Response
	 */
	public function list_orphans(): WP_REST_Response {
		return new WP_REST_Response( array( 'orphans' => $this->audit->orphans() ) );
	}

	/**
	 * Deletes the orphans the person confirmed. Paths are rechecked against a fresh list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function delete_orphans( WP_REST_Request $request ): WP_REST_Response {
		$paths = array_map( 'strval', (array) $request->get_param( 'paths' ) );
		return new WP_REST_Response( array( 'deleted' => true === $request->get_param( 'confirm' ) ? $this->audit->delete_orphans( $paths ) : 0 ) );
	}

	/**
	 * Verifies one page of backup checksums.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function verify( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->audit->verify_page( absint( $request->get_param( 'after' ) ) ) );
	}

	/**
	 * Rebuilds one page of records from the files on disk.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function rebuild( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->rebuilder->rebuild_page( absint( $request->get_param( 'after' ) ) ) );
	}

	/**
	 * Reruns capability detection.
	 *
	 * @return WP_REST_Response
	 */
	public function recheck(): WP_REST_Response {
		$this->backups->needs_server_rules( true );
		return new WP_REST_Response( $this->capabilities->refresh() );
	}

	/**
	 * Empties the activity log.
	 *
	 * @return WP_REST_Response
	 */
	public function clear_logs(): WP_REST_Response {
		$this->log->clear();
		return new WP_REST_Response( array( 'cleared' => true ) );
	}

	/**
	 * Hides the first-run steps on the Overview page.
	 *
	 * @return WP_REST_Response
	 */
	public function hide_setup(): WP_REST_Response {
		SetupSteps::finish();
		return new WP_REST_Response( array( 'hidden' => true ) );
	}

	/**
	 * Scans the library.
	 *
	 * @return WP_REST_Response
	 */
	public function scan(): WP_REST_Response {
		return new WP_REST_Response( $this->scanner->scan() );
	}
}
