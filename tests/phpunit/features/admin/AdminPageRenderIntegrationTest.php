<?php
/**
 * Admin page render integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Admin\Audiences_Page;
use PressWOW\SEO\Admin\Locations_Page;
use PressWOW\SEO\Admin\Settings_Page;
use PressWOW\SEO\Audit\Audit_Page;
use PressWOW\SEO\Feed_Audit\Feed_Audit_Page;
use PressWOW\SEO\Plugin;

final class AdminPageRenderIntegrationTest extends WP_UnitTestCase {

	private int $admin_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		set_current_screen( 'dashboard' );
		$_GET  = array();
		$_POST = array();
	}

	public function tear_down(): void {
		delete_transient( 'settings_errors' );
		delete_option( 'pwseo_flush_rewrite_rules' );
		$GLOBALS['wp_settings_errors'] = array();
		$_GET                         = array();
		$_POST                        = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function render_service_page( string $service_name ): string {
		$service = Plugin::instance()->get_service( $service_name );
		$this->assertIsObject( $service );
		$this->assertTrue( method_exists( $service, 'render_page' ), $service_name );

		ob_start();
		$service->render_page();
		return (string) ob_get_clean();
	}

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	private function set_private_property( object $object, string $property, mixed $value ): void {
		$reflection = new ReflectionProperty( $object, $property );
		$reflection->setValue( $object, $value );
	}

	private function capture_private_output( object $object, string $method, array $args = array() ): string {
		ob_start();
		$this->invoke_private( $object, $method, $args );

		return (string) ob_get_clean();
	}

	public function test_settings_page_renders_feature_sections(): void {
		$output = $this->render_service_page( 'settings_page' );

		$this->assertStringContainsString( 'SEO Settings', $output );
		$this->assertStringContainsString( 'pwseo-accordion', $output );
		$this->assertStringContainsString( 'Search Visibility', $output );
	}

	public function test_settings_save_redirect_preserves_file_verification_errors(): void {
		$service = Plugin::instance()->get_service( 'settings_page' );
		$this->assertInstanceOf( Settings_Page::class, $service );

		$_POST = array(
			'pwseo_feature_slug'                 => 'index-now',
			'_wpnonce'                           => wp_create_nonce( 'pwseo_save_index-now' ),
			'pwseo_google_verification_filename' => ' google-invalid.html ',
			'pwseo_google_verification_content'  => 'wrong',
			'pwseo_bing_verification_content'    => '',
		);

		$location = '';
		$redirect = static function ( string $url ) use ( &$location ): string {
			$location = $url;
			throw new RuntimeException( 'Intercept settings redirect.' );
		};
		add_filter( 'wp_redirect', $redirect );

		try {
			$service->handle_save();
			$this->fail( 'Expected the redirect interceptor to stop execution.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Intercept settings redirect.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}

		$this->assertStringContainsString( 'settings-updated=1', $location );
		$this->assertStringContainsString( 'pwseo_error=index-now', $location );
		$this->assertStringNotContainsString( 'pwseo_saved=', $location );

		$errors = get_transient( 'settings_errors' );
		$this->assertIsArray( $errors );
		$this->assertNotEmpty( $errors );
		$this->assertSame( 'pwseo_file_verification', $errors[0]['setting'] );

		$GLOBALS['wp_settings_errors'] = array();
		$_GET = array(
			'page'             => 'pwseo-settings',
			'settings-updated' => '1',
			'pwseo_error'      => 'index-now',
		);

		ob_start();
		settings_errors();
		$notice = (string) ob_get_clean();
		$output = $this->render_service_page( 'settings_page' );

		$this->assertStringContainsString( 'Enter the filename supplied by Google Search Console.', $notice );
		$this->assertStringNotContainsString( 'Enter the filename supplied by Google Search Console.', $output );
		$this->assertStringNotContainsString( 'Settings saved.', $output );
	}

	public function test_successful_settings_save_keeps_the_existing_success_redirect(): void {
		$service = Plugin::instance()->get_service( 'settings_page' );
		$this->assertInstanceOf( Settings_Page::class, $service );

		$_POST = array(
			'pwseo_feature_slug'                 => 'index-now',
			'_wpnonce'                           => wp_create_nonce( 'pwseo_save_index-now' ),
			'pwseo_google_verification_filename' => 'google-admin.html',
			'pwseo_google_verification_content'  => 'google-site-verification: google-admin.html',
			'pwseo_bing_verification_content'    => '<users><user>BING_Admin-123</user></users>',
		);

		$location = '';
		$redirect = static function ( string $url ) use ( &$location ): string {
			$location = $url;
			throw new RuntimeException( 'Intercept settings redirect.' );
		};
		add_filter( 'wp_redirect', $redirect );

		try {
			$service->handle_save();
			$this->fail( 'Expected the redirect interceptor to stop execution.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Intercept settings redirect.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}

		$this->assertStringContainsString( 'settings-updated=1', $location );
		$this->assertStringContainsString( 'pwseo_saved=index-now', $location );
		$this->assertStringNotContainsString( 'pwseo_error=', $location );
		$this->assertFalse( get_transient( 'settings_errors' ) );
	}

	public function test_route_neutral_settings_save_does_not_schedule_rewrite_flush(): void {
		$service = Plugin::instance()->get_service( 'settings_page' );
		$this->assertInstanceOf( Settings_Page::class, $service );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$_POST = array(
			'pwseo_feature_slug'              => 'sitemap',
			'_wpnonce'                        => wp_create_nonce( 'pwseo_save_sitemap' ),
			'pwseo_sitemap_included_types'    => array( 'post', 'page' ),
			'pwseo_sitemap_images'            => '1',
			'pwseo_sitemap_news_name_custom'  => '1',
			'pwseo_sitemap_news_name'         => 'PressWOW News',
		);

		$redirect = static function (): string {
			throw new RuntimeException( 'Intercept settings redirect.' );
		};
		add_filter( 'wp_redirect', $redirect );

		try {
			$service->handle_save();
			$this->fail( 'Expected the redirect interceptor to stop execution.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Intercept settings redirect.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}

		$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );
	}

	public function test_locations_page_renders_empty_state_and_form(): void {
		$output = $this->render_service_page( 'locations_page' );

		$this->assertStringContainsString( 'Locations', $output );
		$this->assertStringContainsString( 'pwseo-locations-header', $output );
		$this->assertStringContainsString( 'pwseo-locations-empty', $output );
		$this->assertStringContainsString( 'pwseo_location_action', $output );
	}

	public function test_locations_page_renders_notices_and_existing_location_card(): void {
		update_option(
			'pwseo_locations',
			array(
				'loc_abc123' => array(
					'internal_name' => 'Zurich Office',
					'name'          => 'PressWOW Zurich',
					'city'          => 'Zurich',
					'is_local'      => true,
					'business_type' => 'ProfessionalService',
					'is_default'    => true,
				),
			)
		);
		$_GET['pwseo_saved'] = '1';
		$_GET['pwseo_error'] = 'missing_internal_name';

		$output = $this->render_service_page( 'locations_page' );

		$this->assertStringContainsString( 'Location saved.', $output );
		$this->assertStringContainsString( 'Internal name is required.', $output );
		$this->assertStringContainsString( 'Zurich Office', $output );
		$this->assertStringContainsString( 'ProfessionalService', $output );
		$this->assertStringContainsString( 'Default', $output );
	}

	public function test_location_sanitizers_normalize_coordinates_hours_and_service_areas(): void {
		$service = Plugin::instance()->get_service( 'locations_page' );
		$this->assertInstanceOf( Locations_Page::class, $service );

		$location = $this->invoke_private(
			$service,
			'sanitize_location',
			array(
				array(
					'pwseo_loc' => array(
						'internal_name' => '<b>Main</b> Office',
						'name'          => '<script>Bad</script> Good Name',
						'url'           => 'https://example.org/location?x=<bad>',
						'email'         => 'invalid email',
						'business_type' => 'NotAType',
						'lat'           => '91',
						'lng'           => '8.54',
						'hours'         => array(
							0 => array(
								'slots' => array(
									array(
										'open'  => '08:30',
										'close' => '25:00',
									),
								),
							),
							1 => array(
								'closed' => '1',
								'slots'  => array(
									array(
										'open'  => '10:00',
										'close' => '16:00',
									),
								),
							),
						),
						'service_areas' => array(
							array(
								'type' => 'Planet',
								'name' => 'Zurich <b>City</b>',
							),
							array(
								'type' => 'Country',
								'name' => '',
							),
						),
					),
				),
			)
		);

		$this->assertSame( 'Main Office', $location['internal_name'] );
		$this->assertSame( 'Good Name', $location['name'] );
		$this->assertSame( 'LocalBusiness', $location['business_type'] );
		$this->assertSame( '', $location['lat'] );
		$this->assertSame( '8.54', $location['lng'] );
		$this->assertSame( '09:00', $location['hours'][0]['slots'][0]['open'] );
		$this->assertSame( '17:00', $location['hours'][0]['slots'][0]['close'] );
		$this->assertTrue( $location['hours'][1]['closed'] );
		$this->assertSame( array( array( 'type' => 'City', 'name' => 'Zurich City' ) ), $location['service_areas'] );
	}

	public function test_audiences_page_renders_generator_and_editor(): void {
		$output = $this->render_service_page( 'audiences_page' );

		$this->assertStringContainsString( 'Audiences', $output );
		$this->assertStringContainsString( 'pwseo-audiences-header', $output );
		$this->assertStringContainsString( 'pwseo_audience_action', $output );
	}

	public function test_audiences_page_renders_saved_audience_card(): void {
		update_option(
			'pwseo_audiences',
			array(
				'aud_test' => array(
					'name'            => 'Founders',
					'problems'        => 'No time',
					'goals'           => 'Calm growth',
					'fears'           => 'Wasted budget',
					'dreams'          => 'A clearer plan',
					'social_pressure' => 'Competitors are moving',
					'demographics'    => 'B2B',
				),
			)
		);

		$service = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Audiences_Page::class, $service );

		ob_start();
		$service->render_audience_card(
			'aud_test',
			array(
				'name'            => 'Founders',
				'problems'        => 'No time',
				'goals'           => 'Calm growth',
				'fears'           => 'Wasted budget',
				'dreams'          => 'A clearer plan',
				'social_pressure' => 'Competitors are moving',
				'demographics'    => 'B2B',
			)
		);
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Founders', $output );
		$this->assertStringContainsString( 'No time', $output );
		$this->assertStringContainsString( 'pwseo-audience', $output );
	}

	public function test_audience_generation_parsers_progress_and_rows(): void {
		$service = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Audiences_Page::class, $service );

		$_POST['pwseo_generate_count']           = '50';
		$_POST['pwseo_use_ai_target_basis']      = '1';
		$_POST['pwseo_additional_instructions']  = "Keep it concise.\n<script>Bad</script>";
		$args                                   = $this->invoke_private( $service, 'get_generation_request_args' );

		$this->assertSame( 10, $args['count'] );
		$this->assertTrue( $args['use_ai_target_basis'] );
		$this->assertSame( 'Keep it concise.', $args['additional_instructions'] );

		$run = array(
			'token'                   => 'run_abc',
			'requested'               => 3,
			'created'                 => 1,
			'failed'                  => 1,
			'next_index'              => 3,
			'is_complete'             => false,
			'use_ai_target_basis'     => true,
			'additional_instructions' => 'Test',
			'runs'                    => array(
				array(
					'index'       => 2,
					'status'      => 'failed',
					'message'     => 'Could not generate.',
					'audience_id' => '',
					'name'        => '',
				),
				array(
					'index'       => 1,
					'status'      => 'success',
					'audience_id' => 'aud_1',
					'name'        => 'Operators',
				),
				array(
					'index'  => 0,
					'status' => 'ignored',
				),
			),
		);

		$progress = $this->invoke_private( $service, 'get_generation_progress', array( $run ) );
		$rows     = $this->invoke_private( $service, 'get_generation_rows_by_index', array( $run ) );

		$this->assertSame( 3, $progress['requested'] );
		$this->assertSame( 3, $progress['completed'] );
		$this->assertSame( 1, $progress['created'] );
		$this->assertArrayHasKey( 1, $rows );
		$this->assertArrayHasKey( 2, $rows );
		$this->assertArrayNotHasKey( 0, $rows );
		$this->assertStringContainsString( 'Generating audience 3 of 3', $this->invoke_private( $service, 'get_generator_status_message', array( $progress ) ) );
		$progress['is_complete'] = true;
		$this->assertSame( 'Audience generation complete.', $this->invoke_private( $service, 'get_generator_status_message', array( $progress ) ) );

		$this->set_private_property( $service, 'current_generation_run', $run );
		$output = $this->capture_private_output( $service, 'render_generator_result_shell' );

		$this->assertStringContainsString( 'data-run-token="run_abc"', $output );
		$this->assertStringContainsString( 'Saved &quot;Operators&quot; as aud_1.', $output );
		$this->assertStringContainsString( 'Could not generate.', $output );
		$this->assertStringContainsString( 'Waiting to generate', $output );
	}

	public function test_admin_assets_only_enqueue_on_matching_hooks(): void {
		$settings  = Plugin::instance()->get_service( 'settings_page' );
		$locations = Plugin::instance()->get_service( 'locations_page' );
		$audiences = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Settings_Page::class, $settings );
		$this->assertInstanceOf( Locations_Page::class, $locations );
		$this->assertInstanceOf( Audiences_Page::class, $audiences );

		$settings->enqueue_assets( 'dashboard_page_nope' );
		$this->assertFalse( wp_style_is( 'pwseo-settings-page', 'enqueued' ) );

		$settings->enqueue_assets( 'settings_page_pwseo-settings' );
		$locations->enqueue_assets( 'settings_page_pwseo-locations' );
		$audiences->enqueue_assets( 'settings_page_pwseo-audiences' );

		$this->assertTrue( wp_style_is( 'pwseo-settings-page', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'pwseo-locations-page', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'pwseo-audiences-page', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'pwseo-audiences-page', 'enqueued' ) );
	}

	public function test_audit_and_feed_audit_pages_render_shells(): void {
		$audit = $this->render_service_page( 'audit_page' );
		$this->assertStringContainsString( 'SEO Audit', $audit );
		$this->assertStringContainsString( 'wrap pwseo-audit', $audit );

		$feed_audit = $this->render_service_page( 'feed_audit_page' );
		$this->assertStringContainsString( 'Feed Audit', $feed_audit );
		$this->assertStringContainsString( 'pwseo-feed-audit-start', $feed_audit );
	}

	public function test_admin_services_are_registered_with_expected_types(): void {
		$this->assertInstanceOf( Settings_Page::class, Plugin::instance()->get_service( 'settings_page' ) );
		$this->assertInstanceOf( Locations_Page::class, Plugin::instance()->get_service( 'locations_page' ) );
		$this->assertInstanceOf( Audiences_Page::class, Plugin::instance()->get_service( 'audiences_page' ) );
		$this->assertInstanceOf( Audit_Page::class, Plugin::instance()->get_service( 'audit_page' ) );
		$this->assertInstanceOf( Feed_Audit_Page::class, Plugin::instance()->get_service( 'feed_audit_page' ) );
	}

	public function test_audiences_page_redirects_unavailable_generator_on_load_hook_and_not_mid_render(): void {
		$service = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Audiences_Page::class, $service );

		$service->register_menu_page();
		$hook_name = get_plugin_page_hookname( 'pwseo-audiences', 'options-general.php' );
		$this->assertNotFalse(
			has_action( 'load-' . $hook_name, array( $service, 'maybe_redirect_unavailable_generator' ) )
		);

		$_GET['pwseo_view'] = 'generate';
		$redirected         = '';
		$intercepted        = false;
		$interceptor        = static function ( string $location ) use ( &$redirected, &$intercepted ): string {
			$redirected  = $location;
			$intercepted = true;
			throw new \RuntimeException( 'pwseo_test_redirect_intercepted' );
		};
		add_filter( 'wp_redirect', $interceptor );

		try {
			$service->maybe_redirect_unavailable_generator();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'pwseo_test_redirect_intercepted', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $interceptor );
		}

		$this->assertTrue( $intercepted, 'Expected load hook to redirect when generator is requested without PressWOW AI.' );
		$this->assertStringContainsString( 'pwseo_generation_unavailable=1', $redirected );

		// Rendering itself must never redirect mid-output.
		$rendered = $this->render_service_page( 'audiences_page' );
		$this->assertStringContainsString( 'Audiences', $rendered );
	}
}
