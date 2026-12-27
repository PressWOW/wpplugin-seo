<?php
/**
 * Audience generation run manager integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Services\Audience_Generation_Run_Manager;
use PressWOW\SEO\Services\Audience_Manager;

final class AudienceGenerationRunManagerIntegrationTest extends WP_UnitTestCase {

	private Audience_Manager $audience_manager;

	private Audience_Generation_Run_Manager $run_manager;

	public function set_up(): void {
		parent::set_up();

		delete_option( 'pwseo_audiences' );
		$this->audience_manager = new Audience_Manager();
		$this->run_manager      = new Audience_Generation_Run_Manager( $this->audience_manager );
	}

	public function tear_down(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_pwseo_audience_run_%' OR option_name LIKE '_transient_timeout_pwseo_audience_run_%' OR option_name LIKE 'pwseo_audience_run_lock_%'" );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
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

	public function test_processing_without_ai_records_failure_and_completes_run(): void {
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
		$this->assertStringContainsString( 'PressWOW AI is required', $processed['runs'][0]['message'] );

		$processed_again = $this->run_manager->process_next_step( (string) $run['token'] );
		$this->assertIsArray( $processed_again );
		$this->assertSame( $processed['runs'], $processed_again['runs'] );
	}

	public function test_private_generation_helpers_decode_record_and_finalize_payloads(): void {
		$valid = $this->invoke_private(
			$this->run_manager,
			'decode_generated_audience',
			array(
				wp_json_encode(
					array(
						'name'            => '<b>Founders</b>',
						'problems'        => "Too many tabs\nToo little time",
						'goals'           => 'Ship faster',
						'fears'           => 'Wasting budget',
						'dreams'          => 'Calm launch',
						'social_pressure' => 'Competitors move fast',
						'demographics'    => 'B2B teams',
					)
				),
			)
		);

		$this->assertIsArray( $valid );
		$this->assertSame( 'Founders', $valid['name'] );
		$this->assertStringContainsString( 'Too many tabs', $valid['problems'] );

		$this->assertInstanceOf( WP_Error::class, $this->invoke_private( $this->run_manager, 'decode_generated_audience', array( 'not-json' ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->invoke_private( $this->run_manager, 'decode_generated_audience', array( wp_json_encode( array( 'name' => array( 'bad' ) ) ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->invoke_private( $this->run_manager, 'decode_generated_audience', array( wp_json_encode( array( 'name' => '' ) ) ) ) );

		$run = array(
			'token'       => 'manual-run',
			'requested'   => 2,
			'next_index'  => 2,
			'created'     => 0,
			'failed'      => 0,
			'runs'        => array(),
			'is_complete' => false,
		);

		$successful = $this->invoke_private(
			$this->run_manager,
			'record_successful_step',
			array(
				$run,
				1,
				array(
					'id'       => 'aud_123',
					'audience' => array( 'name' => 'Operators' ),
				),
			)
		);
		$this->assertSame( 1, $successful['created'] );
		$this->assertSame( 'success', $successful['runs'][0]['status'] );

		$failed = $this->invoke_private( $this->run_manager, 'record_failed_step', array( $successful, 2, '<b>Bad payload</b>' ) );
		$this->assertSame( 1, $failed['failed'] );
		$this->assertSame( 'Bad payload', $failed['runs'][1]['message'] );

		$finalized = $this->invoke_private( $this->run_manager, 'finalize_processed_run', array( $failed ) );
		$this->assertSame( 3, $finalized['next_index'] );
		$this->assertTrue( $finalized['is_complete'] );
		$this->assertIsArray( $this->run_manager->get_run( 'manual-run' ) );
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
}
