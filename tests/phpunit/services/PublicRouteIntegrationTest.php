<?php
/**
 * Public route delivery policy integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Services\Public_Route;

final class PublicRouteIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		set_query_var( 'pwseo_test_route', '' );
		delete_option( 'pwseo_flush_rewrite_rules' );

		parent::tear_down();
	}

	public function test_registers_renderer_before_canonical_redirect_and_filters_only_recognized_values(): void {
		$route    = new Public_Route( 'pwseo_test_route', array( 'one', 'two' ) );
		$renderer = static function (): void {};

		$route->register_renderer( $renderer );

		$this->assertSame( Public_Route::DELIVERY_PRIORITY, has_action( 'template_redirect', $renderer ) );
		$this->assertSame( 10, has_filter( 'redirect_canonical', array( $route, 'prevent_canonical_redirect' ) ) );

		set_query_var( 'pwseo_test_route', 'one' );
		$this->assertFalse( $route->prevent_canonical_redirect( 'https://example.org/one/' ) );

		set_query_var( 'pwseo_test_route', 'two' );
		$this->assertFalse( $route->prevent_canonical_redirect( 'https://example.org/two/' ) );

		set_query_var( 'pwseo_test_route', 'unknown' );
		$this->assertSame(
			'https://example.org/unknown/',
			$route->prevent_canonical_redirect( 'https://example.org/unknown/' )
		);

		set_query_var( 'pwseo_test_route', '' );
		$this->assertSame(
			'https://example.org/ordinary/',
			$route->prevent_canonical_redirect( 'https://example.org/ordinary/' )
		);

		remove_action( 'template_redirect', $renderer, Public_Route::DELIVERY_PRIORITY );
		remove_filter( 'redirect_canonical', array( $route, 'prevent_canonical_redirect' ) );
	}

	public function test_schedules_the_existing_delayed_rewrite_flush(): void {
		delete_option( 'pwseo_flush_rewrite_rules' );

		Public_Route::schedule_rewrite_flush();

		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
	}

	/**
	 * @dataProvider invalid_route_signature_provider
	 * @param array<int, mixed> $recognized_values Recognized query var values.
	 */
	public function test_rejects_invalid_route_signatures( string $query_var, array $recognized_values ): void {
		$this->expectException( InvalidArgumentException::class );
		new Public_Route( $query_var, $recognized_values );
	}

	/**
	 * @return array<string, array{0: string, 1: array<int, mixed>}>
	 */
	public function invalid_route_signature_provider(): array {
		return array(
			'empty query var'      => array( '', array( 'one' ) ),
			'empty values list'    => array( 'pwseo_test_route', array() ),
			'non-string value'     => array( 'pwseo_test_route', array( 1 ) ),
		);
	}
}
