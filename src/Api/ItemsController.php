<?php
/**
 * Single-attachment routes.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use PixelKeep\Admin\Format;
use PixelKeep\Pipeline\OptimizeResult;
use PixelKeep\Pipeline\Optimizer;
use PixelKeep\Pipeline\Restorer;
use PixelKeep\Queue\Jobs;
use PixelKeep\Queue\Lock;
use PixelKeep\Storage\AttachmentState;
use PixelKeep\Storage\BackupManager;
use PixelKeep\Storage\ItemsRepository;
use PixelKeep\Support\ErrorCodes;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Details, optimize, restore and the original file for comparison.
 */
final class ItemsController extends Controller {

	/**
	 * Builds the controller.
	 *
	 * @param Jobs            $jobs      Background jobs.
	 * @param Optimizer       $optimizer Optimization pipeline.
	 * @param Restorer        $restorer  Restore pipeline.
	 * @param ItemsRepository $items     Records table.
	 * @param AttachmentState $state     Attachment meta.
	 * @param BackupManager   $backups   Backups.
	 * @param Lock            $lock      Lock service.
	 */
	public function __construct(
		private readonly Jobs $jobs,
		private readonly Optimizer $optimizer,
		private readonly Restorer $restorer,
		private readonly ItemsRepository $items,
		private readonly AttachmentState $state,
		private readonly BackupManager $backups,
		private readonly Lock $lock
	) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'validate_callback' => static fn( $value ) => is_numeric( $value ),
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( $this, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/optimize',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'optimize' ),
				'permission_callback' => array( $this, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => array( $this, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/items/(?P<id>\d+)/original',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'original' ),
				'permission_callback' => array( $this, 'can_edit_attachment' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/restore',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'restore_many' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'ids' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'all' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		add_filter( 'rest_pre_serve_request', array( $this, 'serve_file' ), 10, 2 );
	}

	/**
	 * Returns an attachment's records and status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function get_item( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->describe( (int) $request->get_param( 'id' ) ) );
	}

	/**
	 * Optimizes an attachment now.
	 *
	 * Runs inline so the person who clicked sees the result; the job's deadline and the
	 * temp-then-commit pipeline mean a server timeout cannot leave a half-written image.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function optimize( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id    = (int) $request->get_param( 'id' );
		$force = (bool) $request->get_param( 'force' );

		$key   = $this->lock->attachment_key( $id );
		$token = $this->lock->acquire( $key );
		if ( null === $token ) {
			return new WP_Error( 'locked', ErrorCodes::message( 'locked' ), array( 'status' => 409 ) );
		}

		try {
			$result = $this->optimizer->optimize( $id, array( 'force' => $force ) );
		} finally {
			$this->lock->release( $key, $token );
		}

		$body           = $this->describe( $id );
		$body['result'] = $this->result_for_display( $result );
		return new WP_REST_Response( $body );
	}

	/**
	 * Restores an attachment now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id    = (int) $request->get_param( 'id' );
		$key   = $this->lock->attachment_key( $id );
		$token = $this->lock->acquire( $key );
		if ( null === $token ) {
			return new WP_Error( 'locked', ErrorCodes::message( 'locked' ), array( 'status' => 409 ) );
		}

		try {
			$result = $this->restorer->restore( $id );
		} finally {
			$this->lock->release( $key, $token );
		}

		$body           = $this->describe( $id );
		$body['result'] = $this->result_for_display( $result );
		return new WP_REST_Response( $body );
	}

	/**
	 * Queues restores for selected attachments or for all of them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function restore_many( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$ids = array_values( array_filter( array_map( 'absint', (array) $request->get_param( 'ids' ) ) ) );
		if ( array() === $ids && ! $request->get_param( 'all' ) ) {
			return new WP_Error( 'pixelkeep_no_selection', __( 'Choose at least one image to restore.', 'pixelkeep' ), array( 'status' => 400 ) );
		}
		return new WP_REST_Response( array( 'queued' => $this->jobs->enqueue_restore( $ids ) ) );
	}

	/**
	 * Returns the backed-up original for the compare view.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return FileResponse|WP_Error
	 */
	public function original( WP_REST_Request $request ): FileResponse|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$record = $this->state->get( $id )['backup'] ?? null;
		$path   = is_array( $record ) ? $this->backups->absolute_path( $record ) : null;
		if ( null === $path ) {
			return new WP_Error( 'no_backup', ErrorCodes::message( 'no_backup' ), array( 'status' => 404 ) );
		}

		$response               = new FileResponse();
		$response->file_path    = $path;
		$response->content_type = (string) get_post_mime_type( $id );
		return $response;
	}

	/**
	 * Sends a FileResponse as raw bytes instead of JSON.
	 *
	 * @param bool  $served Whether the request was already served.
	 * @param mixed $result Response.
	 * @return bool
	 */
	public function serve_file( $served, $result ) {
		if ( ! $result instanceof FileResponse || '' === $result->file_path ) {
			return $served;
		}
		header( 'Content-Type: ' . $result->content_type );
		header( 'Content-Length: ' . (string) filesize( $result->file_path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store' );
		readfile( $result->file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a validated local file.
		return true;
	}

	/**
	 * Builds the details payload for an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>
	 */
	private function describe( int $id ): array {
		$state  = $this->state->get( $id );
		$rows   = $this->items->for_attachment( $id );
		$totals = $this->items->attachment_totals( $id );
		$record = is_array( $state['backup'] ?? null ) ? $state['backup'] : null;
		$status = $this->state->status( $id );
		$code   = (string) ( $state['error_code'] ?? '' );
		$url    = wp_get_attachment_url( $id );

		$files = array();
		foreach ( $rows as $row ) {
			$before  = (int) $row['bytes_before'];
			$after   = (int) $row['bytes_after'];
			$files[] = array(
				'size_name'     => (string) $row['size_name'],
				'format'        => (string) $row['format'],
				'bytes_before'  => $before,
				'bytes_after'   => $after,
				'before_label'  => (string) size_format( $before, 1 ),
				'after_label'   => (string) size_format( $after, 1 ),
				'saved_pct'     => $before > 0 ? round( ( $before - $after ) / $before * 100, 1 ) : 0,
				'width'         => (int) $row['w_after'],
				'height'        => (int) $row['h_after'],
				'method'        => (string) $row['method'],
				'quality'       => null === $row['quality'] ? null : (int) $row['quality'],
				'quality_label' => Format::quality( $row ),
				'status'        => (string) $row['status'],
				'error_code'    => (string) $row['error_code'],
				'updated_at'    => (string) $row['updated_at'],
			);
		}

		return array(
			'id'           => $id,
			'title'        => get_the_title( $id ),
			'status'       => $status,
			'code'         => $code,
			'message'      => '' !== $code ? ErrorCodes::message( $code ) : '',
			'files'        => $files,
			'bytes_before' => $totals['before'],
			'bytes_after'  => $totals['after'],
			'before_label' => (string) size_format( $totals['before'], 1 ),
			'after_label'  => (string) size_format( $totals['after'], 1 ),
			'saved_pct'    => $totals['before'] > 0 ? round( ( $totals['before'] - $totals['after'] ) / $totals['before'] * 100, 1 ) : 0,
			'has_backup'   => null !== $record && null !== $this->backups->absolute_path( $record ),
			'backup_date'  => null !== $record ? (string) ( $record['created_at'] ?? '' ) : '',
			'current_url'  => false === $url ? '' : add_query_arg( 'pf', rawurlencode( (string) ( $state['updated_at'] ?? '0' ) ), $url ),
		);
	}

	/**
	 * Converts a result to the friendly form shown to users.
	 *
	 * @param OptimizeResult $result Outcome.
	 * @return array<string, mixed>
	 */
	private function result_for_display( OptimizeResult $result ): array {
		$display            = $result->to_array();
		$display['message'] = '' !== $result->code ? ErrorCodes::message( $result->code ) : '';
		return $display;
	}
}
