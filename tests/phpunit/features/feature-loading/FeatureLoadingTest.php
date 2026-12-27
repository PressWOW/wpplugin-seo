<?php
/**
 * SEO feature loading integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Admin\Feature_Manager;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Plugin;

/**
 * @covers \PressWOW\SEO\Admin\Feature_Manager
 * @covers \PressWOW\SEO\Features\Feature_Loader
 */
final class FeatureLoadingTest extends WP_UnitTestCase {

	/**
	 * Slugs every valid SEO feature manifest must expose.
	 *
	 * @return array<int, string>
	 */
	private function expected_manifest_slugs(): array {
		return array(
			'breadcrumbs',
			'cornerstone',
			'details-faq',
			'feeds',
			'index-now',
			'llms-txt',
			'schema',
			'schema-article',
			'schema-post',
			'seo-meta',
			'sitemap',
			'social-profiles',
			'social-title',
			'title-rewrite',
		);
	}

	public function test_all_manifest_features_are_discovered_and_active(): void {
		$manager = new Feature_Manager();
		$slugs   = $manager->get_active_slugs();

		sort( $slugs );

		$this->assertSame( $this->expected_manifest_slugs(), $slugs );

		foreach ( $this->expected_manifest_slugs() as $slug ) {
			$feature = $manager->get_feature( $slug );

			$this->assertIsArray( $feature );
			$this->assertTrue( $manager->is_active( $slug ) );
			$this->assertArrayHasKey( 'feature_class', $feature );
			$this->assertTrue( class_exists( (string) $feature['feature_class'] ) );
		}
	}

	public function test_feature_loader_loads_every_feature_in_settings_order(): void {
		$loader = Plugin::instance()->get_service( 'feature_loader' );

		$this->assertInstanceOf( Feature_Loader::class, $loader );

		$features = $loader->get_features();

		$this->assertSame(
			array(
				'seo-meta',
				'feeds',
				'cornerstone',
				'title-rewrite',
				'breadcrumbs',
				'social-title',
				'schema',
				'schema-article',
				'schema-post',
				'sitemap',
				'index-now',
				'llms-txt',
				'social-profiles',
				'details-faq',
			),
			array_keys( $features )
		);

		foreach ( $features as $feature ) {
			$this->assertInstanceOf( Feature_Interface::class, $feature );
		}
	}

	public function test_non_admin_boot_scopes_rest_frontend_and_admin_hooks(): void {
		$plugin = Plugin::instance();

		$this->assertSame( 5, has_action( 'rest_api_init', array( $plugin, 'register_rest_hooks' ) ) );
		$this->assertSame( 0, has_action( 'wp', array( $plugin, 'register_frontend_hooks' ) ) );
		$this->assertFalse( has_action( 'wp_ajax_pwseo_audit_init' ) );
		$this->assertFalse( has_action( 'wp_ajax_pwseo_feed_audit_init' ) );
	}

	public function test_plugin_init_is_idempotent_and_get_service_is_lazy_without_registering_hooks(): void {
		$plugin = Plugin::instance();

		$services_prop = new \ReflectionProperty( Plugin::class, 'services' );
		$before_loader = $plugin->get_service( 'feature_loader' );
		$before_policy = $plugin->get_service( 'indexability_policy' );

		// Audit runners must not be eagerly composed during boot.
		$services_before = $services_prop->getValue( $plugin );
		$this->assertIsArray( $services_before );
		$this->assertArrayNotHasKey( 'audit_runner', $services_before );
		$this->assertArrayNotHasKey( 'feed_audit_runner', $services_before );

		// Calling init() a second time must be a no-op and preserve instances and hook counts.
		$initialized_prop = new \ReflectionProperty( Plugin::class, 'initialized' );
		$this->assertTrue( $initialized_prop->getValue( $plugin ) );

		$rest_hook    = $GLOBALS['wp_filter']['rest_api_init'] ?? null;
		$hooks_before = $rest_hook instanceof \WP_Hook ? count( $rest_hook->callbacks[5] ?? array() ) : 0;
		$plugin->init();
		$hooks_after = $rest_hook instanceof \WP_Hook ? count( $rest_hook->callbacks[5] ?? array() ) : 0;

		$this->assertSame( $hooks_before, $hooks_after );
		$this->assertSame( $before_loader, $plugin->get_service( 'feature_loader' ) );
		$this->assertSame( $before_policy, $plugin->get_service( 'indexability_policy' ) );

		// Calling register_rest_hooks() twice must not throw or duplicate routes.
		$plugin->register_rest_hooks();
		$plugin->register_rest_hooks();

		// Requesting one lazy service instantiates only that service and never calls register_hooks().
		$row_actions = $plugin->get_service( 'post_row_actions' );
		$this->assertInstanceOf( \PressWOW\SEO\Admin\Post_Row_Actions::class, $row_actions );
		$this->assertFalse( has_action( 'admin_init', array( $row_actions, 'attach_row_action_filters' ) ) );

		$services_after = $services_prop->getValue( $plugin );
		$this->assertIsArray( $services_after );
		$this->assertArrayNotHasKey( 'audit_runner', $services_after );
		$this->assertArrayNotHasKey( 'feed_audit_runner', $services_after );
	}
}
