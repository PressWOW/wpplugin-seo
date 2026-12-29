<?php
/**
 * Transient-backed audience generation run manager.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Admin\Admin_UI;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Manages stepwise AI audience generation runs and per-run processing locks.
 */
class Audience_Generation_Run_Manager {

	private const TEMPLATE_PATH        = '/plugins/presswow-seo/prompt-templates/generate-audience';
	private const TRANSIENT_KEY_PREFIX = 'pwseo_audience_run_';
	private const LOCK_OPTION_PREFIX   = 'pwseo_audience_run_lock_';
	private const RUN_EXPIRATION       = 1800;
	private const LOCK_TIMEOUT         = 300;
	private const LOCK_ACQUIRE_TIMEOUT = 1;

	public function __construct(
		private Audience_Manager $audience_manager,
	) {}

	/**
	 * @param array<string, mixed> $run Run payload.
	 * @return array{requested: int, completed: int, created: int, failed: int, next_index: int, is_complete: bool}
	 */
	public static function summarize_progress( array $run ): array {
		$runs      = is_array( $run['runs'] ?? null ) ? $run['runs'] : array();
		$completed = count( $runs );

		return array(
			'requested'   => absint( $run['requested'] ?? 0 ),
			'completed'   => $completed,
			'created'     => absint( $run['created'] ?? 0 ),
			'failed'      => absint( $run['failed'] ?? 0 ),
			'next_index'  => absint( $run['next_index'] ?? ( $completed + 1 ) ),
			'is_complete' => ! empty( $run['is_complete'] ),
		);
	}

	/**
	 * @param array<string, mixed> $args Run creation arguments.
	 * @return array<string, mixed>
	 */
	public function create_run( array $args ): array {
		$run = array(
			'token'                   => wp_generate_uuid4(),
			'user_id'                 => absint( $args['user_id'] ?? get_current_user_id() ),
			'requested'               => max( 1, absint( $args['requested'] ?? 0 ) ),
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

	/** @return array<string, mixed>|\WP_Error */
	public function get_run( string $token ): array|\WP_Error {
		$token = sanitize_key( $token );
		if ( '' === $token ) {
			return new \WP_Error( 'pwseo_invalid_run_token', __( 'The audience generation run token is invalid.', 'presswow-seo' ) );
		}

		$run = get_transient( self::TRANSIENT_KEY_PREFIX . $token );
		if ( ! is_array( $run ) || (string) ( $run['token'] ?? '' ) !== $token ) {
			return new \WP_Error( 'pwseo_run_not_found', __( 'The audience generation run could not be found or has expired.', 'presswow-seo' ) );
		}

		return $run;
	}

	/** @param array<string, mixed> $run Run payload. */
	public function save_run( array $run ): void {
		$token = sanitize_key( (string) ( $run['token'] ?? '' ) );
		if ( '' !== $token ) {
			$run['token'] = $token;
			set_transient( self::TRANSIENT_KEY_PREFIX . $token, $run, self::RUN_EXPIRATION );
		}
	}

	public function delete_run( string $token ): void {
		$token = sanitize_key( $token );
		if ( '' !== $token ) {
			delete_transient( self::TRANSIENT_KEY_PREFIX . $token );
		}
	}

	/** @param array<string, mixed> $run Run payload. */
	public function assert_run_owner( array $run ): ?\WP_Error {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'pwseo_forbidden', __( 'You are not allowed to manage audience generation runs.', 'presswow-seo' ) );
		}
		if ( get_current_user_id() !== absint( $run['user_id'] ?? 0 ) ) {
			return new \WP_Error( 'pwseo_run_forbidden', __( 'You are not allowed to access this audience generation run.', 'presswow-seo' ) );
		}

		return null;
	}

	/** @return array<string, mixed>|\WP_Error */
	public function process_next_step( string $token ): array|\WP_Error {
		$run = $this->get_run( $token );
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		$ownership_error = $this->assert_run_owner( $run );
		if ( is_wp_error( $ownership_error ) ) {
			return $ownership_error;
		}

		$lock_token   = (string) $run['token'];
		$lock_expires = $this->acquire_run_lock( $lock_token );
		if ( null === $lock_expires ) {
			return new \WP_Error( 'pwseo_run_locked', __( 'This audience generation run is already being processed.', 'presswow-seo' ) );
		}

		try {
			$run = $this->get_run( $lock_token );
			if ( is_wp_error( $run ) || ! empty( $run['is_complete'] ) ) {
				return $run;
			}

			$index     = max( 1, absint( $run['next_index'] ?? 1 ) );
			$requested = absint( $run['requested'] ?? 0 );
			if ( $index > $requested ) {
				$run['is_complete'] = true;
				$this->save_run( $run );
				return $run;
			}

			$step_result = $this->generate_audience_step( $run, $index, $requested );
			if ( is_wp_error( $step_result ) ) {
				++$run['failed'];
				$run['runs'][] = array(
					'index'   => $index,
					'status'  => 'failed',
					'message' => sanitize_text_field( $step_result->get_error_message() ),
				);
			} else {
				$saved = $this->audience_manager->add_audience_record( $step_result );
				++$run['created'];
				$run['runs'][] = array(
					'index'       => $index,
					'status'      => 'success',
					'audience_id' => $saved['id'],
					'name'        => $saved['audience']['name'],
				);
			}

			$run['next_index']  = $index + 1;
			$run['is_complete'] = $run['next_index'] > $requested;
			$this->save_run( $run );

			return $run;
		} finally {
			Settings_Repository::shared()->delete_if_value( self::LOCK_OPTION_PREFIX . $lock_token, (string) $lock_expires );
		}
	}

	/**
	 * @param array<string, mixed> $run       Run payload.
	 * @param int                  $index     1-based step index.
	 * @param int                  $requested Total requested audiences.
	 * @return array<string, string>|\WP_Error
	 */
	private function generate_audience_step( array $run, int $index, int $requested ): array|\WP_Error {
		if ( ! Admin_UI::is_ai_available() || ! function_exists( 'pwai_generate' ) ) {
			return new \WP_Error( 'pwseo_ai_unavailable', __( 'PressWOW AI is required to generate audiences.', 'presswow-seo' ) );
		}

		$context = array(
			'generation_index'        => (string) $index,
			'generation_total'        => (string) $requested,
			'additional_instructions' => (string) ( $run['additional_instructions'] ?? '' ),
		);
		if ( empty( $run['use_ai_target_basis'] ) ) {
			$context['audience'] = '';
		}

		$payload = pwai_generate(
			array(
				'template_path' => self::TEMPLATE_PATH,
				'context'       => $context,
			)
		);

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}
		if ( ! is_string( $payload ) ) {
			return new \WP_Error( 'pwseo_invalid_audience_json', __( 'AI did not return valid audience JSON.', 'presswow-seo' ) );
		}

		return $this->decode_generated_audience( $payload );
	}

	/** @return array<string, string>|\WP_Error */
	private function decode_generated_audience( string $payload ): array|\WP_Error {
		$data = json_decode( $payload, true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'pwseo_invalid_audience_json', __( 'AI did not return valid audience JSON.', 'presswow-seo' ) );
		}

		foreach ( Audience_Manager::FIELDS as $field ) {
			if ( array_key_exists( $field, $data ) && ! is_string( $data[ $field ] ) ) {
				return new \WP_Error( 'pwseo_invalid_audience_field_type', __( 'AI returned an audience field in an invalid format.', 'presswow-seo' ) );
			}
		}

		$audience = $this->audience_manager->sanitize_audience( $data );
		if ( '' === $audience['name'] ) {
			return new \WP_Error( 'pwseo_missing_audience_name', __( 'AI did not return an audience name.', 'presswow-seo' ) );
		}

		return $audience;
	}

	private function acquire_run_lock( string $token ): ?int {
		$settings  = Settings_Repository::shared();
		$lock_name = self::LOCK_OPTION_PREFIX . $token;
		$deadline  = microtime( true ) + self::LOCK_ACQUIRE_TIMEOUT;

		do {
			$now     = time();
			$expires = $now + self::LOCK_TIMEOUT;
			if ( $settings->add( $lock_name, $expires, false ) ) {
				return $expires;
			}

			$observed_lock = $settings->get( $lock_name, null );
			if ( is_scalar( $observed_lock ) ) {
				if ( (int) $observed_lock > $now ) {
					return null;
				}
				$settings->delete_if_value( $lock_name, (string) $observed_lock );
			}

			if ( microtime( true ) >= $deadline ) {
				break;
			}
			usleep( 25_000 );
		} while ( microtime( true ) < $deadline );

		return null;
	}
}
