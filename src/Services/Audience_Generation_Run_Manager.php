<?php
declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Manages transient-backed audience generation runs.
 */
class Audience_Generation_Run_Manager {

	/**
	 * Prompt template path for audience generation.
	 */
	private const TEMPLATE_PATH = '/plugins/presswow-seo/prompt-templates/generate-audience';

	/**
	 * Run transient key prefix.
	 */
	private const TRANSIENT_KEY_PREFIX = 'pwseo_audience_run_';

	/**
	 * Run expiration in seconds.
	 */
	private const RUN_EXPIRATION = 1800;

	/**
	 * Maximum age for a processing lock in seconds.
	 */
	private const LOCK_TIMEOUT = 300;

	/**
	 * Maximum time spent recovering an expired run lock in seconds.
	 */
	private const LOCK_ACQUIRE_TIMEOUT = 1;

	/**
	 * Constructor.
	 *
	 * @param Audience_Manager $audience_manager Shared audience persistence service.
	 */
	public function __construct(
		private Audience_Manager $audience_manager,
	) {}

	/**
	 * Create a new generation run.
	 *
	 * @param array<string, mixed> $args Run creation arguments.
	 * @return array<string, mixed>
	 */
	public function create_run( array $args ): array {
		$requested = max( 1, absint( $args['requested'] ?? 0 ) );
		$run       = array(
			'token'                   => wp_generate_uuid4(),
			'user_id'                 => absint( $args['user_id'] ?? get_current_user_id() ),
			'requested'               => $requested,
			'next_index'              => 1,
			'created'                 => 0,
			'failed'                  => 0,
			'use_ai_target_basis'     => ! empty( $args['use_ai_target_basis'] ),
			'additional_instructions' => sanitize_textarea_field( (string) ( $args['additional_instructions'] ?? '' ) ),
			'runs'                    => array(),
			'is_complete'             => false,
		);

		$this->save_run( $run );

		return $run;
	}

	/**
	 * Retrieve a generation run by token.
	 *
	 * @param string $token Run token.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_run( string $token ): array|\WP_Error {
		$token = sanitize_key( $token );

		if ( '' === $token ) {
			return new \WP_Error(
				'pwseo_invalid_run_token',
				__( 'The audience generation run token is invalid.', 'presswow-seo' )
			);
		}

		$run = get_transient( $this->get_transient_key( $token ) );

		if ( ! is_array( $run ) || (string) ( $run['token'] ?? '' ) !== $token ) {
			return new \WP_Error(
				'pwseo_run_not_found',
				__( 'The audience generation run could not be found or has expired.', 'presswow-seo' )
			);
		}

		return $run;
	}

	/**
	 * Persist a generation run.
	 *
	 * @param array<string, mixed> $run Run payload.
	 * @return void
	 */
	public function save_run( array $run ): void {
		$token = sanitize_key( (string) ( $run['token'] ?? '' ) );

		if ( '' === $token ) {
			return;
		}

		$run['token'] = $token;

		set_transient(
			$this->get_transient_key( $token ),
			$run,
			self::RUN_EXPIRATION
		);
	}

	/**
	 * Delete a generation run.
	 *
	 * @param string $token Run token.
	 * @return void
	 */
	public function delete_run( string $token ): void {
		$token = sanitize_key( $token );

		if ( '' === $token ) {
			return;
		}

		delete_transient( $this->get_transient_key( $token ) );
	}

	/**
	 * Ensure the current user owns the run and may manage audiences.
	 *
	 * @param array<string, mixed> $run Run payload.
	 * @return \WP_Error|null
	 */
	public function assert_run_owner( array $run ): ?\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'pwseo_forbidden',
				__( 'You are not allowed to manage audience generation runs.', 'presswow-seo' )
			);
		}

		if ( get_current_user_id() !== absint( $run['user_id'] ?? 0 ) ) {
			return new \WP_Error(
				'pwseo_run_forbidden',
				__( 'You are not allowed to access this audience generation run.', 'presswow-seo' )
			);
		}

		return null;
	}

	/**
	 * Process the next audience generation step for a run.
	 *
	 * @param string $token Run token.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function process_next_step( string $token ): array|\WP_Error {
		$run = $this->get_run( $token );

		if ( is_wp_error( $run ) ) {
			return $run;
		}

		$ownership_error = $this->assert_run_owner( $run );

		if ( is_wp_error( $ownership_error ) ) {
			return $ownership_error;
		}

		$lock_token = (string) $run['token'];

		if ( ! $this->acquire_run_lock( $lock_token ) ) {
			return new \WP_Error(
				'pwseo_run_locked',
				__( 'This audience generation run is already being processed.', 'presswow-seo' )
			);
		}

		try {
			$run = $this->get_run( $lock_token );

			if ( is_wp_error( $run ) ) {
				return $run;
			}

			if ( ! empty( $run['is_complete'] ) ) {
				return $run;
			}

			$index = max( 1, absint( $run['next_index'] ?? 1 ) );

			if ( $index > absint( $run['requested'] ?? 0 ) ) {
				$run['is_complete'] = true;
				$this->save_run( $run );

				return $run;
			}

			$context = array(
				'generation_index'        => (string) $index,
				'generation_total'        => (string) absint( $run['requested'] ?? 0 ),
				'additional_instructions' => (string) ( $run['additional_instructions'] ?? '' ),
			);

			if ( empty( $run['use_ai_target_basis'] ) ) {
				$context['audience'] = '';
			}

			if ( ! defined( 'PWAI_VERSION' ) || ! function_exists( 'pwai_generate' ) ) {
				$run = $this->record_failed_step(
					$run,
					$index,
					__( 'PressWOW AI is required to generate audiences.', 'presswow-seo' )
				);

				return $this->finalize_processed_run( $run );
			}

			$payload = pwai_generate(
				array(
					'template_path' => self::TEMPLATE_PATH,
					'context'       => $context,
				)
			);

			if ( is_wp_error( $payload ) ) {
				$run = $this->record_failed_step( $run, $index, $payload->get_error_message() );

				return $this->finalize_processed_run( $run );
			}

			$audience = $this->decode_generated_audience( $payload );

			if ( is_wp_error( $audience ) ) {
				$run = $this->record_failed_step( $run, $index, $audience->get_error_message() );

				return $this->finalize_processed_run( $run );
			}

			$saved_audience = $this->audience_manager->add_audience_record( $audience );
			$run            = $this->record_successful_step( $run, $index, $saved_audience );

			return $this->finalize_processed_run( $run );
		} finally {
			$this->release_run_lock( $lock_token );
		}
	}

	/**
	 * Decode and sanitize an AI-generated audience payload.
	 *
	 * @param string $payload Raw AI payload.
	 * @return array<string, string>|\WP_Error
	 */
	private function decode_generated_audience( string $payload ): array|\WP_Error {
		$data = json_decode( $payload, true );

		if ( ! is_array( $data ) ) {
			return new \WP_Error(
				'pwseo_invalid_audience_json',
				__( 'AI did not return valid audience JSON.', 'presswow-seo' )
			);
		}

		foreach ( array( 'name', 'problems', 'goals', 'fears', 'dreams', 'social_pressure', 'demographics' ) as $field ) {
			if ( array_key_exists( $field, $data ) && ! is_string( $data[ $field ] ) ) {
				return new \WP_Error(
					'pwseo_invalid_audience_field_type',
					__( 'AI returned an audience field in an invalid format.', 'presswow-seo' )
				);
			}
		}

		$audience = $this->audience_manager->sanitize_audience( $data );

		if ( '' === $audience['name'] ) {
			return new \WP_Error(
				'pwseo_missing_audience_name',
				__( 'AI did not return an audience name.', 'presswow-seo' )
			);
		}

		return $audience;
	}

	/**
	 * Record a successful generation step.
	 *
	 * @param array<string, mixed>                                                   $run            Run payload.
	 * @param int                                                                    $index          Generated audience index.
	 * @param array{id:string, audience:array<string, string>}                       $saved_audience Persisted audience data.
	 * @return array<string, mixed>
	 */
	private function record_successful_step( array $run, int $index, array $saved_audience ): array {
		++$run['created'];
		$run['runs'][] = array(
			'index'       => $index,
			'status'      => 'success',
			'audience_id' => $saved_audience['id'],
			'name'        => $saved_audience['audience']['name'],
		);

		return $run;
	}

	/**
	 * Record a failed generation step.
	 *
	 * @param array<string, mixed> $run     Run payload.
	 * @param int                  $index   Failed audience index.
	 * @param string               $message Failure message.
	 * @return array<string, mixed>
	 */
	private function record_failed_step( array $run, int $index, string $message ): array {
		++$run['failed'];
		$run['runs'][] = array(
			'index'   => $index,
			'status'  => 'failed',
			'message' => sanitize_text_field( $message ),
		);

		return $run;
	}

	/**
	 * Advance and persist a processed run.
	 *
	 * @param array<string, mixed> $run Run payload.
	 * @return array<string, mixed>
	 */
	private function finalize_processed_run( array $run ): array {
		$run['next_index']  = max( 1, absint( $run['next_index'] ?? 1 ) ) + 1;
		$run['is_complete'] = $run['next_index'] > absint( $run['requested'] ?? 0 );
		$this->save_run( $run );

		return $run;
	}

	/**
	 * Build the transient key for a run.
	 *
	 * @param string $token Run token.
	 * @return string
	 */
	private function get_transient_key( string $token ): string {
		return self::TRANSIENT_KEY_PREFIX . $token;
	}

	/**
	 * Acquire a short-lived processing lock for a run.
	 *
	 * @param string $token Run token.
	 * @return bool
	 */
	private function acquire_run_lock( string $token ): bool {
		$lock_name = $this->get_lock_option_name( $token );
		$deadline  = microtime( true ) + self::LOCK_ACQUIRE_TIMEOUT;

		do {
			$now        = time();
			$expires_at = $now + self::LOCK_TIMEOUT;

			if ( \PressWOW\SEO\Options\Settings_Repository::shared()->add( $lock_name, $expires_at, false ) ) {
				return true;
			}

			$observed_lock = \PressWOW\SEO\Options\Settings_Repository::shared()->get( $lock_name, null );

			if ( is_scalar( $observed_lock ) ) {
				if ( (int) $observed_lock > $now ) {
					return false;
				}

				\PressWOW\SEO\Options\Settings_Repository::shared()->delete_if_value( $lock_name, (string) $observed_lock );
			}

			if ( microtime( true ) >= $deadline ) {
				break;
			}

			usleep( 25_000 );
		} while ( microtime( true ) < $deadline );

		return false;
	}

	/**
	 * Release a processing lock for a run.
	 *
	 * @param string $token Run token.
	 * @return void
	 */
	private function release_run_lock( string $token ): void {
		\PressWOW\SEO\Options\Settings_Repository::shared()->delete( $this->get_lock_option_name( $token ) );
	}

	/**
	 * Build the option name for a run lock.
	 *
	 * @param string $token Run token.
	 * @return string
	 */
	private function get_lock_option_name( string $token ): string {
		return 'pwseo_audience_run_lock_' . $token;
	}
}
