<?php
/**
 * Shared REST helpers.
 *
 * @package PixelKeep
 */

namespace PixelKeep\Api;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for REST controllers. Every route must use one of these permission callbacks.
 */
abstract class Controller {

	public const REST_NAMESPACE = 'pixelkeep/v1';

	/**
	 * Registers the controller's routes.
	 *
	 * @return void
	 */
	abstract public function register_routes(): void;

	/**
	 * Permission callback for settings, bulk and tools routes.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage(): bool|WP_Error {
		return current_user_can( 'manage_options' ) ? true : $this->forbidden();
	}

	/**
	 * Permission callback for actions on one attachment.
	 *
	 * @param WP_REST_Request $request Request with an `id` parameter.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function can_edit_attachment( WP_REST_Request $request ): bool|WP_Error {
		$id = (int) $request->get_param( 'id' );
		if ( current_user_can( 'upload_files' ) && $id > 0 && 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		return $this->forbidden();
	}

	/**
	 * Builds the standard refusal. Always 403, including for visitors who are not logged in.
	 *
	 * @return WP_Error
	 */
	protected function forbidden(): WP_Error {
		return new WP_Error(
			'pixelkeep_forbidden',
			__( 'You do not have permission to do this.', 'pixelkeep' ),
			array( 'status' => 403 )
		);
	}
}
