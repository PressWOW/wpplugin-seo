<?php
/**
 * Admin page render and form-handler integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Admin\Audiences_Page;
use PressWOW\SEO\Admin\Locations_Page;
use PressWOW\SEO\Admin\Settings_Page;
use PressWOW\SEO\Plugin;

final class AdminPageRenderIntegrationTest extends WP_UnitTestCase {

	private int $admin_id;

	private int $subscriber_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->admin_id );
		set_current_screen( 'dashboard' );
		$_GET  = array();
		$_POST = array();
	}

	public function tear_down(): void {
		delete_transient( 'settings_errors' );
		delete_option( 'pwseo_flush_rewrite_rules' );
		delete_option( 'pwseo_locations' );
		delete_option( 'pwseo_audiences' );
		delete_option( 'pwseo_google_verification_filename' );
		delete_option( 'pwseo_google_verification_content' );
		delete_option( 'pwseo_bing_verification_content' );
		delete_option( 'pwseo_sitemap_excluded_types' );
		delete_option( 'pwseo_sitemap_images' );
		delete_option( 'pwseo_sitemap_news_name_custom' );
		delete_option( 'pwseo_sitemap_news_name' );
		foreach ( array( 'pwseo-file-verification', 'pwseo-settings-page', 'pwseo-locations-page', 'pwseo-audiences-page', 'pwseo-admin-ui' ) as $handle ) {
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		$GLOBALS['wp_settings_errors'] = array();
		$_GET                          = array();
		$_POST                         = array();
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

	private function intercept_redirect( callable $action ): string {
		$location = '';
		$redirect = static function ( string $url ) use ( &$location ): string {
			$location = $url;
			throw new RuntimeException( 'Intercept admin redirect.' );
		};
		add_filter( 'wp_redirect', $redirect );

		try {
			$action();
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Intercept admin redirect.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}

		return $location;
	}

	/**
	 * @dataProvider admin_page_smoke_provider
	 */
	public function test_admin_pages_render_expected_shells( string $service_name, string $expected_marker ): void {
		$output = $this->render_service_page( $service_name );

		$this->assertStringContainsString( $expected_marker, $output );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function admin_page_smoke_provider(): array {
		return array(
			'settings'   => array( 'settings_page', 'pwseo-accordion' ),
			'locations'  => array( 'locations_page', 'pwseo_location_action' ),
			'audiences'  => array( 'audiences_page', 'pwseo_audience_action' ),
			'audit'      => array( 'audit_page', 'pwseo-audit-url-list' ),
			'feed_audit' => array( 'feed_audit_page', 'pwseo-feed-audit-start' ),
		);
	}

	public function test_settings_handle_save_enforces_nonce_capability_and_redirects(): void {
		$service = Plugin::instance()->get_service( 'settings_page' );
		$this->assertInstanceOf( Settings_Page::class, $service );

		// Invalid nonce does not persist settings or redirect.
		$_POST = array(
			'pwseo_feature_slug'                 => 'index-now',
			'_wpnonce'                           => 'invalid-nonce',
			'pwseo_google_verification_filename' => 'google-csrf.html',
			'pwseo_google_verification_content'  => 'google-site-verification: google-csrf.html',
		);
		$this->assertSame( '', $this->intercept_redirect( array( $service, 'handle_save' ) ) );
		$this->assertFalse( get_option( 'pwseo_google_verification_filename', false ) );

		// Unauthorized subscriber cannot save settings even with a valid nonce.
		wp_set_current_user( $this->subscriber_id );
		$_POST['_wpnonce'] = wp_create_nonce( 'pwseo_save_index-now' );
		$this->assertSame( '', $this->intercept_redirect( array( $service, 'handle_save' ) ) );
		$this->assertFalse( get_option( 'pwseo_google_verification_filename', false ) );

		// Invalid verification values redirect with error flag and preserve settings_errors transient.
		wp_set_current_user( $this->admin_id );
		$_POST = array(
			'pwseo_feature_slug'                 => 'index-now',
			'_wpnonce'                           => wp_create_nonce( 'pwseo_save_index-now' ),
			'pwseo_google_verification_filename' => ' google-invalid.html ',
			'pwseo_google_verification_content'  => 'wrong',
			'pwseo_bing_verification_content'    => '',
		);
		$error_location = $this->intercept_redirect( array( $service, 'handle_save' ) );
		$this->assertStringContainsString( 'settings-updated=1', $error_location );
		$this->assertStringContainsString( 'pwseo_error=index-now', $error_location );
		$this->assertStringNotContainsString( 'pwseo_saved=', $error_location );

		$errors = get_transient( 'settings_errors' );
		$this->assertIsArray( $errors );
		$this->assertSame( 'pwseo_file_verification', $errors[0]['setting'] );

		// Valid save redirects with saved flag and clears settings_errors transient.
		$GLOBALS['wp_settings_errors'] = array();
		$_POST = array(
			'pwseo_feature_slug'                 => 'index-now',
			'_wpnonce'                           => wp_create_nonce( 'pwseo_save_index-now' ),
			'pwseo_google_verification_filename' => 'google-admin.html',
			'pwseo_google_verification_content'  => 'google-site-verification: google-admin.html',
			'pwseo_bing_verification_content'    => '<users><user>BING_Admin-123</user></users>',
		);
		$saved_location = $this->intercept_redirect( array( $service, 'handle_save' ) );
		$this->assertStringContainsString( 'settings-updated=1', $saved_location );
		$this->assertStringContainsString( 'pwseo_saved=index-now', $saved_location );
		$this->assertStringNotContainsString( 'pwseo_error=', $saved_location );
		$this->assertFalse( get_transient( 'settings_errors' ) );
		$this->assertSame( 'google-admin.html', get_option( 'pwseo_google_verification_filename' ) );
	}

	public function test_route_neutral_settings_save_does_not_schedule_rewrite_flush(): void {
		$service = Plugin::instance()->get_service( 'settings_page' );
		$this->assertInstanceOf( Settings_Page::class, $service );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$_POST = array(
			'pwseo_feature_slug'             => 'sitemap',
			'_wpnonce'                       => wp_create_nonce( 'pwseo_save_sitemap' ),
			'pwseo_sitemap_included_types'   => array( 'post', 'page' ),
			'pwseo_sitemap_images'           => '1',
			'pwseo_sitemap_news_name_custom' => '1',
			'pwseo_sitemap_news_name'        => 'PressWOW News',
		);

		$location = $this->intercept_redirect( array( $service, 'handle_save' ) );
		$this->assertStringContainsString( 'pwseo_saved=sitemap', $location );
		$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );
	}

	public function test_locations_handle_save_enforces_security_and_sanitizes_roundtrip(): void {
		$service = Plugin::instance()->get_service( 'locations_page' );
		$this->assertInstanceOf( Locations_Page::class, $service );

		$payload = array(
			'pwseo_location_action' => 'save',
			'_wpnonce'              => 'invalid-nonce',
			'pwseo_loc'             => array(
				'internal_name' => '<b>Main</b> Office',
				'name'          => '<script>Bad</script> Good Name',
				'business_type' => 'NotAType',
				'lat'           => '91',
				'lng'           => '8.54',
				'hours'         => array(
					0 => array(
						'slots' => array(
							array( 'open' => '08:30', 'close' => '25:00' ),
						),
					),
					1 => array(
						'closed' => '1',
						'slots'  => array(
							array( 'open' => '10:00', 'close' => '16:00' ),
						),
					),
				),
				'service_areas' => array(
					array( 'type' => 'Planet', 'name' => 'Zurich <b>City</b>' ),
					array( 'type' => 'Country', 'name' => '' ),
				),
			),
		);

		// Invalid nonce is rejected.
		$_POST = $payload;
		$this->assertSame( '', $this->intercept_redirect( array( $service, 'handle_save' ) ) );
		$this->assertSame( array(), get_option( 'pwseo_locations', array() ) );

		// Subscriber lacking manage_options is rejected.
		wp_set_current_user( $this->subscriber_id );
		$_POST['_wpnonce'] = wp_create_nonce( 'pwseo_save_location' );
		$this->assertSame( '', $this->intercept_redirect( array( $service, 'handle_save' ) ) );
		$this->assertSame( array(), get_option( 'pwseo_locations', array() ) );

		// Admin save persists normalized location and auto-sets first location as default.
		wp_set_current_user( $this->admin_id );
		$_POST['_wpnonce'] = wp_create_nonce( 'pwseo_save_location' );
		$location_redirect = $this->intercept_redirect( array( $service, 'handle_save' ) );
		$this->assertStringContainsString( 'pwseo_saved=1', $location_redirect );

		$stored = get_option( 'pwseo_locations', array() );
		$this->assertCount( 1, $stored );
		$saved = reset( $stored );
		$this->assertSame( 'Main Office', $saved['internal_name'] );
		$this->assertSame( 'Good Name', $saved['name'] );
		$this->assertSame( 'LocalBusiness', $saved['business_type'] );
		$this->assertSame( '', $saved['lat'] );
		$this->assertSame( '8.54', $saved['lng'] );
		$this->assertSame( '09:00', $saved['hours'][0]['slots'][0]['open'] );
		$this->assertSame( '17:00', $saved['hours'][0]['slots'][0]['close'] );
		$this->assertTrue( $saved['hours'][1]['closed'] );
		$this->assertTrue( $saved['is_default'] );
		$this->assertSame( array( array( 'type' => 'City', 'name' => 'Zurich City' ) ), $saved['service_areas'] );
	}

	public function test_locations_page_renders_multiple_cards_without_duplicate_logo_id(): void {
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
				'loc_def456' => array(
					'internal_name' => 'Berlin Office',
					'name'          => 'PressWOW Berlin',
					'city'          => 'Berlin',
					'is_local'      => true,
					'business_type' => 'LocalBusiness',
					'is_default'    => false,
				),
			)
		);

		$output = $this->render_service_page( 'locations_page' );

		$this->assertStringContainsString( 'Zurich Office', $output );
		$this->assertStringContainsString( 'Berlin Office', $output );
		$this->assertStringContainsString( 'ProfessionalService', $output );
		$this->assertLessThanOrEqual(
			1,
			substr_count( $output, 'id="pwseo-loc-logo"' ),
			'Rendered Locations page must not emit duplicate id="pwseo-loc-logo" attributes.'
		);
	}

	public function test_audiences_handle_save_enforces_security_and_persists_crud_roundtrip(): void {
		$service = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Audiences_Page::class, $service );

		$_POST = array(
			'pwseo_audience_action' => 'save',
			'_wpnonce'              => 'invalid-nonce',
			'pwseo_aud'             => array(
				'name'     => '<b>Founders</b>',
				'problems' => 'Too many tabs',
			),
		);
		$this->assertSame( '', $this->intercept_redirect( array( $service, 'handle_save' ) ) );
		$this->assertSame( array(), get_option( 'pwseo_audiences', array() ) );

		wp_set_current_user( $this->subscriber_id );
		$_POST['_wpnonce'] = wp_create_nonce( 'pwseo_save_audience' );
		$this->assertSame( '', $this->intercept_redirect( array( $service, 'handle_save' ) ) );
		$this->assertSame( array(), get_option( 'pwseo_audiences', array() ) );

		wp_set_current_user( $this->admin_id );
		$_POST['_wpnonce'] = wp_create_nonce( 'pwseo_save_audience' );
		$create_redirect   = $this->intercept_redirect( array( $service, 'handle_save' ) );
		$this->assertStringContainsString( 'pwseo_saved=1', $create_redirect );

		$stored = get_option( 'pwseo_audiences', array() );
		$this->assertCount( 1, $stored );
		$audience_id = (string) array_key_first( $stored );
		$this->assertSame( 'Founders', $stored[ $audience_id ]['name'] );

		$_POST = array(
			'pwseo_audience_action' => 'save',
			'pwseo_audience_id'     => $audience_id,
			'_wpnonce'              => wp_create_nonce( 'pwseo_save_audience' ),
			'pwseo_aud'             => array(
				'name'  => 'Operators',
				'goals' => 'Ship faster',
			),
		);
		$update_redirect = $this->intercept_redirect( array( $service, 'handle_save' ) );
		$this->assertStringContainsString( '#aud-' . $audience_id, $update_redirect );

		$updated = get_option( 'pwseo_audiences', array() );
		$this->assertSame( 'Operators', $updated[ $audience_id ]['name'] );
		$this->assertSame( 'Ship faster', $updated[ $audience_id ]['goals'] );
	}

	public function test_admin_assets_enqueue_only_on_matching_hooks_and_share_settings_css(): void {
		$settings  = Plugin::instance()->get_service( 'settings_page' );
		$locations = Plugin::instance()->get_service( 'locations_page' );
		$audiences = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Settings_Page::class, $settings );
		$this->assertInstanceOf( Locations_Page::class, $locations );
		$this->assertInstanceOf( Audiences_Page::class, $audiences );

		$settings->enqueue_assets( 'dashboard_page_nope' );
		$locations->enqueue_assets( 'dashboard_page_nope' );
		$audiences->enqueue_assets( 'dashboard_page_nope' );
		$this->assertFalse( wp_style_is( 'pwseo-settings-page', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'pwseo-locations-page', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'pwseo-audiences-page', 'enqueued' ) );

		$settings->enqueue_assets( 'settings_page_pwseo-settings' );
		$locations->enqueue_assets( 'settings_page_pwseo-locations' );
		$audiences->enqueue_assets( 'settings_page_pwseo-audiences' );

		foreach ( array( 'pwseo-settings-page', 'pwseo-locations-page', 'pwseo-audiences-page' ) as $handle ) {
			$this->assertTrue( wp_style_is( $handle, 'enqueued' ), $handle );
			$this->assertTrue( wp_script_is( $handle, 'enqueued' ), $handle );
			$style = wp_styles()->registered[ $handle ] ?? null;
			$this->assertInstanceOf( _WP_Dependency::class, $style );
			$this->assertStringEndsWith( 'assets/css/settings-page.css', (string) $style->src );
		}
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
		$redirected         = $this->intercept_redirect( array( $service, 'maybe_redirect_unavailable_generator' ) );
		$this->assertStringContainsString( 'pwseo_generation_unavailable=1', $redirected );

		$rendered = $this->render_service_page( 'audiences_page' );
		$this->assertStringContainsString( 'pwseo-audiences-header', $rendered );
	}

	public function test_locations_and_audiences_get_actions_enforce_csrf_capabilities_and_reassign_default(): void {
		$locations = Plugin::instance()->get_service( 'locations_page' );
		$audiences = Plugin::instance()->get_service( 'audiences_page' );
		$this->assertInstanceOf( Locations_Page::class, $locations );
		$this->assertInstanceOf( Audiences_Page::class, $audiences );

		update_option( 'pwseo_locations', array( 'loc_aaa111' => array( 'internal_name' => 'Zurich', 'is_default' => true ), 'loc_bbb222' => array( 'internal_name' => 'Berlin', 'is_default' => false ) ) );
		update_option( 'pwseo_audiences', array( 'aud_aaa111' => array( 'name' => 'Founders' ) ) );

		foreach ( array( array( 'pwseo_set_default', 'loc_bbb222', array( $locations, 'handle_set_default' ) ), array( 'pwseo_delete_location', 'loc_bbb222', array( $locations, 'handle_delete' ) ), array( 'pwseo_delete_audience', 'aud_aaa111', array( $audiences, 'handle_delete' ) ) ) as list( $action, $id, $handler ) ) {
			wp_set_current_user( $this->admin_id );
			$_GET = array( $action => $id, '_wpnonce' => 'invalid-nonce' );
			$this->assertSame( '', $this->intercept_redirect( $handler ), $action . ' invalid nonce' );

			wp_set_current_user( $this->subscriber_id );
			$_GET = array( $action => $id, '_wpnonce' => wp_create_nonce( $action ) );
			$this->assertSame( '', $this->intercept_redirect( $handler ), $action . ' subscriber' );
		}
		$this->assertCount( 2, get_option( 'pwseo_locations' ) );
		$this->assertTrue( get_option( 'pwseo_locations' )['loc_aaa111']['is_default'] );
		$this->assertCount( 1, get_option( 'pwseo_audiences' ) );

		wp_set_current_user( $this->admin_id );
		$_GET = array( 'pwseo_set_default' => 'loc_bbb222', '_wpnonce' => wp_create_nonce( 'pwseo_set_default' ) );
		$this->assertStringContainsString( 'pwseo_saved=1', $this->intercept_redirect( array( $locations, 'handle_set_default' ) ) );
		$this->assertTrue( get_option( 'pwseo_locations' )['loc_bbb222']['is_default'] );
		$this->assertFalse( get_option( 'pwseo_locations' )['loc_aaa111']['is_default'] );

		$_GET = array( 'pwseo_delete_location' => 'loc_bbb222', '_wpnonce' => wp_create_nonce( 'pwseo_delete_location' ) );
		$this->assertStringContainsString( 'pwseo_deleted=1', $this->intercept_redirect( array( $locations, 'handle_delete' ) ) );
		$remaining = get_option( 'pwseo_locations' );
		$this->assertSame( array( 'loc_aaa111' ), array_keys( $remaining ) );
		$this->assertTrue( $remaining['loc_aaa111']['is_default'] );

		$_GET = array( 'pwseo_delete_audience' => 'aud_aaa111', '_wpnonce' => wp_create_nonce( 'pwseo_delete_audience' ) );
		$this->assertStringContainsString( 'pwseo_deleted=1', $this->intercept_redirect( array( $audiences, 'handle_delete' ) ) );
		$this->assertSame( array(), get_option( 'pwseo_audiences' ) );
	}
}
