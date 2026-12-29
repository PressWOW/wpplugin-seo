<?php
/**
 * SEO feature loading integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Admin\Post_Row_Actions;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Plugin;

final class FeatureLoadingTest extends WP_UnitTestCase {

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
		$this->assertFalse( has_action( 'wp_ajax_pwseo_audit_init' ) );
		$this->assertFalse( has_action( 'wp_ajax_pwseo_feed_audit_init' ) );
	}

	public function test_plugin_init_is_idempotent_and_get_service_is_lazy_without_registering_hooks(): void {
		$plugin        = Plugin::instance();
		$before_loader = $plugin->get_service( 'feature_loader' );
		$before_policy = $plugin->get_service( 'indexability_policy' );

		$rest_hook    = $GLOBALS['wp_filter']['rest_api_init'] ?? null;
		$hooks_before = $rest_hook instanceof \WP_Hook ? count( $rest_hook->callbacks[5] ?? array() ) : 0;
		$plugin->init();
		$hooks_after = $rest_hook instanceof \WP_Hook ? count( $rest_hook->callbacks[5] ?? array() ) : 0;

		$this->assertSame( $hooks_before, $hooks_after );
		$this->assertSame( $before_loader, $plugin->get_service( 'feature_loader' ) );
		$this->assertSame( $before_policy, $plugin->get_service( 'indexability_policy' ) );

		// Firing rest_api_init twice keeps REST route registration idempotent.
		do_action( 'rest_api_init', rest_get_server() );
		do_action( 'rest_api_init', rest_get_server() );
		$this->assertArrayHasKey( '/pwseo/v1/audience-generation/step', rest_get_server()->get_routes() );

		// Requesting a lazy admin service instantiates it without attaching its hooks.
		$row_actions = $plugin->get_service( 'post_row_actions' );
		$this->assertInstanceOf( Post_Row_Actions::class, $row_actions );
		$this->assertSame( $row_actions, $plugin->get_service( 'post_row_actions' ) );
		$this->assertFalse( has_action( 'admin_init', array( $row_actions, 'attach_row_action_filters' ) ) );
		$this->assertNull( $plugin->get_service( 'unknown_service_key' ) );
	}
}
