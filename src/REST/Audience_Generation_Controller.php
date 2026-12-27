<?php
declare( strict_types=1 );

namespace PressWOW\SEO\REST;

use PressWOW\SEO\Services\Audience_Generation_Run_Manager;

/**
 * REST controller for stepwise audience generation.
 */
class Audience_Generation_Controller {

	/**
	 * Constructor.
	 *
	 * @param Audience_Generation_Run_Manager $run_manager Audience generation run manager.
	 */
	public function __construct(
		private Audience_Generation_Run_Manager $run_manager,
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'pwseo/v1',
			'/audience-generation/step',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'process_step' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'token' => array(
						'description'       => __( 'Generation run token.', 'presswow-seo' ),
						'required'          => true,
						'type'              => 'string',
						'minLength'         => 1,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && '' !== trim( $value ),
					),
				),
			)
		);
	}

	/**
	 * Require an authenticated admin-capable user.
	 *
	 * @return bool|\WP_Error
	 */
	public function check_permission(): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'pwseo_rest_auth_required',
				__( 'You must be logged in to generate audiences.', 'presswow-seo' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'pwseo_rest_forbidden',
				__( 'You are not allowed to generate audiences.', 'presswow-seo' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Process one audience generation step for a run token.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function process_step( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$run = $this->run_manager->process_next_step( (string) $request->get_param( 'token' ) );

		if ( is_wp_error( $run ) ) {
			return $this->prepare_rest_error( $run );
		}

		$runs      = $run['runs'] ?? array();
		$completed = is_array( $runs ) ? count( $runs ) : 0;

		return rest_ensure_response(
			array(
				'token'       => (string) ( $run['token'] ?? '' ),
				'progress'    => array(
					'requested'   => absint( $run['requested'] ?? 0 ),
					'completed'   => $completed,
					'created'     => absint( $run['created'] ?? 0 ),
					'failed'      => absint( $run['failed'] ?? 0 ),
					'next_index'  => absint( $run['next_index'] ?? 1 ),
					'is_complete' => ! empty( $run['is_complete'] ),
				),
				'latest_rows' => $this->get_latest_rows( $run ),
			)
		);
	}

	/**
	 * Prepare the latest run rows for the REST response.
	 *
	 * @param array<string, mixed> $run Run payload.
	 * @return array<int, array<string, int|string>>
	 */
	private function get_latest_rows( array $run ): array {
		$runs = $run['runs'] ?? array();

		if ( ! is_array( $runs ) ) {
			return array();
		}

		$latest_rows = array_slice( array_values( $runs ), -1 );

		return array_map(
			static function ( mixed $row ): array {
				if ( ! is_array( $row ) ) {
					return array();
				}

				$response_row = array(
					'index'  => absint( $row['index'] ?? 0 ),
					'status' => sanitize_key( (string) ( $row['status'] ?? '' ) ),
				);

				if ( isset( $row['audience_id'] ) ) {
					$response_row['audience_id'] = sanitize_text_field( (string) $row['audience_id'] );
				}

				if ( isset( $row['name'] ) ) {
					$response_row['name'] = sanitize_text_field( (string) $row['name'] );
				}

				if ( isset( $row['message'] ) ) {
					$response_row['message'] = sanitize_text_field( (string) $row['message'] );
				}

				return $response_row;
			},
			$latest_rows
		);
	}

	/**
	 * Ensure returned errors have REST-friendly status codes.
	 *
	 * @param \WP_Error $error Error returned by the run manager.
	 * @return \WP_Error
	 */
	private function prepare_rest_error( \WP_Error $error ): \WP_Error {
		if ( null !== $error->get_error_data() ) {
			return $error;
		}

		$status = match ( $error->get_error_code() ) {
			'pwseo_invalid_run_token' => 400,
			'pwseo_run_not_found' => 404,
			'pwseo_forbidden',
			'pwseo_run_forbidden' => 403,
			'pwseo_run_locked' => 409,
			default => 500,
		};

		$error->add_data( array( 'status' => $status ) );

		return $error;
	}
}
