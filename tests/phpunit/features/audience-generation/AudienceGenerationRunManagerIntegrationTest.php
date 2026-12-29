<?php
/**
 * Audience generation run manager integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin {
	if ( ! function_exists( __NAMESPACE__ . '\\defined' ) ) {
		function defined( string $constant_name ): bool {
			if ( 'PWAI_VERSION' === $constant_name && isset( $GLOBALS['pwseo_test_ai_generator'] ) && is_callable( $GLOBALS['pwseo_test_ai_generator'] ) ) {
				return true;
			}

			return \defined( $constant_name );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\function_exists' ) ) {
		function function_exists( string $function ): bool {
			if ( 'pwai_generate' === $function && isset( $GLOBALS['pwseo_test_ai_generator'] ) && is_callable( $GLOBALS['pwseo_test_ai_generator'] ) ) {
				return true;
			}

			return \function_exists( $function );
		}
	}
}

namespace PressWOW\SEO\Services {
	if ( ! function_exists( __NAMESPACE__ . '\\function_exists' ) ) {
		function function_exists( string $function ): bool {
			if ( 'pwai_generate' === $function && isset( $GLOBALS['pwseo_test_ai_generator'] ) && is_callable( $GLOBALS['pwseo_test_ai_generator'] ) ) {
				return true;
			}

			return \function_exists( $function );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\pwai_generate' ) ) {
		/**
		 * @param array<string, mixed> $args Generation request arguments.
		 * @return mixed
		 */
		function pwai_generate( array $args ): mixed {
			if ( isset( $GLOBALS['pwseo_test_ai_generator'] ) && is_callable( $GLOBALS['pwseo_test_ai_generator'] ) ) {
				return ( $GLOBALS['pwseo_test_ai_generator'] )( $args );
			}

			return \function_exists( 'pwai_generate' ) ? \pwai_generate( $args ) : new \WP_Error( 'pwseo_ai_unavailable', 'AI unavailable' );
		}
	}
}

namespace {

use PressWOW\SEO\Services\Audience_Generation_Run_Manager;
use PressWOW\SEO\Services\Audience_Manager;

final class AudienceGenerationRunManagerIntegrationTest extends WP_UnitTestCase {

	private Audience_Manager $audience_manager;

	private Audience_Generation_Run_Manager $run_manager;

	public function set_up(): void {
		parent::set_up();

		$GLOBALS['pwseo_test_ai_generator'] = null;
		delete_option( 'pwseo_audiences' );
		$this->audience_manager = new Audience_Manager();
		$this->run_manager      = new Audience_Generation_Run_Manager( $this->audience_manager );
	}

	public function tear_down(): void {
		global $wpdb;

		$GLOBALS['pwseo_test_ai_generator'] = null;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_pwseo_audience_run_%' OR option_name LIKE '_transient_timeout_pwseo_audience_run_%' OR option_name LIKE 'pwseo_audience_run_lock_%'" );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_run_lifecycle_sanitizes_persists_and_deletes_tokens(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$run = $this->run_manager->create_run(
			array(
				'requested'               => 0,
				'user_id'                 => $admin_id,
				'use_ai_target_basis'     => true,
				'additional_instructions' => "Use founders\n<script>drop</script>",
			)
		);

		$this->assertNotSame( '', $run['token'] );
		$this->assertSame( 1, $run['requested'] );
		$this->assertSame( $admin_id, $run['user_id'] );
		$this->assertTrue( $run['use_ai_target_basis'] );
		$this->assertStringContainsString( 'Use founders', $run['additional_instructions'] );
		$this->assertStringNotContainsString( '<script>', $run['additional_instructions'] );

		$loaded = $this->run_manager->get_run( strtoupper( (string) $run['token'] ) );
		$this->assertIsArray( $loaded );
		$this->assertSame( $run['token'], $loaded['token'] );

		$this->run_manager->save_run(
			array_merge(
				$loaded,
				array(
					'token'      => 'Bad Token With Spaces',
					'requested'  => 2,
					'next_index' => 3,
				)
			)
		);

		$sanitized = $this->run_manager->get_run( 'badtokenwithspaces' );
		$this->assertIsArray( $sanitized );
		$this->assertSame( 'badtokenwithspaces', $sanitized['token'] );
		$this->assertSame( 2, $sanitized['requested'] );

		$this->run_manager->delete_run( 'badtokenwithspaces' );
		$this->assertInstanceOf( WP_Error::class, $this->run_manager->get_run( 'badtokenwithspaces' ) );
		$this->assertInstanceOf( WP_Error::class, $this->run_manager->get_run( '' ) );
	}

	public function test_owner_checks_and_processing_lock_errors_are_reported(): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $owner_id );

		$run = $this->run_manager->create_run(
			array(
				'requested' => 1,
				'user_id'   => $owner_id,
			)
		);

		wp_set_current_user( 0 );
		$anonymous_error = $this->run_manager->assert_run_owner( $run );
		$this->assertInstanceOf( WP_Error::class, $anonymous_error );
		$this->assertSame( 'pwseo_forbidden', $anonymous_error->get_error_code() );

		wp_set_current_user( $other_id );
		$owner_error = $this->run_manager->assert_run_owner( $run );
		$this->assertInstanceOf( WP_Error::class, $owner_error );
		$this->assertSame( 'pwseo_run_forbidden', $owner_error->get_error_code() );

		wp_set_current_user( $owner_id );
		add_option( 'pwseo_audience_run_lock_' . $run['token'], time() + 60, '', false );
		$locked = $this->run_manager->process_next_step( (string) $run['token'] );
		$this->assertInstanceOf( WP_Error::class, $locked );
		$this->assertSame( 'pwseo_run_locked', $locked->get_error_code() );
		delete_option( 'pwseo_audience_run_lock_' . $run['token'] );
	}

	public function test_processing_without_ai_records_failure_and_is_idempotent_after_completion(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$run = $this->run_manager->create_run(
			array(
				'requested'               => 1,
				'user_id'                 => $admin_id,
				'use_ai_target_basis'     => false,
				'additional_instructions' => 'Keep it concise.',
			)
		);

		$processed = $this->run_manager->process_next_step( (string) $run['token'] );

		$this->assertIsArray( $processed );
		$this->assertSame( 0, $processed['created'] );
		$this->assertSame( 1, $processed['failed'] );
		$this->assertSame( 2, $processed['next_index'] );
		$this->assertTrue( $processed['is_complete'] );
		$this->assertSame( 'failed', $processed['runs'][0]['status'] );
		$this->assertNotSame( '', $processed['runs'][0]['message'] );

		$processed_again = $this->run_manager->process_next_step( (string) $run['token'] );
		$this->assertIsArray( $processed_again );
		$this->assertSame( $processed['runs'], $processed_again['runs'] );
	}

	public function test_expired_run_lock_recovers_under_warm_option_cache(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$run       = $this->run_manager->create_run(
			array(
				'requested'               => 1,
				'user_id'                 => $admin_id,
				'use_ai_target_basis'     => false,
				'additional_instructions' => '',
			)
		);
		$lock_name = 'pwseo_audience_run_lock_' . (string) $run['token'];

		// Seed an expired lock and warm WP's option cache so stale cache cannot break CAS recovery.
		add_option( $lock_name, time() - 30, '', false );
		$this->assertIsInt( get_option( $lock_name ) );

		$processed = $this->run_manager->process_next_step( (string) $run['token'] );

		$this->assertIsArray( $processed );
		$this->assertTrue( $processed['is_complete'] );
		$this->assertFalse( get_option( $lock_name, false ) );
	}

	public function test_process_next_step_rejects_malformed_non_string_and_empty_name_payloads_and_sanitizes_html(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$invalid_payloads = array(
			'malformed-json'  => '{not valid json',
			'non-string-name' => (string) wp_json_encode( array( 'name' => array( 'Nested' ) ) ),
			'non-string-prop' => (string) wp_json_encode( array( 'name' => 'Founders', 'problems' => array( 'Nested' ) ) ),
			'empty-name'      => (string) wp_json_encode( array( 'name' => '   ', 'problems' => 'No name' ) ),
			'script-only'     => (string) wp_json_encode( array( 'name' => '<script>alert(1)</script>', 'problems' => 'Only script' ) ),
		);

		try {
			foreach ( $invalid_payloads as $label => $payload ) {
				$GLOBALS['pwseo_test_ai_generator'] = static fn (): string => $payload;
				$run                                = $this->run_manager->create_run(
					array(
						'requested' => 1,
						'user_id'   => $admin_id,
					)
				);

				$step = $this->run_manager->process_next_step( (string) $run['token'] );
				$this->assertIsArray( $step, $label );
				$this->assertSame( 0, $step['created'], $label );
				$this->assertSame( 1, $step['failed'], $label );
				$this->assertSame( 'failed', $step['runs'][0]['status'], $label );
			}
			$this->assertSame( array(), $this->audience_manager->get_audiences() );

			// Valid JSON payload strips HTML/script tags from name and fields while saving the record.
			$GLOBALS['pwseo_test_ai_generator'] = static fn (): string => (string) wp_json_encode(
				array(
					'name'            => '<script>alert(1)</script><b>Agency</b> Owners',
					'problems'        => "<i>Slow</i> publishing\n<script>xss()</script>Manual checks",
					'goals'           => '<em>Higher</em> rankings',
					'fears'           => 'Traffic drops',
					'dreams'          => 'Steady organic growth',
					'social_pressure' => 'Client expectations',
					'demographics'    => 'Small digital agencies',
				)
			);

			$valid_run = $this->run_manager->create_run(
				array(
					'requested' => 1,
					'user_id'   => $admin_id,
				)
			);
			$completed = $this->run_manager->process_next_step( (string) $valid_run['token'] );

			$this->assertIsArray( $completed );
			$this->assertSame( 1, $completed['created'] );
			$this->assertSame( 0, $completed['failed'] );
			$this->assertSame( 'success', $completed['runs'][0]['status'] );
			$this->assertSame( 'Agency Owners', $completed['runs'][0]['name'] );

			$saved_id = (string) $completed['runs'][0]['audience_id'];
			$saved    = $this->audience_manager->get_audiences()[ $saved_id ] ?? null;
			$this->assertIsArray( $saved );
			$this->assertSame( 'Agency Owners', $saved['name'] );
			$this->assertStringNotContainsString( '<script>', $saved['problems'] );
			$this->assertStringNotContainsString( '<i>', $saved['problems'] );
			$this->assertStringContainsString( 'Slow publishing', $saved['problems'] );
			$this->assertStringContainsString( 'Manual checks', $saved['problems'] );
			$this->assertSame( 'Higher rankings', $saved['goals'] );
		} finally {
			$GLOBALS['pwseo_test_ai_generator'] = null;
		}
	}
}
}
