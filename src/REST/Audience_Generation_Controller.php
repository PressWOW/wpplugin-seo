<?php
/**
 * REST controller for stepwise audience generation.
 *
 * @package PressWOW\SEO\REST
 */

declare( strict_types=1 );

namespace PressWOW\SEO\REST;

use PressWOW\SEO\Services\Audience_Generation_Run_Manager;

/**
 * Exposes POST /wp-json/pwseo/v1/audience-generation/step.
 */
class Audience_Generation_Controller {

	public function __construct(
		private Audience_Generation_Run_Manager $run_manager,
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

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
						'validate_callback' => static fn ( mixed $value ): bool => is_string( $value ) && '' !== trim( $value ),
					),
				),
			)
		);
	}

	public function check_permission(): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'pwseo_rest_auth_required', __( 'You must be logged in to generate audiences.', 'presswow-seo' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'pwseo_rest_forbidden', __( 'You are not allowed to generate audiences.', 'presswow-seo' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/** @param \WP_REST_Request<array<string, mixed>> $request REST request. */
	public function process_step( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$run = $this->run_manager->process_next_step( (string) $request->get_param( 'token' ) );
		if ( is_wp_error( $run ) ) {
			return $this->prepare_rest_error( $run );
		}

		$runs = is_array( $run['runs'] ?? null ) ? $run['runs'] : array();

		return rest_ensure_response(
			array(
				'token'       => (string) ( $run['token'] ?? '' ),
				'progress'    => Audience_Generation_Run_Manager::summarize_progress( $run ),
				'latest_rows' => $this->get_latest_rows( $runs ),
			)
		);
	}

	/**
	 * @param array<mixed> $runs Run rows.
	 * @return array<int, array<string, int|string>>
	 */
	private function get_latest_rows( array $runs ): array {
		return array_map(
			static function ( mixed $row ): array {
				if ( ! is_array( $row ) ) {
					return array();
				}
				$out = array(
					'index'  => absint( $row['index'] ?? 0 ),
					'status' => sanitize_key( (string) ( $row['status'] ?? '' ) ),
				);
				foreach ( array( 'audience_id', 'name', 'message' ) as $field ) {
					if ( isset( $row[ $field ] ) ) {
						$out[ $field ] = sanitize_text_field( (string) $row[ $field ] );
					}
				}
				return $out;
			},
			array_slice( array_values( $runs ), -1 )
		);
	}

	private function prepare_rest_error( \WP_Error $error ): \WP_Error {
		if ( null === $error->get_error_data() ) {
			$status = match ( $error->get_error_code() ) {
				'pwseo_invalid_run_token' => 400,
				'pwseo_run_not_found' => 404,
				'pwseo_forbidden', 'pwseo_run_forbidden' => 403,
				'pwseo_run_locked' => 409,
				default => 500,
			};
			$error->add_data( array( 'status' => $status ) );
		}

		return $error;
	}
}
