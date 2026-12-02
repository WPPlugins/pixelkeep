<?php
/**
 * Bulk optimization routes.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use PixelKeep\Core\Settings;
use PixelKeep\Pipeline\Optimizer;
use PixelKeep\Queue\BulkRun;
use PixelKeep\Queue\Jobs;
use PixelKeep\Storage\LibraryScanner;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Scan, estimate, start, pause, resume, cancel, retry and progress.
 */
final class BulkController extends Controller {

	private const SAMPLE_SIZE = 5;

	/**
	 * Builds the controller.
	 *
	 * @param Jobs           $jobs      Background jobs.
	 * @param BulkRun        $bulk      Bulk run state.
	 * @param LibraryScanner $scanner   Library queries.
	 * @param Optimizer      $optimizer Optimization pipeline.
	 * @param Settings       $settings  Plugin settings.
	 */
	public function __construct(
		private readonly Jobs $jobs,
		private readonly BulkRun $bulk,
		private readonly LibraryScanner $scanner,
		private readonly Optimizer $optimizer,
		private readonly Settings $settings
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_routes(): void {
		$routes = array(
			'/bulk/scan'     => array( WP_REST_Server::CREATABLE, 'scan' ),
			'/bulk/estimate' => array( WP_REST_Server::CREATABLE, 'estimate' ),
			'/bulk/start'    => array( WP_REST_Server::CREATABLE, 'start' ),
			'/bulk/retry'    => array( WP_REST_Server::CREATABLE, 'retry' ),
			'/bulk/restored' => array( WP_REST_Server::CREATABLE, 'restored' ),
			'/bulk/pause'    => array( WP_REST_Server::CREATABLE, 'pause' ),
			'/bulk/resume'   => array( WP_REST_Server::CREATABLE, 'resume' ),
			'/bulk/cancel'   => array( WP_REST_Server::CREATABLE, 'cancel' ),
			'/bulk/progress' => array( WP_REST_Server::READABLE, 'progress' ),
		);
		foreach ( $routes as $route => $config ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					'methods'             => $config[0],
					'callback'            => array( $this, $config[1] ),
					'permission_callback' => array( $this, 'can_manage' ),
				)
			);
		}
	}

	/**
	 * Scans the library.
	 *
	 * @return WP_REST_Response
	 */
	public function scan(): WP_REST_Response {
		return new WP_REST_Response( $this->scanner->scan() );
	}

	/**
	 * Estimates savings from a small sample, without changing any file.
	 *
	 * @return WP_REST_Response
	 */
	public function estimate(): WP_REST_Response {
		$pending = $this->scanner->count_scope( LibraryScanner::SCOPE_PENDING );
		$summary = $this->optimizer->estimate( $this->scanner->sample_pending_ids( self::SAMPLE_SIZE ) );

		$estimated = 0;
		if ( $summary['sampled'] > 0 ) {
			$saved_per_image = ( $summary['bytes_before'] - $summary['bytes_after'] ) / $summary['sampled'];
			$estimated       = (int) round( $saved_per_image * $pending );
		}

		return new WP_REST_Response(
			array(
				'pending'         => $pending,
				'sampled'         => $summary['sampled'],
				'estimated_bytes' => $estimated,
				'estimated_label' => size_format( $estimated, 1 ),
				'backup'          => $this->settings->flag( 'backup' ),
			)
		);
	}

	/**
	 * Starts a run over all pending images.
	 *
	 * @return WP_REST_Response
	 */
	public function start(): WP_REST_Response {
		return new WP_REST_Response( $this->jobs->start_bulk( LibraryScanner::SCOPE_PENDING ) );
	}

	/**
	 * Starts a run over failed images.
	 *
	 * @return WP_REST_Response
	 */
	public function retry(): WP_REST_Response {
		return new WP_REST_Response( $this->jobs->start_bulk( LibraryScanner::SCOPE_FAILED ) );
	}

	/**
	 * Starts a run over restored images, which only happens when someone asks for it.
	 *
	 * @return WP_REST_Response
	 */
	public function restored(): WP_REST_Response {
		return new WP_REST_Response( $this->jobs->start_bulk( LibraryScanner::SCOPE_RESTORED ) );
	}

	/**
	 * Pauses the run.
	 *
	 * @return WP_REST_Response
	 */
	public function pause(): WP_REST_Response {
		$this->bulk->pause();
		return new WP_REST_Response( $this->bulk->progress() );
	}

	/**
	 * Resumes the run.
	 *
	 * @return WP_REST_Response
	 */
	public function resume(): WP_REST_Response {
		return new WP_REST_Response( $this->jobs->resume_bulk() );
	}

	/**
	 * Cancels the run.
	 *
	 * @return WP_REST_Response
	 */
	public function cancel(): WP_REST_Response {
		$this->bulk->cancel();
		return new WP_REST_Response( $this->bulk->progress() );
	}

	/**
	 * Reports progress, and restarts the background runner if it stopped.
	 *
	 * @return WP_REST_Response
	 */
	public function progress(): WP_REST_Response {
		if ( $this->bulk->is_running() ) {
			$this->jobs->ensure_pump();
			$this->jobs->kick_queue();
		}
		$progress                   = $this->bulk->progress();
		$progress['failed_total']   = $this->scanner->count_scope( LibraryScanner::SCOPE_FAILED );
		$progress['pending_total']  = $this->scanner->count_scope( LibraryScanner::SCOPE_PENDING );
		$progress['convert_total']  = $this->scanner->count_scope( LibraryScanner::SCOPE_CONVERT );
		$progress['restored_total'] = $this->scanner->count_scope( LibraryScanner::SCOPE_RESTORED );
		return new WP_REST_Response( $progress );
	}
}
