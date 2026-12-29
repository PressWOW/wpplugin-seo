<?php
/**
 * Audience generation REST integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Services\Audience_Generation_Run_Manager;
use PressWOW\SEO\Plugin;

/**
 * @covers \PressWOW\SEO\REST\Audience_Generation_Controller
 * @covers \PressWOW\SEO\Services\Audience_Generation_Run_Manager
 */
final class AudienceGenerationRestTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;

		$wp_rest_server = null;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_audience_generation_requires_authentication(): void {
		$request = new WP_REST_Request( 'POST', '/pwseo/v1/audience-generation/step' );
		$request->set_body_params( array( 'token' => 'missing-token' ) );

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'pwseo_rest_auth_required', $data['code'] );
	}

	public function test_audience_generation_requires_manage_options(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/pwseo/v1/audience-generation/step' );
		$request->set_body_params( array( 'token' => 'missing-token' ) );

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pwseo_rest_forbidden', $data['code'] );
	}

	public function test_audience_generation_run_is_limited_to_owner(): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $owner_id );

		$manager = Plugin::instance()->get_service( 'audience_generation_run_manager' );
		$this->assertInstanceOf( Audience_Generation_Run_Manager::class, $manager );

		$run = $manager->create_run(
			array(
				'requested' => 1,
				'user_id'   => $owner_id,
			)
		);

		wp_set_current_user( $other_id );

		$request = new WP_REST_Request( 'POST', '/pwseo/v1/audience-generation/step' );
		$request->set_body_params( array( 'token' => $run['token'] ) );

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'pwseo_run_forbidden', $data['code'] );
	}

	public function test_audience_generation_step_returns_progress_payload(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$manager = Plugin::instance()->get_service( 'audience_generation_run_manager' );
		$this->assertInstanceOf( Audience_Generation_Run_Manager::class, $manager );

		$run = $manager->create_run(
			array(
				'requested' => 1,
				'user_id'   => $admin_id,
			)
		);

		$request = new WP_REST_Request( 'POST', '/pwseo/v1/audience-generation/step' );
		$request->set_body_params( array( 'token' => $run['token'] ) );

		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		$this->assertSame( $run['token'], $data['token'] );
		$this->assertSame( 1, $data['progress']['requested'] );
		$this->assertSame( 1, $data['progress']['completed'] );
		$this->assertSame( 1, $data['progress']['failed'] );
		$this->assertTrue( $data['progress']['is_complete'] );
		$this->assertSame( 'failed', $data['latest_rows'][0]['status'] );
	}

	public function test_audience_generation_returns_400_404_and_409_error_contracts(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$post = static function ( string $token ): WP_REST_Response {
			$req = new WP_REST_Request( 'POST', '/pwseo/v1/audience-generation/step' );
			$req->set_body_params( array( 'token' => $token ) );
			return rest_do_request( $req );
		};

		foreach ( array( '', '   ' ) as $blank ) {
			$this->assertSame( 400, $post( $blank )->get_status() );
		}
		$missing = $post( 'missing-run-token' );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'pwseo_run_not_found', $missing->get_data()['code'] );

		$manager = Plugin::instance()->get_service( 'audience_generation_run_manager' );
		$this->assertInstanceOf( Audience_Generation_Run_Manager::class, $manager );
		$run      = $manager->create_run( array( 'requested' => 1, 'user_id' => $admin_id ) );
		$lock_key = 'pwseo_audience_run_lock_' . $run['token'];
		update_option( $lock_key, time() + 300, false );
		try {
			$locked = $post( $run['token'] );
			$this->assertSame( 409, $locked->get_status() );
			$this->assertSame( 'pwseo_run_locked', $locked->get_data()['code'] );
		} finally {
			delete_option( $lock_key );
			$manager->delete_run( $run['token'] );
		}
	}
}
